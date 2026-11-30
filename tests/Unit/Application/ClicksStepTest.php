<?php
namespace AffibloomLassoMigrator\Tests\Unit\Application;

use AffibloomLassoMigrator\Application\ClicksStep;
use AffibloomLassoMigrator\Domain\Migration\ClickWriter;
use AffibloomLassoMigrator\Tests\Unit\Fakes\FakeIdMap;
use AffibloomLassoMigrator\Tests\Unit\Fakes\FakeLassoSource;
use AffibloomLassoMigrator\Tests\Unit\TestCase;

/**
 * Staging audit 2026-11-30: each published record's 30-day clicks go to its product once; a record without a product
 * is left with its reason, and a second run changes nothing.
 */
final class ClicksStepTest extends TestCase {

	public function test_each_record_s_clicks_go_to_its_product_once(): void {
		$map        = new FakeIdMap();
		$map->map   = array(
			1 => array( 100 ),
			2 => array( 101 ),
		);
		$writer     = new class() implements ClickWriter {
			/** @var array<int, int> */
			public array $figures = array();
			public function imported( int $product ): int {
				return $this->figures[ $product ] ?? 0;
			}
			public function import( int $product, int $clicks ): void {
				$this->figures[ $product ] = $clicks;
			}
		};
		$source     = new FakeLassoSource( clicks: array( 1 => 42, 2 => 7, 3 => 5 ) );
		$step       = new ClicksStep( $source, $map, $writer );
		$actions    = static fn ( array $lines ): array => array_map( static fn ( $line ): string => $line->key . ':' . $line->action->value . ':' . $line->value, $lines );

		self::assertSame( array( '1:create:42', '2:create:7', '3:skip:5' ), $actions( $step->plan() ) );
		self::assertSame( array(), $writer->figures, 'The dry run writes nothing.' );

		$step->run();
		self::assertSame( array( 100 => 42, 101 => 7 ), $writer->figures );
		self::assertSame( array( '1:unchanged:42', '2:unchanged:7', '3:skip:5' ), $actions( $step->run() ) );
	}
}
