<?php
/**
 * Checks the feed the way an app would get it: fetches the website's /.well-known/iqamah.json and checks how it is
 * served (SPEC 2.3). Shown on the settings page and in Site Health.
 *
 * @package OpenIqamah
 */

namespace OpenIqamah;

defined( 'ABSPATH' ) || exit;

final class Health {

	/**
	 * Each check: [passed (true, false, or null when it couldn't be checked), what it checks, what was found].
	 *
	 * @return array<int, array{0: ?bool, 1: string, 2: string}>
	 */
	public static function check(): array {
		$feed = Plugin::feed();
		if ( null === $feed ) {
			return array( array( false, __( 'Settings', 'openiqamah' ), __( "There is no feed until the masjid's name and time zone are set.", 'openiqamah' ) ) );
		}
		$results = array();
		$https = null !== Plugin::website();
		$results[] = array(
			$https,
			__( 'HTTPS, at the root of the website', 'openiqamah' ),
			/* translators: %s: the address of this site. */
			$https ? Plugin::website() : sprintf( __( 'Apps only read feeds from https:// websites, at /.well-known/ on the website itself. This site is at %s', 'openiqamah' ), home_url( '/' ) ),
		);
		// With the feed file on, the web server may answer from it: it is brought up to date first, and what stops the
		// plugin from writing it is part of the report.
		if ( Plugin::settings()['static_file'] ) {
			$problem = Plugin::refresh_static_file();
			if ( null !== $problem ) {
				$results[] = array( false, __( 'Feed file', 'openiqamah' ), $problem );
			}
		}
		$url = Plugin::urls()['well-known'];
		// The site's own URL; "safe" refuses redirects to private addresses.
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'     => 10,
				'redirection' => 3,
				'headers'     => array( 'Accept' => 'application/json' ),
				'user-agent'  => 'openiqamah-wordpress/' . Plugin::VERSION,
			)
		);
		if ( is_wp_error( $response ) ) {
			/* translators: %s: why the request failed. */
			$results[] = array( null, $url, sprintf( __( 'This site could not fetch its own feed: %s', 'openiqamah' ), $response->get_error_message() ) );
			return $results;
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$type = strtolower( trim( explode( ';', self::header( $response, 'content-type' ) )[0] ) );
		$body = (string) wp_remote_retrieve_body( $response );
		$served = json_decode( $body, true );
		// The first date served is the feed's, or the day before: just after midnight, a cache or the feed file, which
		// is written every hour, still starts at yesterday.
		$first = is_array( $served ) && is_string( $served['days'][0]['date'] ?? null ) ? Times::day_number( $served['days'][0]['date'] ) : null;
		$behind = null === $first ? null : Times::day_number( $feed['days'][0]['date'] ) - $first;
		$ours = is_array( $served ) && ( $served['masjid']['name'] ?? null ) === $feed['masjid']['name'] && ( 0 === $behind || 1 === $behind );
		if ( 200 !== $status ) {
			/* translators: %d: an HTTP status code, such as 404. */
			$found = sprintf( __( 'It answers %d, not 200.', 'openiqamah' ), $status );
		} else {
			$found = $ours ? __( "It serves this plugin's feed.", 'openiqamah' ) : __( "It doesn't serve this plugin's current feed: another file may be in the way.", 'openiqamah' );
		}
		$results[] = array( 200 === $status && $ours, $url, $found );
		if ( 200 !== $status ) {
			return $results;
		}
		$results[] = array( 'application/json' === $type, 'Content-Type', $type ? $type : __( 'none', 'openiqamah' ) );
		$cors = self::header( $response, 'access-control-allow-origin' );
		$results[] = array( '*' === $cors, 'Access-Control-Allow-Origin', '' !== $cors ? $cors : __( 'none: websites and screens cannot read the feed from a browser', 'openiqamah' ) );
		$cache = self::header( $response, 'cache-control' );
		$age = preg_match( '/(?:^|,)\s*max-age=([0-9]+)/i', $cache, $m ) ? (int) $m[1] : null;
		$validator = self::header( $response, 'etag' ) . self::header( $response, 'last-modified' );
		if ( '' === $cache ) {
			$found = '' === $validator ? __( 'none, and no ETag or Last-Modified', 'openiqamah' ) : __( 'none', 'openiqamah' );
		} elseif ( '' === $validator ) {
			/* translators: %s: the value of the Cache-Control header. */
			$found = sprintf( __( '%s, and no ETag or Last-Modified', 'openiqamah' ), $cache );
		} else {
			$found = $cache;
		}
		$results[] = array( null !== $age && $age >= 300 && $age <= 86400 && '' !== $validator, 'Cache-Control', $found );
		return $results;
	}

	/** A header of a response, as one line: a header sent twice comes as an array, and is joined as HTTP joins them. */
	private static function header( $response, string $name ): string {
		$value = wp_remote_retrieve_header( $response, $name );
		return is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;
	}

	/** Whether every check passed. */
	public static function passed( array $results ): bool {
		return ! in_array( false, array_column( $results, 0 ), true ) && ! in_array( null, array_column( $results, 0 ), true );
	}

	/**
	 * An asynchronous test: the check fetches the site's own feed, which can take up to 10 seconds, so the Site Health
	 * page asks for it over REST after it has loaded, rather than waiting for it. Its weekly check calls it directly.
	 */
	public static function register( array $tests ): array {
		$tests['async']['openiqamah'] = array(
			'label'             => __( 'Open Iqamah feed', 'openiqamah' ),
			'test'              => rest_url( 'openiqamah/v1/site-health' ),
			'has_rest'          => true,
			'async_direct_test' => array( self::class, 'site_health' ),
		);
		return $tests;
	}

	public static function rest(): void {
		register_rest_route(
			'openiqamah/v1',
			'/site-health',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'site_health' ),
				'permission_callback' => function () {
					return current_user_can( 'view_site_health_checks' );
				},
			)
		);
	}

	public static function site_health(): array {
		$results = self::check();
		$passed = self::passed( $results );
		$list = '';
		foreach ( $results as list( $ok, $what, $found ) ) {
			$list .= sprintf( '<li>%s <strong>%s</strong>: %s</li>', true === $ok ? '✓' : '✗', esc_html( $what ), esc_html( $found ) );
		}
		return array(
			'label'       => $passed ? __( 'Apps can read your iqamah times', 'openiqamah' ) : __( 'Apps may not be able to read your iqamah times', 'openiqamah' ),
			'status'      => $passed ? 'good' : 'recommended',
			'badge'       => array(
				'label' => 'Open Iqamah',
				'color' => $passed ? 'blue' : 'orange',
			),
			'description' => '<ul>' . $list . '</ul>',
			'actions'     => sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'options-general.php?page=openiqamah' ) ), esc_html__( 'Open Iqamah settings', 'openiqamah' ) ),
			'test'        => 'openiqamah',
		);
	}
}
