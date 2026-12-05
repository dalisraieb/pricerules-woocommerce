<?php
/**
 * WooCommerce → Settings → PriceRules.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Settings;

use PriceRules\WooCommerce\Admin\ConnectionTest;
use PriceRules\WooCommerce\Api\ApiKey;
use PriceRules\WooCommerce\Api\Client;

defined( 'ABSPATH' ) || exit;

/**
 * The settings tab. The API key is never printed back: the field is always empty, with the masked
 * key shown beside it. Saving an empty field keeps the stored key.
 */
class SettingsPage {

	public const TAB             = 'pricerules';
	public const KEY_FIELD_TYPE  = 'pricerules_api_key';
	public const TEST_FIELD_TYPE = 'pricerules_test_connection';
	public const CLEAR_KEY       = 'pricerules_wc_api_key_clear';

	/** Where rules are managed. */
	public const APP_URL = 'https://pricerules.app';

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
		add_action( 'woocommerce_admin_field_' . self::TEST_FIELD_TYPE, array( $this, 'render_test_connection_field' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . Settings::API_KEY, array( $this, 'sanitize_api_key' ), 10, 3 );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . Settings::CACHE_TTL, array( Settings::class, 'clamp_ttl' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . Settings::LISTING_LIMIT, array( Settings::class, 'clamp_listing_limit' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . Settings::WORKSPACE_CURRENCY, array( $this, 'sanitize_currency' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . Settings::CUSTOMER_META_KEY, array( $this, 'sanitize_meta_key' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . Settings::EXPORT_GROUP_META_KEY, array( $this, 'sanitize_export_meta_key' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . Settings::EXPORT_ROLES, array( $this, 'sanitize_roles' ) );
	}

	/**
	 * Add the tab.
	 *
	 * @param array<string, string> $tabs Tabs.
	 * @return array<string, string>
	 */
	public function add_tab( $tabs ) {
		$tabs[ self::TAB ] = __( 'PriceRules', 'pricerules-for-woocommerce' );
		return $tabs;
	}

	/**
	 * Render the tab: the test mode notice, then the fields.
	 */
	public function render(): void {
		if ( $this->settings->is_test_mode() ) {
			echo '<div class="notice notice-info inline pricerules-test-mode"><p><strong>'
				. esc_html__( 'Test mode is on: only administrators see PriceRules prices. Customers see normal prices until you turn it off.', 'pricerules-for-woocommerce' )
				. '</strong></p></div>';
		}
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
		$currency_options = array( '' => __( 'Choose the workspace currency…', 'pricerules-for-woocommerce' ) );
		foreach ( $currencies as $code => $name ) {
			$currency_options[ $code ] = $code . ' – ' . $name;
		}

		return array(
			array(
				'id'    => Settings::PREFIX . 'section',
				'type'  => 'title',
				'title' => __( 'PriceRules', 'pricerules-for-woocommerce' ),
				'desc'  => __( 'Logged-in customers see their own prices from PriceRules on product pages, shop and category pages, in the cart and at checkout. Guests keep WooCommerce\'s normal prices. On product pages, listings and in the cart, an error or timeout also keeps WooCommerce\'s prices; at checkout, the setting below decides. Nothing is written to your products.', 'pricerules-for-woocommerce' )
					. "\n\n" . sprintf(
						'<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
						esc_url( self::APP_URL ),
						esc_html__( 'Manage rules in PriceRules', 'pricerules-for-woocommerce' )
					),
			),
			array(
				'id'      => Settings::ENABLED,
				'type'    => 'checkbox',
				'title'   => __( 'Enable', 'pricerules-for-woocommerce' ),
				'desc'    => __( 'Apply PriceRules prices', 'pricerules-for-woocommerce' ),
				'default' => 'no',
			),
			array(
				'id'       => Settings::TEST_MODE,
				'type'     => 'checkbox',
				'title'    => __( 'Test mode', 'pricerules-for-woocommerce' ),
				'desc'     => __( 'Only administrators see PriceRules prices', 'pricerules-for-woocommerce' ),
				'desc_tip' => __( 'Recommended while you check your prices: customers keep WooCommerce prices everywhere (product pages, cart and checkout) and only administrators see PriceRules prices.', 'pricerules-for-woocommerce' ),
				'default'  => 'yes',
			),
			array(
				'id'    => Settings::API_KEY,
				'type'  => self::KEY_FIELD_TYPE,
				'title' => __( 'API key', 'pricerules-for-woocommerce' ),
			),
			array(
				'id'    => Settings::PREFIX . 'test_connection',
				'type'  => self::TEST_FIELD_TYPE,
				'title' => __( 'Connection', 'pricerules-for-woocommerce' ),
			),
			array(
				'id'      => Settings::WORKSPACE_CURRENCY,
				'type'    => 'select',
				'title'   => __( 'Workspace currency', 'pricerules-for-woocommerce' ),
				'desc'    => __( 'The currency your PriceRules prices are in. If the store currency differs, or a currency switcher is active, no PriceRules prices are shown.', 'pricerules-for-woocommerce' ),
				'options' => $currency_options,
				'default' => '',
				'class'   => 'wc-enhanced-select',
			),
			array(
				'id'      => Settings::CUSTOMER_MAPPING,
				'type'    => 'select',
				'title'   => __( 'Customer ID', 'pricerules-for-woocommerce' ),
				'desc'    => __( 'What is sent to PriceRules as customer_id. It must match the customer code in your workspace.', 'pricerules-for-woocommerce' ),
				'options' => array(
					Settings::MAPPING_USER_ID   => __( 'WordPress user ID (default)', 'pricerules-for-woocommerce' ),
					Settings::MAPPING_USER_META => __( 'Customer code from a user meta field', 'pricerules-for-woocommerce' ),
					Settings::MAPPING_EMAIL     => __( 'Email address (sent to PriceRules)', 'pricerules-for-woocommerce' ),
				),
				'default' => Settings::MAPPING_USER_ID,
			),
			array(
				'id'          => Settings::CUSTOMER_META_KEY,
				'type'        => 'text',
				'title'       => __( 'User meta key', 'pricerules-for-woocommerce' ),
				'desc'        => __( 'Used with "Customer code from a user meta field". Users without a value see normal prices.', 'pricerules-for-woocommerce' ),
				'default'     => Settings::DEFAULT_META_KEY,
				'placeholder' => Settings::DEFAULT_META_KEY,
			),
			array(
				'id'                => Settings::CACHE_TTL,
				'type'              => 'number',
				'title'             => __( 'Cache lifetime (seconds)', 'pricerules-for-woocommerce' ),
				'desc'              => sprintf(
					/* translators: 1: minimum seconds, 2: maximum seconds */
					__( 'How long a customer\'s price is kept before asking PriceRules again (%1$d–%2$d).', 'pricerules-for-woocommerce' ),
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
				'id'       => Settings::LISTING_PRICES,
				'type'     => 'checkbox',
				'title'    => __( 'Shop and category pages', 'pricerules-for-woocommerce' ),
				'desc'     => __( 'Show PriceRules prices on shop and category pages', 'pricerules-for-woocommerce' ),
				'desc_tip' => __( 'Also product tags, search results, the [products] shortcode, product blocks, related products, upsells and cross-sells. Each product shown counts as one resolution (cached answers excepted). Variable products keep WooCommerce\'s price or range there; they get PriceRules prices on their product page. Switch this off to save resolutions.', 'pricerules-for-woocommerce' ),
				'default'  => 'yes',
			),
			array(
				'id'                => Settings::LISTING_LIMIT,
				'type'              => 'number',
				'title'             => __( 'Products priced per page', 'pricerules-for-woocommerce' ),
				'desc'              => sprintf(
					/* translators: 1: minimum, 2: maximum */
					__( 'At most this many products get PriceRules prices on one page view of a listing; the rest show WooCommerce prices (%1$d–%2$d).', 'pricerules-for-woocommerce' ),
					Settings::MIN_LISTING_LIMIT,
					Settings::MAX_LISTING_LIMIT
				),
				'default'           => (string) Settings::DEFAULT_LISTING_LIMIT,
				'custom_attributes' => array(
					'min'  => Settings::MIN_LISTING_LIMIT,
					'max'  => Settings::MAX_LISTING_LIMIT,
					'step' => 1,
				),
			),
			array(
				'id'      => Settings::SHOW_REASON,
				'type'    => 'checkbox',
				'title'   => __( 'Pricing reason', 'pricerules-for-woocommerce' ),
				'desc'    => __( 'Show customers why a cart line has their price (for example "Your contract price")', 'pricerules-for-woocommerce' ),
				'default' => 'no',
			),
			array(
				'id'       => Settings::CHECKOUT_FALLBACK,
				'type'     => 'select',
				'title'    => __( 'If PriceRules is unavailable at checkout', 'pricerules-for-woocommerce' ),
				'desc'     => __( 'When an order is placed, prices are confirmed with PriceRules once more. If PriceRules can\'t answer then, either stop the order with a message asking the customer to try again, or charge WooCommerce prices. Product pages and the cart always fall back to WooCommerce prices.', 'pricerules-for-woocommerce' ),
				'options'  => array(
					Settings::CHECKOUT_BLOCK           => __( 'Block checkout with a message (default)', 'pricerules-for-woocommerce' ),
					Settings::CHECKOUT_USE_WOOCOMMERCE => __( 'Use WooCommerce prices', 'pricerules-for-woocommerce' ),
				),
				'default'  => Settings::CHECKOUT_BLOCK,
				'desc_tip' => __( 'Either way, an order is never placed at a price the customer was not shown: if a price changed, the order stops and the customer sees the new price.', 'pricerules-for-woocommerce' ),
			),
			array(
				'id'      => Settings::PRICERULES_WINS,
				'type'    => 'checkbox',
				'title'   => __( 'PriceRules wins', 'pricerules-for-woocommerce' ),
				'desc'    => __( 'Apply PriceRules prices even when another pricing plugin is active', 'pricerules-for-woocommerce' ),
				'default' => 'no',
			),
			array(
				'id'   => Settings::PREFIX . 'section',
				'type' => 'sectionend',
			),
			array(
				'id'    => Settings::PREFIX . 'export_section',
				'type'  => 'title',
				'title' => __( 'Export for PriceRules', 'pricerules-for-woocommerce' ),
				'desc'  => __( 'Which customers go into customers.csv, and what fills its "group" column. products.csv always leaves "group" blank, so PriceRules keeps each product\'s current group.', 'pricerules-for-woocommerce' ),
			),
			array(
				'id'      => Settings::EXPORT_ROLES,
				'type'    => 'multiselect',
				'title'   => __( 'Also export these roles', 'pricerules-for-woocommerce' ),
				'desc'    => __( 'Users with the Customer role are always exported. Add the other roles that buy from you.', 'pricerules-for-woocommerce' ),
				'options' => self::role_options(),
				'default' => array(),
				'class'   => 'wc-enhanced-select',
			),
			array(
				'id'      => Settings::EXPORT_GROUP_SOURCE,
				'type'    => 'select',
				'title'   => __( 'Customer group', 'pricerules-for-woocommerce' ),
				'desc'    => __( 'Blank keeps each customer\'s current group in PriceRules. PriceRules creates any group it doesn\'t know, and the Free plan allows 5.', 'pricerules-for-woocommerce' ),
				'options' => array(
					Settings::EXPORT_GROUP_NONE => __( 'Leave blank (default)', 'pricerules-for-woocommerce' ),
					Settings::EXPORT_GROUP_ROLE => __( 'The user\'s role', 'pricerules-for-woocommerce' ),
					Settings::EXPORT_GROUP_META => __( 'A user meta field', 'pricerules-for-woocommerce' ),
				),
				'default' => Settings::EXPORT_GROUP_NONE,
			),
			array(
				'id'    => Settings::EXPORT_GROUP_META_KEY,
				'type'  => 'text',
				'title' => __( 'Group meta key', 'pricerules-for-woocommerce' ),
				'desc'  => __( 'Used with "A user meta field".', 'pricerules-for-woocommerce' ),
			),
			array(
				'id'   => Settings::PREFIX . 'export_section',
				'type' => 'sectionend',
			),
		);
	}

	/**
	 * Roles that can be added to the export (all but Customer, which is always exported).
	 *
	 * @return array<string, string>
	 */
	public static function role_options(): array {
		$names = function_exists( 'wp_roles' ) ? wp_roles()->get_names() : array();
		unset( $names[ Settings::CUSTOMER_ROLE ] );
		$options = array();
		foreach ( $names as $role => $name ) {
			$options[ (string) $role ] = function_exists( 'translate_user_role' ) ? translate_user_role( (string) $name ) : (string) $name;
		}
		return $options;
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
							esc_html__( 'Current key: %s. Leave the field empty to keep it.', 'pricerules-for-woocommerce' ),
							'<code>' . esc_html( $masked ) . '</code>'
						);
						?>
					</p>
					<label>
						<input type="checkbox" name="<?php echo esc_attr( self::CLEAR_KEY ); ?>" value="1" />
						<?php esc_html_e( 'Remove the stored key', 'pricerules-for-woocommerce' ); ?>
					</label>
				<?php else : ?>
					<p class="description"><?php esc_html_e( 'Create a key in PriceRules under API keys.', 'pricerules-for-woocommerce' ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Render the "Test connection" button. It tests the key typed in the API key field, or the saved
	 * key when the field is empty (admin-ajax, one API call), and shows the plain-text answer.
	 * Nothing is saved: the typed key goes only in that request.
	 *
	 * @param array<string, mixed> $field Field definition.
	 */
	public function render_test_connection_field( $field ): void {
		$button_id = 'pricerules-wc-test-connection';
		$result_id = $button_id . '-result';
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php echo esc_html( (string) ( $field['title'] ?? '' ) ); ?></th>
			<td class="forminp">
				<button
					type="button"
					class="button"
					id="<?php echo esc_attr( $button_id ); ?>"
					data-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"
					data-action="<?php echo esc_attr( ConnectionTest::ACTION ); ?>"
					data-nonce="<?php echo esc_attr( wp_create_nonce( ConnectionTest::ACTION ) ); ?>"
					data-key-field="<?php echo esc_attr( Settings::API_KEY ); ?>"
					data-testing="<?php esc_attr_e( 'Testing…', 'pricerules-for-woocommerce' ); ?>"
					data-failed="<?php esc_attr_e( 'The test could not run. Reload the page and try again.', 'pricerules-for-woocommerce' ); ?>"
				><?php esc_html_e( 'Test connection', 'pricerules-for-woocommerce' ); ?></button>
				<p id="<?php echo esc_attr( $result_id ); ?>" role="status" aria-live="polite"></p>
				<p class="description"><?php esc_html_e( 'Tests the key in the field above, or the saved key if the field is empty, without saving anything. One price lookup (counts as one resolution); also compares the store and workspace currencies.', 'pricerules-for-woocommerce' ); ?></p>
			</td>
		</tr>
		<?php
		wp_print_inline_script_tag( self::test_connection_script( $button_id, $result_id ) );
	}

	/**
	 * The button's script: one POST to admin-ajax with the typed key, if any; the answer shown as
	 * text (never as HTML). The field itself is left as it is.
	 *
	 * @param string $button_id Button element ID.
	 * @param string $result_id Result element ID.
	 */
	public static function test_connection_script( string $button_id, string $result_id ): string {
		return sprintf(
			'(function(){var b=document.getElementById(%1$s),o=document.getElementById(%2$s);if(!b||!o||!window.fetch){return;}'
			. 'b.addEventListener("click",function(){var f=new FormData();f.append("action",b.dataset.action);f.append("_ajax_nonce",b.dataset.nonce);'
			. 'var k=document.getElementById(b.dataset.keyField),v=k?k.value.replace(/\\s+/g,""):"";if(v){f.append(%3$s,v);}'
			. 'b.disabled=true;o.style.color="";o.textContent=b.dataset.testing;'
			. 'fetch(b.dataset.url,{method:"POST",credentials:"same-origin",body:f}).then(function(r){return r.json();}).then(function(j){'
			. 'var d=j&&j.data?j.data:{};o.textContent=d.message||b.dataset.failed;o.style.color=j&&j.success&&"ok"===d.status?"#008a20":"#b32d2e";'
			. '}).catch(function(){o.textContent=b.dataset.failed;o.style.color="#b32d2e";}).finally(function(){b.disabled=false;});});})();',
			wp_json_encode( $button_id ),
			wp_json_encode( $result_id ),
			wp_json_encode( ConnectionTest::TYPED_KEY_FIELD )
		);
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

		$submitted = is_string( $raw_value ) ? (string) preg_replace( '/\s+/', '', $raw_value ) : '';
		if ( '' === $submitted ) {
			return null;
		}

		// The same check as Test connection. The rejected value is never echoed back.
		$key = ApiKey::clean( $submitted );
		if ( '' === $key ) {
			if ( class_exists( 'WC_Admin_Settings' ) ) {
				\WC_Admin_Settings::add_error(
					sprintf(
						/* translators: %d: maximum number of characters */
						__( 'The API key was not saved: it can only contain printable ASCII characters, with no spaces, and at most %d characters. The previous key is kept.', 'pricerules-for-woocommerce' ),
						ApiKey::MAX_LENGTH
					)
				);
			}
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
	 * A meta key, or '' (no group).
	 *
	 * @param mixed $value Submitted value.
	 */
	public function sanitize_export_meta_key( $value ): string {
		return is_string( $value ) ? sanitize_key( $value ) : '';
	}

	/**
	 * Only existing roles.
	 *
	 * @param mixed $value Submitted value.
	 * @return string[]
	 */
	public function sanitize_roles( $value ): array {
		$known = self::role_options();
		$roles = is_array( $value ) ? $value : array();
		return array_values( array_filter( $roles, static fn( $role ): bool => is_string( $role ) && isset( $known[ $role ] ) ) );
	}

	/**
	 * A new or removed key: forget the old key's 401 notice.
	 */
	private function forget_key_state(): void {
		delete_transient( Client::AUTH_ERROR_TRANSIENT );
	}
}
