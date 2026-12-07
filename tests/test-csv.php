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
			'Line 4: the fajr iqamah is before its adhan.',
			'Line 4: dhuhr_iqama "25:00" is not a time, or is after midnight, which only Maghrib and Isha can be.',
			'Line 5: "13/01/2026" is not a date written MM/DD/YYYY.',
			'Line 6: 2026-12-08 is already on an earlier line.',
			'Line 7: maghrib_iqama "6:37" would be in the morning: write evening times with 24 hours, such as 19:45, or with pm.',
			'Line 7: maghrib_athan "6:32" would be in the morning: write evening times with 24 hours, such as 19:45, or with pm.',
			'Line 7: isha_iqama "7:45" would be in the morning: write evening times with 24 hours, such as 19:45, or with pm.',
			'Line 7: isha_athan "7:44" would be in the morning: write evening times with 24 hours, such as 19:45, or with pm.',
		),
		$result['problems']
	);
	same( array( 'Line 1: there is no "day" column. Is the first line the column names?' ), Csv::import( "date,fajr\n", 'YYYY-MM-DD', '2026-01-01' )['problems'] );
	same( array( 'The file is not UTF-8 text.' ), Csv::import( "day\n\xff", 'YYYY-MM-DD', '2026-01-01' )['problems'] );
} );

test( 'CSV import is bounded in time and memory, whatever the file', function () {
	$cases = array(
		'one character a line' => array( str_repeat( "a\n", 524288 ), 'there is no "day" column' ),
		'many lines'           => array( "day\n" . str_repeat( "x\n", 300000 ), 'And 981 more.' ),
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
	$many = Csv::import( "day\n" . str_repeat( "x\n", 30 ), 'YYYY-MM-DD', '2026-01-01' )['problems'];
	same( 21, count( $many ) );
	same( 'And 10 more.', end( $many ) );
} );
