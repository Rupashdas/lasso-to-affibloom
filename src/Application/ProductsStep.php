<?php
/**
 * The products family.
 *
 * @package AffibloomLassoMigrator
 */

declare( strict_types=1 );

namespace AffibloomLassoMigrator\Application;

use AffibloomLassoMigrator\Domain\Lasso\LassoRecord;
use AffibloomLassoMigrator\Domain\Lasso\LassoSource;
use AffibloomLassoMigrator\Domain\Migration\Action;
use AffibloomLassoMigrator\Domain\Migration\Family;
use AffibloomLassoMigrator\Domain\Migration\MigratedProducts;
use AffibloomLassoMigrator\Domain\Migration\MigrationLine;
use AffibloomLassoMigrator\Domain\Migration\MigrationMark;
use AffibloomLassoMigrator\Domain\Migration\ProductRules;
use AffibloomLassoMigrator\Domain\Migration\ProductWriter;
use InvalidArgumentException;

/**
 * The products family (F10 R4-R6, D1, D4-D7, D19; Tasks 25A, 26A): one line per Lasso record, every status. A record
 * that already has a product is unchanged (a product of the one-time import is adopted: it gets its mark); one with
 * no link is skipped with the ASIN in its slug; a published one becomes a new product with the record's dates; a
 * trashed one a product in the trash; a retired one a retired product pointing at its target's, made after the
 * targets. A published record whose link a product no record has already holds takes that product over with its
 * values and dates instead of a second one: Auto-Detect makes products from the posts' links between Affibloom's
 * activation and the migration (staging 2026-11-30, issue A). A value Affibloom refuses is an error line and the rest go on; two products with one Lasso ID stop the
 * family. The dry run and the run share each record's decision, so the run does what the dry run said.
 *
 * With --update (D8; Task 26B) a record changed in Lasso since its migration updates its product, unless the product
 * was changed in Affibloom too: then it is kept and reported, and --force takes Lasso's side. A product no longer
 * published in Affibloom is left as it is; a record deleted in Lasso is reported and its product kept.
 */
final class ProductsStep implements RunStep {

	/** R6: how far a retired record's pointer is followed. */
	private const MAX_HOPS = 50;

	/** The note of a record that takes over the product Affibloom made from its link (staging 2026-11-30, issue A). */
	private const TAKEN_OVER = "made by Affibloom from the same link before the migration: taken over with Lasso's values";

	/** The fields Affibloom keeps fresh from Amazon itself, which a forced restore leaves (Task 29A). */
	private const KEPT_FRESH = array( 'price', 'show_price' );

	/**
	 * Builds the step.
	 *
	 * @param LassoSource       $source   Lasso's records.
	 * @param LassoRecordMapper $mapper   A record as Affibloom's fields.
	 * @param MigratedProducts  $migrated The ID map and the marks.
	 * @param ProductRules      $rules    What Affibloom refuses.
	 * @param ProductWriter     $writer   Affibloom's products, written through its API.
	 */
	public function __construct( private LassoSource $source, private LassoRecordMapper $mapper, private MigratedProducts $migrated, private ProductRules $rules, private ProductWriter $writer ) {}

	/**
	 * The family it migrates.
	 */
	public function family(): Family {
		return Family::Products;
	}

	/**
	 * One line per Lasso record, nothing written.
	 *
	 * @param bool $update Refresh migrated products from Lasso (--update).
	 * @param bool $force  Take Lasso's side where both changed (--force).
	 * @return list<MigrationLine>
	 */
	public function plan( bool $update = false, bool $force = false ): array {
		$decisions = $this->decisions( $update, $force );

		return array_merge( array_map( static fn ( array $decision ): MigrationLine => $decision['line'], $decisions ), $update ? $this->deleted_in_lasso() : array() );
	}

	/**
	 * The migration: published and trashed records first, then the retired ones, so their targets have products.
	 *
	 * @param bool $update Refresh migrated products from Lasso (--update).
	 * @param bool $force  Take Lasso's side where both changed (--force).
	 * @return list<MigrationLine>
	 */
	public function run( bool $update = false, bool $force = false ): array {
		$decisions = $this->decisions( $update, $force );
		$lines     = array();
		foreach ( $decisions as $key => $decision ) {
			if ( Action::Retire !== $decision['line']->action ) {
				$lines[ $key ] = $this->apply( $decision );
			}
		}
		foreach ( $decisions as $key => $decision ) {
			if ( Action::Retire === $decision['line']->action ) {
				$lines[ $key ] = $this->apply( $decision );
			}
		}
		ksort( $lines );

		return array_merge( array_values( $lines ), $update ? $this->deleted_in_lasso() : array() );
	}

	/**
	 * The records deleted in Lasso since their migration: reported, their products kept (Task 26B).
	 *
	 * @return list<MigrationLine>
	 */
	private function deleted_in_lasso(): array {
		$present = array_flip( $this->source->ids() );
		$lines   = array();
		foreach ( $this->migrated->all() as $lasso_id => $products ) {
			if ( ! isset( $present[ $lasso_id ] ) ) {
				$lines[] = new MigrationLine( Family::Products, (string) $lasso_id, '', '', 'deleted', Action::Skip, '#' . implode( ', #', $products ), 'deleted in Lasso: its product is kept' );
			}
		}

		return $lines;
	}

	/**
	 * Each record's decision, in Lasso's order; the family stops at a record with two products.
	 *
	 * @param bool $update With --update.
	 * @param bool $force  With --force.
	 * @return list<array{record: LassoRecord, line: MigrationLine, fields: array<string, mixed>|null, product: int, target: int, write?: array<string, mixed>, take_over?: bool}>
	 */
	private function decisions( bool $update, bool $force ): array {
		$records = array();
		foreach ( $this->source->records( $this->source->ids() ) as $record ) {
			$records[ $record->id ] = $record;
		}
		// The products records have: none of them is another record's to take over.
		$claimed = array();
		foreach ( $this->migrated->all() as $products ) {
			foreach ( $products as $product ) {
				$claimed[ $product ] = true;
			}
		}

		$decisions = array();
		foreach ( $records as $record ) {
			$products = $this->migrated->for_record( $record->id );
			if ( count( $products ) > 1 ) {
				$decisions[] = $this->decision( $record, Action::Error, null, sprintf( 'Lasso #%d has products %s: keep one, then run again.', $record->id, '#' . implode( ' and #', $products ) ) );
				break;
			}
			$decisions[] = $this->decide( $record, $products[0] ?? 0, $records, $update, $force, $claimed );
		}

		return $decisions;
	}

	/**
	 * What becomes of one record.
	 *
	 * @param LassoRecord             $record  The record.
	 * @param int                     $product Its product, 0 when it has none.
	 * @param array<int, LassoRecord> $records Every record by ID, for a retired one's target.
	 * @param bool                    $update  With --update.
	 * @param bool                    $force   With --force.
	 * @param array<int, true>        $claimed The products a record has or takes over, by ID; a take-over adds its own.
	 * @return array{record: LassoRecord, line: MigrationLine, fields: array<string, mixed>|null, product: int, target: int, write?: array<string, mixed>, take_over?: bool}
	 */
	private function decide( LassoRecord $record, int $product, array $records, bool $update, bool $force, array &$claimed ): array {
		$fields = $this->mapper->fields( $record );
		if ( $product > 0 ) {
			return $update && null !== $fields ? $this->refresh( $record, $product, $fields, $force ) : $this->decision( $record, Action::Unchanged, $fields, '', '#' . $product, $product );
		}
		if ( null === $fields ) {
			return $this->decision( $record, Action::Skip, null, 'no link' );
		}
		$refusals = $this->rules->refusals( $fields );
		if ( array() !== $refusals ) {
			$reasons = array();
			foreach ( $refusals as $field => $reason ) {
				$reasons[] = $field . ': ' . $reason;
			}
			return $this->decision( $record, Action::Error, $fields, implode( '; ', $reasons ) );
		}

		if ( 'lasso_delete' === $record->status ) {
			$target = $this->target( $record, $records );
			return 0 === $target
				? $this->decision( $record, Action::Retire, $fields, 'its target is missing: retired with no pointer' )
				: $this->decision( $record, Action::Retire, $fields, "points at Lasso #$target's product", 'Lasso #' . $target, 0, $target );
		}

		if ( 'publish' === $record->status ) {
			$made = $this->writer->with_link( (string) $fields['url'] );
			if ( $made > 0 && ! isset( $claimed[ $made ] ) ) {
				$claimed[ $made ]      = true;
				$decision              = $this->decision( $record, Action::Update, $fields, self::TAKEN_OVER, '#' . $made, $made );
				$decision['take_over'] = true;

				return $decision;
			}
		}

		return match ( $record->status ) {
			'publish' => $this->decision( $record, Action::Create, $fields, $this->made_from_asin( $record, $fields ) ? 'no link: made from the ASIN ' . $fields['url'] . ' in its slug' : (string) $fields['url'] ),
			'trash'   => $this->decision( $record, Action::Trash, $fields, 'a product in the trash' ),
			default   => $this->decision( $record, Action::Skip, null, 'status ' . $record->status . ': Lasso shows only published records' ),
		};
	}

	/**
	 * Whether the record had no link and its product is made from the ASIN in its slug (staging audit 2026-11-30).
	 *
	 * @param LassoRecord          $record The record.
	 * @param array<string, mixed> $fields Its fields.
	 */
	private function made_from_asin( LassoRecord $record, array $fields ): bool {
		$asin = $this->mapper->asin_from_slug( $record );

		return '' !== $asin && $asin === $fields['url'];
	}

	/**
	 * Whether a migrated product takes its record's new values (D8): only when Lasso changed the record since; not
	 * when the product was changed in Affibloom too, unless --force; never for a product no longer published.
	 *
	 * @param LassoRecord          $record  The record.
	 * @param int                  $product Its product.
	 * @param array<string, mixed> $fields  The record's fields now.
	 * @param bool                 $force   With --force.
	 * @return array{record: LassoRecord, line: MigrationLine, fields: array<string, mixed>|null, product: int, target: int, write?: array<string, mixed>}
	 */
	private function refresh( LassoRecord $record, int $product, array $fields, bool $force ): array {
		$mark = $this->migrated->mark( $product );
		// An adopted product kept the one-time import's values (D7); --force gives it Lasso's where they differ, the
		// Amazon price Affibloom keeps fresh aside (Task 29A, deviation 161). Done once: its mark then says it is not adopted.
		if ( $force && null !== $mark && $mark->adopted ) {
			$current = $this->writer->fields( $product );
			// Affibloom takes the cloaking switch as `link_cloaking` and reads it back as `cloak`.
			$lasso = null === $current ? array() : MigrationMark::differing( $fields, $current + array( 'link_cloaking' => $current['cloak'] ?? null ), self::KEPT_FRESH );
			if ( array() !== $lasso ) {
				$decision          = $this->decision( $record, Action::Update, $fields, "adopted from the one-time import: Lasso's values taken (--force): " . implode( ', ', array_keys( $lasso ) ), '#' . $product, $product );
				$decision['write'] = $lasso;

				return $decision;
			}
		}
		if ( null === $mark || ! $mark->lasso_changed( $fields ) ) {
			// Unmarked: the one-time import's product, adopted as it is by the run.
			return $this->decision( $record, Action::Unchanged, $fields, '', '#' . $product, $product );
		}
		$current = $this->writer->fields( $product );
		if ( null === $current ) {
			return $this->decision( $record, Action::Unchanged, null, 'changed in Lasso, but its product is not published in Affibloom: left as it is', '#' . $product, $product );
		}
		if ( ! $mark->affibloom_changed( $current ) ) {
			return $this->decision( $record, Action::Update, $fields, 'changed in Lasso', '#' . $product, $product );
		}

		return $force
			? $this->decision( $record, Action::Update, $fields, "changed on both sides: Lasso's values taken (--force)", '#' . $product, $product )
			: $this->decision( $record, Action::Skip, null, "changed on both sides: Affibloom's edit kept (--force takes Lasso's)", '#' . $product, $product );
	}

	/**
	 * Carries out a decision and says what was done.
	 *
	 * @param array{record: LassoRecord, line: MigrationLine, fields: array<string, mixed>|null, product: int, target: int, write?: array<string, mixed>, take_over?: bool} $decision The decision.
	 */
	private function apply( array $decision ): MigrationLine {
		$record = $decision['record'];
		$line   = $decision['line'];
		$fields = $decision['fields'];
		if ( Action::Unchanged === $line->action ) {
			// The one-time import's product (D7): adopted, so a later --update can tell an edit from a Lasso change.
			if ( null !== $fields && null === $this->migrated->mark( $decision['product'] ) ) {
				$this->mark( $decision['product'], $record->id, $fields, true );
				return $this->line( $record, Action::Unchanged, $line->target, 'adopted from the one-time import' );
			}
			return $line;
		}
		if ( Action::Update === $line->action && null !== $fields ) {
			try {
				$this->writer->update( $decision['product'], $decision['write'] ?? $fields );
				// A product the migration updates, or takes over, keeps its record's dates: saving it stamps "now", and the
				// Dashboard lists by date changed as Lasso's does (staging audit 2026-11-30).
				$this->writer->date( $decision['product'], $record->date, $record->modified );
				// A restored product carries Lasso's values now, so it is no longer the import's; otherwise the flag stays.
				$this->mark( $decision['product'], $record->id, $fields, ! isset( $decision['write'] ) && ( $this->migrated->mark( $decision['product'] )->adopted ?? false ) );
			} catch ( InvalidArgumentException $refused ) {
				return $this->line( $record, Action::Error, $line->target, $refused->getMessage() );
			}
			return $line;
		}
		if ( null === $fields || ! in_array( $line->action, array( Action::Create, Action::Trash, Action::Retire ), true ) ) {
			return $line;
		}

		try {
			$product = $this->writer->import( $fields, $record->date, $record->modified );
			$this->mark( $product, $record->id, $fields );
			// A status change stamps "now"; the record's dates are written again after it (Lasso's trash or retire time).
			if ( Action::Trash === $line->action ) {
				$this->writer->trash( $product );
				$this->writer->date( $product, $record->date, $record->modified );
			} elseif ( Action::Retire === $line->action ) {
				$to = 0 === $decision['target'] ? 0 : (int) ( $this->migrated->for_record( $decision['target'] )[0] ?? 0 );
				$this->writer->retire( $product, $to );
				$this->writer->date( $product, $record->date, $record->modified );
				return $this->line( $record, Action::Retire, '#' . $product, 0 === $to ? 'retired with no pointer: its target has no product' : '#' . $to . ' took its place' );
			}
		} catch ( InvalidArgumentException $refused ) {
			return $this->line( $record, Action::Error, '', $refused->getMessage() );
		}

		return $this->line( $record, $line->action, '#' . $product, $line->note );
	}

	/**
	 * Names the product's record and keeps what it was given and what Affibloom stored (D8).
	 *
	 * @param int                  $product  The product.
	 * @param int                  $lasso_id Its record.
	 * @param array<string, mixed> $fields   What the record's fields are.
	 * @param bool                 $adopted  Whether the product was adopted from the one-time import.
	 */
	private function mark( int $product, int $lasso_id, array $fields, bool $adopted = false ): void {
		$this->migrated->link( $product, $lasso_id, new MigrationMark( MigrationMark::hash( $fields ), MigrationMark::hash( $this->writer->fields( $product ) ?? array() ), $adopted ) );
	}

	/**
	 * The record a retired one ends at (R6): its pointer followed through retired records, 0 at a missing target or a
	 * loop.
	 *
	 * @param LassoRecord             $record  The retired record.
	 * @param array<int, LassoRecord> $records Every record by ID.
	 */
	private function target( LassoRecord $record, array $records ): int {
		$seen   = array( $record->id => true );
		$target = $record->repointed_to();
		for ( $hop = 1; $hop <= self::MAX_HOPS && isset( $records[ $target ] ) && ! isset( $seen[ $target ] ); $hop++ ) {
			if ( 'lasso_delete' !== $records[ $target ]->status ) {
				return $target;
			}
			$seen[ $target ] = true;
			$target          = $records[ $target ]->repointed_to();
		}

		return 0;
	}

	/**
	 * A decision.
	 *
	 * @param LassoRecord               $record  The record.
	 * @param Action                    $action  What becomes of it.
	 * @param array<string, mixed>|null $fields  Its Affibloom fields.
	 * @param string                    $note    Why.
	 * @param string                    $target  What it becomes or points at.
	 * @param int                       $product Its product, when it has one.
	 * @param int                       $to      A retired record's target record.
	 * @return array{record: LassoRecord, line: MigrationLine, fields: array<string, mixed>|null, product: int, target: int, write?: array<string, mixed>}
	 */
	private function decision( LassoRecord $record, Action $action, ?array $fields, string $note, string $target = '', int $product = 0, int $to = 0 ): array {
		return array(
			'record'  => $record,
			'line'    => $this->line( $record, $action, $target, $note ),
			'fields'  => $fields,
			'product' => $product,
			'target'  => $to,
		);
	}

	/**
	 * A line for a record.
	 *
	 * @param LassoRecord $record The record.
	 * @param Action      $action What becomes of it.
	 * @param string      $target What it becomes or points at.
	 * @param string      $note   Why.
	 */
	private function line( LassoRecord $record, Action $action, string $target = '', string $note = '' ): MigrationLine {
		return new MigrationLine(
			Family::Products,
			(string) $record->id,
			trim( html_entity_decode( $record->title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ),
			'' === $record->product_type ? 'other' : $record->product_type,
			$record->status,
			$action,
			$target,
			$note
		);
	}
}
