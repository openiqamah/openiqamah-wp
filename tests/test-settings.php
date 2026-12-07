<?php
use OpenIqamah\{Settings, Times};

/** A form submission, as the settings page sends it, with a base schedule. */
function form( array $extra = array() ): array {
	$times = array(
		'fajr'    => array( 'all' => '6:15' ),
		'dhuhr'   => array( 'all' => '1:30 pm', 5 => 'none' ),
		'asr'     => array( 'all' => '15:15' ),
		'maghrib' => array( 'all' => '+5' ),
		'isha'    => array( 'all' => '20:00', 6 => '0:30' ),
	);
	return array_merge(
		array(
			'name'      => 'Example Masjid',
			'timezone'  => 'America/New_York',
			'latitude'  => '40.7128',
			'longitude' => '-74.006',
			'schedules' => array( array( 'times' => $times ) ),
		),
		$extra
	);
}

test( 'a form becomes settings, with times written as the spec writes them', function () {
	list( $s, $errors ) = Settings::sanitize( form(), '2026-12-07' );
	same( array(), $errors );
	same( '06:15', $s['schedules'][0]['times']['fajr']['all'] );
	same( '13:30', $s['schedules'][0]['times']['dhuhr']['all'] );
	same( 'none', $s['schedules'][0]['times']['dhuhr'][5] );
	same( '+5', $s['schedules'][0]['times']['maghrib']['all'] );
	same( '24:30', $s['schedules'][0]['times']['isha'][6], 'Isha at 00:30 is after midnight' );
	same( 40.7128, $s['latitude'] );
	same( 30, $s['days'] );
} );

test( 'what can not be used is left out, with a message', function () {
	$input = form(
		array(
			'name'      => '',
			'timezone'  => 'Mars/Olympus',
			'latitude'  => '95',
			'longitude' => '',
			'days'      => '500',
		)
	);
	$input['schedules'][0]['times']['fajr']['all'] = '25:00';
	list( $s, $errors ) = Settings::sanitize( $input, '2026-12-07' );
	same( '', $s['name'] );
	same( '', $s['timezone'] );
	same( null, $s['latitude'] );
	same( '', $s['schedules'][0]['times']['fajr']['all'] );
	same( '', $s['schedules'][0]['times']['maghrib']['all'], 'after sunset needs coordinates' );
	same( 60, $s['days'], 'clamped' );
	same( 5, count( $errors ), implode( ' | ', $errors ) );
	list( , $errors ) = Settings::sanitize( form( array( 'latitude' => '40' , 'longitude' => '' ) ), '2026-12-07' );
	ok( in_array( 'Give both the latitude and the longitude, or neither.', $errors, true ), 'both or neither' );
} );

test( 'Maghrib or Isha written in the morning is refused, not published as the morning', function () {
	$input = form();
	$input['schedules'][0]['times']['isha']['all'] = '7:45';
	$input['schedules'][0]['times']['maghrib']['all'] = '6:15';
	$input['schedules'][0]['times']['isha'][5] = '7:45 pm';
	$input['schedules'][0]['times']['isha'][6] = '19:45';
	$input['exceptions'] = array( array( 'date' => '2026-12-24', 'prayer' => 'isha', 'iqamah' => '11:30 am' ) );
	list( $s, $errors ) = Settings::sanitize( $input, '2026-12-07' );
	same( '', $s['schedules'][0]['times']['isha']['all'] );
	same( '', $s['schedules'][0]['times']['maghrib']['all'] );
	same( '19:45', $s['schedules'][0]['times']['isha'][5] );
	same( '19:45', $s['schedules'][0]['times']['isha'][6] );
	same( array(), $s['exceptions'] );
	same( 3, count( $errors ), implode( ' | ', $errors ) );
	ok( false !== strpos( implode( ' | ', $errors ), '"7:45" would be in the morning: write it as 19:45, or with pm.' ), implode( ' | ', $errors ) );
	ok( false !== strpos( implode( ' | ', $errors ), '"11:30 am" would be in the morning: write it as 23:30' ), implode( ' | ', $errors ) );
} );

test( 'schedules: in date order, and one that has started replaces the first', function () {
	$input = form();
	$input['schedules'][] = array( 'from' => '2027-03-14', 'times' => array( 'isha' => array( 'all' => '21:00' ) ) );
	$input['schedules'][] = array( 'from' => '2026-12-01', 'times' => array( 'isha' => array( 'all' => '19:45' ) ) );
	$input['schedules'][] = array( 'from' => '2027-01-01', 'remove' => '1', 'times' => array( 'isha' => array( 'all' => '19:00' ) ) );
	$input['schedules'][] = array( 'from' => '', 'times' => array() ); // the empty "new schedule" row
	$input['schedules'][] = array( 'from' => '', 'times' => array( 'fajr' => array( 'all' => '6:00' ) ) );
	list( $s, $errors ) = Settings::sanitize( $input, '2026-12-07' );
	same( array( '', '2027-03-14' ), array_column( $s['schedules'], 'from' ) );
	same( '19:45', $s['schedules'][0]['times']['isha']['all'], 'the schedule from 2026-12-01 is now the first' );
	same( array( 'A new schedule needs the date it starts.' ), $errors );
} );

test( "exceptions, Jumu'ah and special prayers", function () {
	list( $s, $errors ) = Settings::sanitize(
		form(
			array(
				'exceptions' => array(
					array( 'date' => '2026-12-24', 'prayer' => 'isha', 'iqamah' => '0:15', 'note' => 'Late for the <i>dinner</i>.' ),
					array( 'date' => '2026-12-01', 'prayer' => 'fajr', 'iqamah' => '6:00' ), // past: removed
					array( 'date' => '2026-12-25', 'prayer' => 'dhuhr', 'iqamah' => 'none' ),
					array( 'date' => '2026-12-26', 'prayer' => 'maghrib', 'iqamah' => '+5' ),
					array( 'date' => '', 'prayer' => 'fajr', 'iqamah' => '' ),
				),
				'jumuah'     => array(
					array( 'khutbah' => '1:30 pm', 'language' => 'en', 'khateeb' => 'Imam <script>x</script>' ),
					array( 'khutbah' => '12:15', 'iqamah' => '12:45', 'language' => 'english' ),
					array( 'khutbah' => '' ),
				),
				'no_jumuah'  => array( array( 'date' => '2026-12-25', 'note' => 'At the convention.' ), array( 'date' => '2026-12-24' ) ),
				'special'    => array(
					array( 'date' => '2027-03-20', 'name' => 'Eid al-Fitr', 'times' => '9:30, 8:00 am, 8:00' ),
					array( 'date' => '2027-03-10', 'name' => 'Qiyam', 'times' => '26:00' ),
					array( 'date' => '2026-11-01', 'name' => 'Past', 'times' => '8:00' ),
				),
			)
		),
		'2026-12-07'
	);
	same(
		array(
			array( 'date' => '2026-12-24', 'prayer' => 'isha', 'iqamah' => '24:15', 'note' => 'Late for the dinner.' ),
			array( 'date' => '2026-12-25', 'prayer' => 'dhuhr', 'iqamah' => 'none', 'note' => '' ),
		),
		$s['exceptions']
	);
	same( array( '12:15', '13:30' ), array_column( $s['jumuah'], 'khutbah' ), 'sorted' );
	same( 'Imam x', $s['jumuah'][1]['khateeb'] );
	ok( ! isset( $s['jumuah'][0]['language'] ), 'a bad language tag is left out' );
	same( array( array( 'date' => '2026-12-25', 'note' => 'At the convention.' ) ), $s['no_jumuah'] );
	same( array( '08:00', '09:30' ), $s['special'][1]['times'], 'sorted, once each' );
	same( array( '2027-03-10', '2027-03-20' ), array_column( $s['special'], 'date' ) );
	same( 3, count( $errors ), implode( ' | ', $errors ) );
} );

test( 'sanitizing settings again changes nothing', function () {
	list( $s ) = Settings::sanitize( form(), '2026-12-07' );
	list( $again, $errors ) = Settings::sanitize( $s, '2026-12-07' );
	same( $s, $again );
	same( array(), $errors );
} );

test( 'anything at all can be sent without an error from PHP', function () {
	foreach ( array( null, 'x', 7, array( 'schedules' => 'x' ), array( 'schedules' => array( array( 'times' => array( 'fajr' => 'x' ) ) ) ),
		array( 'name' => array(), 'exceptions' => array( 'x', array( 'date' => array() ) ), 'special' => array( array( 'times' => array( array() ) ) ) ) ) as $input ) {
		list( $s ) = Settings::sanitize( $input, '2026-12-07' );
		same( 1, count( $s['schedules'] ) );
	}
} );
