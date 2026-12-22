<?php
/*
Plugin Name: JPKCom Enable Argon2
Plugin URI: https://github.com/JPKCom/jpkcom-argon2
Description: Enables ARGON2ID for password hashes.
Version: 2.0.13
Author: Jean Pierre Kolb <jpk@jpkc.com>
Author URI: https://www.jpkc.com
Contributors: JPKCom
Tags: Security, Encryption, Password, WordPress, Argon2
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.3
Network: true
Stable tag: 2.0.13
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Update URI: https://github.com/JPKCom/jpkcom-argon2
*/

declare(strict_types=1);

if ( ! defined( constant_name: 'WPINC' ) ) {
	die;
}


/**
 * Plugin Constants
 *
 * @since 2.0.2
 */
if ( ! defined( 'JPKCOM_ARGON2_VERSION' ) ) {
    define( 'JPKCOM_ARGON2_VERSION', '2.0.13' );
}


/**
 * Initialize Plugin Updater
 *
 * Loads and initializes the GitHub-based plugin updater with SHA256 checksum verification.
 *
 * @since 2.0.2
 *
 * @return void
 */
add_action( 'init', static function (): void {
    $updater_file = plugin_dir_path( __FILE__ ) . 'includes/class-plugin-updater.php';

    if ( file_exists( $updater_file ) ) {
        require_once $updater_file;

        if ( class_exists( 'JPKComArgon2GitUpdate\\JPKComGitPluginUpdater' ) ) {
            new \JPKComArgon2GitUpdate\JPKComGitPluginUpdater(
                plugin_file: __FILE__,
                current_version: JPKCOM_ARGON2_VERSION,
                manifest_url: 'https://jpkcom.github.io/jpkcom-argon2/plugin_jpkcom-argon2.json'
            );
        }
    }
}, 5 );

/**
 * Whether this PHP build can create and verify Argon2id hashes.
 *
 * The constant alone is not enough: password_algos() lists the algorithms that
 * are really registered. bcrypt is the only one every PHP build has.
 *
 * @since 2.0.13
 *
 * @return bool True if Argon2id is available.
 */
function jpkcom_argon2_is_supported(): bool {
    return defined( 'PASSWORD_ARGON2ID' ) && in_array( PASSWORD_ARGON2ID, password_algos(), true );
}

/**
 * Set the WordPress password hashing algorithm to Argon2id.
 *
 * Without Argon2id in PHP the algorithm is passed through unchanged. Core applies
 * this filter on every successful login (wp_password_needs_rehash()), so an
 * undefined constant here would turn each of them into a fatal error.
 *
 * @since 1.0.0
 * @since 2.0.13 Passes the algorithm through if PHP does not support Argon2id.
 *
 * @param mixed $algorithm The algorithm chosen so far (core: PASSWORD_BCRYPT).
 *
 * @return mixed PASSWORD_ARGON2ID, or the unchanged algorithm.
 */
add_filter( 'wp_hash_password_algorithm', static fn( mixed $algorithm ): mixed => jpkcom_argon2_is_supported() ? PASSWORD_ARGON2ID : $algorithm );

/**
 * Provide a wp_hash_password() that trims the password for Argon2id as well.
 *
 * Core trims it only for bcrypt, but at every login; see
 * includes/wp-hash-password.php.
 *
 * Runs after the last active plugin, right before WordPress loads its own version.
 * Another plugin may bring a function of its own, usually together with a matching
 * wp_check_password(). If this one took its place, every password saved from then
 * on would be refused at login.
 *
 * @since 2.0.14
 *
 * @param mixed $plugin Full path of the plugin that has just been loaded, or
 *                      an empty string on `muplugins_loaded`.
 *
 * @return void
 */
function jpkcom_argon2_provide_hash_function( mixed $plugin = '' ): void {
    // Core reads the list once, before it loads the first plugin.
    static $plugins = null;

    if ( '' === $plugin ) {
        // Active for the network or as a must-use plugin, and no others follow.
        $is_last = [] === wp_get_active_and_valid_plugins();
    } else {
        $plugins ??= wp_get_active_and_valid_plugins();
        $is_last   = end( $plugins ) === $plugin;
    }

    // The file may be gone for a moment while the plugin is being updated.
    $file = __DIR__ . '/includes/wp-hash-password.php';

    if ( $is_last && jpkcom_argon2_is_supported() && is_file( $file ) ) {
        require_once $file;
    }
}
add_action( 'muplugins_loaded', 'jpkcom_argon2_provide_hash_function' );
add_action( 'plugin_loaded', 'jpkcom_argon2_provide_hash_function', PHP_INT_MAX );

/**
 * Warn on the Dashboard and Plugins screens if PHP does not support Argon2id.
 *
 * @since 2.0.13
 *
 * @return void
 */
function jpkcom_argon2_unsupported_notice(): void {
    if ( jpkcom_argon2_is_supported() || ! current_user_can( 'activate_plugins' ) ) {
        return;
    }

    if ( ! in_array( get_current_screen()?->id, [ 'dashboard', 'plugins', 'dashboard-network', 'plugins-network' ], true ) ) {
        return;
    }

    wp_admin_notice(
        '<strong>JPKCom Enable Argon2:</strong> PHP on this server does not support Argon2id. The plugin therefore has no effect, and WordPress keeps its own password hashing (bcrypt by default). Passwords that are already stored as Argon2id hashes cannot be checked here: those users have to reset their password.',
        [ 'type' => 'warning' ]
    );
}
add_action( 'admin_notices', 'jpkcom_argon2_unsupported_notice' );
add_action( 'network_admin_notices', 'jpkcom_argon2_unsupported_notice' );
