<?php
use OpenIqamah\{Sun, Text, Times};

test( 'dates exist, and count across months, years and the proleptic calendar', function () {
	ok( Times::is_date( '2028-02-29' ), 'a leap day' );
	ok( Times::is_date( '2000-02-29' ), 'a 400-year leap day' );
	foreach ( array( '2026-02-29', '1900-02-29', '2026-04-31', '2026-13-01', '2026-1-01', "2026-01-01\n", '' ) as $bad ) {
		ok( ! Times::is_date( $bad ), "$bad is not a date" );
	}
	same( '2027-01-01', Times::add_days( '2026-12-31', 1 ) );
	same( '2028-02-29', Times::add_days( '2028-03-01', -1 ) );
	same( '0000-03-01', Times::add_days( '0000-02-29', 1 ) );
	same( 5, Times::weekday( '2026-12-11' ), '2026-12-11 is a Friday' );
	same( 0, Times::weekday( '1970-01-04' ), '1970-01-04 was a Sunday' );
	same( 4, Times::weekday( '1969-12-25' ), 'before 1970' );
} );

test( 'reading typed times', function () {
	same( 13 * 60 + 30, Times::read( '13:30' ) );
	same( 13 * 60 + 30, Times::read( '1:30 PM' ) );
	same( 13 * 60 + 30, Times::read( '1:30p.m.' ) );
	same( 30, Times::read( '12:30 am' ) );
	same( 6 * 60 + 15, Times::read( '06:15:59' ), 'seconds are dropped' );
	same( 24 * 60 + 15, Times::read( '00:15', 'isha' ), 'an evening time before 06:00 is after midnight' );
	same( 24 * 60 + 15, Times::read( '24:15', 'isha' ) );
	same( 5 * 60 + 30, Times::read( '05:30', 'fajr' ) );
	same( null, Times::read( '24:15', 'fajr' ), 'only evening prayers go past midnight' );
	same( null, Times::read( '24:15' ) );
	same( 25 * 60, Times::read( '25:00', null, true ), 'special prayers may' );
	foreach ( array( '13:60', '30:00', '13 30', '1330', '13:30 x', '0:30 pm', '13:30 pm', '' ) as $bad ) {
		same( null, Times::read( $bad, 'isha' ), $bad );
	}
	same( 5 * 60 + 49, Times::read( "5:49\u{202F}AM" ), 'a narrow no-break space before AM, as spreadsheets write' );
	same( 17 * 60 + 49, Times::read( "5:49\u{00A0}pm" ), 'a no-break space' );
	same( null, Times::read( "5:49 \xff" ), 'not UTF-8' );
	same( '24:15', Times::time_of( 1455 ) );
	same( 1455, Times::minutes( '24:15' ) );
	same( null, Times::minutes( "06:15\n" ) );
} );

test( 'a time that can not be right for its prayer: most often 12 hours without pm', function () {
	$meant = function ( string $text, ?string $kind ) {
		$prayer = 'jumuah' === $kind ? null : $kind;
		$minutes = Times::read( $text, $prayer );
		$meant = Times::meant( $text, $minutes, $kind );
		return null === $meant ? null : Times::time_of( $meant );
	};
	// Asked about, with what was most likely meant.
	same( '16:45', $meant( '4:45', 'maghrib' ) );
	same( '13:00', $meant( '01:00', 'maghrib' ) );
	same( '17:45', $meant( '5:45', 'isha' ) );
	same( '15:00', $meant( '3:00', 'isha' ) );
	same( '19:45', $meant( '7:45', 'isha' ), 'the morning' );
	same( '23:30', $meant( '11:30 am', 'isha' ), 'the morning, however it was written' );
	same( '13:30', $meant( '1:30', 'dhuhr' ) );
	same( '12:30', $meant( '12:30 am', 'dhuhr' ) );
	same( '15:15', $meant( '3:15', 'asr' ) );
	same( '21:59', $meant( '9:59', 'asr' ) );
	same( '13:15', $meant( '1:15', 'jumuah' ) );
	// Fine as they are.
	foreach ( array(
		array( '16:45', 'maghrib' ), array( '4:45 pm', 'maghrib' ), array( '0:05', 'maghrib' ), array( '4:45 am', 'maghrib' ), array( '28:45', 'maghrib' ),
		array( '0:30', 'isha' ), array( '2:59', 'isha' ), array( '27:15', 'isha' ), array( '3:15 a.m.', 'isha' ), array( '23:10', 'isha' ),
		array( '10:50', 'dhuhr' ), array( '1:30 pm', 'dhuhr' ), array( '15:15', 'asr' ), array( '11:30', 'jumuah' ), array( '13:15', 'jumuah' ),
		array( '4:45', 'fajr' ), array( '9:30', null ),
	) as list( $text, $kind ) ) {
		same( null, $meant( $text, $kind ), "$text for " . var_export( $kind, true ) );
	}
	same( '"4:45" would be after midnight: write it as 16:45, or with pm. For a time after midnight, write 28:45.', Times::doubt( '4:45', Times::read( '4:45', 'maghrib' ), 'maghrib' ) );
	same( '"1:30" would be at night: write it as 13:30, or with pm.', Times::doubt( '1:30', 90, 'dhuhr' ) );
	same( '"7:45" would be in the morning: write it as 19:45, or with pm.', Times::doubt( '7:45', 465, 'isha' ) );
	same( null, Times::doubt( '13:30', 810, 'dhuhr' ) );
} );

test( 'text is one line of plain UTF-8', function () {
	same( 'Masjid Al-Noor & Center', Text::clean( "  Masjid <b>Al-Noor</b>\n&\tCenter ", 200 ) );
	same( '', Text::clean( "bad \xff byte", 200 ) );
	foreach ( array( "\xED\xA0\x80", "\xC0\xAF", "\xF4\x90\x80\x80", "\xE2\x82" ) as $bad ) { // a surrogate, an overlong, past U+10FFFF, cut short
		same( false, Text::is_utf8( $bad ), bin2hex( $bad ) );
	}
	same( true, Text::is_utf8( "\u{10FFFF} \u{FEFF} مسجد" ) );
	same( 'ab', Text::clean( 'abc', 2 ) );
	same( 'مسجد', Text::clean( 'مسجد النور', 4 ), 'counted in characters' );
	same( '', Text::clean( array( 'x' ), 10 ) );
	same( 'a b', Text::clean( "a\u{2028}b", 10 ) );
	same( 'parking <5 min walk, ages 7<12', Text::clean( 'parking <5 min walk, ages 7<12', 200 ), 'a lone < is text' );
	same( 'x y', Text::clean( '<b>x</b> <!-- c --><br/>y', 200 ) );
	same( 'a < b > c', Text::clean( 'a < b > c', 200 ) );
	foreach ( array( '<scr<b>ipt>x', '<<b>i>x', '<a<b>>x', "<\u{202E}script>x", "<\u{FDD0}b>x", "<\x01b>" ) as $nested ) {
		same( 0, preg_match( Text::TAG, Text::clean( $nested, 200 ) ), bin2hex( $nested ) . ' leaves no tag' );
	}
} );

test( 'text has no bidirectional formatting characters or noncharacters, and keeps direction marks', function () {
	same( 'Masjid Roon-la', Text::clean( "Masjid \u{202E}Roon-la\u{202C}", 200 ), 'an override' );
	same( 'Iqamah moved to 20:15', Text::clean( "Iqamah \u{2067}moved\u{2069} to 20:15", 200 ), 'isolates' );
	same( 'Doors open early', Text::clean( "Doors open \u{FDD0}\u{FFFE}\u{10FFFF}early", 200 ), 'noncharacters' );
	same( 'a b', Text::clean( "a\u{0085}b", 10 ), 'a line break from C1' );
	$arabic = "مسجد النور\u{200F} \u{061C}12:30\u{200E} نماز\u{200C}ہا";
	same( $arabic, Text::clean( $arabic, 200 ), 'direction marks and joiners stay' );
	same( 'a b', Text::strip( "a\u{202E}\t\u{2028}b" ), 'strip: a run of breaks is one space, and the override goes' );
} );

test( 'sunrise and sunset match published tables to the minute', function () {
	$cases = array(
		// Place, date, latitude, longitude, zone, sunrise, sunset (timeanddate.com and NOAA).
		array( '2026-06-21', 40.7128, -74.0060, 'America/New_York', '05:25', '20:31' ),
		array( '2026-12-21', 40.7128, -74.0060, 'America/New_York', '07:16', '16:32' ),
		array( '2026-12-21', 51.5074, -0.1278, 'Europe/London', '08:03', '15:54' ),
		array( '2026-03-20', 21.4225, 39.8262, 'Asia/Riyadh', '06:24', '18:32' ),
		// The sun sets after midnight: a late time (SPEC 3.4).
		array( '2026-06-21', 64.1466, -21.9426, 'Atlantic/Reykjavik', '02:55', '24:05' ),
		// UTC+14 at longitude 157 W: local noon is on the previous UTC date.
		array( '2026-03-20', 1.87, -157.43, 'Pacific/Kiritimati', '06:34', '18:41' ),
		// UTC+13 in summer at longitude 175 E: local noon is on the previous UTC date, and solar noon on the next.
		array( '2026-12-21', -36.8485, 174.7633, 'Pacific/Auckland', '05:58', '20:40' ),
		array( '2026-06-21', -36.8485, 174.7633, 'Pacific/Auckland', '07:33', '17:11' ),
		// UTC+12 at longitude 176 W, all year.
		array( '2026-12-08', -13.28, -176.17, 'Pacific/Wallis', '05:09', '18:03' ),
	);
	foreach ( $cases as list( $date, $lat, $lng, $zone, $rise, $set ) ) {
		list( $r, $s ) = Sun::times( $date, $lat, $lng, new DateTimeZone( $zone ) );
		ok( abs( $r - Times::minutes( $rise ) ) <= 1 && abs( $s - Times::minutes( $set ) ) <= 1,
			"$zone $date: " . Times::time_of( $r ) . ' and ' . Times::time_of( $s ) . ", not $rise and $set" );
	}
	same( array( null, null ), Sun::times( '2026-12-21', 69.6492, 18.9553, new DateTimeZone( 'Europe/Oslo' ) ), 'polar night' );
	same( array( null, null ), Sun::times( '2026-06-21', 69.6492, 18.9553, new DateTimeZone( 'Europe/Oslo' ) ), 'midnight sun' );
} );
