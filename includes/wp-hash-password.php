<?php
/**
 * Replacement for core's pluggable wp_hash_password().
 *
 * wp_authenticate() trims every password before it is checked. Core's
 * wp_hash_password() trims only for phpass and bcrypt; for any other algorithm it
 * hashes the password as given. With Argon2id, a password saved with a space at
 * the beginning or the end could therefore never be used to log in.
 *
 * This is core's function as of WordPress 6.9 to 7.2 with that one difference. It
 * is loaded by jpkcom_argon2_provide_hash_function(), and only if nobody else has
 * defined the function. CLAUDE.md says how to check it against a new WordPress.
 *
 * @package JPKComArgon2
 * @since 2.0.14
 */

declare(strict_types=1);

if ( ! defined( constant_name: 'WPINC' ) ) {
	die;
}

if ( ! function_exists( 'wp_hash_password' ) ) {
	/**
	 * Creates a hash of a plain text password.
	 *
	 * @since 2.0.14
	 *
	 * @global PasswordHash $wp_hasher phpass object.
	 *
	 * @param mixed $password Plain text user password to hash.
	 *
	 * @throws TypeError If the password is an array, as in core.
	 *
	 * @return string The hash string of the password.
	 */
	function wp_hash_password( #[\SensitiveParameter] $password ) {
		global $wp_hasher;

		// Core has no strict types: a number is hashed as its digits there. A cast
		// would also turn an array into the password "Array", which core refuses.
		if ( is_array( $password ) ) {
			throw new \TypeError( 'wp_hash_password(): Argument #1 ($password) must be of type string, array given' );
		}

		$password = (string) $password;

		if ( ! empty( $wp_hasher ) ) {
			return $wp_hasher->HashPassword( trim( $password ) );
		}

		if ( strlen( $password ) > 4096 ) {
			return '*';
		}

		/** This filter is documented in wp-includes/pluggable.php */
		$algorithm = apply_filters( 'wp_hash_password_algorithm', PASSWORD_BCRYPT );

		/** This filter is documented in wp-includes/pluggable.php */
		$options = apply_filters( 'wp_hash_password_options', array(), $algorithm );

		if ( PASSWORD_BCRYPT !== $algorithm ) {
			// The difference to core: trimmed, as wp_authenticate() does.
			return password_hash( trim( $password ), $algorithm, $options );
		}

		// Core's own format for bcrypt, in case another plugin has the last word on
		// the algorithm.
		$password_to_hash = base64_encode( hash_hmac( 'sha384', trim( $password ), 'wp-sha384', true ) );

		return '$wp' . password_hash( $password_to_hash, $algorithm, $options );
	}
}
