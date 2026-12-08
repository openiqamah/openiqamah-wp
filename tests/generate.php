<?php
/**
 * Writes example feeds to a folder, to check with the Open Iqamah validator:
 *   php tests/generate.php <folder> <now, RFC 3339>
 * Each covers different settings. CI checks every one with the reference implementation's command line.
 *
 * @package OpenIqamah
 */

define( 'ABSPATH', __DIR__ . '/' );

/** WordPress's __(), which gives a message in the site's language: here, the message as it is written. */
function __( string $text, string $domain = 'default' ): string {
	return $text;
}

foreach ( array( 'Text', 'Times', 'Sun', 'Csv', 'Settings', 'Feed' ) as $class ) {
	require dirname( __DIR__ ) . "/includes/$class.php";
}

use OpenIqamah\{Csv, Feed, Settings};

list( , $folder, $now ) = $argv + array( '', '', '' );
if ( '' === $folder || false === strtotime( $now ) ) {
	fwrite( STDERR, "Usage: php tests/generate.php <folder> <now>\n" );
	exit( 2 );
}
$now = new DateTimeImmutable( $now );
@mkdir( $folder, 0755, true );

$week = function ( array $all, array $by_day = array() ) {
	$cells = array();
	foreach ( $all as $prayer => $time ) {
		$cells[ $prayer ] = array( 'all' => $time ) + ( $by_day[ $prayer ] ?? array() );
	}
	return $cells;
};
$local = function ( string $zone, string $change ) use ( $now ) {
	return $now->setTimezone( new DateTimeZone( $zone ) )->modify( $change )->format( 'Y-m-d' );
};
$examples = array(
	// Fixed times only: a 0.1 feed.
	'fixed'    => array(
		'name'      => 'Fixed Times Masjid',
		'timezone'  => 'Europe/London',
		'schedules' => array( array( 'times' => $week( array( 'fajr' => '6:30', 'dhuhr' => '12:30', 'asr' => '14:00', 'maghrib' => '16:15', 'isha' => '19:30' ) ) ) ),
		'jumuah'    => array( array( 'khutbah' => '12:45', 'iqamah' => '13:15' ) ),
	),
	// Everything: sunset, late Isha, weekday cells, a later schedule, exceptions, no Jumu'ah, special prayers.
	'full'     => array(
		'name'       => 'Masjid Al-Noor / مسجد النور',
		'timezone'   => 'America/New_York',
		'address'    => '1 Main Street, Springfield',
		'latitude'   => '40.7128',
		'longitude'  => '-74.006',
		'schedules'  => array(
			array( 'times' => $week( array( 'fajr' => '6:15', 'dhuhr' => '1:30 pm', 'asr' => '3:15 pm', 'maghrib' => '+5', 'isha' => '8:00 pm' ), array( 'dhuhr' => array( 5 => 'none' ), 'isha' => array( 6 => '0:15' ) ) ) ),
			array( 'from' => $now->modify( '+10 days' )->format( 'Y-m-d' ), 'times' => $week( array( 'fajr' => '6:30', 'dhuhr' => '1:30 pm', 'asr' => '3:30 pm', 'maghrib' => '+10', 'isha' => '8:15 pm' ) ) ),
		),
		'exceptions' => array( array( 'date' => $now->modify( '+3 days' )->format( 'Y-m-d' ), 'prayer' => 'isha', 'iqamah' => 'none', 'note' => 'No Isha: the hall is closed.' ) ),
		'jumuah'     => array( array( 'khutbah' => '12:15', 'language' => 'ar' ), array( 'khutbah' => '13:30', 'language' => 'en', 'khateeb' => 'Imam Example', 'location' => 'Main hall' ) ),
		'no_jumuah'  => array( array( 'date' => $now->modify( 'next friday' )->modify( '+7 days' )->format( 'Y-m-d' ), 'note' => "Jumu'ah at the convention center." ) ),
		'special'    => array( array( 'date' => $now->modify( '+20 days' )->format( 'Y-m-d' ), 'name' => 'Qiyam', 'times' => '26:00', 'note' => 'Bring a friend.' ) ),
		'days'       => 60,
	),
	// The sun sets after midnight in June, and not at all in a polar winter.
	'north'    => array(
		'name'      => 'Northern Masjid',
		'timezone'  => 'Atlantic/Reykjavik',
		'latitude'  => '64.1466',
		'longitude' => '-21.9426',
		'schedules' => array( array( 'times' => $week( array( 'dhuhr' => '13:30', 'maghrib' => '+10' ) ) ) ),
		'days'      => 14,
	),
	// A zone whose local noon is on the previous UTC date.
	'kiribati' => array(
		'name'      => 'Kiritimati Masjid',
		'timezone'  => 'Pacific/Kiritimati',
		'latitude'  => '1.87',
		'longitude' => '-157.43',
		'schedules' => array( array( 'times' => $week( array( 'fajr' => '5:45', 'maghrib' => '+5', 'isha' => '20:00' ) ) ) ),
	),
	// East of UTC+12, with Maghrib after sunset. At 12:00 UTC it is just after midnight there, and last night's Qiyam
	// is still to come: the feed starts with yesterday.
	'auckland' => array(
		'name'      => 'Auckland Masjid',
		'timezone'  => 'Pacific/Auckland',
		'latitude'  => '-36.8485',
		'longitude' => '174.7633',
		'schedules' => array( array( 'times' => $week( array( 'fajr' => '5:00', 'dhuhr' => '13:30', 'maghrib' => '+5', 'isha' => '22:15' ) ) ) ),
		'special'   => array(
			array( 'date' => $local( 'Pacific/Auckland', '-1 day' ), 'name' => 'Qiyam', 'times' => '27:30' ),
			array( 'date' => $local( 'Pacific/Auckland', '+1 day' ), 'name' => 'Qiyam', 'times' => '27:30' ),
		),
	),
);
foreach ( $examples as $name => $input ) {
	$today = $local( $input['timezone'], '+0 days' ); // the masjid's date, as the settings page works it out
	list( $settings, $errors ) = Settings::sanitize( $input, $today );
	if ( $errors ) {
		fwrite( STDERR, "$name: " . implode( ' ', $errors ) . "\n" );
		exit( 1 );
	}
	$imported = array( 'days' => array() );
	if ( 'fixed' === $name ) {
		$csv = "day,fajr_athan,fajr_iqama,isha_athan,isha_iqama\n" . $now->modify( '+2 days' )->format( 'Y-m-d' ) . ",05:58,06:30,17:55,19:30\n";
		$imported = Csv::import( $csv, 'YYYY-MM-DD', $today );
	}
	file_put_contents( "$folder/$name.json", Feed::encode( Feed::build( $settings, $imported, $now, 'https://masjid.example.org' ) ) );
	echo "$folder/$name.json\n";
}
