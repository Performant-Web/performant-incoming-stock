<?php
/**
 * The landed cost screen and handler (SPEC §8 F7).
 *
 * @package Performant\IncomingStock
 */

namespace Performant\IncomingStock\Tests;

use Performant\IncomingStock\Admin\CostForm;
use Performant\IncomingStock\Lifecycle;
use Performant\IncomingStock\Lines;
use Performant\IncomingStock\Shipments;
use WP_UnitTestCase;

/**
 * Covers Admin\CostForm.
 */
class CostFormTest extends WP_UnitTestCase {

	/**
	 * URLs of requests made.
	 *
	 * @var array<int, string>
	 */
	private array $http = array();

	/**
	 * Emails sent.
	 *
	 * @var int
	 */
	private int $mails = 0;

	public function set_up(): void {
		parent::set_up();
		Lifecycle::install();
		update_option( 'woocommerce_feature_cost_of_goods_sold_enabled', 'yes' );
		wp_cache_flush();
		$role = get_role( 'shop_manager' ) ?? add_role( 'shop_manager', 'Shop manager' );
		$role->add_cap( 'manage_woocommerce' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		add_filter( 'wp_redirect', fn( $l, $s ) => throw new \RuntimeException( esc_html( $s . ' ' . $l ) ), 10, 2 );
		add_filter( 'wp_die_handler', fn() => fn( $m = '', $t = '', $a = array() ) => throw new \RuntimeException( 'die ' . (int) ( $a['response'] ?? 0 ) ) );
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				$this->http[] = $url;
				return $pre;
			},
			10,
			3
		);
		add_filter(
			'pre_wp_mail',
			function () {
				++$this->mails;
				return true;
			}
		);
	}

	public function tear_down(): void {
		$_POST    = array();
		$_REQUEST = array();
		$_GET     = array();
		parent::tear_down();
	}

	/**
	 * A received shipment of one product, unit 2.00 × 10 and freight 30.00 (landed 5.00).
	 *
	 * @return array{0: array<string, mixed>, 1: int}
	 */
	private function shipment(): array {
		$product = new \WC_Product_Simple();
		$product->set_name( 'P' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 10 );
		$pid = $product->save();
		$id  = Shipments::create( 'Acme', gmdate( 'Y-m-d', strtotime( '+30 days' ) ), array( array( $pid, 10 ) ) );
		Shipments::set_costs( $id, '30.00', '0.00', '0.00', 'value' );
		$line = Lines::for_shipment( $id )[0]['id'];
		Lines::set_unit_cost( $line, '2.00' );
		Lines::add_received( $line, 0, 10 );
		return array( Shipments::get( $id ), $pid );
	}

	private function post( int $id, array $extra = array(), ?string $nonce = null ): string {
		// phpcs:disable WordPress.Security.NonceVerification
		$_POST    = array_merge(
			array(
				'id'       => $id,
				'_wpnonce' => $nonce ?? wp_create_nonce( 'perfinc_apply_cost_' . $id ),
			),
			$extra
		);
		$_REQUEST = $_POST;
		// phpcs:enable
		try {
			CostForm::handle();
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		}
		return 'returned';
	}

	public function test_preview_shows_old_and_new_cost_and_confirm(): void {
		[ $s ] = $this->shipment();
		ob_start();
		CostForm::render( $s );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Use this cost', $html );
		$this->assertStringContainsString( 'Weighted average with units in stock', $html );
		$this->assertStringContainsString( 'None', $html );
		$this->assertStringContainsString( 'Confirm', $html );
	}

	public function test_feature_off_weighted_choice_shows_a_disabled_dash_not_none(): void {
		[ $s ] = $this->shipment();
		update_option( 'woocommerce_feature_cost_of_goods_sold_enabled', 'no' );
		wp_cache_flush();
		ob_start();
		CostForm::render( $s );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Weighted average with units in stock', $html );
		$this->assertMatchesRegularExpression( '/<input type="radio" name="[^"]+" value="weighted" disabled>/', $html );
		$this->assertStringContainsString( 'Not available while Cost of Goods Sold is off', $html );
		$this->assertStringNotContainsString( 'None', $html );
	}

	public function test_feature_off_parent_managed_variation_offers_no_weighted_choice(): void {
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'V' );
		$parent->set_manage_stock( true );
		$parent->set_stock_quantity( 10 );
		$parent_id = $parent->save();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent_id );
		$variation->set_manage_stock( 'parent' );
		$variation_id = $variation->save();
		$id           = Shipments::create( 'Acme', gmdate( 'Y-m-d', strtotime( '+30 days' ) ), array( array( $variation_id, 10 ) ) );
		Shipments::set_costs( $id, '30.00', '0.00', '0.00', 'value' );
		$line = Lines::for_shipment( $id )[0]['id'];
		Lines::set_unit_cost( $line, '2.00' );
		Lines::add_received( $line, 0, 10 );
		update_option( 'woocommerce_feature_cost_of_goods_sold_enabled', 'no' );
		wp_cache_flush();
		ob_start();
		CostForm::render( Shipments::get( $id ) );
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'Weighted average with units in stock', $html );
		$this->assertStringContainsString( 'Use this cost', $html );
	}

	public function test_preview_without_feature_has_no_confirm(): void {
		[ $s ] = $this->shipment();
		update_option( 'woocommerce_feature_cost_of_goods_sold_enabled', 'no' );
		wp_cache_flush();
		ob_start();
		CostForm::render( $s );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Turn on Cost of Goods Sold', $html );
		$this->assertStringNotContainsString( 'Confirm', $html );
	}

	public function test_preview_feature_off_shows_a_dash_not_none_for_a_product_with_a_cost(): void {
		[ $s, $pid ] = $this->shipment();

		$product = wc_get_product( $pid );
		$product->set_cogs_value( 7.0 );
		$product->save();
		update_option( 'woocommerce_feature_cost_of_goods_sold_enabled', 'no' );
		wp_cache_flush();
		ob_start();
		CostForm::render( $s );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '—', $html );
		$this->assertStringContainsString( 'Not available while Cost of Goods Sold is off', $html );
		$this->assertStringNotContainsString( 'None', $html );
		$this->assertStringNotContainsString( 'Confirm', $html );
	}

	public function test_editor_gets_403_and_bad_nonce_writes_nothing(): void {
		[ $s, $pid ] = $this->shipment();
		$this->assertStringStartsWith( 'die', $this->post( $s['id'], array(), 'bad' ) );
		$this->assertSame( '', (string) wc_get_product( $pid )->get_cogs_value() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 'die 403', $this->post( $s['id'] ) );
		$this->assertSame( '', (string) wc_get_product( $pid )->get_cogs_value() );
	}

	public function test_posted_figures_are_ignored_and_nothing_leaves_the_site(): void {
		[ $s, $pid ] = $this->shipment();
		$extra       = array(
			'new'               => '999',
			'cost'              => '999',
			'perfinc_cost_mode' => array( $s['lines'][0]['id'] => 'use' ),
		);
		$out         = $this->post( $s['id'], $extra );
		$this->assertStringContainsString( '303', $out );
		$this->assertEquals( 5.0, (float) wc_get_product( $pid )->get_cogs_value() );
		$this->assertSame( array(), $this->http );
		$this->assertSame( 0, $this->mails );
	}
}
