# GitHub updates — RC7.1

Repository and Update URI: https://github.com/johnny57gr/wordpress-maintenance-reporter

The bundled, pinned Plugin Update Checker **6.0** uses the native WordPress HTTP,
update transient, Plugins/Updates interface and upgrader. No token, credentials,
custom update server, Composer install or hosting service is needed. It checks
approximately every 12 hours using WP cron/admin traffic. The Plugins screen also
offers PUC's nonce/capability-protected **Check for updates** action. Existing
WordPress permissions and automatic-update preferences apply; auto-installation
is not enabled by this plugin.

## Channels

An installed `-rc`, `-alpha` or `-beta` version defaults to the QA channel.
Stable installed versions default to stable releases only. Stable filtering checks
both GitHub's prerelease flag and the version suffix, including accidentally
unflagged RCs. RC7.1 is **1.0.0-rc.7.1**, not a stable release.

An administrator managing deployment may explicitly configure `wp-config.php`:

```php
define('MAINTENANCE_REPORTER_PRERELEASE_UPDATES', false); // Stable channel only.
// Set true instead to explicitly opt a stable installation into QA.
```

The value must be boolean `true` to opt in. No new settings UI or stored channel
preference is added. QA and stable updater caches use separate `mr_github_updates_*`
options, so changing channels cannot reuse an RC offer from the other channel.

## Release contract (publication requires owner approval)

- Tag: `v1.0.0-rc.7.1` (or the same version without `v`); mark this as a pre-release.
- Plugin header, `Bootstrap::VERSION`, release tag and installation asset version
  must agree. Update both version declarations for every future release.
- Upload **maintenance-reporter-1.0.0-rc.7.1.zip** as a GitHub Release asset.
  The single root directory must be `maintenance-reporter/`, with
  `maintenance-reporter.php` inside. Preserve this slug and directory permanently.
- Only a completed, nonempty asset from this repository at the exact expected
  release download URL is accepted. Duplicate matching assets are rejected.
- Drafts, non-version tags, older/equal versions, mismatched remote headers and
  releases without the exact installation asset are ignored. There is **no**
  fallback to automatic source archives, tags or branch downloads, even on HTTP
  failure, 404 or unauthenticated GitHub rate limiting.
- Selection examines up to 100 recent releases in GitHub API order. Keep current
  eligible releases within that window. GitHub API availability/rate limits and
  working outbound HTTPS remain requirements.

The updater writes only its own cache and WordPress scheduling/update metadata;
it does not migrate plugin tables, change users/roles, settings or backup code.
PUC removes its cron hook on deactivation. As with other WordPress plugins,
normal native installation and update capture run through existing lifecycle hooks.

## Validation boundary

Local checks use intercepted GitHub HTTP responses on existing isolated WordPress
7.1.5 sites under PHP 8.2/8.3. They exercise PUC discovery, rejection/failure paths
and actual native update metadata injection. They do not download from a published
project Release and do not install an update on a live site. The installable ZIP
is independently checked for CRC, entry bytes, licenses and fixed root path.

After owner approval and publication, separately test real unauthenticated GitHub
discovery, asset download and native installation from RC7.1 to a newer approved
QA release. An RC7 installation has no updater and needs the RC7.1 ZIP installed
manually first. Confirm unchanged plugin basename, data/settings/permissions and
backup smoke behavior after that real update. **F03 remains OPEN**; GitHub updater
tests do not close affected-hosting Live QA. No RC8 UI/UX work is included.
