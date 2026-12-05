<?php
/**
 * Checks the store's price display settings against the workspace currency.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Safety;

use PriceRules\WooCommerce\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * PriceRules prices are plain numbers with up to 2 decimals (4 when the base price has more). If
 * the store shows more decimals than the currency has, a price reads wrong: EUR with 3 decimals and
 * "," as decimal separator shows 16.65 as "16,650", which reads as sixteen thousand. With fewer
 * decimals, PriceRules prices are shown rounded. With "," as decimal and "." as thousand separator,
 * a price typed as 9.90 is saved as 990. Only warns: nothing is changed.
 */
class PriceFormatCheck {

	/** Sample price used in the messages (the case that was hit: 16.65 shown as "16,650"). */
	public const SAMPLE_PRICE = 16.65;

	/**
	 * ISO 4217 minor units for currencies that don't use 2 decimals. Every other currency: 2.
	 *
	 * @var array<string, int>
	 */
	public const MINOR_UNITS = array(
		'BIF' => 0,
		'CLP' => 0,
		'DJF' => 0,
		'GNF' => 0,
		'ISK' => 0,
		'JPY' => 0,
		'KMF' => 0,
		'KRW' => 0,
		'PYG' => 0,
		'RWF' => 0,
		'UGX' => 0,
		'UYI' => 0,
		'VND' => 0,
		'VUV' => 0,
		'XAF' => 0,
		'XOF' => 0,
		'XPF' => 0,
		'BHD' => 3,
		'IQD' => 3,
		'JOD' => 3,
		'KWD' => 3,
		'LYD' => 3,
		'OMR' => 3,
		'TND' => 3,
		'CLF' => 4,
		'UYW' => 4,
	);

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( private Settings $settings ) {}

	/**
	 * Warnings, as plain text. Empty when the settings look right.
	 *
	 * @return string[]
	 */
	public function messages(): array {
		$currency = $this->settings->workspace_currency();
		if ( '' === $currency ) {
			$currency = strtoupper( (string) get_option( 'woocommerce_currency', '' ) );
		}
		if ( '' === $currency ) {
			return array();
		}

		$decimals  = $this->decimals();
		$expected  = self::minor_units( $currency );
		$decimal   = $this->decimal_separator();
		$thousands = $this->thousand_separator();
		$messages  = array();

		if ( $decimals > $expected ) {
			$messages[] = sprintf(
				/* translators: 1: number of decimals set in WooCommerce, 2: currency code, 3: decimals the currency uses, 4: a sample price, 5: the same price as the store shows it */
				__( 'Prices are shown with %1$d decimals, but %2$s uses %3$d. A price of %4$s shows as "%5$s", which customers can misread. Check "Number of decimals" under WooCommerce → Settings → General.', 'pricerules-for-woocommerce' ),
				$decimals,
				$currency,
				$expected,
				number_format( self::SAMPLE_PRICE, $expected, '.', '' ),
				number_format( self::SAMPLE_PRICE, $decimals, $decimal, $thousands )
			);
		} elseif ( $decimals < $expected ) {
			$messages[] = sprintf(
				/* translators: 1: number of decimals set in WooCommerce, 2: currency code, 3: decimals the currency uses, 4: a sample price, 5: the same price as the store shows it */
				__( 'Prices are shown with %1$d decimals, but %2$s uses %3$d. PriceRules prices are shown rounded: %4$s shows as "%5$s". Check "Number of decimals" under WooCommerce → Settings → General.', 'pricerules-for-woocommerce' ),
				$decimals,
				$currency,
				$expected,
				number_format( self::SAMPLE_PRICE, $expected, '.', '' ),
				number_format( self::SAMPLE_PRICE, $decimals, $decimal, $thousands )
			);
		}

		if ( '' !== $thousands && $thousands === $decimal ) {
			$messages[] = sprintf(
				/* translators: 1: the separator, 2: a sample price as the store shows it */
				__( 'The thousand separator and the decimal separator are both "%1$s", so 1234.50 shows as "%2$s". Check the separators under WooCommerce → Settings → General.', 'pricerules-for-woocommerce' ),
				$decimal,
				number_format( 1234.5, max( 0, $decimals ), $decimal, $thousands )
			);
		}

		if ( ',' === $decimal && '.' === $thousands ) {
			$messages[] = __( 'The decimal separator is "," and the thousand separator is ".". Typing 9.90 in a product price saves 990, because the "." is read as a thousand separator. Type prices with a comma (9,90), or check the separators under WooCommerce → Settings → General.', 'pricerules-for-woocommerce' );
		}

		return $messages;
	}

	/**
	 * Decimals a currency uses (ISO 4217), 2 when unknown.
	 *
	 * @param string $currency Currency code.
	 */
	public static function minor_units( string $currency ): int {
		/**
		 * Filters the decimals PriceRules expects for a currency.
		 *
		 * @param int    $decimals Decimals.
		 * @param string $currency Currency code.
		 */
		return (int) apply_filters( 'pricerules_wc_currency_decimals', self::MINOR_UNITS[ strtoupper( $currency ) ] ?? 2, strtoupper( $currency ) );
	}

	/**
	 * The store's "Number of decimals".
	 */
	private function decimals(): int {
		if ( function_exists( 'wc_get_price_decimals' ) ) {
			return max( 0, (int) wc_get_price_decimals() );
		}
		return max( 0, (int) get_option( 'woocommerce_price_num_decimals', 2 ) );
	}

	/**
	 * The store's decimal separator.
	 */
	private function decimal_separator(): string {
		if ( function_exists( 'wc_get_price_decimal_separator' ) ) {
			return (string) wc_get_price_decimal_separator();
		}
		$separator = (string) get_option( 'woocommerce_price_decimal_sep', '.' );
		return '' === $separator ? '.' : $separator;
	}

	/**
	 * The store's thousand separator.
	 */
	private function thousand_separator(): string {
		if ( function_exists( 'wc_get_price_thousand_separator' ) ) {
			return (string) wc_get_price_thousand_separator();
		}
		return (string) get_option( 'woocommerce_price_thousand_sep', ',' );
	}
}
