<?php
/**
 * Affibloom's imported click figures.
 *
 * @package AffibloomLassoMigrator
 */

declare( strict_types=1 );

namespace AffibloomLassoMigrator\Domain\Migration;

/**
 * A product's imported 30-day click figure in Affibloom (staging audit 2026-11-30): one row dated the import's day,
 * which a second import replaces.
 */
interface ClickWriter {

	/**
	 * The product's imported clicks; 0 when it has none.
	 *
	 * @param int $product The product.
	 */
	public function imported( int $product ): int;

	/**
	 * Gives the product this figure, replacing any it was given before.
	 *
	 * @param int $product The product.
	 * @param int $clicks  The figure.
	 */
	public function import( int $product, int $clicks ): void;
}
