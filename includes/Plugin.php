<?php
/**
 * Serves the feed (SPEC 2): at /.well-known/iqamah.json, and at /?openiqamah=feed, which the home page links to for
 * servers that keep /.well-known/ from WordPress. Optionally also writes it as a file, for servers that serve
 * /.well-known/ from disk only.
 *
 * @package OpenIqamah
 */

namespace OpenIqamah;

use DateTimeImmutable;
use WP;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	const VERSION = '0.2.0-dev';
	const QUERY_VAR = 'openiqamah';
	const IMPORTED = 'openiqamah_imported';
	const STATIC_FILE = 'openiqamah_static_file';
	const CRON = 'openiqamah_refresh';

	/** @var array|null|false The feed for this request; false until it is built. */
	private static $feed = false;

	public static function boot(): void {
		add_action( 'init', array( self::class, 'add_rewrite_rule' ) );
		add_filter( 'query_vars', array( self::class, 'query_vars' ) );
		add_action( 'parse_request', array( self::class, 'serve' ), 0 );
		add_action( 'wp_head', array( self::class, 'home_link' ), 1 );
		add_action( self::CRON, array( self::class, 'refresh_static_file' ) );
		add_action( 'update_option_' . Settings::OPTION, array( self::class, 'changed' ) );
		add_action( 'add_option_' . Settings::OPTION, array( self::class, 'changed' ) );
		add_action( 'update_option_' . self::IMPORTED, array( self::class, 'changed' ) );
		add_action( 'add_option_' . self::IMPORTED, array( self::class, 'changed' ) );
		add_action( 'delete_option_' . self::IMPORTED, array( self::class, 'changed' ) );
		add_filter( 'site_status_tests', array( Health::class, 'register' ) );
		if ( is_admin() ) {
			Admin::boot();
		}
		Display::boot();
	}

	public static function activate(): void {
		self::add_rewrite_rule();
		flush_rewrite_rules( false );
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time(), 'hourly', self::CRON );
		}
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::CRON );
		self::remove_static_file();
		flush_rewrite_rules( false );
	}

	public static function add_rewrite_rule(): void {
		add_rewrite_rule( '^\.well-known/iqamah\.json$', 'index.php?' . self::QUERY_VAR . '=feed', 'top' );
	}

	public static function query_vars( array $vars ): array {
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	public static function settings(): array {
		$stored = get_option( Settings::OPTION );
		return array_merge( Settings::defaults(), is_array( $stored ) ? $stored : array() );
	}

	public static function imported(): array {
		$stored = get_option( self::IMPORTED );
		return is_array( $stored ) && isset( $stored['days'] ) && is_array( $stored['days'] ) ? $stored : array( 'days' => array(), 'modified' => 0 );
	}

	/**
	 * The masjid's website, when WordPress is at the root of an https:// host: the website a feed found there speaks
	 * for (SPEC 4.4). Null otherwise.
	 */
	public static function website(): ?string {
		$home = wp_parse_url( home_url( '/' ) );
		if ( 'https' !== ( $home['scheme'] ?? '' ) || empty( $home['host'] ) || '/' !== ( $home['path'] ?? '/' ) ) {
			return null;
		}
		return 'https://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
	}

	/** The URLs the feed is served at. */
	public static function urls(): array {
		return array(
			'well-known' => home_url( '/.well-known/iqamah.json' ),
			'query'      => add_query_arg( self::QUERY_VAR, 'feed', home_url( '/' ) ),
		);
	}

	/** The feed, or null when the settings don't make one yet. */
	public static function feed(): ?array {
		if ( false === self::$feed ) {
			self::$feed = Feed::build( self::settings(), self::imported(), new DateTimeImmutable( 'now' ), self::website() );
		}
		return self::$feed;
	}

	/** Answers a request for the feed, before WordPress does anything else with it. */
	public static function serve( WP $wp ): void {
		if ( 'feed' !== ( $wp->query_vars[ self::QUERY_VAR ] ?? null ) ) {
			return;
		}
		$method = strtoupper( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET' );
		$feed = self::feed();
		if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			self::send( 405, array( 'Allow' => 'GET, HEAD' ), '' );
		} elseif ( null === $feed ) {
			self::send( 404, array( 'Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store' ), "There is no feed yet: the masjid's name and time zone are not set.\n" );
		}
		$body = Feed::encode( $feed );
		$etag = '"' . substr( hash( 'sha256', $body ), 0, 32 ) . '"';
		$headers = array(
			'Content-Type'                => 'application/json',
			'Access-Control-Allow-Origin' => '*',
			'Cache-Control'               => 'public, max-age=' . (int) self::settings()['max_age'],
			'ETag'                        => $etag,
		);
		$asked = isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_NONE_MATCH'] ) ) : '';
		$tags = array_map(
			function ( $tag ) {
				return preg_replace( '/^W\//', '', trim( $tag ) );
			},
			explode( ',', $asked )
		);
		if ( in_array( $etag, $tags, true ) || '*' === trim( $asked ) ) {
			self::send( 304, $headers, '' );
		}
		self::send( 200, $headers + array( 'Content-Length' => (string) strlen( $body ) ), 'HEAD' === $method ? '' : $body );
	}

	/**
	 * Sends a response and ends the request.
	 *
	 * @param int                   $status  The status code.
	 * @param array<string, string> $headers The headers.
	 * @param string                $body    The body, sent as it is.
	 */
	private static function send( int $status, array $headers, string $body ): void {
		status_header( $status );
		header( 'X-Content-Type-Options: nosniff' );
		foreach ( $headers as $name => $value ) {
			header( "$name: $value" );
		}
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON or plain text, not HTML.
		exit;
	}

	/** The home page links to the feed (SPEC 2.2), so that apps find it even where /.well-known/ doesn't reach WordPress. */
	public static function home_link(): void {
		if ( ! is_front_page() || ! self::settings()['home_link'] || null === self::website() || null === self::feed() ) {
			return;
		}
		printf( '<link rel="iqamah" href="%s">' . "\n", esc_url( self::urls()['query'] ) );
	}

	/** After the settings or imported times change. */
	public static function changed(): void {
		self::$feed = false;
		self::refresh_static_file();
	}

	/** Where the feed file goes: the folder of the website's root, when WordPress is at the root of its host. */
	public static function static_path(): ?string {
		if ( '/' !== ( wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ?? '/' ) ) {
			return null;
		}
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		return trailingslashit( get_home_path() ) . '.well-known/iqamah.json';
	}

	/**
	 * Writes the feed file, when the settings ask for it, or removes it when they don't. Never touches a file this
	 * plugin didn't write. Returns a message when it can't do what the settings ask.
	 */
	public static function refresh_static_file(): ?string {
		$feed = self::settings()['static_file'] ? self::feed() : null;
		if ( null === $feed ) {
			self::remove_static_file();
			return null;
		}
		$path = self::static_path();
		if ( null === $path ) {
			return __( 'WordPress is not at the root of its website, so it cannot write /.well-known/iqamah.json.', 'openiqamah' );
		}
		$body = Feed::encode( $feed );
		$written = get_option( self::STATIC_FILE );
		if ( file_exists( $path ) ) {
			$current = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( ! self::ours( $written, $path ) ) {
				return __( 'There is already a file at /.well-known/iqamah.json that this plugin did not write. Remove it to let the plugin write the feed there.', 'openiqamah' );
			}
			if ( $current === $body ) {
				return null;
			}
		}
		$folder = dirname( $path );
		if ( ! is_dir( $folder ) && ! wp_mkdir_p( $folder ) ) {
			return __( 'The folder /.well-known/ could not be made.', 'openiqamah' );
		}
		$temporary = $folder . '/.iqamah.json.' . wp_generate_password( 12, false );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === file_put_contents( $temporary, $body ) || ! rename( $temporary, $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			wp_delete_file( $temporary );
			return __( 'The file /.well-known/iqamah.json could not be written.', 'openiqamah' );
		}
		chmod( $path, 0644 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		update_option(
			self::STATIC_FILE,
			array(
				'path' => $path,
				'hash' => hash( 'sha256', $body ),
			),
			false
		);
		return null;
	}

	/** Removes the feed file, if this plugin wrote it and nobody changed it since. */
	public static function remove_static_file(): void {
		$written = get_option( self::STATIC_FILE );
		if ( is_array( $written ) && is_string( $written['path'] ?? null ) && self::ours( $written, $written['path'] ) ) {
			wp_delete_file( $written['path'] );
		}
		delete_option( self::STATIC_FILE );
	}

	/** Whether the file at $path is the one this plugin wrote, unchanged since. */
	private static function ours( $written, string $path ): bool {
		return is_array( $written ) && ( $written['path'] ?? null ) === $path && is_string( $written['hash'] ?? null )
			&& is_file( $path ) && hash_equals( $written['hash'], (string) hash_file( 'sha256', $path ) );
	}
}
