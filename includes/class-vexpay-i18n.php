<?php
/**
 * Checkout language: which translation the VEX Pay boxes use.
 *
 * Until 1.6.1 the plugin never loaded its own languages/ files: a store got Spanish only
 * when WordPress.org had a language pack for its exact locale, so most Spanish stores
 * (es_CO, es_MX, plain "es"…) saw English. The store admin now picks the language in
 * the VEX Pay settings ("Checkout language"); the default follows the site.
 *
 * @package VEXPay_Gateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads the plugin translations in the language the store admin picked.
 */
final class VEXPay_I18n {

	public const DOMAIN = 'vexpay-gateway-for-woocommerce';

	/** Setting values offered in the gateway settings. */
	public const CHOICES = array( 'auto', 'es', 'en' );

	/**
	 * Hook the loader (called on plugins_loaded, before init).
	 */
	public static function register(): void {
		add_action( 'init', array( __CLASS__, 'load' ), 1 );
		add_filter( 'load_script_translation_file', array( __CLASS__, 'filter_script_translation_file' ), 10, 3 );
	}

	/**
	 * The admin's choice: auto (same as the site), es or en.
	 */
	public static function setting(): string {
		$settings = get_option( 'woocommerce_vexpay_settings', array() );
		$value    = is_array( $settings ) ? (string) ( $settings['checkout_language'] ?? 'auto' ) : 'auto';
		return in_array( $value, self::CHOICES, true ) ? $value : 'auto';
	}

	/**
	 * Locale to load for a setting and the site's locale.
	 *
	 * Spanish always means the Venezuelan file unless the site is on es_ES (also bundled).
	 *
	 * @param string $setting     auto, es or en.
	 * @param string $site_locale WordPress locale, e.g. es_CO.
	 */
	public static function resolve( string $setting, string $site_locale ): string {
		if ( 'es' === $setting ) {
			return 'es_ES' === $site_locale ? 'es_ES' : 'es_VE';
		}
		if ( 'en' === $setting ) {
			return 'en_US';
		}
		if ( 'es_VE' === $site_locale || 'es_ES' === $site_locale ) {
			return $site_locale;
		}
		if ( 'es' === $site_locale || 0 === strpos( $site_locale, 'es_' ) ) {
			return 'es_VE';
		}
		return '' !== $site_locale ? $site_locale : 'en_US';
	}

	/**
	 * Whether the choice applies to this request: the shop side (pages, AJAX, REST),
	 * not the wp-admin screens, which keep the admin's own language.
	 */
	public static function applies(): bool {
		return ! is_admin() || ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() );
	}

	/**
	 * The locale this request should use for the plugin's strings.
	 */
	public static function locale(): string {
		$site = function_exists( 'determine_locale' ) ? (string) determine_locale() : (string) get_locale();
		if ( ! self::applies() ) {
			return self::resolve( 'auto', $site );
		}
		return self::resolve( self::setting(), $site );
	}

	/**
	 * Load the .mo for the chosen locale: a WordPress.org language pack when the site has
	 * one, otherwise the copy shipped in languages/.
	 */
	public static function load(): void {
		$locale = self::locale();
		unload_textdomain( self::DOMAIN );
		$mofile = self::DOMAIN . '-' . $locale . '.mo';
		if ( defined( 'WP_LANG_DIR' ) && is_readable( WP_LANG_DIR . '/plugins/' . $mofile ) ) {
			load_textdomain( self::DOMAIN, WP_LANG_DIR . '/plugins/' . $mofile, $locale );
			return;
		}
		load_textdomain( self::DOMAIN, VEXPAY_GATEWAY_PATH . 'languages/' . $mofile, $locale );
	}

	/**
	 * Point the block checkout scripts at the JSON for the chosen locale.
	 *
	 * @param string|false $file   Path WordPress picked.
	 * @param string       $handle Script handle.
	 * @param string       $domain Text domain.
	 * @return string|false
	 */
	public static function filter_script_translation_file( $file, $handle, $domain ) {
		unset( $handle );
		if ( self::DOMAIN !== $domain || ! is_string( $file ) ) {
			return $file;
		}
		if ( ! preg_match( '/-([0-9a-f]{32})\.json$/', $file, $m ) ) {
			return $file;
		}
		$candidate = VEXPAY_GATEWAY_PATH . 'languages/' . self::DOMAIN . '-' . self::locale() . '-' . $m[1] . '.json';
		return is_readable( $candidate ) ? $candidate : $file;
	}
}
