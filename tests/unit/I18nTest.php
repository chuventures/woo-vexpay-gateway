<?php
/**
 * Checkout language choice (VEXPay_I18n) and the bank field markup.
 *
 * @package VEXPay_Gateway
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/class-vexpay-i18n.php';

/**
 * @covers VEXPay_I18n
 */
final class I18nTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['vexpay_test']['options']['woocommerce_vexpay_settings'] );
	}

	public function test_same_as_site_keeps_bundled_spanish_locales(): void {
		$this->assertSame( 'es_VE', VEXPay_I18n::resolve( 'auto', 'es_VE' ) );
		$this->assertSame( 'es_ES', VEXPay_I18n::resolve( 'auto', 'es_ES' ) );
	}

	public function test_same_as_site_maps_other_spanish_variants_to_es_ve(): void {
		foreach ( array( 'es', 'es_CO', 'es_MX', 'es_AR', 'es_CL' ) as $site ) {
			$this->assertSame( 'es_VE', VEXPay_I18n::resolve( 'auto', $site ), $site );
		}
	}

	public function test_same_as_site_keeps_other_languages(): void {
		$this->assertSame( 'en_US', VEXPay_I18n::resolve( 'auto', 'en_US' ) );
		$this->assertSame( 'pt_BR', VEXPay_I18n::resolve( 'auto', 'pt_BR' ) );
		$this->assertSame( 'en_US', VEXPay_I18n::resolve( 'auto', '' ) );
	}

	public function test_admin_choice_overrides_the_site(): void {
		$this->assertSame( 'es_VE', VEXPay_I18n::resolve( 'es', 'en_US' ) );
		$this->assertSame( 'es_ES', VEXPay_I18n::resolve( 'es', 'es_ES' ) );
		$this->assertSame( 'en_US', VEXPay_I18n::resolve( 'en', 'es_VE' ) );
	}

	public function test_setting_defaults_to_auto_and_rejects_unknown_values(): void {
		$this->assertSame( 'auto', VEXPay_I18n::setting() );
		$GLOBALS['vexpay_test']['options']['woocommerce_vexpay_settings'] = array( 'checkout_language' => 'en' );
		$this->assertSame( 'en', VEXPay_I18n::setting() );
		$GLOBALS['vexpay_test']['options']['woocommerce_vexpay_settings'] = array( 'checkout_language' => 'fr' );
		$this->assertSame( 'auto', VEXPay_I18n::setting() );
	}

	public function test_every_resolved_locale_ships_a_translation(): void {
		foreach ( array( 'es_VE', 'es_ES', 'en_US' ) as $locale ) {
			$this->assertFileExists( dirname( __DIR__, 2 ) . '/languages/vexpay-gateway-for-woocommerce-' . $locale . '.mo' );
		}
	}

	/**
	 * The bank picker is a <div>: inside a <p> the browser splits it out, checkout.js can't
	 * find the hidden field and every débito order failed with "Select your bank" (1.5.0).
	 */
	public function test_bank_field_is_not_a_paragraph(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-vexpay-gateway.php' );
		$this->assertDoesNotMatchRegularExpression( '/<p[^>]*vexpay-bank-field/', $src );
		$this->assertSame( 2, substr_count( $src, '<div class="form-row form-row-wide vexpay-field-group vexpay-bank-field">' ) );
	}
}
