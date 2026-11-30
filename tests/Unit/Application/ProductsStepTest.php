<?php
namespace AffibloomLassoMigrator\Tests\Unit\Application;

use AffibloomLassoMigrator\Application\LassoRecordMapper;
use AffibloomLassoMigrator\Application\ProductsStep;
use AffibloomLassoMigrator\Domain\Lasso\LassoRecord;
use AffibloomLassoMigrator\Domain\Migration\Action;
use AffibloomLassoMigrator\Domain\Migration\MigrationLine;
use AffibloomLassoMigrator\Domain\Migration\MigrationMark;
use AffibloomLassoMigrator\Tests\Unit\Fakes\FakeAffibloom;
use AffibloomLassoMigrator\Tests\Unit\Fakes\FakeIdMap;
use AffibloomLassoMigrator\Tests\Unit\Fakes\FakeLassoSource;
use AffibloomLassoMigrator\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * F10 R5, R6, D1, D5-D7, D19, AC7, AC8 (Tasks 25A, 26A): one line per record, every status; the run makes what the dry
 * run said, retired records after their targets, adopts the one-time import's products and changes nothing again.
 */
final class ProductsStepTest extends TestCase {

	private FakeAffibloom $affibloom;

	private FakeIdMap $map;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		$this->affibloom = new FakeAffibloom();
		$this->map       = new FakeIdMap();
	}

	/**
	 * The step over these records.
	 *
	 * @param list<LassoRecord> $records Lasso's records.
	 */
	private function step( array $records ): ProductsStep {
		return new ProductsStep( new FakeLassoSource( $records ), new LassoRecordMapper( 'https://site.example' ), $this->map, $this->affibloom, $this->affibloom );
	}

	private static function record( int $id, string $status = 'publish', array $meta = array( 'lasso_final_url' => 'https://c.example/' ), string $slug = '' ): LassoRecord {
		return new LassoRecord( id: $id, title: "Record $id", status: $status, slug: $slug, date: '2024-01-0' . ( $id % 9 + 1 ) . ' 10:00:00', modified: '2025-01-01 10:00:00', meta: $meta );
	}

	private static function retired( int $id, int $to ): LassoRecord {
		return self::record(
			$id,
			'lasso_delete',
			array(
				'lasso_final_url'             => 'https://c.example/',
				'lasso_repointed_to_lasso_id' => (string) $to,
			)
		);
	}

	/**
	 * Each line's action, by Lasso ID.
	 *
	 * @param list<MigrationLine> $lines The lines.
	 * @return array<string, string>
	 */
	private static function actions( array $lines ): array {
		$actions = array();
		foreach ( $lines as $line ) {
			$actions[ $line->key ] = $line->action->value;
		}

		return $actions;
	}

	public function test_every_status_has_its_action(): void {
		$lines = $this->step(
			array(
				self::record( 1 ),
				self::record( 2, 'trash' ),
				self::retired( 3, 1 ),
				self::record( 4, 'publish', array(), 'amzn-mizuno-b07xyz1234-shoe' ),
				self::record( 5, 'draft' ),
				self::record( 6, 'publish', array(), 'mizuno-shoe' ),
			)
		)->plan();

		self::assertSame(
			array(
				'1' => 'create',
				'2' => 'trash',
				'3' => 'retire',
				'4' => 'create',
				'5' => 'skip',
				'6' => 'skip',
			),
			self::actions( $lines )
		);
		self::assertSame( 'Lasso #1', $lines[2]->target );
		self::assertSame( 'no link: made from the ASIN B07XYZ1234 in its slug', $lines[3]->note );
		self::assertSame( 'no link', $lines[5]->note );
		self::assertSame( 'other', $lines[0]->type );
		self::assertSame( array(), $this->affibloom->products, 'The dry run writes nothing.' );
	}

	public function test_a_retired_record_follows_its_pointer_through_retired_ones_and_stops_at_a_loop_or_a_missing_target(): void {
		$lines = $this->step( array( self::record( 1 ), self::retired( 2, 3 ), self::retired( 3, 1 ), self::retired( 4, 5 ), self::retired( 5, 4 ), self::retired( 6, 99 ) ) )->plan();

		self::assertSame( 'Lasso #1', $lines[1]->target );
		self::assertSame( 'Lasso #1', $lines[2]->target );
		self::assertSame( '', $lines[3]->target );
		self::assertSame( 'its target is missing: retired with no pointer', $lines[5]->note );
	}

	public function test_the_run_makes_each_product_with_its_dates_status_and_mark_and_retires_after_the_targets(): void {
		// The retired record comes first in Lasso's order; its target's product must exist before it is retired.
		$lines = $this->step( array( self::retired( 3, 1 ), self::record( 1 ), self::record( 2, 'trash' ), self::record( 4, 'publish', array() ) ) )->run();

		self::assertSame(
			array(
				'3' => 'retire',
				'1' => 'create',
				'2' => 'trash',
				'4' => 'skip',
			),
			self::actions( $lines )
		);
		$target = $this->map->for_record( 1 )[0];
		$old    = $this->map->for_record( 3 )[0];
		self::assertSame( 'publish', $this->affibloom->products[ $target ]['status'] );
		self::assertSame( 'trash', $this->affibloom->products[ $this->map->for_record( 2 )[0] ]['status'] );
		self::assertSame( 'retired', $this->affibloom->products[ $old ]['status'] );
		self::assertSame( $target, $this->affibloom->products[ $old ]['to'] );
		self::assertSame( '2024-01-02 10:00:00', $this->affibloom->products[ $target ]['created'] );
		self::assertSame( '2025-01-01 10:00:00', $this->affibloom->products[ $old ]['modified'] ?? '', 'Dated again after it was retired.' );
		self::assertNotNull( $this->map->mark( $target ) );
		self::assertSame( '#' . $target, $lines[1]->target );
	}

	public function test_a_second_run_changes_nothing(): void {
		$records = array( self::record( 1 ), self::record( 2, 'trash' ), self::retired( 3, 1 ) );
		$this->step( $records )->run();
		$written = $this->affibloom->products;

		$again = $this->step( $records )->run();

		self::assertSame(
			array(
				'1' => 'unchanged',
				'2' => 'unchanged',
				'3' => 'unchanged',
			),
			self::actions( $again )
		);
		self::assertSame( $written, $this->affibloom->products );
	}

	public function test_the_one_time_import_s_product_is_adopted_once(): void {
		$this->affibloom->products[40] = array(
			'status'  => 'publish',
			'fields'  => array( 'name' => 'Imported' ),
			'to'      => 0,
			'created' => '',
		);
		$this->map->map[1]             = array( 40 );

		$first = $this->step( array( self::record( 1 ) ) )->run();
		self::assertSame( 'adopted from the one-time import', $first[0]->note );
		self::assertNotNull( $this->map->mark( 40 ) );

		$second = $this->step( array( self::record( 1 ) ) )->run();
		self::assertSame( '', $second[0]->note );
	}

	/**
	 * Task 29A (deviation 161): an adopted product kept the one-time import's values; --update --force gives it Lasso's
	 * where they differ, Affibloom's fresh Amazon price aside, once; without --force, or for a product the migration
	 * made, nothing changes.
	 */
	public function test_force_gives_an_adopted_product_lasso_s_values_once_keeping_its_price(): void {
		$lasso    = self::record(
			1,
			'publish',
			array(
				'lasso_final_url' => 'https://c.example/',
				'open_new_tab'    => '1',
			)
		);
		$fields   = ( new LassoRecordMapper( 'https://site.example' ) )->fields( $lasso );
		// Affibloom reads the cloaking switch back as `cloak`: the same as Lasso's, so it is no difference.
		$imported = array_merge( array_diff_key( $fields, array( 'link_cloaking' => true ) ), array( 'cloak' => false, 'new_tab' => false, 'price' => '$19.99' ) );
		$this->affibloom->products[40] = array(
			'status'  => 'publish',
			'fields'  => $imported,
			'to'      => 0,
			'created' => '',
		);
		$this->map->map[1]             = array( 40 );
		$this->step( array( $lasso ) )->run();
		self::assertTrue( $this->map->mark( 40 )->adopted );

		self::assertSame( Action::Unchanged, $this->step( array( $lasso ) )->run( true )[0]->action, 'Without --force an adopted product keeps its values.' );

		$forced = $this->step( array( $lasso ) )->run( true, true );
		self::assertSame( Action::Update, $forced[0]->action );
		self::assertSame( "adopted from the one-time import: Lasso's values taken (--force): new_tab", $forced[0]->note );
		self::assertSame( $fields['new_tab'], $this->affibloom->products[40]['fields']['new_tab'] );
		self::assertSame( '$19.99', $this->affibloom->products[40]['fields']['price'], "Affibloom's Amazon price is kept." );
		self::assertFalse( $this->map->mark( 40 )->adopted, 'Restored: it carries the values Lasso gives now.' );

		self::assertSame( Action::Unchanged, $this->step( array( $lasso ) )->run( true, true )[0]->action, 'A second run changes nothing.' );
	}

	public function test_force_leaves_a_product_the_migration_made(): void {
		$this->step( array( self::record( 1 ) ) )->run();
		$product = $this->map->for_record( 1 )[0];
		$this->affibloom->products[ $product ]['fields']['new_tab'] = false;

		self::assertSame( Action::Unchanged, $this->step( array( self::record( 1 ) ) )->run( true, true )[0]->action );
		self::assertFalse( $this->affibloom->products[ $product ]['fields']['new_tab'] );
	}

	public function test_a_value_affibloom_refuses_is_an_error_line_and_the_rest_continue(): void {
		$this->affibloom->refuse_url = 'https://bad.example/';
		$lines                       = $this->step( array( self::record( 1, 'publish', array( 'lasso_final_url' => 'https://bad.example/' ) ), self::record( 2 ) ) )->run();

		self::assertSame(
			array(
				'1' => 'error',
				'2' => 'create',
			),
			self::actions( $lines )
		);
		self::assertSame( 'url: invalid_url', $lines[0]->note );
	}

	/** The record's badge, as Lasso changes it. */
	private static function badged( int $id, string $badge ): LassoRecord {
		return self::record(
			$id,
			'publish',
			array(
				'lasso_final_url' => 'https://c.example/',
				'badge_text'      => $badge,
			)
		);
	}

	public function test_update_takes_a_lasso_change_into_an_untouched_product(): void {
		$this->step( array( self::badged( 1, 'Best' ) ) )->run();
		$product = $this->map->for_record( 1 )[0];
		// Saving the product stamps its date changed with now, as WordPress does.
		$this->affibloom->products[ $product ]['modified'] = '2026-11-30 07:49:55';

		$lines = $this->step( array( self::badged( 1, 'Top pick' ) ) )->run( true );

		self::assertSame( Action::Update, $lines[0]->action );
		self::assertSame( 'Top pick', $this->affibloom->products[ $product ]['fields']['badge'] );
		self::assertSame( '2025-01-01 10:00:00', $this->affibloom->products[ $product ]['modified'], "The record's dates again (staging audit 2026-11-30)." );
		self::assertSame( Action::Unchanged, $this->step( array( self::badged( 1, 'Top pick' ) ) )->run( true )[0]->action, 'Marked again: nothing more to do.' );
	}

	public function test_without_update_a_lasso_change_waits(): void {
		$this->step( array( self::badged( 1, 'Best' ) ) )->run();

		self::assertSame( Action::Unchanged, $this->step( array( self::badged( 1, 'Top pick' ) ) )->run()[0]->action );
	}

	public function test_an_affibloom_edit_alone_is_left_and_an_edit_on_both_sides_is_kept_unless_force(): void {
		$this->step( array( self::badged( 1, 'Best' ) ) )->run();
		$product = $this->map->for_record( 1 )[0];
		$this->affibloom->products[ $product ]['fields']['badge'] = 'Edited';

		self::assertSame( Action::Unchanged, $this->step( array( self::badged( 1, 'Best' ) ) )->run( true )[0]->action );

		$kept = $this->step( array( self::badged( 1, 'Top pick' ) ) )->run( true );
		self::assertSame( Action::Skip, $kept[0]->action );
		self::assertStringStartsWith( 'changed on both sides', $kept[0]->note );
		self::assertSame( 'Edited', $this->affibloom->products[ $product ]['fields']['badge'] );

		$forced = $this->step( array( self::badged( 1, 'Top pick' ) ) )->run( true, true );
		self::assertSame( Action::Update, $forced[0]->action );
		self::assertSame( 'Top pick', $this->affibloom->products[ $product ]['fields']['badge'] );
	}

	/** The record's badge and cloaking switch, as Lasso changes them. */
	private static function cloaked( int $id, string $badge, string $cloaking ): LassoRecord {
		return self::record(
			$id,
			'publish',
			array(
				'lasso_final_url' => 'https://c.example/',
				'badge_text'      => $badge,
				'link_cloaking'   => $cloaking,
			)
		);
	}

	/**
	 * Staging 2026-11-30 (D6): the product comes with Lasso's cloaking switch, so the slugs family's copy of it is no
	 * Affibloom edit, and a later Lasso change still updates the product.
	 */
	public function test_the_product_comes_with_lasso_s_cloaking_switch(): void {
		$this->step( array( self::cloaked( 1, 'Best', '' ), self::cloaked( 2, 'Best', '1' ) ) )->run();
		$off = $this->map->for_record( 1 )[0];
		$on  = $this->map->for_record( 2 )[0];

		self::assertFalse( $this->affibloom->products[ $off ]['fields']['cloak'], "Empty is off, as Lasso reads it, not Affibloom's default." );
		self::assertTrue( $this->affibloom->products[ $on ]['fields']['cloak'] );
		$lines = $this->step( array( self::cloaked( 1, 'Top pick', '' ), self::cloaked( 2, 'Top pick', '1' ) ) )->plan( true );
		self::assertSame( array( 'changed in Lasso', 'changed in Lasso' ), array( $lines[0]->note, $lines[1]->note ) );
	}

	/**
	 * A mark made before the product came with the cloaking switch (1.0.5 and earlier) hashed the fields without it, and
	 * the slugs family then turned the switch off: that mark still tells a Lasso change from an Affibloom edit, and the
	 * update marks the product again the new way, keeping the record's dates (D6).
	 */
	public function test_a_mark_made_without_the_cloaking_switch_still_tells_the_sides_apart(): void {
		$mapper = new LassoRecordMapper( 'https://site.example' );
		foreach ( array( 1, 2 ) as $id ) {
			$old     = array_diff_key( (array) $mapper->fields( self::cloaked( $id, 'Best', '0' ) ), array( 'link_cloaking' => true ) );
			$product = $this->affibloom->import( $old, '2024-01-01 10:00:00', '2025-01-01 10:00:00' );
			$this->map->link( $product, $id, new MigrationMark( MigrationMark::hash( $old ), MigrationMark::hash( (array) $this->affibloom->fields( $product ) ) ) );
			// Affibloom's default at import; the slugs family then copies Lasso's switch.
			self::assertTrue( $this->affibloom->products[ $product ]['fields']['cloak'] );
			$this->affibloom->products[ $product ]['fields']['cloak'] = false;
		}
		$edited = $this->map->for_record( 2 )[0];
		$this->affibloom->products[ $edited ]['fields']['badge'] = 'Edited';

		self::assertSame( array( 'unchanged', 'unchanged' ), array_values( self::actions( $this->step( array( self::cloaked( 1, 'Best', '0' ), self::cloaked( 2, 'Best', '0' ) ) )->plan( true ) ) ) );

		$product = $this->map->for_record( 1 )[0];
		$this->affibloom->products[ $product ]['modified'] = '2026-11-30 07:49:55';
		$lines = $this->step( array( self::cloaked( 1, 'Top pick', '0' ), self::cloaked( 2, 'Top pick', '0' ) ) )->run( true );
		self::assertSame( 'changed in Lasso', $lines[0]->note );
		self::assertSame( 'Top pick', $this->affibloom->products[ $product ]['fields']['badge'] );
		self::assertFalse( $this->affibloom->products[ $product ]['fields']['cloak'] );
		self::assertSame( '2025-01-01 10:00:00', $this->affibloom->products[ $product ]['modified'], "The record's dates are kept." );
		self::assertStringStartsWith( 'changed on both sides', $lines[1]->note, 'A real Affibloom edit is still one.' );
		self::assertSame( 'Edited', $this->affibloom->products[ $edited ]['fields']['badge'] );

		self::assertSame( Action::Unchanged, $this->step( array( self::cloaked( 1, 'Top pick', '0' ) ) )->plan( true )[0]->action, 'Marked again the new way.' );
	}

	public function test_update_leaves_a_product_no_longer_published_and_reports_a_record_deleted_in_lasso(): void {
		$this->step( array( self::badged( 1, 'Best' ), self::record( 2 ) ) )->run();
		$product = $this->map->for_record( 1 )[0];
		$this->affibloom->products[ $product ]['status'] = 'trash';

		$lines = $this->step( array( self::badged( 1, 'Top pick' ) ) )->run( true );

		self::assertSame( Action::Unchanged, $lines[0]->action );
		self::assertSame( 'trash', $this->affibloom->products[ $product ]['status'] );
		self::assertSame( '2', $lines[1]->key );
		self::assertSame( 'deleted in Lasso: its product is kept', $lines[1]->note );
	}

	public function test_update_still_creates_new_records(): void {
		$this->step( array( self::record( 1 ) ) )->run();

		$lines = $this->step( array( self::record( 1 ), self::record( 2 ) ) )->run( true );

		self::assertSame(
			array(
				'1' => 'unchanged',
				'2' => 'create',
			),
			self::actions( $lines )
		);
	}

	/**
	 * Staging 2026-11-30, issue A: Auto-Detect made products from the links in posts between Affibloom's activation and
	 * the migration. A published record takes such a product (the same link, no record's) with its own values and
	 * dates, instead of a second product; one product goes to one record; a product a record has, and a trashed
	 * record, are left to the usual rules.
	 */
	public function test_a_product_affibloom_made_from_the_same_link_is_taken_over_not_duplicated(): void {
		$detected = static fn ( string $url ): array => array(
			'status'  => 'publish',
			'fields'  => array(
				'name' => 'A page title',
				'url'  => $url,
			),
			'to'      => 0,
			'created' => '2026-11-30 05:00:00',
		);
		$this->affibloom->products[40] = $detected( 'https://a.example/' );
		$this->affibloom->products[41] = $detected( 'https://b.example/' );
		$this->map->map[9]             = array( 41 ); // Record 9's product already: not another record's to take.
		$records                       = array(
			self::record( 1, 'publish', array( 'lasso_final_url' => 'https://a.example/' ) ),
			self::record( 2, 'publish', array( 'lasso_final_url' => 'https://a.example/' ) ),
			self::record( 3, 'publish', array( 'lasso_final_url' => 'https://b.example/' ) ),
			self::record( 4, 'trash', array( 'lasso_final_url' => 'https://a.example/' ) ),
		);

		$plan = $this->step( $records )->plan();
		self::assertSame(
			array(
				'1' => 'update',
				'2' => 'create',
				'3' => 'create',
				'4' => 'trash',
			),
			self::actions( $plan )
		);
		self::assertSame( '#40', $plan[0]->target );
		self::assertSame( "made by Affibloom from the same link before the migration: taken over with Lasso's values", $plan[0]->note );

		$lines = $this->step( $records )->run();

		self::assertSame( self::actions( $plan ), self::actions( $lines ) );
		self::assertSame( array( 40 ), $this->map->for_record( 1 ) );
		self::assertSame( 'Record 1', $this->affibloom->products[40]['fields']['name'] );
		self::assertSame( '2024-01-02 10:00:00', $this->affibloom->products[40]['created'], "The record's dates." );
		self::assertFalse( $this->map->mark( 40 )->adopted, "It holds Lasso's values: not the one-time import's." );
		self::assertCount( 5, $this->affibloom->products, 'Records 2, 3 and 4 made one product each.' );
		self::assertSame( 'unchanged', self::actions( $this->step( $records )->run() )['1'], 'A second run changes nothing.' );
	}

	public function test_two_products_with_one_lasso_id_stop_the_family_naming_both(): void {
		$this->map->map[2] = array( 40, 41 );
		$lines             = $this->step( array( self::record( 1 ), self::record( 2 ), self::record( 3 ) ) )->run();

		self::assertCount( 2, $lines );
		self::assertSame( Action::Error, $lines[1]->action );
		self::assertStringContainsString( '#40 and #41', $lines[1]->note );
		self::assertCount( 1, $this->affibloom->products, 'Only the record before the stop was migrated.' );
	}
}
