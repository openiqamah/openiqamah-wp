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
			$https ? Plugin::website() : __( 'Apps only read feeds from https:// websites, at /.well-known/ on the website itself. This site is at ', 'openiqamah' ) . home_url( '/' ),
		);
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
			$results[] = array( null, $url, __( 'This site could not fetch its own feed: ', 'openiqamah' ) . $response->get_error_message() );
			return $results;
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$type = strtolower( trim( explode( ';', (string) wp_remote_retrieve_header( $response, 'content-type' ) )[0] ) );
		$body = (string) wp_remote_retrieve_body( $response );
		$served = json_decode( $body, true );
		$ours = is_array( $served ) && ( $served['masjid']['name'] ?? null ) === $feed['masjid']['name']
			&& ( $served['days'][0]['date'] ?? null ) === $feed['days'][0]['date'];
		$results[] = array(
			200 === $status && $ours,
			$url,
			200 !== $status ? sprintf( __( 'It answers %d, not 200.', 'openiqamah' ), $status )
				: ( $ours ? __( "It serves this plugin's feed.", 'openiqamah' ) : __( "It doesn't serve this plugin's current feed: another file may be in the way.", 'openiqamah' ) ),
		);
		if ( 200 !== $status ) {
			return $results;
		}
		$results[] = array( 'application/json' === $type, 'Content-Type', $type ? $type : __( 'none', 'openiqamah' ) );
		$cors = (string) wp_remote_retrieve_header( $response, 'access-control-allow-origin' );
		$results[] = array( '*' === $cors, 'Access-Control-Allow-Origin', '' !== $cors ? $cors : __( 'none: websites and screens cannot read the feed from a browser', 'openiqamah' ) );
		$cache = (string) wp_remote_retrieve_header( $response, 'cache-control' );
		$age = preg_match( '/(?:^|,)\s*max-age=([0-9]+)/i', $cache, $m ) ? (int) $m[1] : null;
		$validator = (string) wp_remote_retrieve_header( $response, 'etag' ) . (string) wp_remote_retrieve_header( $response, 'last-modified' );
		$results[] = array(
			null !== $age && $age >= 300 && $age <= 86400 && '' !== $validator,
			'Cache-Control',
			( '' !== $cache ? $cache : __( 'none', 'openiqamah' ) ) . ( '' === $validator ? __( ', and no ETag or Last-Modified', 'openiqamah' ) : '' ),
		);
		return $results;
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
