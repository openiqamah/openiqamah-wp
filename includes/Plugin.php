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
	const RULE = '^\.well-known/iqamah\.json$';
	const RULE_FLUSHED = 'openiqamah_rewrite_flushed';

	/** @var array|null|false The feed for this request; false until it is built. */
	private static $feed = false;

	public static function boot(): void {
		add_action( 'init', array( self::class, 'add_rewrite_rule' ) );
		add_action( 'wp_loaded', array( self::class, 'ensure_rewrite_rule' ) );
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
		add_action( 'rest_api_init', array( Health::class, 'rest' ) );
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
		global $wp_rewrite;
		wp_clear_scheduled_hook( self::CRON );
		self::remove_static_file();
		// The rule that init added in this request goes first: flushing alone would store it again, and the feed's URL
		// would then show the home page instead of answering 404.
		unset( $wp_rewrite->extra_rules_top[ self::RULE ] );
		flush_rewrite_rules( false );
	}

	public static function add_rewrite_rule(): void {
		add_rewrite_rule( self::RULE, 'index.php?' . self::QUERY_VAR . '=feed', 'top' );
	}

	/**
	 * WordPress keeps its rewrite rules until something flushes them, and runs the activation hook on one site only
	 * when a network activates the plugin; an update doesn't run it at all. So where the stored rules lack the feed's,
	 * they are flushed: at most once a day, in case another plugin keeps removing it.
	 */
	public static function ensure_rewrite_rule(): void {
		$rules = get_option( 'rewrite_rules' );
		if ( ! is_array( $rules ) || ! $rules || isset( $rules[ self::RULE ] ) || get_transient( self::RULE_FLUSHED ) ) {
			return; // plain permalinks have no rules: the feed is at ?openiqamah=feed
		}
		set_transient( self::RULE_FLUSHED, 1, DAY_IN_SECONDS );
		flush_rewrite_rules( false );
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
		// Only at the feed's own URLs: elsewhere, a cache that ignores query strings could keep the feed for a page.
		if ( ! in_array( $wp->request, array( '', 'index.php', '.well-known/iqamah.json' ), true ) ) {
			return;
		}
		$method = strtoupper( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET' );
		$feed = self::feed();
		if ( 'OPTIONS' === $method ) {
			// A browser asks first before a page on another website sends If-None-Match.
			self::send(
				204,
				array(
					'Allow'                        => 'GET, HEAD, OPTIONS',
					'Access-Control-Allow-Origin'  => '*',
					'Access-Control-Allow-Methods' => 'GET, HEAD, OPTIONS',
					'Access-Control-Allow-Headers' => 'If-None-Match, If-Modified-Since',
					'Access-Control-Max-Age'       => '86400',
				),
				''
			);
		} elseif ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			self::send( 405, array( 'Allow' => 'GET, HEAD, OPTIONS' ), '' );
		} elseif ( null === $feed ) {
			self::send( 404, array( 'Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store' ), "There is no feed yet: the masjid's name and time zone are not set.\n" );
		}
		$body = Feed::encode( $feed );
		$etag = '"' . substr( hash( 'sha256', $body ), 0, 32 ) . '"';
		$headers = array(
			'Content-Type'                  => 'application/json',
			'Access-Control-Allow-Origin'   => '*',
			'Access-Control-Expose-Headers' => 'ETag',
			'Cache-Control'                 => 'public, max-age=' . (int) self::settings()['max_age'],
			'ETag'                          => $etag,
		);
		$asked = isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_NONE_MATCH'] ) ) : '';
		$tags = array_map(
			function ( $tag ) {
				// Weak or not, and without the "-gzip" or "-br" a web server adds to the ETag of what it compresses.
				return preg_replace( '/-(?:gzip|br)"$/', '"', preg_replace( '/^W\//', '', trim( $tag ) ) );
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
		// Whatever was printed before now is not part of the response: a byte order mark or a blank line in a file of
		// another plugin or the theme, held in an output buffer, would come before the JSON and push its end past the
		// Content-Length. A buffer that can't be removed, such as the one that compresses output, is emptied and kept.
		while ( ob_get_level() > 0 ) {
			$buffer = ob_get_status();
			if ( empty( $buffer['flags'] ) || ! ( $buffer['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) || ! ob_end_clean() ) {
				if ( ! empty( $buffer['flags'] ) && ( $buffer['flags'] & PHP_OUTPUT_HANDLER_CLEANABLE ) ) {
					ob_clean();
				}
				break;
			}
		}
		// What another plugin's session added: with these, caches don't keep the feed.
		foreach ( array( 'Set-Cookie', 'Pragma', 'Expires' ) as $name ) {
			header_remove( $name );
		}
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

	/**
	 * Where the feed file goes: /.well-known/iqamah.json in the folder the website's root is served from. Worked out
	 * from the site's settings and ABSPATH alone, so that it is the same in every request, cron and the command line
	 * included. Null where that folder isn't certain: on multisite, where the sites share one folder, and when
	 * WordPress isn't at the root of its website.
	 */
	public static function static_path(): ?string {
		if ( is_multisite() || '/' !== ( wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ?? '/' ) ) {
			return null;
		}
		$root = trailingslashit( wp_normalize_path( ABSPATH ) );
		// WordPress in a folder of the website, such as https://example.org/wp/: the website's root is the folder above.
		$folder = trailingslashit( (string) ( wp_parse_url( site_url( '/' ), PHP_URL_PATH ) ?? '/' ) );
		if ( '/' !== $folder ) {
			if ( substr( $root, -strlen( $folder ) ) !== $folder ) {
				return null;
			}
			$root = substr( $root, 0, strlen( $root ) - strlen( $folder ) + 1 );
		}
		return '/' === $root ? null : $root . '.well-known/iqamah.json';
	}

	/**
	 * Writes the feed file, when the settings ask for it, or removes it when they don't. Never touches a file this
	 * plugin didn't write. Returns a message when it can't do what the settings ask.
	 */
	public static function refresh_static_file(): ?string {
		$feed = self::settings()['static_file'] ? self::feed() : null;
		$path = null === $feed ? null : self::static_path();
		if ( null === $path ) {
			self::remove_static_file();
			if ( null === $feed ) {
				return null;
			}
			return is_multisite()
				? __( 'On multisite, the sites share one folder, so the plugin does not write the feed file.', 'openiqamah' )
				: __( 'The plugin cannot tell which folder the website is served from, so it does not write /.well-known/iqamah.json.', 'openiqamah' );
		}
		return self::locked(
			function () use ( $path, $feed ) {
				return self::write_static_file( $path, Feed::encode( $feed ) );
			}
		);
	}

	private static function write_static_file( string $path, string $body ): ?string {
		$written = get_option( self::STATIC_FILE );
		if ( is_array( $written ) && ( $written['path'] ?? null ) !== $path ) {
			// The website moved: the file written before is not the feed any more. A file at the new place with the
			// very content this plugin last wrote is that file, moved with the website's other files: still its own.
			$moved = array(
				'path' => $path,
				'hash' => $written['hash'] ?? null,
			);
			self::remove_static_file();
			$written = false;
			if ( self::ours( $moved, $path ) ) {
				$written = $moved;
				update_option( self::STATIC_FILE, $written, false );
			}
		}
		if ( file_exists( $path ) || is_link( $path ) ) {
			if ( ! self::ours( $written, $path ) ) {
				return __( 'There is already a file at /.well-known/iqamah.json that this plugin did not write, or that changed since it did. Remove it, or replace it from the settings page, to let the plugin write the feed there.', 'openiqamah' );
			}
			if ( hash_equals( $written['hash'], hash( 'sha256', $body ) ) ) {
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

	/**
	 * Runs $write holding a lock on the file, so that two requests (cron and a settings page, say) can't interleave
	 * their checks and writes, and leave a file the plugin no longer knows as its own.
	 */
	private static function locked( callable $write ): ?string {
		$file = self::lock_file();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$lock = null === $file ? false : fopen( $file, 'c' );
		if ( false === $lock ) {
			return $write(); // a host with no writable uploads folder: writing unlocked is still better than not at all
		}
		try {
			// Never waits long: whoever holds the lock is writing the same feed, and the next hour writes it again.
			for ( $tries = 0; ! flock( $lock, LOCK_EX | LOCK_NB ); $tries++ ) {
				if ( $tries >= 20 ) {
					return __( 'Another request is writing the feed file just now. Load this page again to see how it went.', 'openiqamah' );
				}
				usleep( 100000 );
			}
			return $write();
		} finally {
			flock( $lock, LOCK_UN );
			fclose( $lock ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
	}

	/**
	 * The lock file: in the site's own uploads folder, not in a temporary folder that other accounts of a shared
	 * server can write to. Null when there is no such folder to write in.
	 */
	public static function lock_file(): ?string {
		$uploads = wp_upload_dir( null, false );
		$folder = is_string( $uploads['basedir'] ?? null ) ? $uploads['basedir'] : '';
		if ( '' === $folder || ! wp_mkdir_p( $folder ) || ! wp_is_writable( $folder ) ) {
			return null;
		}
		return trailingslashit( $folder ) . 'openiqamah.lock';
	}

	/** Whether a file that this plugin can't tell is its own is where the feed file goes. */
	public static function static_file_in_the_way(): bool {
		$path = self::static_path();
		return null !== $path && ( file_exists( $path ) || is_link( $path ) ) && ! self::ours( get_option( self::STATIC_FILE ), $path );
	}

	/**
	 * Takes the file at /.well-known/iqamah.json as this plugin's own, and writes the feed there: only when an
	 * administrator asks for it. After a database is restored from a backup, say, the plugin can no longer tell that it
	 * wrote the file. A link is never taken. Returns a message when the feed file can't be written.
	 */
	public static function replace_static_file(): ?string {
		$path = self::static_path();
		if ( null !== $path && self::settings()['static_file'] ) {
			self::locked(
				function () use ( $path ) {
					if ( is_file( $path ) && ! is_link( $path ) ) {
						update_option(
							self::STATIC_FILE,
							array(
								'path' => $path,
								'hash' => (string) hash_file( 'sha256', $path ),
							),
							false
						);
					}
					return null;
				}
			);
		}
		return self::refresh_static_file();
	}

	/** Removes the feed file, if this plugin wrote it and nobody changed it since. */
	public static function remove_static_file(): void {
		$written = get_option( self::STATIC_FILE );
		if ( is_array( $written ) && is_string( $written['path'] ?? null ) && self::ours( $written, $written['path'] ) ) {
			wp_delete_file( $written['path'] );
		}
		delete_option( self::STATIC_FILE );
	}

	/** Whether the file at $path is the feed file this plugin wrote, unchanged since. */
	private static function ours( $written, string $path ): bool {
		return is_array( $written ) && ( $written['path'] ?? null ) === $path && is_string( $written['hash'] ?? null )
			&& 'iqamah.json' === basename( $path ) && '.well-known' === basename( dirname( $path ) )
			&& is_file( $path ) && ! is_link( $path ) && hash_equals( $written['hash'], (string) hash_file( 'sha256', $path ) );
	}
}
