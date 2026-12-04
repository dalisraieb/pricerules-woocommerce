<?php
/**
 * WooCommerce → Settings → PriceRules.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Settings;

use PriceRules\WooCommerce\Api\ApiKey;
use PriceRules\WooCommerce\Api\Client;

defined( 'ABSPATH' ) || exit;

/**
 * The settings tab. The API key is never printed back: the field is always empty, with the masked
 * key shown beside it. Saving an empty field keeps the stored key.
 */
class SettingsPage {

	public const TAB            = 'pricerules';
	public const KEY_FIELD_TYPE = 'pricerules_api_key';
	public const CLEAR_KEY      = 'pricerules_wc_api_key_clear';

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( private Settings $settings ) {}

	/**
	 * Hook in.
	 */
	public function register(): void {
		add_filter( 'woocommerce_settings_tabs_array', array( $this, 'add_tab' ), 50 );
		add_action( 'woocommerce_settings_tabs_' . self::TAB, array( $this, 'render' ) );
		add_action( 'woocommerce_update_options_' . self::TAB, array( $this, 'save' ) );
		add_action( 'woocommerce_admin_field_' . self::KEY_FIELD_TYPE, array( $this, 'render_api_key_field' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . Settings::API_KEY, array( $this, 'sanitize_api_key' ), 10, 3 );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . Settings::CACHE_TTL, array( Settings::class, 'clamp_ttl' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . Settings::WORKSPACE_CURRENCY, array( $this, 'sanitize_currency' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . Settings::CUSTOMER_META_KEY, array( $this, 'sanitize_meta_key' ) );
	}

	/**
	 * Add the tab.
	 *
	 * @param array<string, string> $tabs Tabs.
	 * @return array<string, string>
	 */
	public function add_tab( $tabs ) {
		$tabs[ self::TAB ] = __( 'PriceRules', 'pricerules-woocommerce' );
		return $tabs;
	}

	/**
	 * Render the tab.
	 */
	public function render(): void {
		woocommerce_admin_fields( $this->fields() );
	}

	/**
	 * Save the tab (WooCommerce checks the nonce and capability first).
	 */
	public function save(): void {
		woocommerce_update_options( $this->fields() );
	}

	/**
	 * The fields.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function fields(): array {
		$currencies       = function_exists( 'get_woocommerce_currencies' ) ? get_woocommerce_currencies() : array();
		$currency_options = array( '' => __( 'Choose the workspace currency…', 'pricerules-woocommerce' ) );
		foreach ( $currencies as $code => $name ) {
			$currency_options[ $code ] = $code . ' – ' . $name;
		}

		return array(
			array(
				'id'    => Settings::PREFIX . 'section',
				'type'  => 'title',
				'title' => __( 'PriceRules', 'pricerules-woocommerce' ),
				'desc'  => __( 'Logged-in customers see their own prices from PriceRules on product pages, in the cart and at checkout. Guests keep WooCommerce\'s normal prices. On product pages and in the cart, an error or timeout also keeps WooCommerce\'s prices; at checkout, the setting below decides. Nothing is written to your products.', 'pricerules-woocommerce' ),
			),
			array(
				'id'      => Settings::ENABLED,
				'type'    => 'checkbox',
				'title'   => __( 'Enable', 'pricerules-woocommerce' ),
				'desc'    => __( 'Apply PriceRules prices', 'pricerules-woocommerce' ),
				'default' => 'no',
			),
			array(
				'id'       => Settings::TEST_MODE,
				'type'     => 'checkbox',
				'title'    => __( 'Test mode', 'pricerules-woocommerce' ),
				'desc'     => __( 'Only administrators see PriceRules prices', 'pricerules-woocommerce' ),
				'desc_tip' => __( 'Recommended while you check your prices: customers keep WooCommerce prices everywhere (product pages, cart and checkout) and only administrators see PriceRules prices.', 'pricerules-woocommerce' ),
				'default'  => 'yes',
			),
			array(
				'id'    => Settings::API_KEY,
				'type'  => self::KEY_FIELD_TYPE,
				'title' => __( 'API key', 'pricerules-woocommerce' ),
			),
			array(
				'id'      => Settings::WORKSPACE_CURRENCY,
				'type'    => 'select',
				'title'   => __( 'Workspace currency', 'pricerules-woocommerce' ),
				'desc'    => __( 'The currency your PriceRules prices are in. If the store currency differs, or a currency switcher is active, no PriceRules prices are shown.', 'pricerules-woocommerce' ),
				'options' => $currency_options,
				'default' => '',
				'class'   => 'wc-enhanced-select',
			),
			array(
				'id'      => Settings::CUSTOMER_MAPPING,
				'type'    => 'select',
				'title'   => __( 'Customer ID', 'pricerules-woocommerce' ),
				'desc'    => __( 'What is sent to PriceRules as customer_id. It must match the customer code in your workspace.', 'pricerules-woocommerce' ),
				'options' => array(
					Settings::MAPPING_USER_ID   => __( 'WordPress user ID (default)', 'pricerules-woocommerce' ),
					Settings::MAPPING_USER_META => __( 'Customer code from a user meta field', 'pricerules-woocommerce' ),
					Settings::MAPPING_EMAIL     => __( 'Email address (sent to PriceRules)', 'pricerules-woocommerce' ),
				),
				'default' => Settings::MAPPING_USER_ID,
			),
			array(
				'id'          => Settings::CUSTOMER_META_KEY,
				'type'        => 'text',
				'title'       => __( 'User meta key', 'pricerules-woocommerce' ),
				'desc'        => __( 'Used with "Customer code from a user meta field". Users without a value see normal prices.', 'pricerules-woocommerce' ),
				'default'     => Settings::DEFAULT_META_KEY,
				'placeholder' => Settings::DEFAULT_META_KEY,
			),
			array(
				'id'                => Settings::CACHE_TTL,
				'type'              => 'number',
				'title'             => __( 'Cache lifetime (seconds)', 'pricerules-woocommerce' ),
				'desc'              => sprintf(
					/* translators: 1: minimum seconds, 2: maximum seconds */
					__( 'How long a customer\'s price is kept before asking PriceRules again (%1$d–%2$d).', 'pricerules-woocommerce' ),
					Settings::MIN_CACHE_TTL,
					Settings::MAX_CACHE_TTL
				),
				'default'           => (string) Settings::DEFAULT_CACHE_TTL,
				'custom_attributes' => array(
					'min'  => Settings::MIN_CACHE_TTL,
					'max'  => Settings::MAX_CACHE_TTL,
					'step' => 1,
				),
			),
			array(
				'id'      => Settings::SHOW_REASON,
				'type'    => 'checkbox',
				'title'   => __( 'Pricing reason', 'pricerules-woocommerce' ),
				'desc'    => __( 'Show customers why a cart line has their price (for example "Your contract price")', 'pricerules-woocommerce' ),
				'default' => 'no',
			),
			array(
				'id'       => Settings::CHECKOUT_FALLBACK,
				'type'     => 'select',
				'title'    => __( 'If PriceRules is unavailable at checkout', 'pricerules-woocommerce' ),
				'desc'     => __( 'When an order is placed, prices are confirmed with PriceRules once more. If PriceRules can\'t answer then, either stop the order with a message asking the customer to try again, or charge WooCommerce prices. Product pages and the cart always fall back to WooCommerce prices.', 'pricerules-woocommerce' ),
				'options'  => array(
					Settings::CHECKOUT_BLOCK           => __( 'Block checkout with a message (default)', 'pricerules-woocommerce' ),
					Settings::CHECKOUT_USE_WOOCOMMERCE => __( 'Use WooCommerce prices', 'pricerules-woocommerce' ),
				),
				'default'  => Settings::CHECKOUT_BLOCK,
				'desc_tip' => __( 'Either way, an order is never placed at a price the customer was not shown: if a price changed, the order stops and the customer sees the new price.', 'pricerules-woocommerce' ),
			),
			array(
				'id'      => Settings::PRICERULES_WINS,
				'type'    => 'checkbox',
				'title'   => __( 'PriceRules wins', 'pricerules-woocommerce' ),
				'desc'    => __( 'Apply PriceRules prices even when another pricing plugin is active', 'pricerules-woocommerce' ),
				'default' => 'no',
			),
			array(
				'id'   => Settings::PREFIX . 'section',
				'type' => 'sectionend',
			),
		);
	}

	/**
	 * Render the API key field: always empty, the stored key only ever shown masked.
	 *
	 * @param array<string, mixed> $field Field definition.
	 */
	public function render_api_key_field( $field ): void {
		$stored = $this->settings->api_key();
		$masked = ApiKey::mask( $stored );
		$id     = (string) ( $field['id'] ?? Settings::API_KEY );
		?>
		<tr valign="top">
			<th scope="row" class="titledesc">
				<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( (string) ( $field['title'] ?? '' ) ); ?></label>
			</th>
			<td class="forminp">
				<input
					type="password"
					id="<?php echo esc_attr( $id ); ?>"
					name="<?php echo esc_attr( $id ); ?>"
					value=""
					autocomplete="new-password"
					spellcheck="false"
					class="regular-text"
					placeholder="<?php echo esc_attr( '' !== $masked ? $masked : 'pf_live_…' ); ?>"
				/>
				<?php if ( '' !== $masked ) : ?>
					<p class="description">
						<?php
						printf(
							/* translators: %s: masked API key */
							esc_html__( 'Current key: %s. Leave the field empty to keep it.', 'pricerules-woocommerce' ),
							'<code>' . esc_html( $masked ) . '</code>'
						);
						?>
					</p>
					<label>
						<input type="checkbox" name="<?php echo esc_attr( self::CLEAR_KEY ); ?>" value="1" />
						<?php esc_html_e( 'Remove the stored key', 'pricerules-woocommerce' ); ?>
					</label>
				<?php else : ?>
					<p class="description"><?php esc_html_e( 'Create a key in PriceRules under API keys.', 'pricerules-woocommerce' ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Sanitize the submitted key. Returning null leaves the stored key unchanged.
	 *
	 * @param mixed                $value     Cleaned value.
	 * @param array<string, mixed> $option    Field definition.
	 * @param mixed                $raw_value Raw submitted value.
	 * @return string|null
	 */
	public function sanitize_api_key( $value, $option = array(), $raw_value = null ) {
		unset( $option );
		// WooCommerce verified the settings nonce before saving.
		if ( ! empty( $_POST[ self::CLEAR_KEY ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$this->forget_key_state();
			return '';
		}

		$key = is_string( $raw_value ) ? preg_replace( '/\s+/', '', $raw_value ) : '';
		if ( '' === $key || null === $key ) {
			return null;
		}

		if ( $key !== $this->settings->api_key() ) {
			$this->forget_key_state();
		}
		return $key;
	}

	/**
	 * Only known currency codes, or ''.
	 *
	 * @param mixed $value Submitted value.
	 */
	public function sanitize_currency( $value ): string {
		$code = strtoupper( is_string( $value ) ? trim( $value ) : '' );
		if ( function_exists( 'get_woocommerce_currencies' ) && ! array_key_exists( $code, get_woocommerce_currencies() ) ) {
			return '';
		}
		return $code;
	}

	/**
	 * A meta key, or the default.
	 *
	 * @param mixed $value Submitted value.
	 */
	public function sanitize_meta_key( $value ): string {
		$key = is_string( $value ) ? sanitize_key( $value ) : '';
		return '' === $key ? Settings::DEFAULT_META_KEY : $key;
	}

	/**
	 * A new or removed key: forget the old key's 401 notice.
	 */
	private function forget_key_state(): void {
		delete_transient( Client::AUTH_ERROR_TRANSIENT );
	}
}
