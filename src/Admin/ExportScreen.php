<?php
/**
 * "Export for PriceRules" on the settings tab.
 *
 * @package PriceRules\WooCommerce
 */

namespace PriceRules\WooCommerce\Admin;

use Closure;
use PriceRules\WooCommerce\Export\Dataset;
use PriceRules\WooCommerce\Export\Exporter;
use PriceRules\WooCommerce\Export\Run;
use PriceRules\WooCommerce\Export\Skip;
use PriceRules\WooCommerce\Settings\Settings;
use PriceRules\WooCommerce\Settings\SettingsPage;

defined( 'ABSPATH' ) || exit;

/**
 * Downloads products.csv and customers.csv in PriceRules' import format, plus a report of the
 * rows left out. Admin-only (manage_woocommerce) and nonce-protected. Read-only: nothing in the
 * store changes. Files are streamed in the response, batch by batch, and never saved on the server.
 *
 * "Check what will be exported" counts both files first (AJAX, in steps of a few seconds, so large
 * stores don't time out); the download buttons appear once the counts are shown.
 */
class ExportScreen {

	public const DOWNLOAD = 'pricerules_wc_export';
	public const PREVIEW  = 'pricerules_wc_export_preview';

	/** Download names, by file parameter. */
	public const FILES = array(
		'products'          => 'products.csv',
		'customers'         => 'customers.csv',
		'products-skipped'  => 'products-skipped.csv',
		'customers-skipped' => 'customers-skipped.csv',
	);

	/** Seconds of work per preview request. */
	public const PREVIEW_SECONDS = 8.0;

	/** The preview's state between steps, per user and file. */
	public const STATE_TRANSIENT = 'pricerules_wc_export_state_';

	public const FREE_PRODUCTS  = 250;
	public const FREE_CUSTOMERS = 25;
	public const FREE_GROUPS    = 5;

	/**
	 * Datasets by kind.
	 *
	 * @var array<string, Dataset>
	 */
	private array $datasets = array();

	/**
	 * Opens the download response for a file name and returns its writer.
	 *
	 * @var Closure
	 */
	private Closure $open;

	/**
	 * Ends the request after a download.
	 *
	 * @var Closure
	 */
	private Closure $finish;

	/**
	 * Constructor.
	 *
	 * @param Settings     $settings        Settings.
	 * @param Exporter     $exporter        Exporter.
	 * @param Dataset[]    $datasets        Products and customers.
	 * @param float        $preview_seconds Seconds of work per preview request.
	 * @param Closure|null $open            fn( string $filename ): callable writer (default: the HTTP response).
	 * @param Closure|null $finish          Ends the request after a download (default: exit).
	 */
	public function __construct(
		private Settings $settings,
		private Exporter $exporter,
		array $datasets,
		private float $preview_seconds = self::PREVIEW_SECONDS,
		?Closure $open = null,
		?Closure $finish = null
	) {
		foreach ( $datasets as $dataset ) {
			$this->datasets[ $dataset->kind() ] = $dataset;
		}
		$this->open   = $open ?? Closure::fromCallable( array( self::class, 'open_response' ) );
		$this->finish = $finish ?? static function (): void {
			exit;
		};
	}

	/**
	 * Hook in.
	 */
	public function register(): void {
		add_action( 'woocommerce_settings_tabs_' . SettingsPage::TAB, array( $this, 'render' ), 15 );
		add_action( 'admin_post_' . self::DOWNLOAD, array( $this, 'download' ) );
		add_action( 'wp_ajax_' . self::PREVIEW, array( $this, 'preview' ) );
	}

	/**
	 * Warnings to read before importing, as plain text.
	 *
	 * @return string[]
	 */
	public function warnings(): array {
		$warnings = array();

		$taxes_on      = function_exists( 'wc_tax_enabled' ) ? wc_tax_enabled() : 'yes' === get_option( 'woocommerce_calc_taxes', 'no' );
		$include_taxes = function_exists( 'wc_prices_include_tax' ) ? wc_prices_include_tax() : ( $taxes_on && 'yes' === get_option( 'woocommerce_prices_include_tax', 'no' ) );
		if ( $include_taxes ) {
			$warnings[] = __( 'WooCommerce prices are entered including tax. base_price is exported as entered, tax included. PriceRules does not handle tax: it never adds or removes it, so your PriceRules prices must include tax too.', 'pricerules-for-woocommerce' );
		}

		$store     = strtoupper( (string) ( function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : get_option( 'woocommerce_currency', '' ) ) );
		$workspace = $this->settings->workspace_currency();
		if ( '' === $workspace ) {
			$warnings[] = sprintf(
				/* translators: %s: store currency code */
				__( 'The workspace currency is not set above, so it can\'t be checked. base_price is exported in the store currency (%s), without conversion.', 'pricerules-for-woocommerce' ),
				'' !== $store ? $store : '?'
			);
		} elseif ( '' !== $store && $store !== $workspace ) {
			$warnings[] = sprintf(
				/* translators: 1: store currency code, 2: workspace currency code */
				__( 'The store currency (%1$s) differs from the workspace currency (%2$s). base_price is exported in %1$s, without conversion.', 'pricerules-for-woocommerce' ),
				$store,
				$workspace
			);
		}

		if ( Settings::MAPPING_EMAIL === $this->settings->customer_mapping() ) {
			$warnings[] = __( 'Customer ID is set to "Email address", so customers.csv will contain your customers\' email addresses (as their customer codes). Keep the file private and delete it after the import.', 'pricerules-for-woocommerce' );
		}

		return $warnings;
	}

	/**
	 * Print the export box, below the settings.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$box = 'pricerules-wc-export';
		?>
		<div id="<?php echo esc_attr( $box ); ?>" style="max-width:960px">
			<p><?php esc_html_e( 'Download your products and customers as products.csv and customers.csv, ready for the PriceRules Import page. Import products and customers before pricing rules. Nothing in your store changes, and the files are not kept on the server.', 'pricerules-for-woocommerce' ); ?></p>
			<?php foreach ( $this->warnings() as $warning ) : ?>
				<div class="notice notice-warning inline"><p><?php echo esc_html( $warning ); ?></p></div>
			<?php endforeach; ?>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: products allowed, 2: customers allowed */
						__( 'The Free plan allows %1$d products and %2$d customers. An import over your plan\'s limit is rejected whole: nothing is saved.', 'pricerules-for-woocommerce' ),
						self::FREE_PRODUCTS,
						self::FREE_CUSTOMERS
					)
				);
				?>
			</p>
			<p>
				<button type="button" class="button" id="<?php echo esc_attr( $box . '-check' ); ?>"
					data-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"
					data-action="<?php echo esc_attr( self::PREVIEW ); ?>"
					data-nonce="<?php echo esc_attr( wp_create_nonce( self::PREVIEW ) ); ?>"
					data-failed="<?php esc_attr_e( 'The check could not run. Reload the page and try again.', 'pricerules-for-woocommerce' ); ?>"
				><?php esc_html_e( 'Check what will be exported', 'pricerules-for-woocommerce' ); ?></button>
				<span class="description"><?php esc_html_e( 'Save changes first if you changed the export settings above.', 'pricerules-for-woocommerce' ); ?></span>
			</p>
			<div id="<?php echo esc_attr( $box . '-result' ); ?>" role="status" aria-live="polite"></div>
			<p id="<?php echo esc_attr( $box . '-downloads' ); ?>" hidden>
				<?php foreach ( self::FILES as $file => $filename ) : ?>
					<a class="button<?php echo str_contains( $file, 'skipped' ) ? '' : ' button-primary'; ?>"
						data-file="<?php echo esc_attr( $file ); ?>"
						<?php
						// Skipped-rows buttons stay hidden until the check finds skipped rows. The
						// hidden attribute alone doesn't hide them: WordPress's .button CSS sets display.
						echo str_contains( $file, 'skipped' ) ? 'hidden style="display:none"' : '';
						?>
						href="<?php echo esc_url( $this->download_url( $file ) ); ?>"
					>
						<?php
						echo esc_html(
							str_contains( $file, 'skipped' )
								/* translators: %s: file name */
								? sprintf( __( 'Skipped rows (%s)', 'pricerules-for-woocommerce' ), $filename )
								/* translators: %s: file name */
								: sprintf( __( 'Download %s', 'pricerules-for-woocommerce' ), $filename )
						);
						?>
					</a>
				<?php endforeach; ?>
			</p>
		</div>
		<?php
		wp_print_inline_script_tag( self::script( $box, array_keys( $this->datasets ) ) );
	}

	/**
	 * The download URL for a file (admin-post, nonce in the URL).
	 *
	 * @param string $file Key of FILES.
	 */
	public function download_url( string $file ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::DOWNLOAD,
					'file'   => $file,
				),
				admin_url( 'admin-post.php' )
			),
			self::DOWNLOAD
		);
	}

	/**
	 * Handler for admin-post: stream one file.
	 */
	public function download(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'pricerules-for-woocommerce' ), '', array( 'response' => 403 ) );
			return;
		}
		check_admin_referer( self::DOWNLOAD );

		$file = isset( $_GET['file'] ) ? sanitize_key( wp_unslash( $_GET['file'] ) ) : '';
		if ( ! isset( self::FILES[ $file ] ) ) {
			wp_die( esc_html__( 'Unknown export file.', 'pricerules-for-woocommerce' ), '', array( 'response' => 400 ) );
			return;
		}

		$this->send( $file, ( $this->open )( self::FILES[ $file ] ) );
		( $this->finish )();
	}

	/**
	 * Start the CSV download: no time limit, no output buffering, download headers. Returns the
	 * writer, which sends each chunk at once (nothing is kept on the server).
	 *
	 * @param string $filename Download name.
	 */
	private static function open_response( string $filename ): callable {
		if ( function_exists( 'wc_set_time_limit' ) ) {
			wc_set_time_limit( 0 );
		}
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
			header( 'X-Content-Type-Options: nosniff' );
			header( 'X-Accel-Buffering: no' );
		}
		return static function ( string $chunk ): void {
			// CSV served as text/csv for download, not HTML.
			echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			flush();
		};
	}

	/**
	 * Write one file to a writer.
	 *
	 * @param string   $file  Key of FILES.
	 * @param callable $write Receives each chunk.
	 */
	public function send( string $file, callable $write ): ?Run {
		$report  = str_ends_with( $file, '-skipped' );
		$dataset = $this->datasets[ $report ? substr( $file, 0, -strlen( '-skipped' ) ) : $file ] ?? null;
		if ( null === $dataset ) {
			return null;
		}
		return $report ? $this->exporter->write_report( $dataset, $write ) : $this->exporter->write_file( $dataset, $write );
	}

	/**
	 * Handler for admin-ajax: one step of the count.
	 */
	public function preview(): void {
		check_ajax_referer( self::PREVIEW );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'pricerules-for-woocommerce' ) ), 403 );
			return;
		}
		// The nonce was checked above.
		$kind = isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : '';
		$page = isset( $_POST['page'] ) ? absint( wp_unslash( $_POST['page'] ) ) : 1;

		$result = $this->preview_step( $kind, $page );
		if ( null === $result ) {
			wp_send_json_error( array( 'message' => __( 'The check expired or was started again in another tab. Click "Check what will be exported" again.', 'pricerules-for-woocommerce' ) ), 400 );
			return;
		}
		wp_send_json_success( $result );
	}

	/**
	 * Count from a page on, for a few seconds; the state is kept per user in between.
	 *
	 * @param string $kind "products" or "customers".
	 * @param int    $page Page to start from (1 starts over).
	 * @return array{kind: string, done: bool, next: int, exported: int, skipped: int, lines: string[]}|null
	 */
	public function preview_step( string $kind, int $page ): ?array {
		$dataset = $this->datasets[ $kind ] ?? null;
		if ( null === $dataset ) {
			return null;
		}
		$transient = self::STATE_TRANSIENT . get_current_user_id() . '_' . $kind;
		$page      = max( 1, $page );
		if ( 1 === $page ) {
			$run = new Run();
		} else {
			$state = get_transient( $transient );
			if ( ! is_array( $state ) || (int) ( $state['next'] ?? 0 ) !== $page ) {
				return null;
			}
			$run = Run::from_array( $state['run'] ?? array() );
		}

		$next = $this->exporter->count( $dataset, $run, $page, $this->preview_seconds );
		if ( $next > 0 ) {
			set_transient(
				$transient,
				array(
					'next' => $next,
					'run'  => $run->to_array(),
				),
				HOUR_IN_SECONDS
			);
		} else {
			delete_transient( $transient );
		}

		return array(
			'kind'     => $kind,
			'done'     => 0 === $next,
			'next'     => $next,
			'exported' => $run->exported(),
			'skipped'  => $run->skipped(),
			'lines'    => 0 === $next ? $this->summary( $kind, $run ) : array( $this->progress( $kind, $run ) ),
		);
	}

	/**
	 * The finished count, as plain-text lines.
	 *
	 * @param string $kind Kind.
	 * @param Run    $run  Run.
	 * @return string[]
	 */
	private function summary( string $kind, Run $run ): array {
		$products = 'products' === $kind;
		$lines    = array(
			sprintf(
				$products
					/* translators: 1: rows exported, 2: rows skipped */
					? _n( 'products.csv: %1$s product will be exported, %2$s skipped.', 'products.csv: %1$s products will be exported, %2$s skipped.', $run->exported(), 'pricerules-for-woocommerce' )
					/* translators: 1: rows exported, 2: rows skipped */
					: _n( 'customers.csv: %1$s customer will be exported, %2$s skipped.', 'customers.csv: %1$s customers will be exported, %2$s skipped.', $run->exported(), 'pricerules-for-woocommerce' ),
				self::number( $run->exported() ),
				self::number( $run->skipped() )
			),
		);
		foreach ( $run->skipped_by_reason() as $reason => $count ) {
			$lines[] = '– ' . Skip::label( $reason ) . ': ' . self::number( $count );
		}
		$limit = $products ? self::FREE_PRODUCTS : self::FREE_CUSTOMERS;
		if ( $run->exported() > $limit ) {
			$lines[] = sprintf(
				/* translators: %d: plan limit */
				__( 'That is more than the Free plan\'s %d. On the Free plan the whole file is rejected if it would take you over the limit (rows that update existing records don\'t count).', 'pricerules-for-woocommerce' ),
				$limit
			);
		}
		if ( $run->groups() > 0 ) {
			$lines[] = sprintf(
				/* translators: 1: number of groups, 2: groups allowed on the Free plan */
				_n( '%1$s group in the file. PriceRules creates groups it doesn\'t know; the Free plan allows %2$d.', '%1$s groups in the file. PriceRules creates groups it doesn\'t know; the Free plan allows %2$d.', $run->groups(), 'pricerules-for-woocommerce' ),
				self::number( $run->groups() ),
				self::FREE_GROUPS
			);
		}
		return $lines;
	}

	/**
	 * A progress line.
	 *
	 * @param string $kind Kind.
	 * @param Run    $run  Run.
	 */
	private function progress( string $kind, Run $run ): string {
		return sprintf(
			/* translators: 1: file name, 2: rows checked so far */
			__( 'Checking %1$s… %2$s rows so far.', 'pricerules-for-woocommerce' ),
			self::FILES[ $kind ] ?? $kind,
			self::number( $run->exported() + $run->skipped() )
		);
	}

	/**
	 * A count in the site's number format.
	 *
	 * @param int $value Count.
	 */
	private static function number( int $value ): string {
		return function_exists( 'number_format_i18n' ) ? (string) number_format_i18n( $value ) : number_format( $value );
	}

	/**
	 * The box's script: counts each file in steps, shows the lines as text (never as HTML), then
	 * shows the download buttons. A skipped-rows button is shown only for a file with skipped rows
	 * (hidden attribute and display, since WordPress's .button CSS overrides the attribute).
	 *
	 * @param string   $box   Box element ID.
	 * @param string[] $kinds Kinds, in order.
	 */
	public static function script( string $box, array $kinds ): string {
		return sprintf(
			'(function(){var b=document.getElementById(%1$s),o=document.getElementById(%2$s),d=document.getElementById(%3$s),kinds=%4$s;'
			. 'if(!b||!o||!d||!window.fetch){return;}'
			. 'function show(lines,el){el.textContent="";lines.forEach(function(t){var p=document.createElement("p");p.textContent=t;el.appendChild(p);});}'
			. 'function fail(m){show([m||b.dataset.failed],o);o.style.color="#b32d2e";b.disabled=false;}'
			. 'b.addEventListener("click",function(){b.disabled=true;d.hidden=true;o.style.color="";o.textContent="";var done=[],i=0;'
			. 'function step(page){var f=new FormData();f.append("action",b.dataset.action);f.append("_ajax_nonce",b.dataset.nonce);f.append("kind",kinds[i]);f.append("page",page);'
			. 'fetch(b.dataset.url,{method:"POST",credentials:"same-origin",body:f}).then(function(r){return r.json();}).then(function(j){'
			. 'if(!j||!j.success){fail(j&&j.data&&j.data.message);return;}var r=j.data;'
			. 'if(!r.done){show(done.concat(r.lines),o);step(r.next);return;}'
			. 'done=done.concat(r.lines);var s=d.querySelector("[data-file=\'"+r.kind+"-skipped\']");if(s){s.hidden=r.skipped<1;s.style.display=r.skipped<1?"none":"";}'
			. 'if(++i<kinds.length){show(done,o);step(1);return;}show(done,o);d.hidden=false;b.disabled=false;'
			. '}).catch(function(){fail();});}step(1);});})();',
			wp_json_encode( $box . '-check' ),
			wp_json_encode( $box . '-result' ),
			wp_json_encode( $box . '-downloads' ),
			wp_json_encode( array_values( $kinds ) )
		);
	}
}
