<?php
/**
 * The settings page, under Settings → Open Iqamah: the masjid, its schedules and exceptions, Jumu'ah, special
 * prayers and publishing; a CSV import; and a check of the feed as apps get it.
 *
 * @package OpenIqamah
 */

namespace OpenIqamah;

use DateTimeImmutable;
use DateTimeZone;

defined( 'ABSPATH' ) || exit;

final class Admin {

	const PAGE = 'openiqamah';
	const NOTICE = 'openiqamah_notice_';
	const MAX_UPLOAD = 1048576;
	const EMPTY_ROWS = 2;

	/** The last field of the settings form. A server that reads only so many fields of a form drops the last ones. */
	const COMPLETE = 'openiqamah_complete';

	/** @var string[] Messages already given: WordPress can sanitize an option twice in one save. */
	private static $reported = array();

	public static function boot(): void {
		add_action( 'admin_init', array( self::class, 'register' ) );
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_openiqamah_import', array( self::class, 'import' ) );
		add_action( 'admin_post_openiqamah_forget_import', array( self::class, 'forget_import' ) );
		add_action( 'admin_post_openiqamah_replace_file', array( self::class, 'replace_file' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( OPENIQAMAH_FILE ), array( self::class, 'action_links' ) );
	}

	public static function register(): void {
		register_setting(
			self::PAGE,
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( self::class, 'sanitize' ),
				'default'           => Settings::defaults(),
				'show_in_rest'      => false,
			)
		);
	}

	public static function menu(): void {
		add_options_page( __( 'Open Iqamah', 'openiqamah' ), __( 'Open Iqamah', 'openiqamah' ), 'manage_options', self::PAGE, array( self::class, 'page' ) );
	}

	public static function action_links( array $links ): array {
		array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( self::url() ), esc_html__( 'Settings', 'openiqamah' ) ) );
		return $links;
	}

	/** The settings form's sanitize callback. options.php has checked the nonce and the capability. */
	public static function sanitize( $input ): array {
		$old = Plugin::settings();
		// PHP reads at most max_input_vars fields of a form (1000 unless the host changed it) and drops the rest. The
		// publishing fields are the last ones: read as missing, they would turn the feed file and the home page link
		// off. So when the form's last field didn't arrive, nothing of it is saved.
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- options.php has checked the nonce.
		$from_form = isset( $_POST['option_page'] ) && self::PAGE === sanitize_key( wp_unslash( $_POST['option_page'] ) );
		$complete = isset( $_POST[ self::COMPLETE ] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( $from_form && ! $complete ) {
			/* translators: %d: how many fields of a form this server reads. */
			$error = sprintf( __( 'Nothing was saved: the form has more fields than this server reads (%d, PHP\'s max_input_vars). Remove rows you no longer need and save again, or ask your host to raise max_input_vars.', 'openiqamah' ), (int) ini_get( 'max_input_vars' ) );
			if ( ! in_array( $error, self::$reported, true ) ) {
				self::$reported[] = $error;
				add_settings_error( Settings::OPTION, 'openiqamah-incomplete', esc_html( $error ) );
			}
			return $old;
		}
		$zone = is_array( $input ) && is_string( $input['timezone'] ?? null ) && Settings::is_timezone( trim( $input['timezone'] ) ) ? trim( $input['timezone'] ) : null;
		list( $settings, $errors ) = Settings::sanitize( $input, self::today( $zone ) );
		if ( is_multisite() ) {
			$settings['static_file'] = false; // the sites share one folder: one site's file would be every site's feed
		}
		$settings['modified'] = Settings::content( $settings ) === Settings::content( $old ) ? (int) $old['modified'] : time();
		foreach ( $errors as $error ) {
			if ( ! in_array( $error, self::$reported, true ) ) {
				self::$reported[] = $error;
				add_settings_error( Settings::OPTION, 'openiqamah-' . count( self::$reported ), esc_html( $error ) );
			}
		}
		return $settings;
	}

	/** Imports a SalahAPI CSV file, sent from the settings page. */
	public static function import(): void {
		self::allowed( 'openiqamah_import' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- an uploaded file, checked below and read as data only.
		$file = $_FILES['csv'] ?? null;
		$format = isset( $_POST['format'] ) ? sanitize_text_field( wp_unslash( $_POST['format'] ) ) : '';
		if ( ! is_array( $file ) || UPLOAD_ERR_OK !== ( $file['error'] ?? null ) || ! is_string( $file['tmp_name'] ?? null )
			|| ! is_uploaded_file( $file['tmp_name'] ) ) {
			self::finish( 'error', array( __( 'Choose a CSV file to import.', 'openiqamah' ) ) );
		}
		if ( filesize( $file['tmp_name'] ) > self::MAX_UPLOAD ) {
			self::finish( 'error', array( __( 'The file is larger than 1 MiB.', 'openiqamah' ) ) );
		}
		if ( ! in_array( $format, Csv::FORMATS, true ) ) {
			self::finish( 'error', array( __( 'Choose how the file writes dates.', 'openiqamah' ) ) );
		}
		$text = (string) file_get_contents( $file['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		// From yesterday: the feed keeps yesterday while one of its times written from 24:00 is still to come.
		$result = Csv::import( $text, $format, Times::add_days( self::today( self::zone() ), -1 ) );
		if ( ! $result['days'] ) {
			self::finish( 'error', array_merge( array( __( 'Nothing was imported.', 'openiqamah' ) ), $result['problems'] ) );
		}
		update_option(
			Plugin::IMPORTED,
			array(
				'days'     => $result['days'],
				'modified' => time(),
			),
			false
		);
		$dates = array_keys( $result['days'] );
		/* translators: 1: how many dates, 2: the first date, 3: the last date. */
		$message = sprintf( __( 'Imported %1$d dates, from %2$s to %3$s. On those dates they replace the schedule.', 'openiqamah' ), count( $dates ), reset( $dates ), end( $dates ) );
		self::finish( $result['problems'] ? 'warning' : 'success', array_merge( array( $message ), $result['problems'] ) );
	}

	/** Forgets the imported times, so that the schedule applies on every date again. */
	public static function forget_import(): void {
		self::allowed( 'openiqamah_forget_import' );
		// Emptied and not deleted, to keep when: the feed changes now, and its updatedAt must not go back.
		update_option(
			Plugin::IMPORTED,
			array(
				'days'     => array(),
				'modified' => time(),
			),
			false
		);
		self::finish( 'success', array( __( 'The imported times are gone: the schedule applies on every date.', 'openiqamah' ) ) );
	}

	/** Writes the feed over the file at /.well-known/iqamah.json that the plugin can't tell is its own. */
	public static function replace_file(): void {
		self::allowed( 'openiqamah_replace_file' );
		$problem = Plugin::replace_static_file();
		if ( null !== $problem ) {
			self::finish( 'error', array( $problem ) );
		}
		self::finish( 'success', array( __( 'The file /.well-known/iqamah.json now holds the feed.', 'openiqamah' ) ) );
	}

	/** The settings page. */
	public static function page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s = Plugin::settings();
		// A schedule that has started is shown as the first one, as the feed uses it and as saving stores it. Shown
		// after the one it replaced, a change made to that one would be dropped by the save.
		$s['schedules'] = Settings::in_force( $s['schedules'], self::today( self::zone() ) );
		$feed = Plugin::feed();
		echo '<div class="wrap openiqamah-settings"><h1>' . esc_html__( 'Open Iqamah', 'openiqamah' ) . '</h1>';
		self::notice();
		self::status( $s, $feed );

		echo '<form method="post" action="options.php">';
		settings_fields( self::PAGE );
		self::masjid( $s );
		self::schedules( $s );
		self::exceptions( $s );
		self::jumuah( $s );
		self::special( $s );
		self::publishing( $s );
		echo '<input type="hidden" name="' . esc_attr( self::COMPLETE ) . '" value="1">'; // the last field: see sanitize()
		submit_button();
		echo '</form>';

		self::import_form();
		if ( null !== $feed ) {
			printf(
				'<h2>%s</h2><details><summary>%s</summary><pre style="max-height:30em;overflow:auto">%s</pre></details>',
				esc_html__( 'The feed', 'openiqamah' ),
				esc_html__( 'Show the feed apps get', 'openiqamah' ),
				esc_html( Feed::encode( $feed ) )
			);
		}
		echo '</div>';
	}

	private static function allowed( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'openiqamah' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/** Goes back to the settings page, with messages for the person who asked. */
	private static function finish( string $type, array $messages ): void {
		set_transient(
			self::NOTICE . get_current_user_id(),
			array(
				'type'     => $type,
				'messages' => $messages,
			),
			300
		);
		wp_safe_redirect( self::url() );
		exit;
	}

	private static function notice(): void {
		$key = self::NOTICE . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) ) {
			return;
		}
		delete_transient( $key );
		$type = in_array( $notice['type'] ?? '', array( 'error', 'warning', 'success' ), true ) ? $notice['type'] : 'info';
		echo '<div class="notice notice-' . esc_attr( $type ) . '">';
		foreach ( (array) ( $notice['messages'] ?? array() ) as $message ) {
			echo '<p>' . esc_html( (string) $message ) . '</p>';
		}
		echo '</div>';
	}

	private static function url( array $args = array() ): string {
		return add_query_arg( $args + array( 'page' => self::PAGE ), admin_url( 'options-general.php' ) );
	}

	/** The masjid's time zone, when it is set. */
	private static function zone(): ?string {
		$zone = Plugin::settings()['timezone'];
		return Settings::is_timezone( $zone ) ? $zone : null;
	}

	/** Today in the masjid's time zone, or the site's when the masjid has none yet. */
	private static function today( ?string $zone ): string {
		return ( new DateTimeImmutable( 'now', null !== $zone ? new DateTimeZone( $zone ) : wp_timezone() ) )->format( 'Y-m-d' );
	}

	/**
	 * A Maghrib or Isha time after midnight as the person wrote it, 00:30 rather than the feed's 24:30, when reading
	 * that back gives 24:30 again (Times::read). A time that would be asked about when read back stays as the feed
	 * has it: Maghrib at 28:45 is not shown as 04:45, which reads as a 16:45 without its pm.
	 */
	private static function wall_clock( string $cell, string $prayer ): string {
		$minutes = Times::minutes( $cell );
		if ( null === $minutes || $minutes < 1440 ) {
			return $cell;
		}
		$shown = Times::time_of( $minutes - 1440 );
		return Times::read( $shown, $prayer ) === $minutes && null === Times::meant( $shown, $minutes, $prayer ) ? $shown : $cell;
	}

	/** A number as text with a decimal point, whatever the locale: PHP 7.4 writes a float the way the locale does. */
	private static function number( $value ): string {
		return is_float( $value ) ? rtrim( rtrim( number_format( $value, 6, '.', '' ), '0' ), '.' ) : (string) $value;
	}

	/** The name of a settings field: openiqamah_settings[a][b]. */
	private static function name( array $path ): string {
		return Settings::OPTION . '[' . implode( '][', $path ) . ']';
	}

	private static function input( array $path, $value, array $attributes = array() ): string {
		$html = sprintf( '<input name="%s" value="%s"', esc_attr( self::name( $path ) ), esc_attr( self::number( $value ) ) );
		foreach ( $attributes + array( 'type' => 'text' ) as $attribute => $v ) {
			$html .= sprintf( ' %s="%s"', esc_attr( $attribute ), esc_attr( (string) $v ) );
		}
		return $html . '>';
	}

	private static function checkbox( array $path, bool $checked, string $label ): string {
		return sprintf(
			'<label><input type="checkbox" name="%s" value="1"%s> %s</label>',
			esc_attr( self::name( $path ) ),
			checked( $checked, true, false ),
			esc_html( $label )
		);
	}

	private static function status( array $s, ?array $feed ): void {
		if ( null === $feed ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( "Apps get your iqamah times once the masjid's name and time zone are set below.", 'openiqamah' ) . '</p></div>';
			return;
		}
		$links = array();
		foreach ( Plugin::urls() as $url ) {
			$links[] = '<a href="' . esc_url( $url ) . '"><code>' . esc_html( $url ) . '</code></a>';
		}
		/* translators: 1 and 2: the two addresses of the feed, as links. */
		echo '<p>' . sprintf( esc_html__( 'Your feed is at %1$s and %2$s.', 'openiqamah' ), $links[0], $links[1] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the links are built from escaped parts.
		/* translators: %s: the feed's format version, such as 0.2. */
		echo ' ' . esc_html( sprintf( __( 'It is in Open Iqamah format %s.', 'openiqamah' ), $feed['openiqamah'] ) ) . '</p>';

		// Before the check: with the feed file on, the web server may answer from the file, which must be today's.
		$problem = $s['static_file'] ? Plugin::refresh_static_file() : null;
		$check = isset( $_GET['check'], $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ), 'openiqamah_check' );
		if ( $check ) {
			$results = Health::check();
			echo '<div class="notice notice-' . ( Health::passed( $results ) ? 'success' : 'warning' ) . ' inline"><ul>';
			foreach ( $results as list( $ok, $what, $found ) ) {
				printf( '<li>%s <strong>%s</strong>: %s</li>', true === $ok ? '✓' : ( false === $ok ? '✗' : '?' ), esc_html( $what ), esc_html( $found ) );
			}
			echo '</ul></div>';
		}
		printf(
			'<p><a class="button" href="%s">%s</a> %s</p>',
			esc_url( wp_nonce_url( self::url( array( 'check' => '1' ) ), 'openiqamah_check' ) ),
			esc_html__( 'Check the feed as apps get it', 'openiqamah' ),
			esc_html__( 'This site fetches its own feed and checks how it is served.', 'openiqamah' )
		);
		if ( null !== $problem ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $problem ) . '</p>';
			if ( Plugin::static_file_in_the_way() ) {
				// After a database is restored from a backup, say, the plugin can't tell that it wrote the file itself.
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><p>';
				wp_nonce_field( 'openiqamah_replace_file' );
				echo '<input type="hidden" name="action" value="openiqamah_replace_file">';
				submit_button( __( 'Replace that file with the feed', 'openiqamah' ), 'secondary', 'submit', false );
				echo '</p></form>';
			}
			echo '</div>';
		}
	}

	private static function masjid( array $s ): void {
		echo '<h2>' . esc_html__( 'Masjid', 'openiqamah' ) . '</h2><table class="form-table" role="presentation">';
		self::row( __( 'Name', 'openiqamah' ), self::input( array( 'name' ), $s['name'], array( 'class' => 'regular-text', 'maxlength' => 200, 'required' => 'required' ) ) );

		$current = $s['timezone'];
		if ( '' === $current && Settings::is_timezone( wp_timezone_string() ) ) {
			$current = wp_timezone_string();
		}
		$zones = DateTimeZone::listIdentifiers();
		if ( '' !== $current && ! in_array( $current, $zones, true ) ) {
			$zones[] = $current;
		}
		$select = '<select name="' . esc_attr( self::name( array( 'timezone' ) ) ) . '"><option value="">—</option>';
		foreach ( $zones as $zone ) {
			$select .= sprintf( '<option value="%1$s"%2$s>%1$s</option>', esc_attr( $zone ), selected( $zone, $current, false ) );
		}
		self::row( __( 'Time zone', 'openiqamah' ), $select . '</select>', __( "Where the masjid is. Every time in the feed is the masjid's local time.", 'openiqamah' ) );
		self::row( __( 'Address', 'openiqamah' ), self::input( array( 'address' ), $s['address'], array( 'class' => 'large-text', 'maxlength' => 300 ) ) );
		self::row(
			__( 'Latitude and longitude', 'openiqamah' ),
			self::input( array( 'latitude' ), $s['latitude'] ?? '', array( 'inputmode' => 'decimal', 'placeholder' => '40.7128', 'size' => 12 ) ) . ' '
				. self::input( array( 'longitude' ), $s['longitude'] ?? '', array( 'inputmode' => 'decimal', 'placeholder' => '-74.0060', 'size' => 12 ) ),
			__( 'Optional. With them, the feed gives sunrise, and Maghrib can be a number of minutes after sunset.', 'openiqamah' )
		);
		echo '</table>';
	}

	private static function row( string $label, string $field, string $help = '' ): void {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $field is built from escaped parts.
		printf( '<tr><th scope="row">%s</th><td>%s%s</td></tr>', esc_html( $label ), $field, '' !== $help ? '<p class="description">' . esc_html( $help ) . '</p>' : '' );
	}

	private static function schedules( array $s ): void {
		global $wp_locale;
		echo '<h2>' . esc_html__( 'Iqamah times', 'openiqamah' ) . '</h2><p class="description">'
			. esc_html__( 'Write a time such as 13:30 or 1:30 pm; "none" when there is no congregation; or leave it empty when the feed should not give one. A day\'s cell takes the place of "Every day" on that day. Maghrib can be "+5", five minutes after sunset. Isha after midnight is written as it is, such as 0:30.', 'openiqamah' )
			. '</p>';
		$schedules = $s['schedules'];
		$schedules[] = Settings::empty_schedule( '' );
		$last = count( $schedules ) - 1;
		foreach ( $schedules as $i => $schedule ) {
			echo '<fieldset style="margin:1em 0">';
			if ( 0 === $i ) {
				echo '<legend><strong>' . esc_html__( 'Schedule', 'openiqamah' ) . '</strong></legend>';
			} else {
				$label = $i === $last ? __( 'A new schedule, from', 'openiqamah' ) : __( 'From', 'openiqamah' );
				echo '<legend><strong>' . esc_html( $label ) . '</strong> ' . self::input( array( 'schedules', $i, 'from' ), $schedule['from'], array( 'type' => 'date' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				if ( $i !== $last ) {
					echo ' ' . self::checkbox( array( 'schedules', $i, 'remove' ), false, __( 'Remove', 'openiqamah' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
				echo '</legend>';
			}
			echo '<table class="widefat striped" style="width:auto"><thead><tr><th></th><th>' . esc_html__( 'Every day', 'openiqamah' ) . '</th>';
			for ( $day = 0; $day < 7; $day++ ) {
				echo '<th>' . esc_html( $wp_locale->get_weekday_abbrev( $wp_locale->get_weekday( $day ) ) ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( Times::labels() as $prayer => $label ) {
				echo '<tr><th scope="row">' . esc_html( $label ) . '</th>';
				foreach ( array( 'all', 0, 1, 2, 3, 4, 5, 6 ) as $key ) {
					echo '<td>' . self::input( array( 'schedules', $i, 'times', $prayer, $key ), self::wall_clock( $schedule['times'][ $prayer ][ $key ], $prayer ), array( 'size' => 'all' === $key ? 8 : 6 ) ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
				echo '</tr>';
			}
			echo '</tbody></table></fieldset>';
		}
		echo '<p class="description">' . esc_html__( 'A new schedule takes over on its date, for example for Ramadan or a change of clocks. Once its date has come, it becomes the schedule.', 'openiqamah' ) . '</p>';
	}

	/**
	 * A table of rows to add to and remove from.
	 *
	 * @param string   $key     The setting.
	 * @param array    $rows    The rows there are.
	 * @param array    $columns Column => [label, field maker(path, value)].
	 */
	private static function rows( string $key, array $rows, array $columns ): void {
		echo '<table class="widefat striped" style="width:auto"><thead><tr>';
		foreach ( $columns as $column ) {
			echo '<th>' . esc_html( $column[0] ) . '</th>';
		}
		echo '<th></th></tr></thead><tbody>';
		$total = count( $rows );
		for ( $i = 0; $i < $total + self::EMPTY_ROWS; $i++ ) {
			$row = $rows[ $i ] ?? array();
			echo '<tr>';
			foreach ( $columns as $field => $column ) {
				echo '<td>' . $column[1]( array( $key, $i, $field ), $row[ $field ] ?? '' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo '<td>' . ( $i < $total ? self::checkbox( array( $key, $i, 'remove' ), false, __( 'Remove', 'openiqamah' ) ) : '' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</tbody></table>';
	}

	private static function text( int $size, array $attributes = array() ): callable {
		return function ( array $path, $value ) use ( $size, $attributes ) {
			return self::input( $path, $value, $attributes + array( 'size' => $size ) );
		};
	}

	private static function date(): callable {
		return function ( array $path, $value ) {
			return self::input( $path, $value, array( 'type' => 'date' ) );
		};
	}

	private static function exceptions( array $s ): void {
		echo '<h3>' . esc_html__( 'Exceptions', 'openiqamah' ) . '</h3><p class="description">'
			. esc_html__( 'One prayer on one date, such as a holiday: a time, or "none". Dates before yesterday are removed when you save.', 'openiqamah' ) . '</p>';
		$prayer = function ( array $path, $value ) {
			$html = '<select name="' . esc_attr( self::name( $path ) ) . '"><option value="">—</option>';
			foreach ( Times::labels() as $key => $label ) {
				$html .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( $key ), selected( $key, $value, false ), esc_html( $label ) );
			}
			return $html . '</select>';
		};
		$rows = array_map(
			function ( $row ) {
				$row['iqamah'] = self::wall_clock( $row['iqamah'], $row['prayer'] );
				return $row;
			},
			$s['exceptions']
		);
		self::rows(
			'exceptions',
			$rows,
			array(
				'date'   => array( __( 'Date', 'openiqamah' ), self::date() ),
				'prayer' => array( __( 'Prayer', 'openiqamah' ), $prayer ),
				'iqamah' => array( __( 'Iqamah', 'openiqamah' ), self::text( 8 ) ),
				'note'   => array( __( 'Note', 'openiqamah' ), self::text( 40, array( 'maxlength' => 300 ) ) ),
			)
		);
	}

	private static function jumuah( array $s ): void {
		echo '<h2>' . esc_html__( "Jumu'ah", 'openiqamah' ) . '</h2><p class="description">'
			. esc_html__( 'Every Friday. The language is a tag such as en, ar or ur.', 'openiqamah' ) . '</p>';
		self::rows(
			'jumuah',
			$s['jumuah'],
			array(
				'khutbah'  => array( __( 'Khutbah', 'openiqamah' ), self::text( 8 ) ),
				'iqamah'   => array( __( 'Iqamah', 'openiqamah' ), self::text( 8 ) ),
				'language' => array( __( 'Language', 'openiqamah' ), self::text( 5 ) ),
				'khateeb'  => array( __( 'Khateeb', 'openiqamah' ), self::text( 20, array( 'maxlength' => 200 ) ) ),
				'location' => array( __( 'Where, if not the main hall', 'openiqamah' ), self::text( 20, array( 'maxlength' => 200 ) ) ),
			)
		);
		echo '<h3>' . esc_html__( "Fridays without Jumu'ah", 'openiqamah' ) . '</h3>';
		self::rows(
			'no_jumuah',
			$s['no_jumuah'],
			array(
				'date' => array( __( 'Friday', 'openiqamah' ), self::date() ),
				'note' => array( __( 'Note, such as where to go instead', 'openiqamah' ), self::text( 50, array( 'maxlength' => 300 ) ) ),
			)
		);
	}

	private static function special( array $s ): void {
		echo '<h2>' . esc_html__( 'Special prayers', 'openiqamah' ) . '</h2><p class="description">'
			. esc_html__( 'Eid, Taraweeh, Qiyam and others. Several times are separated by commas. Times after midnight are written from 24:00, such as 26:30.', 'openiqamah' ) . '</p>';
		$rows = array_map(
			function ( $row ) {
				$row['times'] = implode( ', ', $row['times'] );
				return $row;
			},
			$s['special']
		);
		self::rows(
			'special',
			$rows,
			array(
				'date'     => array( __( 'Date', 'openiqamah' ), self::date() ),
				'name'     => array( __( 'Name', 'openiqamah' ), self::text( 16, array( 'maxlength' => 100 ) ) ),
				'times'    => array( __( 'Times', 'openiqamah' ), self::text( 14 ) ),
				'location' => array( __( 'Where', 'openiqamah' ), self::text( 16, array( 'maxlength' => 200 ) ) ),
				'note'     => array( __( 'Note', 'openiqamah' ), self::text( 24, array( 'maxlength' => 300 ) ) ),
			)
		);
	}

	private static function publishing( array $s ): void {
		echo '<h2>' . esc_html__( 'Publishing', 'openiqamah' ) . '</h2><table class="form-table" role="presentation">';
		self::row( __( 'Days in the feed', 'openiqamah' ), self::input( array( 'days' ), $s['days'], array( 'type' => 'number', 'min' => 14, 'max' => 60 ) ), __( 'From today, 14 to 60.', 'openiqamah' ) );
		self::row(
			__( 'Apps check for changes every', 'openiqamah' ),
			self::input( array( 'max_age' ), $s['max_age'], array( 'type' => 'number', 'min' => 300, 'max' => 86400, 'step' => 60 ) ) . ' ' . esc_html__( 'seconds', 'openiqamah' ),
			__( 'From 300 (5 minutes) to 86400 (a day). A change can take this long to reach apps.', 'openiqamah' )
		);
		self::row(
			__( 'Home page link', 'openiqamah' ),
			self::checkbox( array( 'home_link' ), $s['home_link'], __( 'Link to the feed from the home page', 'openiqamah' ) ),
			__( 'Lets apps find the feed when the server keeps /.well-known/ from WordPress.', 'openiqamah' )
		);
		if ( ! is_multisite() ) {
			self::row(
				__( 'Feed file', 'openiqamah' ),
				self::checkbox( array( 'static_file' ), $s['static_file'], __( 'Also write the feed to the file /.well-known/iqamah.json', 'openiqamah' ) ),
				__( 'Only for servers that serve /.well-known/ from disk, when the check above fails. The file is rewritten every hour and whenever the times change.', 'openiqamah' )
			);
		}
		echo '</table>';
	}

	private static function import_form(): void {
		echo '<h2>' . esc_html__( 'Import a timetable', 'openiqamah' ) . '</h2><p class="description">'
			. esc_html__( 'A SalahAPI CSV file, with the columns day, sunrise, and fajr_athan, fajr_iqama and so on for each prayer. Its dates replace the schedule on those dates. A new import replaces the last one.', 'openiqamah' ) . '</p>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'openiqamah_import' );
		echo '<input type="hidden" name="action" value="openiqamah_import">';
		echo '<p><input type="file" name="csv" accept=".csv,text/csv" required> <label>' . esc_html__( 'Dates are written', 'openiqamah' ) . ' <select name="format">';
		foreach ( Csv::FORMATS as $format ) {
			printf( '<option value="%1$s">%1$s</option>', esc_attr( $format ) );
		}
		echo '</select></label></p>';
		submit_button( __( 'Import', 'openiqamah' ), 'secondary', 'submit', false );
		echo '</form>';

		$days = array_keys( Plugin::imported()['days'] );
		if ( $days ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><p>';
			/* translators: 1: how many dates, 2: the first date, 3: the last date. */
			echo esc_html( sprintf( __( 'Imported times: %1$d dates, from %2$s to %3$s.', 'openiqamah' ), count( $days ), reset( $days ), end( $days ) ) ) . ' ';
			wp_nonce_field( 'openiqamah_forget_import' );
			echo '<input type="hidden" name="action" value="openiqamah_forget_import">';
			submit_button( __( 'Forget them', 'openiqamah' ), 'delete', 'submit', false );
			echo '</p></form>';
		}
	}
}
