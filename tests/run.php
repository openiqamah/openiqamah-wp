<?php
/**
 * Runs the tests of the parts that don't need WordPress: php tests/run.php
 * A tiny runner, so that the tests need nothing installed.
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

$GLOBALS['tests'] = array();
$GLOBALS['failures'] = array();

function test( string $name, callable $fn ): void {
	$GLOBALS['tests'][ $name ] = $fn;
}

function same( $expected, $actual, string $what = '' ): void {
	if ( $expected !== $actual ) {
		throw new RuntimeException( ( $what ? "$what: " : '' ) . 'expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
	}
}

function ok( $condition, string $what ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $what );
	}
}

foreach ( glob( __DIR__ . '/test-*.php' ) as $file ) {
	require $file;
}
foreach ( $GLOBALS['tests'] as $name => $fn ) {
	try {
		$fn();
		echo "ok - $name\n";
	} catch ( Throwable $e ) {
		$GLOBALS['failures'][] = $name;
		echo "not ok - $name\n  " . $e->getMessage() . "\n  at " . basename( $e->getFile() ) . ':' . $e->getLine() . "\n";
	}
}
printf( "%d of %d tests passed\n", count( $GLOBALS['tests'] ) - count( $GLOBALS['failures'] ), count( $GLOBALS['tests'] ) );
exit( $GLOBALS['failures'] ? 1 : 0 );
