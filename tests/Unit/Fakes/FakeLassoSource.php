<?php
namespace AffibloomLassoMigrator\Tests\Unit\Fakes;

use AffibloomLassoMigrator\Domain\Lasso\LassoAmazon;
use AffibloomLassoMigrator\Domain\Lasso\LassoFields;
use AffibloomLassoMigrator\Domain\Lasso\LassoGroup;
use AffibloomLassoMigrator\Domain\Lasso\LassoInventory;
use AffibloomLassoMigrator\Domain\Lasso\LassoRecord;
use AffibloomLassoMigrator\Domain\Lasso\LassoSettings;
use AffibloomLassoMigrator\Domain\Lasso\LassoAddress;
use AffibloomLassoMigrator\Domain\Lasso\LassoIssues;
use AffibloomLassoMigrator\Domain\Lasso\LassoOpportunities;
use AffibloomLassoMigrator\Domain\Lasso\LassoSource;
use AffibloomLassoMigrator\Domain\Lasso\LassoViews;

/**
 * Lasso's data in memory.
 */
final class FakeLassoSource implements LassoSource {

	/**
	 * Builds the source.
	 *
	 * @param list<LassoRecord> $records   The records, in Lasso's order.
	 * @param LassoInventory    $inventory The counts.
	 * @param LassoSettings     $settings  Lasso's settings.
	 * @param LassoFields       $fields    Lasso's custom fields.
	 * @param list<LassoGroup>  $groups    Lasso's groups.
	 * @param LassoAmazon       $amazon    Lasso's Amazon data.
	 * @param LassoViews        $views     Lasso's saved views, tour and boxes.
	 * @param list<LassoAddress> $slugs    The records' addresses.
	 * @param array<int, list<array{name: string, key: string, kind: string}>> $variants The records' variants.
	 * @param LassoIssues $issues Lasso's link issues and dismissals.
	 * @param list<array<string, mixed>> $tables Lasso's comparison tables.
	 * @param LassoOpportunities $opportunities Lasso's opportunity data.
	 * @param list<array{post: int, url: string, original: string}> $original_links The links Lasso rewrote (Task 26Q).
	 */
	public function __construct( private array $records = array(), private LassoInventory $inventory = new LassoInventory( array() ), private LassoSettings $settings = new LassoSettings( array() ), private LassoFields $fields = new LassoFields(), private array $groups = array(), private LassoAmazon $amazon = new LassoAmazon(), private LassoViews $views = new LassoViews(), private array $slugs = array(), private array $variants = array(), private LassoIssues $issues = new LassoIssues(), private array $tables = array(), private LassoOpportunities $opportunities = new LassoOpportunities(), private array $original_links = array(), private array $clicks = array() ) {}

	public function clicks(): array {
		return $this->clicks;
	}

	public function opportunities(): LassoOpportunities {
		return $this->opportunities;
	}

	public function original_links(): array {
		return $this->original_links;
	}

	public function tables(): array {
		return $this->tables;
	}

	public function issues(): LassoIssues {
		return $this->issues;
	}

	public function variants(): array {
		return $this->variants;
	}

	public function slugs(): array {
		return $this->slugs;
	}

	public function views(): LassoViews {
		return $this->views;
	}

	public function amazon(): LassoAmazon {
		return $this->amazon;
	}

	public function groups(): array {
		return $this->groups;
	}

	public function fields(): LassoFields {
		return $this->fields;
	}

	public function ids(): array {
		return array_map( static fn ( LassoRecord $record ): int => $record->id, $this->records );
	}

	public function records( array $ids ): array {
		return array_values( array_filter( $this->records, static fn ( LassoRecord $record ): bool => in_array( $record->id, $ids, true ) ) );
	}

	public function settings(): LassoSettings {
		return $this->settings;
	}

	public function inventory(): LassoInventory {
		return $this->inventory;
	}
}
