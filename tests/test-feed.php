<?php
use OpenIqamah\{Csv, Feed, Settings};

function settings( array $extra = array() ): array {
	list( $s, $errors ) = Settings::sanitize( form( $extra ), '2026-12-07' );
	same( array(), $errors );
	return $s;
}

function at( string $time ): DateTimeImmutable {
	return new DateTimeImmutable( $time );
}

function day( array $feed, string $date ): array {
	foreach ( $feed['days'] as $day ) {
		if ( $day['date'] === $date ) {
			return $day;
		}
	}
	throw new RuntimeException( "no $date" );
}

test( 'no feed without a name and a time zone', function () {
	$s = settings();
	$s['name'] = '';
	same( null, Feed::build( $s, array(), at( '2026-12-07T12:00:00Z' ), null ) );
} );

test( 'the feed starts today in the masjid\'s time zone, and covers the days the settings say', function () {
	// 03:00 UTC on the 8th is still the 7th in New York.
	$feed = Feed::build( settings(), array(), at( '2026-12-08T03:00:00Z' ), 'https://masjid.example.org' );
	same( '2026-12-07', $feed['days'][0]['date'] );
	same( 30, count( $feed['days'] ) );
	same( '2027-01-05', $feed['days'][29]['date'] );
	same( 'https://masjid.example.org', $feed['masjid']['website'] );
	same( '2026-12-07T05:00:00Z', $feed['updatedAt'], 'the start of today, later than the settings' );
	same( '0.2', $feed['openiqamah'], 'Isha at 24:30 on Saturdays needs 0.2' );
	$s = settings();
	$s['schedules'][0]['times']['isha'][6] = '';
	same( '0.1', Feed::build( $s, array(), at( '2026-12-08T03:00:00Z' ), null )['openiqamah'], 'otherwise 0.1 (rule oldest-version)' );
	ok( ! isset( Feed::build( $s, array(), at( '2026-12-08T03:00:00Z' ), 'http://masjid.example.org' )['masjid']['website'] ), 'https only' );
} );

test( 'a day from the schedule: weekday cells, none, and Maghrib after sunset', function () {
	$feed = Feed::build( settings(), array(), at( '2026-12-07T12:00:00Z' ), null );
	same(
		array(
			'date'    => '2026-12-11',
			'sunrise' => '07:09',
			'fajr'    => array( 'iqamah' => '06:15' ),
			'dhuhr'   => array( 'iqamah' => null ),
			'asr'     => array( 'iqamah' => '15:15' ),
			'maghrib' => array( 'adhan' => '16:29', 'iqamah' => '16:34' ),
			'isha'    => array( 'iqamah' => '20:00' ),
		),
		day( $feed, '2026-12-11' ),
		'Friday'
	);
	same( array( 'iqamah' => '24:30' ), day( $feed, '2026-12-12' )['isha'], 'Saturday' );
} );

test( 'later schedules, exceptions and imported days', function () {
	$input = form(
		array(
			'exceptions' => array(
				array( 'date' => '2026-12-24', 'prayer' => 'isha', 'iqamah' => '0:15', 'note' => 'Community dinner.' ),
				array( 'date' => '2026-12-24', 'prayer' => 'maghrib', 'iqamah' => '16:20' ),
				array( 'date' => '2026-12-31', 'prayer' => 'fajr', 'iqamah' => 'none' ),
			),
		)
	);
	$input['schedules'][] = array( 'from' => '2026-12-20', 'times' => array( 'fajr' => array( 'all' => '6:30' ) ) );
	list( $s ) = Settings::sanitize( $input, '2026-12-07' );
	$imported = Csv::import( "day,fajr_iqama,isha_athan,isha_iqama\n2026-12-30,06:40,17:55,19:30\n", 'YYYY-MM-DD', '2026-12-07' );
	$feed = Feed::build( $s, array( 'days' => $imported['days'], 'modified' => 0 ), at( '2026-12-07T12:00:00Z' ), null );
	same( '06:15', day( $feed, '2026-12-19' )['fajr']['iqamah'] );
	same( '06:30', day( $feed, '2026-12-20' )['fajr']['iqamah'], 'the later schedule' );
	ok( ! isset( day( $feed, '2026-12-20' )['dhuhr'] ), 'a schedule is whole: what it leaves empty, the feed does not say' );
	$eve = day( $feed, '2026-12-24' );
	same( array( 'iqamah' => '24:15' ), $eve['isha'] );
	same( array( 'iqamah' => '16:20' ), $eve['maghrib'], 'an iqamah before sunset drops the adhan, not the iqamah' );
	same( 'Community dinner.', $eve['note'] );
	same( array( 'date' => '2026-12-30', 'sunrise' => '07:19', 'fajr' => array( 'iqamah' => '06:40' ), 'isha' => array( 'adhan' => '17:55', 'iqamah' => '19:30' ) ),
		day( $feed, '2026-12-30' ), 'an imported date replaces the schedule' );
	same( array( 'iqamah' => null ), day( $feed, '2026-12-31' )['fajr'] );
} );

test( "Jumu'ah: the weekly sessions, and Fridays without it within the days covered", function () {
	$feed = Feed::build(
		settings(
			array(
				'jumuah'    => array( array( 'khutbah' => '13:30', 'iqamah' => '14:00', 'language' => 'en' ) ),
				'no_jumuah' => array( array( 'date' => '2026-12-25', 'note' => 'At the convention.' ), array( 'date' => '2027-06-04' ) ),
			)
		),
		array(),
		at( '2026-12-07T12:00:00Z' ),
		null
	);
	same(
		array(
			array( 'khutbah' => '13:30', 'iqamah' => '14:00', 'language' => 'en' ),
			array( 'date' => '2026-12-25', 'khutbah' => null, 'note' => 'At the convention.' ),
		),
		$feed['jumuah']
	);
	same( '0.2', $feed['openiqamah'] );
} );

test( 'yesterday stays first in the feed while one of its times after midnight is still to come', function () {
	// Edinburgh in June: Isha at 00:30, and Qiyam at 02:00, written 26:00 on the evening's date.
	$input = array(
		'name'       => 'Northern Masjid',
		'timezone'   => 'Europe/London',
		'schedules'  => array( array( 'times' => array( 'fajr' => array( 'all' => '3:30' ), 'maghrib' => array( 'all' => '22:10' ), 'isha' => array( 'all' => '0:30' ) ) ) ),
		'exceptions' => array( array( 'date' => '2027-06-20', 'prayer' => 'isha', 'iqamah' => '0:40', 'note' => 'Later tonight.' ) ),
		'special'    => array( array( 'date' => '2027-06-20', 'name' => 'Qiyam', 'times' => '21:00, 26:00' ), array( 'date' => '2027-06-22', 'name' => 'Qiyam', 'times' => '26:00' ) ),
		'no_jumuah'  => array( array( 'date' => '2027-06-25' ) ),
		'days'       => 14,
	);
	list( $s, $errors ) = Settings::sanitize( $input, '2027-06-20' );
	same( array(), $errors );
	$first = function ( string $now ) use ( $s ) {
		$feed = Feed::build( $s, array(), at( $now ), null );
		return array( $feed['days'][0]['date'], count( $feed['days'] ), array_column( $feed['special'], 'date' ), $feed['updatedAt'] );
	};
	same( array( '2027-06-20', 14, array( '2027-06-20', '2027-06-22' ), '2027-06-19T23:31:00Z' ), $first( '2027-06-20T23:50:00+01:00' ), 'before midnight: the 19th left after its Isha at 00:30' );
	same( array( '2027-06-20', 15, array( '2027-06-20', '2027-06-22' ), '2027-06-20T23:00:00Z' ), $first( '2027-06-21T00:10:00+01:00' ), 'Isha at 00:40 and Qiyam at 02:00 are still to come' );
	same( array( '2027-06-20', 15, array( '2027-06-20', '2027-06-22' ), '2027-06-20T23:00:00Z' ), $first( '2027-06-21T02:00:59+01:00' ), 'Qiyam is now' );
	same( array( '2027-06-21', 14, array( '2027-06-22' ), '2027-06-21T01:01:00Z' ), $first( '2027-06-21T02:01:00+01:00' ), 'the night is over: yesterday leaves, and that is when the feed changed' );
	$feed = Feed::build( $s, array(), at( '2027-06-21T00:10:00+01:00' ), null );
	same( array( 'date' => '2027-06-20', 'fajr' => array( 'iqamah' => '03:30' ), 'maghrib' => array( 'iqamah' => '22:10' ), 'isha' => array( 'iqamah' => '24:40' ), 'note' => 'Later tonight.' ), $feed['days'][0], 'yesterday as it was, with its exception' );
	same( '2027-07-04', end( $feed['days'] )['date'], 'and as many days from today as before' );
	// A save just after midnight keeps what the night still needs.
	list( $saved ) = Settings::sanitize( $s, '2027-06-21' );
	same( $first( '2027-06-21T00:10:00+01:00' ), ( function () use ( $saved ) {
		$feed = Feed::build( $saved, array(), at( '2027-06-21T00:10:00+01:00' ), null );
		return array( $feed['days'][0]['date'], count( $feed['days'] ), array_column( $feed['special'], 'date' ), '2027-06-20T23:00:00Z' );
	} )() );
	// With no time after midnight, the feed starts today, as ever.
	$plain = $s;
	$plain['schedules'][0]['times']['isha']['all'] = '23:30';
	$plain['exceptions'] = array();
	$plain['special'] = array();
	same( '2027-06-21', Feed::build( $plain, array(), at( '2027-06-21T00:10:00+01:00' ), null )['days'][0]['date'] );
} );

test( 'east of UTC+12 the feed has sunrise, and Maghrib after sunset', function () {
	$s = settings( array( 'timezone' => 'Pacific/Auckland', 'latitude' => '-36.8485', 'longitude' => '174.7633' ) );
	$feed = Feed::build( $s, array(), at( '2026-12-21T00:00:00Z' ), null );
	same( '2026-12-21', $feed['days'][0]['date'] );
	same( '05:58', $feed['days'][0]['sunrise'] );
	same( array( 'adhan' => '20:40', 'iqamah' => '20:45' ), $feed['days'][0]['maghrib'] );
	foreach ( $feed['days'] as $day ) {
		ok( isset( $day['sunrise'], $day['maghrib']['adhan'] ), $day['date'] );
	}
} );

test( 'a date with no sunset leaves Maghrib after sunset, and sunrise, out', function () {
	$s = settings( array( 'timezone' => 'Europe/Oslo', 'latitude' => '69.6492', 'longitude' => '18.9553' ) );
	$feed = Feed::build( $s, array(), at( '2026-12-21T12:00:00Z' ), null );
	ok( ! isset( $feed['days'][0]['maghrib'] ) && ! isset( $feed['days'][0]['sunrise'] ), 'polar night' );
} );

test( 'saved text has no bidirectional formatting characters, noncharacters or line breaks', function () {
	$s = settings( array( 'name' => "Masjid \u{202E}X", 'address' => "1 Main St\nAnytown \u{FFFF}" ) );
	same( 'Masjid X', $s['name'] );
	same( '1 Main St Anytown', $s['address'] );
} );

test( 'the JSON has none of them either, even from settings saved before they were removed', function () {
	$feed = Feed::build( settings(), array(), at( '2026-12-07T12:00:00Z' ), null );
	$feed['masjid']['name']    = "Masjid \u{202E}X";
	$feed['masjid']['address'] = "1 Main St\nAnytown \u{FFFF}";
	$feed['days'][0]['note']   = "Iqamah \u{2067}moved\u{2069}";
	$json = Feed::encode( $feed );
	same( 0, preg_match( '/[\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FFFF}]|\\\\n/u', $json ), 'no bidi formatting, noncharacter or line break' );
	$read = json_decode( $json, true );
	same( 'Masjid X', $read['masjid']['name'] );
	same( '1 Main St Anytown', $read['masjid']['address'] );
	same( 'Iqamah moved', $read['days'][0]['note'] );
} );

test( 'the array the display reads has none of them either', function () {
	$old = settings();
	$old['name']    = "Masjid \u{202E}X";
	$old['address'] = "1 Main St \u{2066}Anytown\u{2069} \u{FDD0}";
	$feed = Feed::build( $old, array(), at( '2026-12-07T12:00:00Z' ), null );
	same( 'Masjid X', $feed['masjid']['name'] );
	same( '1 Main St Anytown', $feed['masjid']['address'] );
	$old['name'] = "\u{202E}";
	same( null, Feed::build( $old, array(), at( '2026-12-07T12:00:00Z' ), null ), 'a name with nothing left is no name' );
} );

test( 'text that is not UTF-8 is refused, not emptied', function () {
	$feed = Feed::build( settings(), array(), at( '2026-12-07T12:00:00Z' ), null );
	$feed['masjid']['name'] = "Masjid \xE9";
	$thrown = null;
	try {
		Feed::encode( $feed );
	} catch ( JsonException $e ) {
		$thrown = $e;
	}
	ok( null !== $thrown, 'json_encode refuses it' );
} );

test( 'the JSON is UTF-8, unescaped, and ends with a newline', function () {
	$json = Feed::encode( Feed::build( settings( array( 'name' => 'مسجد النور / Masjid' ) ), array(), at( '2026-12-07T12:00:00Z' ), null ) );
	ok( false !== strpos( $json, '"name": "مسجد النور / Masjid"' ), $json );
	same( "\n", substr( $json, -1 ) );
} );
