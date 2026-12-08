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

test( 'a time written with 12 hours and no pm is asked for again, not published as the night', function () {
	$input = form(
		array(
			'jumuah'     => array( array( 'khutbah' => '1:15', 'iqamah' => '1:45' ), array( 'khutbah' => '12:15', 'iqamah' => '1:00' ), array( 'khutbah' => '11:30' ) ),
			'exceptions' => array( array( 'date' => '2026-12-24', 'prayer' => 'maghrib', 'iqamah' => '4:20' ) ),
		)
	);
	$input['schedules'][0]['times'] = array(
		'fajr'    => array( 'all' => '6:15' ),
		'dhuhr'   => array( 'all' => '1:30', 5 => '1:30 pm' ),
		'asr'     => array( 'all' => '3:15' ),
		'maghrib' => array( 'all' => '4:45', 0 => '4:45 pm', 1 => '4:45 am', 2 => '28:45', 3 => '0:05' ),
		'isha'    => array( 'all' => '5:45', 0 => '0:30', 1 => '1:30', 2 => '27:15' ),
	);
	list( $s, $errors ) = Settings::sanitize( $input, '2026-12-07' );
	$times = $s['schedules'][0]['times'];
	same( array( '', '', '', '' ), array( $times['dhuhr']['all'], $times['asr']['all'], $times['maghrib']['all'], $times['isha']['all'] ), 'none is kept' );
	same( '13:30', $times['dhuhr'][5] );
	same( array( '16:45', '28:45', '28:45', '24:05' ), array( $times['maghrib'][0], $times['maghrib'][1], $times['maghrib'][2], $times['maghrib'][3] ), 'with pm, with am, from 24:00, and just after midnight' );
	same( array( '24:30', '25:30', '27:15' ), array( $times['isha'][0], $times['isha'][1], $times['isha'][2] ), 'Isha after midnight as it is written' );
	same( array( array( 'khutbah' => '11:30' ), array( 'khutbah' => '12:15' ) ), $s['jumuah'] );
	same( array(), $s['exceptions'] );
	same(
		array(
			'Dhuhr: "1:30" would be at night: write it as 13:30, or with pm.',
			'Asr: "3:15" would be at night: write it as 15:15, or with pm.',
			'Maghrib: "4:45" would be after midnight: write it as 16:45, or with pm. For a time after midnight, write 28:45.',
			'Isha: "5:45" would be after midnight: write it as 17:45, or with pm. For a time after midnight, write 29:45.',
			'The exception on 2026-12-24: "4:20" would be after midnight: write it as 16:20, or with pm. For a time after midnight, write 28:20.',
			'Jumu\'ah: "1:15" would be at night: write it as 13:15, or with pm.',
			'Jumu\'ah: "1:00" would be at night: write it as 13:00, or with pm.',
		),
		$errors
	);
	// What is stored is read again as it is: 28:45 is not asked about.
	list( $again, $errors ) = Settings::sanitize( $s, '2026-12-07' );
	same( $s, $again );
	same( array(), $errors );
} );

test( 'the schedule in force is the first: on the settings page too, so that a change to it is kept', function () {
	$input = form();
	$input['schedules'][0]['times']['isha']['all'] = '19:30';
	$input['schedules'][] = array( 'from' => '2027-02-08', 'times' => array( 'fajr' => array( 'all' => '5:45' ), 'isha' => array( 'all' => '20:00' ) ) );
	list( $stored ) = Settings::sanitize( $input, '2027-02-01' );
	same( array( '', '2027-02-08' ), array_column( $stored['schedules'], 'from' ), 'not started yet: both are stored' );
	same( $stored['schedules'], Settings::in_force( $stored['schedules'], '2027-02-07' ), 'and both are shown' );
	// On the 10th, the page shows the schedule that started on the 8th as the first, and the only one.
	$shown = Settings::in_force( $stored['schedules'], '2027-02-10' );
	same( array( '' ), array_column( $shown, 'from' ) );
	same( '20:00', $shown[0]['times']['isha']['all'] );
	// The administrator changes Isha in the first table and saves: the change is what is stored.
	$form = $stored;
	$form['schedules'] = $shown;
	$form['schedules'][0]['times']['isha']['all'] = '19:45';
	list( $saved, $errors ) = Settings::sanitize( $form, '2027-02-10' );
	same( array(), $errors );
	same( 1, count( $saved['schedules'] ) );
	same( '19:45', $saved['schedules'][0]['times']['isha']['all'] );
	same( '05:45', $saved['schedules'][0]['times']['fajr']['all'] );
	same( array( Settings::empty_schedule( '' ) ), Settings::in_force( array(), '2027-02-10' ), 'no schedule at all' );
} );

test( "yesterday's exceptions and special prayers stay when the settings are saved: their night may not be over", function () {
	$input = form(
		array(
			'exceptions' => array(
				array( 'date' => '2026-12-06', 'prayer' => 'isha', 'iqamah' => '0:45' ),
				array( 'date' => '2026-12-05', 'prayer' => 'isha', 'iqamah' => '0:45' ),
			),
			'special'    => array(
				array( 'date' => '2026-12-06', 'name' => 'Qiyam', 'times' => '26:00' ),
				array( 'date' => '2026-12-05', 'name' => 'Qiyam', 'times' => '26:00' ),
			),
		)
	);
	list( $s, $errors ) = Settings::sanitize( $input, '2026-12-07' );
	same( array(), $errors );
	same( array( '2026-12-06' ), array_column( $s['exceptions'], 'date' ) );
	same( array( '2026-12-06' ), array_column( $s['special'], 'date' ) );
} );

test( 'coordinates stored as numbers stay numbers', function () {
	list( $s, $errors ) = Settings::sanitize( form( array( 'latitude' => 40.7128, 'longitude' => -74 ) ), '2026-12-07' );
	same( array(), $errors );
	same( array( 40.7128, -74.0 ), array( $s['latitude'], $s['longitude'] ) );
	list( $s, $errors ) = Settings::sanitize( form( array( 'latitude' => NAN, 'longitude' => '40,5' ) ), '2026-12-07' );
	same( array( null, null ), array( $s['latitude'], $s['longitude'] ) );
	ok( in_array( 'Latitude must be a number from -90 to 90.', $errors, true ) && in_array( 'Longitude must be a number from -180 to 180.', $errors, true ), implode( ' | ', $errors ) );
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
