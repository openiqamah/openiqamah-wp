<?php
use OpenIqamah\Csv;

test( 'CSV: quoted fields, doubled quotes, CRLF and a byte order mark', function () {
	same(
		array( array( 1, array( 'a', 'b,c', 'say "hi"' ) ), array( 3, array( 'd', "two\nlines", '' ) ) ),
		Csv::parse( "\xEF\xBB\xBFa,\"b,c\",\"say \"\"hi\"\"\"\r\n\r\nd,\"two\nlines\",\n" )
	);
	same( null, Csv::parse( 'a,"open' ) );
} );

test( 'SalahAPI import: 12-hour times, seconds, late Isha, past dates and problems by line', function () {
	$csv = "Day,fajr_athan,fajr_iqama,sunrise,dhuhr_iqama,maghrib_athan,maghrib_iqama,isha_athan,isha_iqama\n"
		. "12/06/2026,5:49 AM,6:15 AM,7:11,12:30 PM,4:31 PM,4:36 PM,5:52 PM,8:00 PM\n" // past
		. "12/08/2026,05:50:00,06:15:00,07:12,12:30,16:31,16:36,23:50,00:15\n"
		. "12/09/2026,05:51,05:40,07:13,25:00,16:31,16:36,17:53,20:00\n"
		. "13/01/2026,05:51,06:15,,,,,,\n"
		. "12/08/2026,05:51,06:15,,,,,,\n"
		. "12/10/2026,05:52,06:15,,,6:32,6:37,7:44,7:45\n";
	$result = Csv::import( $csv, 'MM/DD/YYYY', '2026-12-07' );
	same( array( '2026-12-08', '2026-12-09', '2026-12-10' ), array_keys( $result['days'] ) );
	ok( ! isset( $result['days']['2026-12-10']['maghrib'] ) && ! isset( $result['days']['2026-12-10']['isha'] ), 'morning Maghrib and Isha are left out' );
	same(
		array(
			'date'    => '2026-12-08',
			'sunrise' => '07:12',
			'fajr'    => array( 'adhan' => '05:50', 'iqamah' => '06:15' ),
			'dhuhr'   => array( 'iqamah' => '12:30' ),
			'maghrib' => array( 'adhan' => '16:31', 'iqamah' => '16:36' ),
			'isha'    => array( 'adhan' => '23:50', 'iqamah' => '24:15' ),
		),
		$result['days']['2026-12-08']
	);
	ok( ! isset( $result['days']['2026-12-09']['fajr'] ) && ! isset( $result['days']['2026-12-09']['dhuhr'] ), 'bad prayers are left out' );
	same(
		array(
			'Line 4: the Fajr iqamah is before its adhan.',
			'Line 4: dhuhr_iqama "25:00" is not a time, or is after midnight, which only Maghrib and Isha can be.',
			'Line 5: "13/01/2026" is not a date written MM/DD/YYYY.',
			'Line 6: 2026-12-08 is already on an earlier line.',
			'Line 7: maghrib_iqama "6:37" would be in the morning: write it as 18:37, or with pm.',
			'Line 7: maghrib_athan "6:32" would be in the morning: write it as 18:32, or with pm.',
			'Line 7: isha_iqama "7:45" would be in the morning: write it as 19:45, or with pm.',
			'Line 7: isha_athan "7:44" would be in the morning: write it as 19:44, or with pm.',
		),
		$result['problems']
	);
	same( array( 'Line 1: there is no "day" column. Is the first line the column names?' ), Csv::import( "date,fajr\n", 'YYYY-MM-DD', '2026-01-01' )['problems'] );
	same( array( 'The file is not UTF-8 text.' ), Csv::import( "day\n\xff", 'YYYY-MM-DD', '2026-01-01' )['problems'] );
} );

test( 'CSV import is bounded in time and memory, whatever the file', function () {
	$cases = array(
		'one character a line' => array( str_repeat( "a\n", 524288 ), 'there is no "day" column' ),
		'many lines'           => array( "day,fajr_iqama\n" . str_repeat( "x\n", 300000 ), 'And 981 more.' ),
		'a wide header'        => array( str_repeat( 'x,', 100000 ) . "day\n" . str_repeat( "1\n", 1000 ), 'at most 64 columns' ),
		'a wide row'           => array( "day,fajr_iqama\n2027-01-01," . str_repeat( ',', 1000000 ) . "\n", '' ),
	);
	foreach ( $cases as $name => list( $csv, $expected ) ) {
		$started = microtime( true );
		$before = memory_get_usage();
		$result = Csv::import( $csv, 'YYYY-MM-DD', '2026-01-01' );
		ok( microtime( true ) - $started < 3, "$name: time" );
		ok( memory_get_usage() - $before < 1048576, "$name: memory kept" );
		ok( '' === $expected || false !== strpos( implode( ' | ', $result['problems'] ), $expected ), "$name: " . implode( ' | ', $result['problems'] ) );
	}
	same( 1000, count( Csv::parse( str_repeat( "a\n", 5000 ), 1000 ) ) );
	same( 65, count( Csv::parse( str_repeat( 'a,', 5000 ) )[0][1] ), 'one field more than allowed, to tell' );
	$many = Csv::import( "day,fajr_iqama\n" . str_repeat( "x\n", 30 ), 'YYYY-MM-DD', '2026-01-01' )['problems'];
	same( 21, count( $many ) );
	same( 'And 10 more.', end( $many ) );
} );

test( 'a file whose columns are not the ones read is refused, and says which', function () {
	$csv = "day,fajr_iqamah,dhuhr_iqamah,isha_iqamah\n2026-12-08,05:55,12:30,19:30\n2026-12-09,05:55,12:30,19:30\n";
	$result = Csv::import( $csv, 'YYYY-MM-DD', '2026-12-07' );
	same( array(), $result['days'], 'no date with no prayers is imported' );
	same(
		array(
			'Line 1: there is no iqamah column, such as fajr_iqama.',
			'Line 1: these columns are not read: "fajr_iqamah", "dhuhr_iqamah", "isha_iqamah". The columns are day, sunrise, and fajr_athan, fajr_iqama and so on for each prayer.',
		),
		$result['problems']
	);
	// One column that is read, and others that are not: imported, and the others are named.
	$result = Csv::import( "day,fajr_iqama,hijri,<b>x</b>\n2026-12-08,05:55,1,2\n", 'YYYY-MM-DD', '2026-12-07' );
	same( array( '2026-12-08' ), array_keys( $result['days'] ) );
	same( array( 'Line 1: these columns are not read: "hijri", "x". The columns are day, sunrise, and fajr_athan, fajr_iqama and so on for each prayer.' ), $result['problems'] );
} );

test( 'a line with no iqamah that can be used is left out: it would empty that date', function () {
	$csv = "day,sunrise,fajr_athan,fajr_iqama\n2026-12-08,07:10,05:50,\n2026-12-09,07:11,05:50,06:15\n2026-12-10,07:12,,x\n";
	$result = Csv::import( $csv, 'YYYY-MM-DD', '2026-12-07' );
	same( array( '2026-12-09' ), array_keys( $result['days'] ) );
	same(
		array(
			'Line 2: 2026-12-08 has no iqamah time that can be used, so it is left out.',
			'Line 4: fajr_iqama "x" is not a time, or is after midnight, which only Maghrib and Isha can be.',
			'Line 4: 2026-12-10 has no iqamah time that can be used, so it is left out.',
		),
		$result['problems']
	);
} );

test( 'dates written in the other order than the one chosen: nothing is imported', function () {
	$file = function ( string $first, string $last, string $pattern ) {
		$csv = "day,fajr_iqama\n";
		for ( $d = OpenIqamah\Times::day_number( $first ); $d <= OpenIqamah\Times::day_number( $last ); $d++ ) {
			list( $y, $m, $day ) = explode( '-', OpenIqamah\Times::date_of( $d ) );
			$csv .= strtr( $pattern, array( 'D' => $day, 'M' => $m, 'Y' => $y ) ) . ",05:30\n";
		}
		return $csv;
	};
	$refusal = array( 'The dates in the file look as if they are written DD/MM/YYYY, not MM/DD/YYYY. Choose DD/MM/YYYY and import it again. If they are MM/DD/YYYY after all, write them as YYYY-MM-DD.' );
	// Two months: the 1st to the 12th of each are dates in either order.
	$result = Csv::import( $file( '2026-12-01', '2027-01-31', 'D/M/Y' ), 'MM/DD/YYYY', '2026-12-01' );
	same( array(), $result['days'] );
	same( $refusal, $result['problems'] );
	// Twelve days, every one a date in either order: read the wrong way, they are a month apart.
	$result = Csv::import( $file( '2026-12-01', '2026-12-12', 'D/M/Y' ), 'MM/DD/YYYY', '2026-12-01' );
	same( array(), $result['days'] );
	same( $refusal, $result['problems'] );
	$result = Csv::import( $file( '2026-12-01', '2026-12-12', 'M/D/Y' ), 'DD/MM/YYYY', '2026-12-01' );
	same( array( 'The dates in the file look as if they are written MM/DD/YYYY, not DD/MM/YYYY. Choose MM/DD/YYYY and import it again. If they are DD/MM/YYYY after all, write them as YYYY-MM-DD.' ), $result['problems'] );
	// The order chosen is the file's: all of it is imported, also with one line mistyped.
	foreach ( array( 'D/M/Y' => 'DD/MM/YYYY', 'M/D/Y' => 'MM/DD/YYYY' ) as $pattern => $format ) {
		$result = Csv::import( $file( '2026-12-01', '2027-01-31', $pattern ) . "13/13/2026,05:30\n", $format, '2026-12-01' );
		same( 62, count( $result['days'] ), $format );
		same( array( '2026-12-01', '2027-01-31' ), array( array_key_first( $result['days'] ), array_key_last( $result['days'] ) ), $format );
		same( 1, count( $result['problems'] ), $format );
	}
	// One line a week, on Fridays: no line follows another, and only the right order makes four dates of them.
	$fridays = "day,fajr_iqama\n04/12/2026,05:30\n11/12/2026,05:30\n18/12/2026,05:30\n25/12/2026,05:30\n";
	same( 4, count( Csv::import( $fridays, 'DD/MM/YYYY', '2026-12-01' )['days'] ) );
	same( array(), Csv::import( $fridays, 'MM/DD/YYYY', '2026-12-01' )['days'] );
} );

test( 'times written with 12 hours and no pm are refused, not imported as the night', function () {
	$csv = "day,dhuhr_iqama,asr_iqama,maghrib_athan,maghrib_iqama,isha_athan,isha_iqama\n"
		. "12/09/2026,1:30,3:15,4:29,4:35,5:50,5:55\n"
		. "12/10/2026,1:30 PM,3:15 PM,4:29 PM,4:35 PM,11:50 PM,0:20\n";
	$result = Csv::import( $csv, 'MM/DD/YYYY', '2026-12-08' );
	same( array( '2026-12-10' ), array_keys( $result['days'] ), 'the line with no time that can be used is left out' );
	same( array( 'adhan' => '23:50', 'iqamah' => '24:20' ), $result['days']['2026-12-10']['isha'], 'Isha after midnight stays' );
	same( 'Line 2: dhuhr_iqama "1:30" would be at night: write it as 13:30, or with pm.', $result['problems'][0] );
	same( 'Line 2: maghrib_iqama "4:35" would be after midnight: write it as 16:35, or with pm. For a time after midnight, write 28:35.', $result['problems'][2] );
	same( 7, count( $result['problems'] ), implode( ' | ', $result['problems'] ) );
} );

test( 'a file from a spreadsheet: semicolons between columns, and a no-break space before AM and PM', function () {
	$csv = "day;fajr_iqama;dhuhr_iqama\n2026-12-09;5:49\u{202F}AM;12:30\u{00A0}PM\n";
	$result = Csv::import( $csv, 'YYYY-MM-DD', '2026-12-08' );
	same( array(), $result['problems'] );
	same( array( 'date' => '2026-12-09', 'fajr' => array( 'iqamah' => '05:49' ), 'dhuhr' => array( 'iqamah' => '12:30' ) ), $result['days']['2026-12-09'] );
	same( array( array( 1, array( 'a;b', 'c' ) ) ), Csv::parse( "a;b,c\n" ), 'a comma unless asked' );
} );
