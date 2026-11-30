<?php
/**
 * The clicks family.
 *
 * @package AffibloomLassoMigrator
 */

declare( strict_types=1 );

namespace AffibloomLassoMigrator\Application;

use AffibloomLassoMigrator\Domain\Lasso\LassoSource;
use AffibloomLassoMigrator\Domain\Migration\Action;
use AffibloomLassoMigrator\Domain\Migration\ClickWriter;
use AffibloomLassoMigrator\Domain\Migration\Family;
use AffibloomLassoMigrator\Domain\Migration\MigratedProducts;
use AffibloomLassoMigrator\Domain\Migration\MigrationLine;

/**
 * The clicks family (staging audit 2026-11-30, reversing decision E1 at the user's word): Lasso's Dashboard shows each
 * published link's clicks of the last 30 days (`lasso_url_details.clicks`, synced daily from its cloud; no click
 * history is kept anywhere else). Each figure goes to the record's product as one row dated the run's day, so
 * Affibloom's Clicks columns show it for the next 30 days; a later run gives the figure Lasso has then in its place.
 * Clicks per post or location exist only in Lasso's cloud and are not migrated.
 */
final class ClicksStep implements RunStep {

	/**
	 * Builds the step.
	 *
	 * @param LassoSource      $source   Lasso's data.
	 * @param MigratedProducts $migrated The products' ID map.
	 * @param ClickWriter      $writer   Affibloom's imported figures.
	 */
	public function __construct( private LassoSource $source, private MigratedProducts $migrated, private ClickWriter $writer ) {}

	/**
	 * The family it migrates.
	 */
	public function family(): Family {
		return Family::Clicks;
	}

	/**
	 * One line per record with clicks, nothing written.
	 *
	 * @param bool $update Unused: a figure is always Lasso's latest.
	 * @param bool $force  Unused, as $update.
	 * @return list<MigrationLine>
	 */
	public function plan( bool $update = false, bool $force = false ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- RunStep's signature.
		return $this->work( false );
	}

	/**
	 * Gives each product its record's figure.
	 *
	 * @param bool $update Unused, as in plan().
	 * @param bool $force  Unused, as in plan().
	 * @return list<MigrationLine>
	 */
	public function run( bool $update = false, bool $force = false ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- RunStep's signature.
		return $this->work( true );
	}

	/**
	 * Decides each line and, when writing, carries it out.
	 *
	 * @param bool $write The run, not the dry run.
	 * @return list<MigrationLine>
	 */
	private function work( bool $write ): array {
		$lines = array();
		foreach ( $this->source->clicks() as $lasso_id => $clicks ) {
			$product = $this->migrated->for_record( $lasso_id )[0] ?? 0;
			$line    = static fn ( Action $action, string $note ): MigrationLine => new MigrationLine( Family::Clicks, (string) $lasso_id, '', 'clicks', 'publish', $action, 0 === $product ? '' : '#' . $product, $note, (string) $clicks );
			if ( 0 === $product ) {
				$lines[] = $line( Action::Skip, 'no product: the products family did not copy this record' );
				continue;
			}
			if ( $this->writer->imported( $product ) === $clicks ) {
				$lines[] = $line( Action::Unchanged, '' );
				continue;
			}
			if ( $write ) {
				$this->writer->import( $product, $clicks );
			}
			$lines[] = $line( Action::Create, '' );
		}

		return $lines;
	}
}
