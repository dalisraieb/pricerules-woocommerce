<?php
/**
 * A stand-in for $wpdb: tables in memory, and the few queries uninstall.php runs, evaluated with
 * MySQL's rules (LIKE with "\" as escape character, case-insensitive).
 *
 * @package PriceRules\WooCommerce\Tests
 */

namespace PriceRules\WooCommerce\Tests\Support;

use LogicException;

/**
 * Only what uninstall.php needs. Any other query throws.
 */
class FakeWpdb {

	/**
	 * Table prefix of the current site.
	 *
	 * @var string
	 */
	public string $prefix = 'wp_';

	/**
	 * Options table of the current site.
	 *
	 * @var string
	 */
	public string $options = 'wp_options';

	/**
	 * Options by table: table => [option_name => value].
	 *
	 * @var array<string, array<string, mixed>>
	 */
	public array $option_rows = array();

	/**
	 * Other tables: table => rows (column => value).
	 *
	 * @var array<string, array<int, array<string, mixed>>>
	 */
	public array $tables = array();

	/**
	 * Queries run, after prepare().
	 *
	 * @var string[]
	 */
	public array $queries = array();

	/**
	 * Switch to a site's tables (what switch_to_blog() does to $wpdb).
	 *
	 * @param int $site_id Site ID.
	 */
	public function use_site( int $site_id ): void {
		$this->prefix  = 1 === $site_id ? 'wp_' : 'wp_' . $site_id . '_';
		$this->options = $this->prefix . 'options';
	}

	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	public function prepare( string $query, ...$args ): string {
		$args = isset( $args[0] ) && is_array( $args[0] ) ? $args[0] : $args;
		foreach ( $args as $arg ) {
			$query = preg_replace( '/%s/', str_replace( '\\', '\\\\', "'" . addslashes( (string) $arg ) . "'" ), $query, 1 );
		}
		return $query;
	}

	public function query( string $query ) {
		$this->queries[] = $query;
		if ( ! preg_match( '/^DELETE FROM (\S+) WHERE (.+)$/s', $query, $m ) ) {
			throw new LogicException( 'Unexpected query: ' . $query );
		}
		$table    = $m[1];
		$patterns = array();
		foreach ( preg_split( '/\s+OR\s+/', $m[2] ) as $condition ) {
			if ( ! preg_match( "/^option_name LIKE '((?:[^'\\\\]|\\\\.)*)'$/s", trim( $condition ), $c ) ) {
				throw new LogicException( 'Unexpected condition: ' . $condition );
			}
			$patterns[] = self::like_to_regex( stripslashes( $c[1] ) );
		}
		$deleted = 0;
		foreach ( array_keys( $this->option_rows[ $table ] ?? array() ) as $name ) {
			foreach ( $patterns as $regex ) {
				if ( preg_match( $regex, (string) $name ) ) {
					unset( $this->option_rows[ $table ][ $name ] );
					++$deleted;
					break;
				}
			}
		}
		return $deleted;
	}

	public function get_var( string $query ) {
		$this->queries[] = $query;
		if ( ! preg_match( "/^SHOW TABLES LIKE '((?:[^'\\\\]|\\\\.)*)'$/s", $query, $m ) ) {
			throw new LogicException( 'Unexpected query: ' . $query );
		}
		$regex = self::like_to_regex( stripslashes( $m[1] ) );
		foreach ( array_keys( $this->tables ) as $table ) {
			if ( preg_match( $regex, $table ) ) {
				return $table;
			}
		}
		return null;
	}

	public function delete( string $table, array $where, $format = null ) {
		if ( ! isset( $this->tables[ $table ] ) ) {
			return false;
		}
		$before                 = count( $this->tables[ $table ] );
		$this->tables[ $table ] = array_values(
			array_filter(
				$this->tables[ $table ],
				static function ( array $row ) use ( $where ): bool {
					foreach ( $where as $column => $value ) {
						if ( (string) ( $row[ $column ] ?? '' ) !== (string) $value ) {
							return true;
						}
					}
					return false;
				}
			)
		);
		return $before - count( $this->tables[ $table ] );
	}

	/**
	 * A LIKE pattern (backslash escapes) as a case-insensitive regex.
	 *
	 * @param string $pattern Pattern.
	 */
	private static function like_to_regex( string $pattern ): string {
		$regex = '';
		$len   = strlen( $pattern );
		for ( $i = 0; $i < $len; $i++ ) {
			$char = $pattern[ $i ];
			if ( '\\' === $char && $i + 1 < $len ) {
				$regex .= preg_quote( $pattern[ ++$i ], '/' );
			} elseif ( '%' === $char ) {
				$regex .= '.*';
			} elseif ( '_' === $char ) {
				$regex .= '.';
			} else {
				$regex .= preg_quote( $char, '/' );
			}
		}
		return '/^' . $regex . '$/is';
	}
}
