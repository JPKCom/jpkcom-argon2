<?php
/**
 * Choice of the password hashing algorithm, with and without Argon2id in PHP.
 *
 * Standalone: no WordPress. The main file is loaded with a small stub of the
 * hook API, and the callbacks it registers are called the way core calls them.
 *
 * A PHP constant cannot be undefined, so a PHP build without Argon2id is
 * simulated on a copy of the main file: the name PASSWORD_ARGON2ID is replaced
 * by a constant that is not defined ("missing"), or by one that is defined but
 * names an algorithm password_algos() does not list ("unregistered"). Each case
 * runs in its own process, because the main file can only be loaded once.
 *
 *     php tests/test-algorithm.php
 *     MAIN_FILE=/path/to/jpkcom-argon2.php php tests/test-algorithm.php
 *
 * Against 2.0.12 this suite must fail with named assertions, not with a fatal:
 * throwables are caught in the child process and reported.
 *
 * @package JPKComArgon2
 */

declare(strict_types=1);

$main_file = getenv( 'MAIN_FILE' ) ?: dirname( __DIR__ ) . '/jpkcom-argon2.php';

// ---------------------------------------------------------------------------
// Child process: load one variant of the main file, print the result as JSON.

if ( isset( $argv[1] ) ) {
	[ , $variant, $screen, $caps ] = $argv;

	error_reporting( E_ALL );
	$php_errors = [];
	set_error_handler( static function ( int $no, string $msg ) use ( &$php_errors ): bool {
		$php_errors[] = $msg;
		return true;
	} );

	define( 'WPINC', 'wp-includes' );
	define( 'JPKCOM_TEST_UNREGISTERED', 'jpkcom-test-unregistered' );

	$hooks = [];

	function add_filter( string $hook, callable $cb, int $prio = 10, int $args = 1 ): bool {
		$GLOBALS['hooks'][ $hook ][] = [ $cb, $args ];
		return true;
	}
	function add_action( string $hook, callable $cb, int $prio = 10, int $args = 1 ): bool {
		return add_filter( $hook, $cb, $prio, $args );
	}
	function current_user_can( string $cap ): bool {
		return in_array( $cap, explode( ',', $GLOBALS['caps'] ), true );
	}
	function get_current_screen(): object {
		return (object) [ 'id' => $GLOBALS['screen'] ];
	}
	function wp_admin_notice( string $message, array $args = [] ): void {
		echo '[' . ( $args['type'] ?? '' ) . '] ' . $message;
	}

	// Stand-in for apply_filters(): passes on only as many arguments as the callback registered for.
	$apply = static function ( string $hook, mixed $value ) use ( &$hooks ): mixed {
		foreach ( $hooks[ $hook ] ?? [] as [ $cb, $args ] ) {
			$value = call_user_func_array( $cb, array_slice( [ $value ], 0, $args ) );
		}
		return $value;
	};

	$source = (string) file_get_contents( $main_file );
	$name   = [
		'native'       => 'PASSWORD_ARGON2ID',
		'missing'      => 'JPKCOM_TEST_MISSING',
		'unregistered' => 'JPKCOM_TEST_UNREGISTERED',
	][ $variant ];
	$tmp    = (string) tempnam( sys_get_temp_dir(), 'argon2' );
	file_put_contents( $tmp, str_replace( 'PASSWORD_ARGON2ID', $name, $source ) );

	$out = [ 'error' => null, 'bcrypt' => null, 'other' => null, 'notices' => [] ];

	try {
		require $tmp;
		$out['bcrypt'] = $apply( 'wp_hash_password_algorithm', PASSWORD_BCRYPT );
		$out['other']  = $apply( 'wp_hash_password_algorithm', 'set-by-another-plugin' );
		foreach ( [ 'admin_notices', 'network_admin_notices' ] as $hook ) {
			ob_start();
			foreach ( $hooks[ $hook ] ?? [] as [ $cb ] ) {
				$cb();
			}
			$out['notices'][ $hook ] = (string) ob_get_clean();
		}
	} catch ( Throwable $e ) {
		$out['error'] = get_class( $e ) . ': ' . $e->getMessage();
	} finally {
		unlink( $tmp );
	}

	$out['php_errors'] = $php_errors;
	echo json_encode( $out );
	exit( 0 );
}

// ---------------------------------------------------------------------------
// Parent process: assertions.

$pass = 0;
$fail = 0;

function section( string $title ): void { echo "\n" . $title . "\n"; }

function chk( string $name, bool $cond, string $detail = '' ): void {
	global $pass, $fail;
	if ( $cond ) {
		++$pass;
		echo "  PASS  {$name}\n";
	} else {
		++$fail;
		echo "  FAIL  {$name}" . ( '' !== $detail ? "  ({$detail})" : '' ) . "\n";
	}
}

function variant( string $variant, string $screen = 'plugins', string $caps = 'activate_plugins' ): array {
	$cmd = [ PHP_BINARY, __FILE__, $variant, $screen, $caps ];
	$raw = (string) shell_exec( implode( ' ', array_map( 'escapeshellarg', $cmd ) ) );
	$out = json_decode( $raw, true );
	if ( ! is_array( $out ) ) {
		$out = [ 'error' => 'no JSON from child: ' . substr( $raw, 0, 200 ), 'bcrypt' => null, 'other' => null, 'notices' => [], 'php_errors' => [] ];
	}
	$out['notices'] += [ 'admin_notices' => '', 'network_admin_notices' => '' ];
	$GLOBALS['all_php_errors'] = array_merge( $GLOBALS['all_php_errors'] ?? [], $out['php_errors'] );
	return $out;
}

$native = defined( 'PASSWORD_ARGON2ID' ) && in_array( PASSWORD_ARGON2ID, password_algos(), true );

section( 'PHP with Argon2id' );
if ( $native ) {
	$r = variant( 'native' );
	chk( 'no error', null === $r['error'], (string) $r['error'] );
	chk( 'the filter returns argon2id', PASSWORD_ARGON2ID === $r['bcrypt'], var_export( $r['bcrypt'], true ) );
	chk( 'argon2id also replaces an algorithm another plugin chose', PASSWORD_ARGON2ID === $r['other'], var_export( $r['other'], true ) );
	chk( 'no notice', '' === implode( '', $r['notices'] ), implode( '', $r['notices'] ) );
} else {
	echo "  SKIP  this PHP has no Argon2id\n";
}

foreach ( [ 'missing' => 'PHP without the constant PASSWORD_ARGON2ID', 'unregistered' => 'Constant defined, algorithm not in password_algos()' ] as $variant => $title ) {
	section( $title );
	$r = variant( $variant );
	chk( 'no error', null === $r['error'], (string) $r['error'] );
	chk( 'core\'s bcrypt is passed through', PASSWORD_BCRYPT === $r['bcrypt'], var_export( $r['bcrypt'], true ) );
	chk( 'an algorithm another plugin chose is passed through', 'set-by-another-plugin' === $r['other'], var_export( $r['other'], true ) );
	try {
		$works = is_string( $r['bcrypt'] ) && password_verify( 'secret', password_hash( 'secret', $r['bcrypt'] ) );
	} catch ( ValueError $e ) {
		$works = false;
	}
	chk( 'password_hash() accepts the returned algorithm', $works );
	chk( 'the Plugins screen shows a warning that names the plugin and Argon2id', str_starts_with( $r['notices']['admin_notices'], '[warning]' ) && str_contains( $r['notices']['admin_notices'], 'JPKCom Enable Argon2' ) && str_contains( $r['notices']['admin_notices'], 'Argon2id' ), $r['notices']['admin_notices'] );
}

section( 'Where and to whom the warning is shown' );
foreach ( [
	[ 'dashboard', 'activate_plugins', 'admin_notices', true ],
	[ 'plugins-network', 'activate_plugins', 'network_admin_notices', true ],
	[ 'dashboard-network', 'activate_plugins', 'network_admin_notices', true ],
	[ 'edit-post', 'activate_plugins', 'admin_notices', false ],
	[ 'plugins', 'edit_posts', 'admin_notices', false ],
] as [ $screen, $caps, $hook, $expected ] ) {
	$r = variant( 'missing', $screen, $caps );
	chk( sprintf( '%s, %s: %s', $screen, $caps, $expected ? 'shown' : 'not shown' ), null === $r['error'] && $expected === ( '' !== $r['notices'][ $hook ] ), $r['error'] ?? $r['notices'][ $hook ] );
}

section( 'Hygiene' );
$errors = array_unique( $GLOBALS['all_php_errors'] );
chk( 'no PHP warning, notice or deprecation during the run', [] === $errors, implode( ' | ', $errors ) );

printf( "\n  %d passed, %d failed\n", $pass, $fail );
exit( $fail > 0 ? 1 : 0 );
