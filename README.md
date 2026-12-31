# WordPress Maintenance Reporter

Maintenance history, private monthly reports and browser-delivered backups for
WordPress administrators.

**Version: 1.0.0-rc.8.2 — QA pre-release.**
F12 caching compatibility passed local QA. F03 Direct Streaming, F09 hosting
incident attribution and F12 affected-host Live QA remain open. No production
installation or general hosting compatibility certification is included.

Download the reviewed [RC8.2 installation ZIP](https://github.com/johnny57gr/wordpress-maintenance-reporter/releases/download/v1.0.0-rc.8.2/maintenance-reporter-1.0.0-rc.8.2.zip).
See [RC8.2 release notes](docs/RELEASE-NOTES.md) and the
[cache exclusion/restore rules](docs/PUBLIC-RESTORE.md).

## Features

- Observe WordPress core, plugin and theme updates and retain operation evidence.
  Missing or ambiguous evidence remains unknown; observations are not a complete
  audit of every possible change to a site.
- Record manual maintenance work and backup information alongside update history.
- Review an administrator dashboard and history, and generate monthly HTML
  reports with browser Print / Save as PDF styling.
- Grant selected WordPress users private access to monthly reports, with a
  restricted client view and explicit access revocation.
- Download **Files Backup**, **Database Backup** or **Full Backup** using either:
  - **Direct Streaming:** existing ZIP/SQL download without a plugin-created
    server archive; ZIP64 supports large members/offsets.
  - **Compatible Mode:** sequential bounded ZIP parts, large-file byte ranges,
    SHA-256 verification, acknowledgements, checkpoints and retry/resume.
- In a supporting browser, choose one empty local folder and automatically save
  and read back each part. A bounded automatic-download fallback is available;
  it honestly leaves local persistence unverified until separately checked.
- Verify and restore Compatible backups offline with a Python standard-library
  helper. No manual concatenation of file fragments is required.

## Requirements and supported profile

| Component | RC8 requirement / scope |
|---|---|
| WordPress | Single-site; plugin header declares WordPress 7.1 or later |
| PHP | 64-bit PHP 8.2 or later; targeted local validation on PHP 8.2 and 8.3 |
| Extensions | `mysqli`, `mbstring`, `zlib`; PHP ZipArchive is not required for downloads |
| Database | Local MySQL primary via `localhost` or `127.0.0.1`, optionally with a port; InnoDB and transaction/advisory-lock support |
| Cache/routing | External object cache and `db.php` / `object-cache.php` drop-ins are currently unsupported |
| Access | WordPress administrator; native capability and fresh stored-primary permission checks |
| Browser | HTTPS or localhost for SHA-256; File System Access API for the native folder flow |
| Offline restore | Python 3.10+ and a compatible MySQL client for SQL import |

Compatible Mode needs a writable **private metadata directory outside the web
root**, accessible only to the PHP account. It normally uses a suitable private
system temp directory. A host-specific `MAINTENANCE_REPORTER_PRIVATE_STATE_DIR`
may point to an existing private directory outside the document root. There is
no public-uploads fallback. Jobs expire after 24 hours; cron cleanup depends on
working cron/traffic, and expired state is removed on the next authorized use.

PHP, webserver, proxy and account limits still apply. The plugin does not raise
them. Other PHP versions, database platforms and hosting profiles are not
certified by the local RC7 checks.

## Installation

Use an isolated test site first and retain an independently verified backup.

1. When an approved installable pre-release ZIP is available, upload it under
   **Plugins β†’ Add New β†’ Upload Plugin**, then activate it. Do not treat GitHub's
   automatically generated source archive as an audited installable release.
2. For a source installation, create `wp-content/plugins/maintenance-reporter/`
   and copy `maintenance-reporter.php`, `uninstall.php` and the complete `src/`
   directory into it. Include `LICENSE`, `NOTICE` and `THIRD_PARTY_NOTICES.md`
   when redistributing. Keep the offline helper/guide available separately.
3. Activate **Maintenance Reporter** and open its administrator menu. Review
   settings and the supported database/cache profile before using it.
4. Open **Backup Center**, choose the backup contents and method, and follow
   the verification guidance below.

No build step, Composer install or JavaScript framework is required to run the plugin. GitHub Releases updates use bundled Plugin Update Checker 6.0; see
[update channels and release contract](docs/GITHUB-UPDATES.md). Deactivation is not an uninstall; stored data
is preserved by default. Destructive uninstall cleanup requires the existing
explicit opt-in setting and its safety checks.

## Backup, verification and restore

For native Compatible Mode, select a **new empty folder** and keep the tab open.
Continue an interrupted job using the original folder; acknowledged local parts
are checked before continuing. Recovery options include reducing file part size.
Cancel clears server metadata; it does not delete your local backup files.

For fallback downloads, allow multiple automatic downloads and use a unique
empty destination. Keep the original numbered filenames and both manifest
files. Local save completion is not certified by the fallback UI.

Use [the offline restore guide](docs/PUBLIC-RESTORE.md) before relying on a
Compatible backup. A transfer or server completion record is not proof of a
successful restore. History/reports retain unknown/unverified semantics.

Backups contain database credentials and potentially personal/customer data.
Keep them private, outside this repository. Do not attach backups, SQL dumps,
logs, tokens or configuration files to public issues.

## Known limits

- **F03 remains OPEN.** Compatible Mode does not by itself prove the original
  hosting issue fixed. See [RC7 release notes](docs/RELEASE-NOTES.md).
- File parts start at 4 MiB and adapt up to 32 MiB, plus at most 256 KiB ZIP
  overhead. Explicit reduction halves the budget to a minimum 64 KiB and stops
  further growth for that job. Metadata/range-count/time bounds can close a part
  before its byte limit. Server state is metadata only, at most 12 MiB including
  one atomic replacement; no complete archive or accumulated parts are spooled.
- SQL uses the existing streaming exporter in **one consistent InnoDB snapshot
  request**. Compatible limits are **256 MiB final uncompressed SQL** and
  **64 MiB compressed response plus 256 KiB ZIP overhead**. Hex encoding expands
  database values. The existing **8 MiB raw-row** bound also applies. Not every
  export below the raw ceiling fits the compressed ceiling or hosting timeout.
- SQL cannot safely continue its old transaction in a later request. A saved
  pending SQL part can be acknowledged; regeneration must match its original
  digest or the job must restart. Incomplete Database/Full jobs fail rather
  than silently omitting SQL. Direct Streaming remains a separate option.
- Files are read live. Files and SQL are **not one atomic point-in-time
  snapshot**. Pause writes, updates and schema changes separately when required.
  The plugin never automatically enables maintenance mode or stops the site.
- Exports cover this installation's table prefix, not external services, DB
  accounts/grants or unrelated tables. Non-InnoDB tables, views, triggers,
  unsupported columns/schema, external content directories, links and unsafe
  paths can cause refusal. Version-control directories are excluded.
- Inventory supports at most 50,000 entries/directories, with additional path,
  per-directory and checkpoint limits. High file counts or very small parts
  can exhaust metadata first. New Compatible jobs seal each file after complete
  SHA-256 range rereading; later live changes do not invalidate captured bytes.
  Frozen inventory excludes later additions; changing or missing unsealed files
  fail closed. Capture intervals and exclusions are explicit in the manifest.
- Monthly reports are bounded to 5,000 records. Automatic destructive retention
  is disabled in this release, so stored history can grow.
- Browser PDF output uses Print / Save as PDF; there is no server PDF renderer,
  email delivery, automatic cloud backup, multisite support or restore web UI.

## Validation status

RC7 has targeted isolated WordPress/WooCommerce checks on PHP 8.2/8.3, real
Files/Full backups and independent SHA-256 restoration, approximately 68 MB SQL
exports with native import/row verification, authorization and interruption
checks, and Chrome folder/fallback validation. Earlier large-backup checks
included an approximately 9 GB backup and a member over 4 GiB. These are scoped
local results, not a universal compatibility claim. Actual bounded hosting
quota and affected-hosting Live QA remain outstanding.

Private environments, fixtures and raw evidence are intentionally not published.
[Release notes](docs/RELEASE-NOTES.md) describe the public validation scope.

## License and dependencies

Original project code, assets, public documentation and the offline helper are
licensed under **GPL-2.0-or-later**, as stated in [NOTICE](NOTICE), with the GPL v2
text in [LICENSE](LICENSE). Bundled ZipStream-PHP 3.1.2 remains MIT-licensed;
its required notices are preserved. See [third-party notices](THIRD_PARTY_NOTICES.md).

The reviewed packaging recipe includes the project GPL text, NOTICE, third-party
attribution and the original dependency license. From a Git checkout, with Git
and Python 3.10+ available, build a new archive using:

```sh
python tools/build-release.py --output dist/maintenance-reporter-1.0.0-rc.7.2.zip
```

The builder preserves existing runtime bytes outside the updater/version integration, verifies archive
contents/CRC and refuses to overwrite an existing output. Keep previous archives
separately before choosing a new destination. ZIPs remain excluded from Git;
creating an archive does not create a tag or GitHub Release.

## Project status

RC7.2 is awaiting maintainer review as a pre-release with GitHub updates.
No stable release is approved. Production readiness still depends on the open release gates above.
