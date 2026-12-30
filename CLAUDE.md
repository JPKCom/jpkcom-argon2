# JPKCom Enable Argon2 – Developer Reference

## Plugin Overview

Switches WordPress password hashing to **Argon2id** by filtering `wp_hash_password_algorithm` to return `PASSWORD_ARGON2ID`. New and re-saved password hashes use Argon2id if the PHP build supports it; otherwise the plugin leaves the algorithm alone and warns in wp-admin.

- **Text Domain:** none declared (defaults to slug `jpkcom-argon2`)
- **Min PHP:** 8.3 | **Min WP:** 6.9
- **Network:** `true` (can be network-activated)

---

## Architecture

```
Main file (jpkcom-argon2.php)
├── declare(strict_types=1)
├── Plugin header (Network: true)
├── JPKCOM_ARGON2_VERSION constant
├── init @ priority 5: boot JPKComGitPluginUpdater
├── jpkcom_argon2_is_supported(): constant defined AND listed in password_algos()
├── add_filter wp_hash_password_algorithm → PASSWORD_ARGON2ID, or the incoming algorithm if unsupported
├── muplugins_loaded / plugin_loaded → jpkcom_argon2_provide_hash_function(): wp_hash_password() that trims
└── admin_notices / network_admin_notices → jpkcom_argon2_unsupported_notice()
```

Intentionally minimal: one filter, one support check, one replaced core function, one notice, plus the shared updater bootstrap.

**WordPress does not fall back on its own.** bcrypt is the only algorithm every PHP build has; Argon2id is optional in every PHP version: it comes from libargon2 (compiled in), the sodium extension (if loaded) or, since PHP 8.4, OpenSSL 3.2+ (`--with-openssl-argon2`). Core applies `wp_hash_password_algorithm` in `wp_hash_password()` and, on every successful login, in `wp_password_needs_rehash()`. Up to 2.0.12 the callback used the constant unchecked, so on a PHP build without Argon2id every correct login ended in a fatal error (HTTP 500), while a wrong password still got the normal error message. Never reference `PASSWORD_ARGON2ID` outside `jpkcom_argon2_is_supported()`'s guard.

Passing the algorithm through cannot help accounts that already have an Argon2id hash: PHP without Argon2id cannot verify it, so those users have to reset their password. The notice says so.

**Why `wp_hash_password()` is replaced (2.0.14).** `wp_authenticate()` trims every password, but core's `wp_hash_password()` trims only for phpass and bcrypt. With Argon2id a password saved with an outer space (REST, `wp_create_user()`, `wp_set_password()`, WooCommerce's registration) never matched at the login. The cause is in core, but only a plugin like this one triggers it. `includes/wp-hash-password.php` is core's function with `trim()` in the branch for other algorithms. Hooks after saving would miss callers that write the hash themselves.

- **It is defined after the last active plugin, not when this plugin loads.** Between the last `plugin_loaded` and `pluggable.php` core fires no other hook, hence the comparison with the end of the plugin list, and `muplugins_loaded` for a network without plugins on the site. A plugin that loads later may bring its own `wp_hash_password()` with a matching `wp_check_password()` (a pepper, for example). Taking its place would lock out everybody who saves a password from then on, which is far worse than the space.
- **Limits, stated in the README:** whoever defines the function first wins. That includes a plugin that loads `wp-includes/pluggable.php` itself while plugins are loading; core's version then stays, with the old behaviour. Defining ours earlier would help there, but at the price above.
- Stored hashes with outer spaces cannot be recognised or repaired; those users need a reset.
- **The copy has to follow core.** For every new WordPress version run `WP_CORE=/path/to/wordpress php tests/test-hash-password.php`. It compares a checksum of core's function (the same in 6.9, 7.0 and 7.2); if it differs, carry the change over and update the checksum. CI has no WordPress and skips this check.

**Memory:** an Argon2id hash takes 64 MB outside `memory_limit` with PHP's defaults. The README explains that to operators; the default stays, on purpose.

---

## Constants

| Constant | Value | Purpose |
|----------|-------|---------|
| `JPKCOM_ARGON2_VERSION` | matches the header `Version:` | Plugin version (sync with header/README/phpdoc.xml) |

---

## File Structure

```
jpkcom-argon2/
├── jpkcom-argon2.php             ← Main: header, constant, filter, updater bootstrap
├── includes/
│   ├── wp-hash-password.php      ← Core's wp_hash_password(), trimming for every algorithm
│   └── class-plugin-updater.php  ← GitHub auto-updater (namespace: JPKComArgon2GitUpdate)
├── .github/workflows/release.yml ← Build ZIP, manifest, PHPDoc, deploy to gh-pages (on tag push)
├── tests/
│   ├── test-algorithm.php        ← Filter and notice with and without Argon2id (red against 2.0.12)
│   ├── test-hash-password.php    ← Outer spaces, load order, foreign functions (red against 2.0.13)
│   └── test-updater-family.php   ← Shared updater suite, identical in every JPKCom plugin
├── phpdoc.xml                    ← phpDocumentor config
├── README.md                     ← Public readme (source for the WP plugin modal)
├── CLAUDE.md                     ← This file
├── LICENSE                       ← GPL-2.0-or-later
└── .gitignore
```

---

## Plugin Updater

**Family updates (updater 1.5.0).** WordPress only runs the code of active plugins, so the updater copy inside an inactive JPKCom plugin never runs and that plugin was never offered an update. Since 1.5.0 every copy registers in a shared registry (`$GLOBALS['jpkcom_git_updater_registry']`); the copy with the highest `UPDATER_VERSION` is elected leader (ties: the first registered) and serves every installed JPKCom plugin, active or inactive. A plugin counts as JPKCom when its Plugin URI is `https://github.com/JPKCom/<slug>` and it sits in the canonical `<slug>/<slug>.php` layout. The leader provides the update rows with icons, "View details" and the SHA-256 gate (`upgrader_pre_download` at priority `PHP_INT_MAX - 100`, which also hashes a package an earlier filter supplied instead of trusting it). All other 1.5+ copies stay passive; a plugin whose pre-1.5 copy is loaded keeps serving itself and the leader leaves it alone.
- Package URLs are removed before the update transient is stored (`pre_set_site_transient_update_plugins`) and re-injected on read. A request in which no 1.5+ copy is loaded therefore finds an empty package and core refuses the update ("Update package not available") instead of installing an unverified ZIP.
- Version-control checkouts (`.git`, `.svn`, `.hg`, `.bzr` as a directory **or a file** - in a Git worktree or submodule `.git` is a file; since updater 1.5.1, like WordPress 7.2's automatic updater; only the plugin's own directory, not its parents; core's `automatic_updates_is_vcs_checkout` filter applies) and renamed folders (e.g. `<slug>-main`) are told about a new release but never get a package (core shows "Automatic update is unavailable for this plugin", and the gate refuses an update through a stale row with core's `no_package` error): an update would wipe the working tree, or unpack into `<slug>/` and orphan the active plugin.
- Installs without a plugin name (`wp plugin install <url>`, the details modal) are claimed by the asset's file name `<slug>.zip`, as in 1.4, so every URL GitHub serves for a release asset (`releases/latest/download/`, any case, `www.`, `http`, a query string) must match the manifest checksum.
- Manifests are fetched while rendering update data only for users with `update_plugins`, in cron and in WP-CLI; an interactive request fetches at most 5 uncached manifests, and a host breaker (`jpk_git_update_host_fail`, 15 min) stops further reads after a transport error, a 429/5xx or a fetch slower than 3 s. Installs, updates and the details modal always may fetch: since 1.5.2 also within the hour after a failed fetch (`…_fail` holds back reads only), and an unreachable manifest is reported neutrally, not as a security problem. Core deletes the stored update data after a failed update, too, so a second click would find no row and answer "The plugin is at the latest version", and `wp plugin update <plugin>` "already updated"; for the plugin an update request or that command names (`is_update_requested()`; not `--all`, `--dry-run`, `--version`) the read may therefore ask like an action, and without an answer it adds a row without package for this request only. After an action got no answer from the host, the rest of that request does not ask again. The manifest cache (`jpk_git_update_<md5(slug)>`, shared with older copies) lives 24–30 h, spread per plugin.
- Multisite: at least one JPKCom plugin with updater 1.5+ must be network-active or active on the main site. A plugin that is active only on a subsite cannot serve updates (nothing is offered; nothing unverified is installed).
- **No DNS lookup outside a real request (1.5.2).** `wp_http_validate_url()` calls `gethostbyname()`, which PHP does not cache; the constructor used it in every request, so ten plugins cost ten lookups per page view and about 10 s each with a dead resolver, and then no copy registered - no checksum gate either. The constructor compares the manifest URL with `https://jpkcom.github.io/<slug>/plugin_<slug>.json` as text; package, banner and icon URLs are checked by pattern. The resolved address is still checked by `wp_safe_remote_get()` and `download_url()` at the moment of the request. Do not bring `wp_http_validate_url()` back into the class.
- **"Check again" (1.5.2)** (`load-update-core.php` with `force-check=1`, `update_plugins`, at most once a minute because the link has no nonce) lifts the failure markers and replaces every member's cached manifest in that request, starts no fetch after 12 s and stops at the host breaker. Slugs not reached stay in the site transient `jpk_git_update_recheck` (`at`, `due`); normal reads and cron fetch them under their usual limits, and the next click starts with them. A cached manifest is replaced, never deleted: a known update stays on offer when the host is down. A plugin whose loaded copy is older than 1.5 is not covered.
- Covered by `tests/test-updater-family.php`, identical in every JPKCom plugin (272 checks, red against 1.4.0; the three Git-worktree checks are red against 1.5.0, the sections marked 1.5.2 against 1.5.1; `UPDATER_OLD_FILE=<older updater>` also runs a real older copy beside it, in both load orders). Measured live on WordPress 7.1.3, single site and multisite.

- **Namespace:** `JPKComArgon2GitUpdate\JPKComGitPluginUpdater`
- **Manifest URL:** `https://jpkcom.github.io/jpkcom-argon2/plugin_jpkcom-argon2.json`
- Shared JPKCom updater (downstream copy of upstream `jpkcom-post-filter`; do not edit per-plugin). SHA256 verification, `wp_safe_remote_get()`, URL validation, race-condition lock, 24 h cache, timing-safe `hash_equals()`. Checksum verification is **mandatory**: a missing or unfetchable `checksum_sha256` aborts the update instead of installing unverified code. The verified temp file is returned from `upgrader_pre_download`, so WordPress installs exactly the bytes that were hashed (no second download). Failed manifest fetches are negatively cached for 1 h.
- Hooks: `plugins_api`, `site_transient_update_plugins`, `pre_set_site_transient_update_plugins` (priority `PHP_INT_MAX`), `upgrader_process_complete`, `deleted_plugin`, `upgrader_pre_download` (priority `PHP_INT_MAX - 100`).

---

## Release Workflow

**Actions are pinned to commit SHAs.** Every `uses:` line in `.github/workflows/` references a 40-character commit SHA instead of a tag (`@v4`), with the version as a trailing comment. A tag is a movable pointer and can be repointed; a SHA cannot. Since the release workflow builds the plugin ZIP **and** the SHA256 checksum the auto-updater trusts, a compromised action would ship a tampered ZIP together with a matching checksum — the checksum secures the transport, the pinning secures the build. `.github/dependabot.yml` keeps the pins current weekly in one combined PR; when updating, always change the SHA *and* the version comment together.

**CI** (`.github/workflows/ci.yml`) runs on every pull request *and* on every push to `main` — a required status check only covers pull requests, so a direct push with bypass rights would otherwise skip the checks entirely. It runs `php -l` over all PHP files; flags invalid named arguments to internal PHP functions (catches `sprintf(format:, values:)` → `ArgumentCountError`, which `php -l` does not see); validates the YAML of every `.github` file; asserts every action is pinned to a 40-character commit SHA; and executes `tests/test-*.php` where present. It also checks that the version is the same everywhere (`.github/check-versions.sh`, identical in every JPKCom plugin). **A tag is built only after these checks:** `release.yml` calls this workflow first (`workflow_call`), and its build stops before anything is published unless the tag equals all version places and the changelog has no "unreleased" heading left. **Everything is built and checked before anything is published:** `.github/release-manifest.py` reads the metadata only above the first `## ` heading of `README.md`, writes all JSON with `json.dumps()` and compares the finished manifest with the tag and the ZIP; only the upload and the deployment follow. Until December 2026 the manifest was put together as text after the release was public, and one double quote in a `**Word:** text` line anywhere in the README would have left a public version that no site is ever offered. If the upload or the deployment fails, "Re-run failed jobs" on that run completes the release, no new version needed: the same commit gives the same ZIP and checksum. Do that only for the newest tag; the run of an older one would deploy the older manifest. Covered by `tests/test-release-checks.php`, identical in every JPKCom plugin.

**Dependabot auto-merge** (`.github/workflows/dependabot-auto-merge.yml`) merges only `semver-patch` and `semver-minor`, and only PRs from `dependabot[bot]` in this repo — never from forks. Major updates get a comment and stay manual. Two repo settings are prerequisites, otherwise this is useless or outright dangerous: "Allow auto-merge" must be enabled, and branch protection must list `CI / Lint & Guards` as a **required status check** — without it `gh pr merge --auto` merges *immediately*, since there is nothing left to wait for. Together with `cooldown: default-days: 7` no action release is adopted during its first week.

Triggered by **pushing a `v*` tag**; the workflow creates the GitHub release automatically. Pipeline: setup PHP/Python/Pandoc/GraphViz → README metadata → slug-named ZIP → SHA256 → `plugin_<slug>.json` manifest → PHPDoc → check of the finished manifest against the tag and the ZIP → upload ZIP + `.sha256` → deploy to `gh-pages`. The documentation page (`index.html` there) is README.md through `.github/docs-page.html` and `.github/docs-page.lua`, styled by [JPKCSS](https://jpkcom.github.io/jpkcss/); both files are identical in every JPKCom plugin.

---

## Security Checklist

- `declare(strict_types=1)` in every PHP file
- The algorithm filter returns `PASSWORD_ARGON2ID` only if `password_algos()` lists it, otherwise the incoming value unchanged
- Updater: SHA256 verification + URL validation (audited separately)

---

## Release Checklist

1. Bump version in: header `Version:` + `Stable tag:`, `JPKCOM_ARGON2_VERSION`, `README.md`, `phpdoc.xml`
2. New WordPress version? Run `tests/test-hash-password.php` with `WP_CORE` (see Architecture)
3. Add a `### x.y.z` block to `## Changelog` in `README.md`
4. Commit, tag `vx.y.z`, push the tag → the workflow builds and publishes everything
