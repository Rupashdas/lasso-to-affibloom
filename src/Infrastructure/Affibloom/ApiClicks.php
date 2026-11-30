<?php
/**
 * Affibloom's imported click figures, through its extension API.
 *
 * @package AffibloomLassoMigrator
 */

declare( strict_types=1 );

namespace AffibloomLassoMigrator\Infrastructure\Affibloom;

use Affibloom\Extension\Api;
use AffibloomLassoMigrator\Domain\Migration\ClickWriter;

/**
 * Affibloom's imported click figures, through its extension API only (staging audit 2026-11-30).
 */
final class ApiClicks implements ClickWriter {

	/**
	 * Builds the bridge.
	 *
	 * @param Api $api Affibloom's extension API.
	 */
	public function __construct( private Api $api ) {}

	/**
	 * The product's imported clicks; 0 when it has none.
	 *
	 * @param int $product The product.
	 */
	public function imported( int $product ): int {
		return $this->api->imported_clicks( $product );
	}

	/**
	 * Gives the product this figure, replacing any it was given before.
	 *
	 * @param int $product The product.
	 * @param int $clicks  The figure.
	 */
	public function import( int $product, int $clicks ): void {
		$this->api->import_clicks( $product, $clicks );
	}
}
