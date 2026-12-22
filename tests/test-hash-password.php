<?php
/**
 * A password with a space at the beginning or the end works at the login.
 *
 * Standalone: no WordPress. Every case runs in a process of its own that walks
 * through the steps of wp-settings.php that matter here: must-use plugins, the
 * active plugins one after the other, then core's pluggable functions. The two
 * copied from core (wp_hash_password(), wp_check_password()) are shortened to the
 * branches for bcrypt and other algorithms.
 *
 *     php tests/test-hash-password.php
 *     PLUGIN_DIR=/path/to/an/older/jpkcom-argon2 php tests/test-hash-password.php
 *
 * With WP_CORE=/path/to/wordpress it also checks that core's wp_hash_password()
 * is still the one this plugin's version was derived from.
 *
 * @package JPKComArgon2
 */

declare(strict_types=1);

$plugin_dir = rtrim( getenv( 'PLUGIN_DIR' ) ?: dirname( __DIR__ ), '/' );

// ---------------------------------------------------------------------------
// Child process: boot, hash, log in, print the result as JSON.

if ( isset( $argv[1] ) ) {
	$case = json_decode( $argv[1], true );

	error_reporting( E_ALL );
	$php_errors = [];
	set_error_handler( static function ( int $no, string $msg ) use ( &$php_errors ): bool {
		$php_errors[] = $msg;
		return true;
	} );

	define( 'WPINC', 'wp-includes' );
	$hooks = [];

	function add_filter( string $hook, callable $cb, int $prio = 10, int $args = 1 ): bool {
		$GLOBALS['hooks'][ $hook ][ $prio ][] = [ $cb, $args ];
		return true;
	}
	function add_action( string $hook, callable $cb, int $prio = 10, int $args = 1 ): bool {
		return add_filter( $hook, $cb, $prio, $args );
	}
	function apply_filters( string $hook, mixed $value, mixed ...$more ): mixed {
		$callbacks = $GLOBALS['hooks'][ $hook ] ?? [];
		ksort( $callbacks );
		foreach ( $callbacks as $at_priority ) {
			foreach ( $at_priority as [ $cb, $args ] ) {
				$value = call_user_func_array( $cb, array_slice( [ $value, ...$more ], 0, $args ) );
			}
		}
		return $value;
	}
	function do_action( string $hook, mixed $arg = '' ): void {
		$callbacks = $GLOBALS['hooks'][ $hook ] ?? [];
		ksort( $callbacks );
		foreach ( $callbacks as $at_priority ) {
			foreach ( $at_priority as [ $cb ] ) {
				$cb( $arg );
			}
		}
	}
	function wp_get_active_and_valid_plugins(): array {
		return $GLOBALS['case']['plugins'];
	}

	/** Load a "plugin": this one, or one of the stand-ins below. */
	$load = static function ( string $plugin ) use ( $plugin_dir ): void {
		if ( 'argon2' === $plugin ) {
			require_once $plugin_dir . '/jpkcom-argon2.php';
		} elseif ( 'pepper' === $plugin && ! function_exists( 'wp_hash_password' ) ) {
			// A pair of functions that only work together.
			eval( 'function wp_hash_password( $p ) { return password_hash( "pepper" . trim( $p ), PASSWORD_BCRYPT, [ "cost" => 4 ] ); }' );
		} elseif ( 'bcrypt' === $plugin ) {
			add_filter( 'wp_hash_password_algorithm', static fn() => PASSWORD_BCRYPT, 99 );
		} elseif ( 'core-early' === $plugin ) {
			$GLOBALS['load_core']();
		}
		if ( 'pepper' === $plugin && ! function_exists( 'wp_check_password' ) ) {
			eval( 'function wp_check_password( $p, $hash ) { return password_verify( "pepper" . $p, $hash ); }' );
		}
	};

	$load_core = static function (): void {
		if ( ! function_exists( 'wp_hash_password' ) ) {
			eval( '
				function wp_hash_password( $password ) {
					global $wp_hasher;
					if ( ! empty( $wp_hasher ) ) { return $wp_hasher->HashPassword( trim( $password ) ); }
					if ( strlen( $password ) > 4096 ) { return "*"; }
					$algorithm = apply_filters( "wp_hash_password_algorithm", PASSWORD_BCRYPT );
					$options   = apply_filters( "wp_hash_password_options", array(), $algorithm );
					if ( PASSWORD_BCRYPT !== $algorithm ) { return password_hash( $password, $algorithm, $options ); }
					return "\$wp" . password_hash( base64_encode( hash_hmac( "sha384", trim( $password ), "wp-sha384", true ) ), $algorithm, $options );
				}
			' );
		}
		if ( ! function_exists( 'wp_check_password' ) ) {
			eval( '
				function wp_check_password( $password, $hash ) {
					if ( strlen( $password ) > 4096 ) { return false; }
					if ( str_starts_with( $hash, "\$wp" ) ) { return password_verify( base64_encode( hash_hmac( "sha384", $password, "wp-sha384", true ) ), substr( $hash, 3 ) ); }
					return password_verify( $password, $hash );
				}
			' );
		}
	};

	$out = [ 'error' => null, 'by' => null, 'info' => [], 'login' => [], 'old' => null, 'array' => null ];

	try {
		add_filter( 'wp_hash_password_options', static function ( array $options, mixed $algorithm = null ): array {
			$GLOBALS['options_for'] = $algorithm;
			return PASSWORD_BCRYPT === $algorithm ? [ 'cost' => 5 ] : [ 'memory_cost' => 1024, 'time_cost' => 1 ];
		}, 10, 2 );

		foreach ( $case['early'] ?? [] as $plugin ) {
			$load( $plugin );
		}
		do_action( 'muplugins_loaded' );
		foreach ( $case['plugins'] as $plugin ) {
			$load( $plugin );
			do_action( 'plugin_loaded', $plugin );
		}
		$load_core();

		if ( isset( $case['hasher'] ) ) {
			$wp_hasher = new class() {
				public function HashPassword( string $p ): string { return "phpass:{$p}"; }
			};
			$out['hasher'] = wp_hash_password( ' x ' );
			unset( $GLOBALS['wp_hasher'] );
		}

		$out['by'] = str_starts_with( (string) ( new ReflectionFunction( 'wp_hash_password' ) )->getFileName(), realpath( $plugin_dir ) . '/includes/' ) ? 'argon2' : 'other';

		foreach ( $case['passwords'] ?? [ 'secret', 'in ner', 'secret ', ' secret', " \tsecret\r\n", '  ', 12345 ] as $password ) {
			$hash                              = wp_hash_password( $password );
			$out['info'][]                     = password_get_info( str_starts_with( $hash, '$wp' ) ? substr( $hash, 3 ) : $hash );
			$out['login'][ (string) json_encode( $password ) ] = wp_check_password( trim( (string) $password ), $hash );
		}

		$out['wrong']       = wp_check_password( 'wrong', wp_hash_password( 'secret' ) );
		$out['options_for'] = $GLOBALS['options_for'] ?? null;
		$out['too_long']    = wp_hash_password( str_repeat( 'x', 4097 ) );
		$out['longest']     = wp_check_password( str_repeat( 'x', 4096 ), wp_hash_password( str_repeat( 'x', 4096 ) ) );

		// Hashes from before: Argon2id without spaces, core's bcrypt.
		$out['old'] = wp_check_password( 'secret', password_hash( 'secret', PASSWORD_ARGON2ID, [ 'memory_cost' => 1024, 'time_cost' => 1 ] ) )
			&& wp_check_password( 'secret', '$wp' . password_hash( base64_encode( hash_hmac( 'sha384', 'secret', 'wp-sha384', true ) ), PASSWORD_BCRYPT, [ 'cost' => 5 ] ) );

		try {
			@wp_hash_password( [ 'x' ] );
			$out['array'] = 'hashed';
		} catch ( TypeError ) {
			$out['array'] = 'TypeError';
		}
	} catch ( Throwable $e ) {
		$out['error'] = get_class( $e ) . ': ' . $e->getMessage();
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

/** Boot a site with these plugins and return what the child process found out. */
function boot( array $case ): array {
	$raw = (string) shell_exec( implode( ' ', array_map( 'escapeshellarg', [ PHP_BINARY, __FILE__, (string) json_encode( $case ) ] ) ) );
	$out = json_decode( $raw, true );
	$out = is_array( $out ) ? $out : [ 'error' => 'no JSON from child: ' . substr( $raw, 0, 200 ), 'by' => null, 'info' => [], 'login' => [], 'old' => null, 'array' => null, 'php_errors' => [] ];

	$GLOBALS['all_php_errors'] = array_merge( $GLOBALS['all_php_errors'] ?? [], $out['php_errors'] );
	return $out;
}

/** Whether every password that was saved also opens the login. */
function all_log_in( array $r ): bool {
	return null === $r['error'] && [] !== $r['login'] && ! in_array( false, $r['login'], true );
}

function algos( array $r ): array {
	return array_values( array_unique( array_column( $r['info'], 'algoName' ) ) );
}

if ( ! defined( 'PASSWORD_ARGON2ID' ) || ! in_array( PASSWORD_ARGON2ID, password_algos(), true ) ) {
	echo "SKIP  this PHP has no Argon2id\n";
	exit( 0 );
}

foreach ( [
	'the only plugin'                              => [ 'plugins' => [ 'argon2' ] ],
	'between other plugins'                        => [ 'plugins' => [ 'a', 'argon2', 'z' ] ],
	'network-active, the site has plugins as well' => [ 'early' => [ 'argon2', 'n' ], 'plugins' => [ 'a', 'z' ] ],
	'network-active, the site has no plugins'      => [ 'early' => [ 'argon2', 'n' ], 'plugins' => [] ],
] as $title => $case ) {
	section( "This plugin is active: {$title}" );
	$r = boot( $case );
	chk( 'every saved password logs in, whatever the spaces around it', all_log_in( $r ), $r['error'] ?? json_encode( $r['login'] ) );
	chk( 'all of them are Argon2id hashes', [ 'argon2id' ] === algos( $r ), json_encode( algos( $r ) ) );
	chk( 'the options of other plugins still apply', 1024 === ( $r['info'][0]['options']['memory_cost'] ?? 0 ) && 'argon2id' === ( $r['options_for'] ?? '' ) );
	chk( 'a wrong password is still refused', false === ( $r['wrong'] ?? null ) );
	chk( 'hashes stored earlier still verify', true === $r['old'] );
	chk( 'the limit of 4096 bytes is that of core', '*' === ( $r['too_long'] ?? '' ) && true === ( $r['longest'] ?? null ) );
	chk( 'an array is refused, as in core', 'TypeError' === $r['array'], (string) $r['array'] );
}

section( 'Together with other plugins that deal with passwords' );
foreach ( [ 'loaded before' => [ 'pepper', 'argon2' ], 'loaded after' => [ 'argon2', 'pepper' ], 'loaded after, not last' => [ 'argon2', 'pepper', 'z' ] ] as $title => $plugins ) {
	$r = boot( [ 'plugins' => $plugins ] );
	chk( "a plugin with functions of its own, {$title}: they stay a pair", 'other' === $r['by'] && all_log_in( $r ), $r['error'] ?? json_encode( $r['login'] ) );
}
$r = boot( [ 'early' => [ 'argon2' ], 'plugins' => [ 'pepper' ] ] );
chk( 'the same if this plugin is network-active', 'other' === $r['by'] && all_log_in( $r ), $r['error'] ?? json_encode( $r['login'] ) );
$r = boot( [ 'plugins' => [ 'argon2', 'bcrypt' ] ] );
chk( "another plugin insists on bcrypt: the hashes have core's format", [ 'bcrypt' ] === algos( $r ) && all_log_in( $r ), $r['error'] ?? json_encode( [ algos( $r ), $r['login'] ] ) );
$r = boot( [ 'plugins' => [ 'argon2', 'z' ], 'hasher' => true ] );
chk( 'a hasher in $wp_hasher keeps its priority', 'phpass:x' === ( $r['hasher'] ?? '' ), (string) ( $r['hasher'] ?? '' ) );
$r = boot( [ 'plugins' => [ 'argon2', 'core-early' ], 'passwords' => [ 'secret' ] ] );
chk( "a plugin that loads core's pluggable.php itself causes no error", null === $r['error'] && all_log_in( $r ) && [ 'argon2id' ] === algos( $r ), (string) $r['error'] );

$core = getenv( 'WP_CORE' );
if ( $core ) {
	section( "Core's own function has not changed" );
	$source = (string) file_get_contents( rtrim( $core, '/' ) . '/wp-includes/pluggable.php' );
	preg_match( '/^\tfunction wp_hash_password\(.*?^\t}/ms', $source, $m );
	$code = '';
	foreach ( token_get_all( '<?php ' . ( $m[0] ?? '' ) ) as $token ) {
		if ( ! is_array( $token ) || ! in_array( $token[0], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true ) ) {
			$code .= is_array( $token ) ? $token[1] : $token;
		}
	}
	$sum = hash( 'sha256', $code );
	chk( 'includes/wp-hash-password.php follows the current version of core', 'bbe7ce2a72fea1301e46095aabfc379130e6e8ce6fa784b1affd4059057e8caf' === $sum, "now {$sum}; compare the two functions, then update this checksum" );
}

section( 'Hygiene' );
$errors = array_unique( $GLOBALS['all_php_errors'] );
chk( 'no PHP warning, notice or deprecation during the run', [] === $errors, implode( ' | ', $errors ) );

printf( "\n  %d passed, %d failed\n", $pass, $fail );
exit( $fail > 0 ? 1 : 0 );
