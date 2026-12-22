# JPKCom Enable Argon2

**Plugin Name:** JPKCom Enable Argon2  
**Plugin URI:** https://github.com/JPKCom/jpkcom-argon2  
**Description:** Enables ARGON2ID for password hashes.  
**Version:** 2.0.13  
**Author:** Jean Pierre Kolb <jpk@jpkc.com>  
**Author URI:** https://www.jpkc.com  
**Contributors:** JPKCom  
**Tags:** Security, Encryption, Password, WordPress, Argon2  
**Requires at least:** 6.9  
**Tested up to:** 7.2  
**Requires PHP:** 8.3  
**Network:** true  
**Stable tag:** 2.0.13  
**License:** GPL-2.0-or-later  
**License URI:** https://www.gnu.org/licenses/gpl-2.0.html  
**Update URI:** https://github.com/JPKCom/jpkcom-argon2

Enables ARGON2ID for password hashes.


## Description

Enables ARGON2ID for password hashes.

For more details visit: https://make.wordpress.org/core/2025/02/17/wordpress-6-8-will-use-bcrypt-for-password-hashing/


Existing password hashes are converted one by one, at each user's next successful login.


### Requirements

PHP must support Argon2id. bcrypt is the only algorithm every PHP build has, whatever its version. To check, run this with the PHP of your **web server** (the one on the command line can be a different build):

```php
var_dump( defined( 'PASSWORD_ARGON2ID' ) && in_array( PASSWORD_ARGON2ID, password_algos(), true ) );
```

If Argon2id is missing, the plugin has no effect: WordPress keeps its own password hashing (bcrypt by default), and a warning appears on the Dashboard and the Plugins screen.


### Memory per login

With PHP's defaults, creating or checking one Argon2id hash takes 64 MB of memory. That is intended: it is what makes guessing expensive. But the memory is allocated outside PHP's own memory management, so **`memory_limit` neither counts nor limits it**, and it only exists for the fraction of a second in which the hash is calculated. bcrypt needs practically none.

What matters is how many passwords are checked at the same moment. 30 parallel logins can take about 2 GB on top of what PHP needs anyway. Allow for that when you choose `pm.max_children`, above all in a container with a hard memory limit. Limiting login attempts, for example with [jpkcom-hide-login](https://github.com/JPKCom/jpkcom-hide-login), also limits this load.

If the server cannot afford it, reduce the memory with WordPress' own filter, for example in a must-use plugin. These values are the minimum OWASP recommends (19 MB, 2 passes):

```php
add_filter( 'wp_hash_password_options', function ( $options, $algorithm ) {
    if ( 'argon2id' === $algorithm ) {
        $options['memory_cost'] = 19456; // KiB
        $options['time_cost']   = 2;
        $options['threads']     = 1;
    }
    return $options;
}, 10, 2 );
```

Existing hashes follow at each user's next successful login. Until then, checking them takes as much memory as before.


### Documentation

**API Documentation:** Complete PHPDoc-generated API documentation is available at:
[https://jpkcom.github.io/jpkcom-argon2/docs/](https://jpkcom.github.io/jpkcom-argon2/docs/)


## Installation

1. In your admin panel, go to 'Plugins' > and click the 'Add New' button.
2. Click Upload Plugin and 'Choose File', then select the Plugin's .zip file. Click 'Install Now'.
3. Click 'Activate' to use the plugin right away.


## FAQ

### A user cannot log in although the password is correct

If the password was saved with a space (or another blank character) at the beginning or the end by version 2.0.13 or older, it cannot be used to log in: WordPress removes such spaces at the login, but the stored Argon2id hash contains them. This happened with passwords from registration forms of other plugins (WooCommerce, for example), the REST API and WP-CLI, not with those from the profile or the reset screen of WordPress.

Since 2.0.14 the spaces are removed when a password is saved, too. **Hashes that are already stored cannot be repaired**, because nobody can tell from a hash whether the password contained a space. These users have to reset their password once with "Lost your password?", or you set a new one for them. The new password may be the old one.

If another active plugin brings its own `wp_hash_password()`, or loads WordPress' `pluggable.php` before all plugins are loaded, that version is used instead and this plugin cannot remove the spaces.

### Users cannot log in after a server move or a PHP change

PHP without Argon2id cannot verify Argon2id hashes, so WordPress reports a wrong password even though it is correct. This plugin cannot change that. Either enable Argon2id in PHP again, or have the affected users reset their password with "Lost your password?"; the new hash then uses bcrypt. With WP-CLI:

```bash
wp user update <user> --user_pass='<new password>' --skip-plugins=jpkcom-argon2
```

`--skip-plugins` matters if the PHP on the command line supports Argon2id and the PHP of the web server does not: without it, WP-CLI stores another hash the website cannot verify.

### What happens when I deactivate the plugin?

Nobody is locked out as long as PHP supports Argon2id: WordPress still verifies the Argon2id hashes and converts each one back to bcrypt at the user's next successful login.


## Changelog

### 2.0.14 (unreleased)
* Fixed: a password saved with a space at the beginning or the end could never be used to log in. WordPress removes such spaces at every login, but when saving only for its own algorithm bcrypt, not for Argon2id. Registration forms of other plugins, the REST API and WP-CLI were affected; the profile and the reset screen of WordPress were not. The plugin now provides a `wp_hash_password()` that removes them for Argon2id as well. If another plugin brings its own version of this function, that one is used, as before
* Note: passwords that were saved with such a space by an older version stay unusable, since a hash cannot be corrected. The users concerned have to reset their password once
* Docs: how much memory a login takes with Argon2id, why `memory_limit` does not cover it, and how to reduce it
* Fixed: every JPKCom plugin looked up the address of the update server on every page view. That normally takes milliseconds, but while the name service (DNS) of the server did not answer, each plugin delayed every page by up to ten seconds. The lookup now only happens when updates are actually requested (updater 1.5.2)
* Fixed: after a failed request to the update server, "View details" and a clicked update of a JPKCom plugin were refused for up to an hour with a message about a failed security verification, and `wp plugin update <plugin>` answered "already updated". All three now ask the server again, and say that the update information is not available if that is the reason; `wp plugin update <plugin>` then ends with an error (exit code 1) instead of success. The checksum check of every package is unchanged
* Added: "Check again" on the Updates screen now also asks for new versions of the JPKCom plugins. Until now a new release could take up to 30 hours to appear there

### 2.0.13
* Fixed: on a PHP build without Argon2id every login with the correct password ended in a fatal error (HTTP 500), because the plugin used the constant `PASSWORD_ARGON2ID` without checking for it. The plugin now leaves WordPress' own algorithm in place there
* Added: a warning on the Dashboard and the Plugins screen (also in the network admin) if PHP does not support Argon2id
* Docs: requirements, and how to recover when a server move leaves Argon2id hashes PHP cannot verify

### 2.0.12
* Fixed: a JPKCom plugin installed as a Git worktree or submodule, where `.git` is a file rather than a folder, is now recognised as a version-control checkout and is no longer offered the release package, which would have replaced the working tree. WordPress 7.2's own automatic updater checks the same way (updater 1.5.1)
* Changed: `Tested up to` raised to WordPress 7.2 (tested against 7.2-RC6), and tested with WP-CLI 3.0.1

### 2.0.11
* Added: updates for inactive JPKCom plugins. WordPress never runs the code of a deactivated plugin, so its own updater never ran and it was never offered an update. Every JPKCom plugin now ships updater 1.5.0; one copy answers for all installed JPKCom plugins, active or not, with the update row, the icon and "View details". The SHA-256 check applies to an inactive plugin exactly as to an active one. On multisite, at least one JPKCom plugin must be network-active or active on the main site
* Security: the stored list of plugin updates no longer contains JPKCom download URLs; they are added back only while a JPKCom updater is loaded, so a request without one cannot install an unverified package. The checksum check now also verifies a package another plugin supplied instead of accepting it, and recognises every GitHub address of a release file
* Changed: plugins installed as a Git (or other version-control) checkout or in a renamed folder are told about a new release but never updated automatically, because an update would delete the checkout or the renamed folder. Update information is fetched only for users who can update plugins, in WordPress's update cron and in WP-CLI, never for anonymous visitors

### 2.0.10
* Added: a plugin icon. The update manifest now points WordPress to the JPKCom logo, so the Updates screen (Dashboard → Updates) shows it next to this plugin instead of the generic pattern wordpress.org generates from the slug

### 2.0.9
* Security: the plugin header now carries `Update URI: https://github.com/JPKCom/jpkcom-argon2`. Without it, WordPress also asks wordpress.org for updates under this plugin's slug, so a same-named plugin published there with a higher version would be offered as an update of this one. With the header, wordpress.org answers nothing for this plugin and updates come only from this repository
* Changed: the updater keeps its manifest cache, its failure marker and its fetch lock in site transients. On multisite the network now fetches the manifest once instead of once per site; on a single site nothing changes. The old per-site entries expire on their own within a day
* Changed: the release workflow downloads phpDocumentor from a fixed GitHub release and verifies its SHA-256 before running it, instead of executing whatever phpdoc.org serves that day. No effect on the shipped plugin
* CI: `shivammathur/setup-php` pinned to 2.40.0

### 2.0.8
* Changed: the update manifest generator now defaults a missing `Network:` header to false instead of true, matching WordPress' own default. No change for this plugin, which declares `Network: true` explicitly
* CI: the lint and guard workflow now also runs on pushes to `main`. It only covered pull requests, so a direct push with bypass rights skipped every check
* Changed: comments, workflow step names and CI output across the repository are now English throughout, and the developer notes in `CLAUDE.md` were translated and trimmed. No effect on the shipped plugin

### 2.0.7
* Changed: `Tested up to` raised to WordPress 7.1
* Changed: the bundled updater's runtime floor now matches the plugin's own minimum. It bailed out below WordPress 6.8 while the plugin header has required 6.9 for several releases, so the check could never fire on a supported installation
* CI: the release manifest's fallback values for `requires` and `tested` now say 6.9 and 7.1. They only apply when the README metadata cannot be read, but a stale fallback would have published a minimum the plugin no longer supports

### 2.0.6
* Added: plugin banners (`assets/banner-1544x500.avif`, `assets/banner-772x250.avif`) — a plain `#3c4955` surface with no lettering. The update manifest already advertised these two URLs, but nothing was published under them, so the plugin card in wp-admin had a broken banner

### 2.0.5
* CI: the release step no longer copies the staging directory into itself, so the ZIP has no empty `jpkcom-argon2/jpkcom-argon2/` folder
* CI: bumped the pinned GitHub Actions (checkout v7.0.1, setup-python v7.0.0, action-gh-release v3.0.2, fetch-metadata v3.1.0), still pinned to full commit SHAs

### 2.0.4
* Security: update packages are now verified *before* installation — the verified file is handed to WordPress instead of being downloaded a second time, so the bytes that were checked are the bytes that get installed
* Security: a missing or unfetchable SHA-256 checksum now aborts the update instead of installing unverified code (previously it silently skipped verification)
* Security: pinned every GitHub Action to a full commit SHA and added Dependabot with a 7-day cooldown, so a moved tag can no longer change the release build
* Security: tightened which download the updater claims, so sibling plugins cannot match each other's package
* Fixed: `sprintf()` calls in the updater bound named arguments to a variadic parameter, which raises `ArgumentCountError` on PHP 8.3
* Fixed: the "View Details" modal could fail with a `TypeError` when the manifest omitted `requires_plugins`
* Performance: a failed manifest fetch is now cached for an hour instead of being retried on every admin request
* Added: CI workflow on every pull request (PHP lint, named-argument check, YAML validation, action-pinning guard)

### 2.0.3
* Docs: linked the published PHPDoc API documentation

### 2.0.2
* Added secure self-hosted plugin updates via GitHub with SHA256 checksum verification
* Added an automated release workflow (builds the ZIP, generates the manifest and deploys to gh-pages on tag push)
* Raised the minimum WordPress version to 6.9 and "Tested up to" to WordPress 7.0
* Switched license metadata to the SPDX identifier `GPL-2.0-or-later` with the HTTPS license URI
* Added PHPDoc-generated API documentation, built and deployed to gh-pages on release
* Hardening: enabled `declare(strict_types=1)`

### 2.0.1
* Fix Stable tag

### 2.0.0
* Added README.md
* Plugin meta data update

### 1.0.0
* Initial Release
