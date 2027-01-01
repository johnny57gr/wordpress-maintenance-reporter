# GitHub updates - Stable 1.0.0

Current Stable tag: v1.0.0; installable asset: maintenance-reporter-1.0.0.zip.
Release is Stable/Latest, not pre-release. Plugin basename remains
maintenance-reporter/maintenance-reporter.php. RC8.5's existing QA channel can
discover 1.0.0; after upgrade the runtime automatically uses the separate Stable
cache/channel and rejects flagged AND unflagged pre-release versions by default.
MAINTENANCE_REPORTER_PRERELEASE_UPDATES=true explicitly opts into QA;
false explicitly restricts Stable. No settings mutation or automatic installation
is forced. Existing native WordPress automatic-update preferences still apply.
Anonymous exact release assets only; no source-archive/tag/branch fallback.

Native RC8.5 upgrades retain initialization/history/settings/Client Access without
reactivation or rewriting the outgoing stamp. Active jobs and the offline format
retain the RC8.5 contract. Finish/discard jobs before downgrading to older runtimes
that do not understand verified-per-file-v1. No common atomic files/DB snapshot.
F12 CLOSED - VERIFIED; F03/F09 OPEN - ACCEPTED NON-BLOCKING. Older notes below
describe their historical releases; current approval supersedes their blockers.

---

# GitHub updates - RC8.5

Current pre-release: `v1.0.0-rc.8.5`, asset `maintenance-reporter-1.0.0-rc.8.5.zip`.
RC8.4 discovers it through the existing anonymous PUC/WordPress channel.
Native active updates preserve initialization, history, settings and Client Access.
New Compatible jobs use verified per-file capture with frozen paths, first-read
identity/size binding, complete range SHA-256 rereading before each file is sealed,
and final receipt coverage verification. Later live changes do not invalidate sealed
files. No point-in-time or common files/database snapshot is claimed. Existing
checkpoints retain their strict legacy source-verification contract; finish/discard
new RC8.5 jobs before downgrading. Safe exclusions, ACKs, readback and restore format
remain. F12 Live QA, F03 and F09 remain OPEN. No production installation authorized.

---

# GitHub updates - RC8.4

Current pre-release: `v1.0.0-rc.8.4`, asset `maintenance-reporter-1.0.0-rc.8.4.zip`.
RC8.3 discovers it through the existing anonymous PUC/WordPress channel. Native
active updates preserve initialization, history, settings and Client Access.
New Compatible jobs exclude only the configured WP Super Cache debug-log viewer,
with active-plugin/default-directory and strict basename checks. Frozen exclusions
remain visible in status/UI and manifest. RC8.3 diagnostics and integrity checks
remain unchanged. F12 Live QA, F03 and F09 remain OPEN.

---

# GitHub updates — RC8.3

Current pre-release contract: tag `v1.0.0-rc.8.3`, installation asset
`maintenance-reporter-1.0.0-rc.8.3.zip`, permanent plugin basename
`maintenance-reporter/maintenance-reporter.php`. RC8.2 follows the existing QA
channel and discovers RC8.3 through the same anonymous PUC/WordPress updater.
No auto-install preference, token requirement or fallback is added.

RC8.3 explicitly retains every earlier supported activation stamp and its own.
Native upgrade must initialize without reactivation or stamp rewriting while
preserving history, settings and Client Access. Cache exclusions apply only to
new Compatible jobs and are visible in their manifests. Finish/discard an active
F12 policy job before downgrading to a build without that policy.

F03 Direct Streaming, F09 incident attribution and F12 Live QA remain open.
This publication authorizes controlled testing, not production installation.
The channel and security contract below remains unchanged. Older release-specific
validation notes are historical and do not replace RC8.3 release evidence.

RC8.3 adds administrator-only relative source paths, failing checks and exact
metadata/SHA-256 diagnostics. Private checkpoint rollback retains the diagnostic
without advancing cursors or changing pending receipts/ACKs. Public logs and
client reports do not contain these details. Integrity and exclusions are unchanged.

---

# GitHub updates β€” RC7.1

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
unflagged RCs. RC7.2 is **1.0.0-rc.7.2**, not a stable release.

An administrator managing deployment may explicitly configure `wp-config.php`:

```php
define('MAINTENANCE_REPORTER_PRERELEASE_UPDATES', false); // Stable channel only.
// Set true instead to explicitly opt a stable installation into QA.
```

The value must be boolean `true` to opt in. No new settings UI or stored channel
preference is added. QA and stable updater caches use separate `mr_github_updates_*`
options, so changing channels cannot reuse an RC offer from the other channel.

## Release contract (publication requires owner approval)

- Tag: `v1.0.0-rc.7.2` (or the same version without `v`); mark this as a pre-release.
- Plugin header, `Bootstrap::VERSION`, release tag and installation asset version
  must agree. Update both version declarations for every future release.
- Upload **maintenance-reporter-1.0.0-rc.7.2.zip** as a GitHub Release asset.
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

## Initialization compatibility (F08)

Native WordPress replacement of an active plugin does not rerun its activation
hook. The stored plugin version records the last completed activation; it is not
a schema migration version. RC7.2 explicitly accepts the RC7 and RC7.1 activation
stamps, plus its own, only alongside all existing primary authority, exact schema,
dataset, active gate, initialization marker and normalized policy/digest checks.
Unknown stamps and incomplete or damaged initialization are rejected. Reading a
compatible installation never reactivates it, repairs it or rewrites metadata.
No database migration or security/permission relaxation is included.

## Validation boundary

The published RC7.1 Release/installation asset and anonymous SHA-256 download
were verified separately from the original intercepted-HTTP local checks. RC7.2
is a local F08 review candidate; no new GitHub tag or Release is approved.

F08 QA uses native WordPress ZIP installation, activation, upload replacement and
upgrader paths on fresh isolated PHP 8.2/8.3 WordPress installations. Its result
and remaining limits are recorded separately. No production installation or
hosting-wide compatibility certification is implied.

A running RC7.2 installation must not offer the older published RC7.1. A real
installed upgrade to a future published RC7.2/newer release remains a separate
step requiring owner approval. RC7 has no updater and needs an approved ZIP
installed manually first. **F03 remains OPEN**; these checks do not close
hosting Live QA. No RC8 UI/UX work is included.

Release-time activation stamp check: `python tools/check_activation_stamps.py`.
The ZIP builder enforces it. See [the compatibility rule and native upgrade gate](ACTIVATION-COMPATIBILITY.md).
