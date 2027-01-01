## Stable 1.0.0 RELEASED — LIVE VERIFIED — 01/01/2027

The owner confirms successful final Live QA at Kouseri Real Estate on
01/01/2027: native updater discovery and RC8.5 → Stable 1.0.0 upgrade, version
confirmation, Dashboard, preservation of history/backup records/settings, and
working frontend — all PASS. This is owner-reported live acceptance; no new
agent-executed tests or production intervention were performed for this update.

F12 remains CLOSED — VERIFIED. F03 remains OPEN — ACCEPTED NON-BLOCKING
LIMITATION. F09 remains OPEN — ACCEPTED NON-BLOCKING, incident attribution
unconfirmed. Other historical/deferred findings and all documented Direct Mode,
Compatible Mode, hosting-resource and SQL-request limits remain unchanged.
There is no common atomic files/database snapshot; Compatible Mode remains
recommended on restrictive hosting. Live acceptance covers this site/profile,
not universal hosting/cache certification.

Only documentation/evidence is updated. Published ZIP, release source commit,
tag v1.0.0 and GitHub Release remain unchanged. The initial failed QA evidence
and previous release evidence remain historical; this acceptance supersedes the
pending final-review status only. See [final acceptance evidence](stable-release-resume-20270101.json).
**STOP — VERSION 1.0.0 COMPLETE.**

# Maintenance Reporter 1.0.0 - Stable, 01/01/2027

Stable 1.0.0 promotes the owner-approved RC8.5 functional baseline. Runtime
changes are limited to header/runtime version, the explicit 1.0.0 activation
stamp and the Settings description changing from release candidate to Stable. Existing schema, security, capture/reporting, backups, restore format,
dependencies and UI remain unchanged. No new feature or migration is introduced.

Features: update history/evidence, manual maintenance and backup records,
administrator dashboard, private monthly client reports and browser Print/Save
as PDF, explicit Client Access grants/revocation, Files/Database/Full downloads,
Direct Streaming and resumable Compatible Mode with SHA-256, local readback and
the bundled offline restore helper. Completion remains restore-unverified until
an independent restore is checked.

Use Compatible Mode on restrictive hosting. Direct Streaming is one long-lived
response and can be truncated by PHP/webserver/proxy/CDN/account limits (F03).
Compatible Mode bounds file parts and checkpoints but cannot bypass CPU, memory,
disk, I/O, timeout or response limits. It requires private writable metadata
outside the web root and a supporting browser for native folder save/readback.
Its SQL export still uses one InnoDB snapshot request: 256 MiB final SQL,
64 MiB compressed response plus 256 KiB ZIP overhead, and 8 MiB raw row maximum.
SQL cannot resume its transaction across requests; oversized/incomplete Full or
Database jobs fail explicitly. Not every database below the size bounds fits
hosting time/resources. Direct SQL remains subject to its request/hosting limits.

Files are captured over an interval, with frozen paths and complete per-file
SHA-256 range rereading before sealing. Later additions are outside the inventory;
later changes do not invalidate sealed bytes. Unstable/missing unsealed sources
fail. Safe generated-cache exclusions and capture intervals appear in manifests.
There is no common atomic files/database or point-in-time filesystem snapshot.
Coordinate writes, updates and schema changes for stronger application consistency.

Owner decisions: F12 CLOSED - VERIFIED (owner-confirmed Kouseri Live Full and
independent offline restore evidence); F03 OPEN - ACCEPTED NON-BLOCKING LIMITATION;
F09 OPEN - ACCEPTED NON-BLOCKING, incident attribution unconfirmed. Other deferred
findings remain historical/open as recorded. This is not universal hosting/cache
certification. No production intervention is part of this release.

Install maintenance-reporter-1.0.0.zip, with slug maintenance-reporter, rather than
GitHub source archives. Native RC8.5 upgrades retain activation, history, settings
and Client Access without reactivation. RC installations discover Stable through
their existing updater; 1.0.0 then defaults to Stable-only offers. A deliberate
MAINTENANCE_REPORTER_PRERELEASE_UPDATES=true override still opts into pre-releases.

Release gates and public verification are recorded in stable-release-20270101.json.
Earlier notes below are historical, including superseded blocking/approval states.

---

## Tracking update — 01/01/2027: F12 CLOSED — VERIFIED

Owner explicitly approved F12 closure based on RC8.5 and the successful Kouseri
Live Compatible Full Backup. Live completion is owner-confirmed; the separate
[independent offline Full restore](kouseri-independent-full-restore-20270101.json)
records PASS for 26,580 files / 52 parts, full SHA-256/CRC/range readback, SQL
import with exact data for 37 tables / 11,233 rows, WordPress boot and
frontend/login/admin HTTP smoke. This supersedes historical F12 OPEN statements
below; original evidence and manifests remain unchanged. It does not certify
all hosting/cache profiles or a common point-in-time files/database snapshot.
F03/F09 remain OPEN without closure or disposition changes. Documentation only;
no new tests, runtime changes, deployment or release. Stable 1.0 awaits separate
approval. STOP — READY FOR REVIEW.

# Maintenance Reporter 1.0.0-rc.8.5 - Verified Per-File Backup

New Compatible jobs freeze inventory paths and bind each file's identity/size at
first capture. All ranges of each completed file are SHA-256 reread before sealing,
including ranges in earlier acknowledged parts. Later source changes and later
path additions do not invalidate sealed bytes. Final verification audits complete,
nonoverlapping receipt coverage instead of demanding a globally unchanged live tree.
Missing inventoried files, unstable unsealed files, altered parts and incomplete
coverage fail explicitly. One retry is limited to an unpublished attempt for a newly
bound file without earlier pending/acknowledged bytes; receipts are never rewritten.

Authorization, safe exclusions, SHA-256, local readback, ACK/resume, private bounded
checkpoints and offline restore remain. Older checkpoints retain strict verification.
New jobs must be finished/discarded before downgrading. Backup History recognizes
both completion records and continues to say restore unverified. Direct Streaming,
SQL export, metadata codec, schema, vendor libraries and CSS are unchanged.

Manifest/UI state capture intervals, exclusions and later-addition scope. A collection
is not a point-in-time or common files/database snapshot. Arbitrary concurrent
in-place writes cannot be made atomic by hashing. Pause coordinated writes/updates
for application consistency; continuously changing included files may still fail.

PHP 8.2/8.3 targeted failures, native RC8.4 upgrade/preservation, actual Full backups
with WP Super Cache 3.1.7 and periodic changes, plus independent file/SQL restores
and WordPress boot gate this pre-release. Windows local QA does not certify Linux
ctime behavior, affected hosting or application consistency on a changing site.

Install maintenance-reporter-1.0.0-rc.8.5.zip, not a GitHub source archive.
F12 Live QA, F03 and F09 remain OPEN. No production intervention.
STOP - READY FOR REVIEW.

---

# Maintenance Reporter 1.0.0-rc.8.4 - WP Super Cache debug viewer

New Compatible Files/Full jobs exclude only the exact configured WP Super Cache
`view_{$wp_cache_debug_log}` at the default cache directory, when WP Super Cache
is active and the configured basename is exactly 32 lowercase hex digits plus
`.php`. The frozen exclusion is visible in job status/UI and restore manifest.
Unknown PHP files and other viewers remain protected; existing jobs retain their
original frozen policy. No metadata/SHA-256 check or RC8.3 diagnostic is relaxed.

Targeted PHP 8.2.36/8.3.30 policy/negative and RC8.3 diagnostics checks, native
active RC8.3 upgrades/preservation, and real Compatible Full backups with WSC
3.1.7 viewer timestamp churn plus independent file/SQL restores gate publication.
No unrelated regression/stress reruns or production intervention.

Install `maintenance-reporter-1.0.0-rc.8.4.zip`, not a GitHub source archive.
F12 remains OPEN until successful Live QA; F03/F09 remain OPEN.
STOP - READY FOR REVIEW.

---

# Maintenance Reporter 1.0.0-rc.8.3 — Targeted Backup Diagnostics

Compatible backup failures now retain the exact relative source path, stage,
failed check and expected/observed metadata or SHA-256, where applicable.
Authorized administrators can review them in **Recovery options and details**,
including after terminal failure and checkpoint rollback. No absolute server
paths, file contents or credentials are added to diagnostics. Public logs and
client reports retain their existing limited information.

Integrity checks, cache exclusions, security, cursors, pending receipts and ACK
semantics are unchanged. RC8.3 explicitly retains all compatible activation
stamps, including RC8.2 and its own. No schema migration or auto-reactivation.

Targeted real file/directory/metadata and SHA-256 mutation tests and native
RC8.2 → RC8.3 upgrade/preservation pass on PHP 8.2.36 and 8.3.30. Unrelated stress
tests were not repeated. The original Kouseri cause remains unconfirmed.

Install the attached `maintenance-reporter-1.0.0-rc.8.3.zip`; GitHub source archives
are not installation packages. This is a pre-release for controlled testing.
F12 Live QA, F03 Direct Streaming and F09 hosting attribution remain OPEN.
No production intervention. STOP — READY FOR REVIEW.

---

# Maintenance Reporter 1.0.0-rc.8.2 — GitHub pre-release

Integrates the locally approved F12 caching compatibility fix. Compatible
Files/Full backups can retain active WP Super Cache page caching and LiteSpeed
CSS/JS optimization while recognized disposable files are purged/regenerated.

- Freeze narrow, default-location cache rules per new job; use them consistently
  for inventory and directory verification. All names still count against the
  existing directory enumeration bounds.
- Show exact cache rules in job status/UI and `cache_exclusions` in the completed
  manifest. Keep configuration, root `.htaccess`, plugins/themes, uploads and
  unknown paths under the existing integrity checks. No plugin is disabled and
  backup code never purges caches. See the included offline restore guide for
  the exact rules and cache rebuild after restoration.
- Preserve full SHA-256, authorization, ACK/resume, SQL snapshots, checkpoint
  limits and offline restore validation. Legacy inventories remain strict.
- Explicitly carry RC8.1 and all previously supported activation stamps, plus
  RC8.2's own stamp. No schema migration, automatic reactivation or role changes.

Use the attached `maintenance-reporter-1.0.0-rc.8.2.zip`; GitHub source archives
are not the installation package. The slug remains `maintenance-reporter/`.
Requires WordPress 7.1+ and 64-bit PHP 8.2+.

Local F12 evidence: nine real Files/Full backup/restores, up to 9,827 files and
14 parts; complete file SHA-256, SQL row verification, WordPress boot and native
cache-asset rebuild passed on PHP 8.2.36/8.3.30. The F12 80 tests/1,476 assertions
were a different selection from the previous 89/1,605: both shared 53/1,374;
F12 added 27/102 codec/caching/recovery tests instead of 36/231 adapter/loading/
UI/initialization/resource tests. No old test cases or required protections were
removed. Relevant initialization/native-upgrade gates are checked for RC8.2;
unrelated stress evidence is reused, not relabeled as rerun.

**Known limits:** F03 affected-host Direct Streaming, F09 hosting attribution and
F12 Kouseri Live QA remain open. The exact historical Kouseri changed file is
unknown. LiteSpeed server-side page-cache engine, Linux/FPM and custom cache-path
certification are not covered by local Apache/Laragon CSS/JS checks. Backups and
SQL/files are not an atomic whole-site snapshot. No production installation or
Stable 1.0 is included. Finish/discard an active F12 job before downgrading.

SHA-256: `99c534f229a99909d1b6c30d39dba9f04db8b0e8ed34fb81c6197c523a64f31f`

---

# Maintenance Reporter 1.0.0-rc.8.1 — GitHub pre-release

QA pre-release for controlled testing. This is not Stable 1.0 or a general hosting compatibility certification.

## RC8.1 Compatible Mode

- Add fixed, private-data-free diagnostic codes and stages in Recovery options and details and PHP logs. Older RC8 generic failures remain explicitly unclassified.
- Separate recoverable checkpoint/transport interruptions from terminal source, integrity and limit failures. Preserve durable receipts and pending-part acknowledgement; never overwrite a possibly committed ACK with an older cursor after ambiguous storage I/O.
- Restore the current owner's server job even if the browser retains a stale job ID. Disable Continue for terminal or absent jobs; retain Finish backup for saving manifests after server completion.
- Explain Inventory → Database → Files → Verification, file-byte progress and final source rereading separately from local readback.
- Store checkpoint metadata as lossless tuples with shared directory/identity dictionaries, indexed range paths and complete binary SHA-256 digests encoded as base64. Keep the 6 MiB atomic-file limit and read older plain checkpoints. Parts, manifests and the offline restore protocol remain unchanged.
- Apply the minimum-size preflight to the compact representation. Very long or fragmented layouts can still exceed the unchanged limits; the former 26,546-file refusal is preserved as historical evidence rather than the current functional result.
- Direct Streaming, shared premium CSS, schema, existing history and F09 resource behavior are preserved. Published as an approved GitHub pre-release for controlled testing; no production installation is included.

Existing RC8 plain checkpoints remain readable and migrate losslessly on successful save. New compact private checkpoints require RC8.1 to resume; finish or discard an active job before downgrading. Completed parts, manifests and offline restores retain their existing format. Native RC8 updates without reactivation, history/settings/Client Access preservation, inherited/fresh/forward activation stamps and ZIP/source checks passed locally on PHP 8.2.36/8.3.30. Large backup/restore stress tests were reused from the approved F11 evidence rather than repeated.

## Previous RC8 changes

- Complete the approved RC8 interface updates across seven administration screens: consistent navigation, update-only History with From/To versions, WordPress timezone display, Maintenance recording, grouped Backup History, and simpler client and print reports.
- Reduce ordinary administration database work by removing duplicate primary initialization. Keep authoritative schema, policy and permission checks at their required boundaries.
- Bound and throttle observation recovery using native WP-Cron. Serialize updater checks using the existing database connection and refresh native PUC state under the lock.
- Add bounded cleanup retries, a persistent pending-cleanup notice and a nonce-protected explicit retry. Checkpoint legacy activation backfill in bounded pages.
- Avoid loading report facts that the report does not display, and preserve indexed backup phase lookup.
- Correct submit/button/reset styling so shared text-field rules no longer override button hover, focus and active backgrounds. This is the only F10 runtime change from F09.
- Preserve compatible RC7, RC7.1, RC7.2 and RC8 activation stamps, without automatic reactivation or rewriting historical activation metadata. Carry-forward validation remains required for future releases.

## Package and validation

Use the attached `maintenance-reporter-1.0.0-rc.8.1.zip`, with the permanent `maintenance-reporter/` plugin directory. GitHub source archives are not the reviewed installation package. Requires WordPress 7.1+ and 64-bit PHP 8.2+; targeted local checks use WordPress 7.1.5, PHP 8.2.36/8.3.30 and MySQL.

The approved F11 metadata-scalability package retains the accepted F11 diagnostics/recovery and F09/F10 behavior. Its SHA-256 is:

`eef3d5c350a634cf91d3f0425156f98a6ada8d9aa75eae696ac4fef10614d2ec`

## Known issues and limits

- **F03 remains OPEN:** interrupted backup responses require final verification on the affected hosting. LiteSpeed/CloudLinux attribution remains unconfirmed.
- **F08 remains OPEN** until final verification on real hosting. Local activation-stamp compatibility checks do not close this finding.
- The cause of the reported F09 production incident / HTTP 503 remains unconfirmed.
- Backups remain unverified until independently restored. Native cron cleanup depends on working cron/traffic; host, proxy and account limits still apply.
- No production installation or Stable 1.0 is included in this release.

---

# 1.0.0-rc.7.2 - F08 initialization compatibility fix (review candidate)

Fixes the initialization error after native replacement of an active RC7 with
RC7.1. WordPress preserves the completed activation metadata during replacement;
RC7.1 compared that historical release stamp to its own release version.
RC7.2 explicitly recognizes the unchanged RC7/RC7.1 initialization contract while
retaining all authority, schema, dataset, policy and gate checks. It does not
activate, repair or rewrite an installation when reading it. Unknown or invalid
initialization remains rejected. No schema, settings, roles or backup changes.

The published RC7.1 Release/asset is preserved. RC7.2 is not published.
Local native clean installation, RC7 overwrite/core Plugins upgrader and broken
RC7.1 recovery passed under PHP 8.2/8.3. All 134 HTTP/backup checks and
83 tests / 1,570 assertions per PHP passed. Original data/settings/permissions
were preserved. Initial helper/client failures remain recorded in the evidence.
The final candidate explicitly carries the RC7.2 activation stamp and adds a
mandatory build-time stamp check. Native RC7.2-to-local-next-version regression
is required on PHP 8.2/8.3; no RC7.3 Release is created.
F03 OPEN; F08 awaits owner confirmation. STOP - READY FOR REVIEW.

# 1.0.0-rc.7.1 ? GitHub updater pre-release

Adds pinned MIT-licensed Plugin Update Checker 6.0, GitHub Update URI and native
WordPress update discovery using only exact versioned installation ZIP assets.
Stable installs skip RCs by default; RC installs follow QA, with an explicit
boolean deployment override. No source archive/tag/branch fallback or credentials.
Plugin slug/directory remain `maintenance-reporter`. No RC8 UI/UX work.

Local PHP 8.2/8.3 checks use intercepted HTTP in isolated WordPress; actual
GitHub Release discovery/download/install awaits approval and publication.
[Channel policy, package contract and test boundary](GITHUB-UPDATES.md).
F03 OPEN; STOP ? READY FOR REVIEW. No push, tag or Release was authorized.

# 1.0.0-rc.7 β€” review pre-release

RC7 adds Compatible Mode alongside the existing Direct Streaming downloads.
It uses sequential bounded ZIP responses, byte ranges for large files, SHA-256
receipts, explicit acknowledgements, private checkpoints and retry/resume.
Supported browsers can select one empty folder and automatically save/read back
parts. Automatic-download fallback remains explicit about unverified local
persistence. The offline helper verifies and reconstructs the complete backup.

Final RC7 adjustments stream the existing SQL exporter through compression in one
consistent InnoDB snapshot, group more ranges within strict response/metadata
bounds, reduce duplicate requests/buffers and simplify the Compatible interface.
Authorization, Direct Streaming and history/report verification semantics remain.

## Local validation scope

Targeted isolated PHP 8.2/8.3 checks covered Direct Files CRC/SHA-256, Compatible
Files/Full restoration, approximately 68 MB SQL exports with native import and
58-table row verification, retry/ACK/reduction, authorization/CSRF/revocation,
source changes, cleanup and restore rejection cases. Chrome native-folder owner
QA and an independent 78-part restore passed; updated large-SQL writer/readback,
resume and automatic-download fallback were checked separately.

A local approximately 301 MB Files sample changed from 78 parts / 189 requests /
319 seconds to 18 parts / 62 requests / 157 seconds. Measured PHP allocator peaks
were 160 MiB for Files and 166 MiB for Full. These are local observations, not
hosting requirements or throughput guarantees. Private raw QA material and site
data are deliberately excluded from the public repository. Functional tests were
not repeated during the GitHub preparation task.

## Open release gates

**F03 remains OPEN and is a release blocker** until successful Live QA on the
hosting where the response interruption occurred. A suspected response cap has
not been established as the sole cause. Local success does not close F03.

Actual bounded hosting quota, broad hosting/cache compatibility and production
deployment are not certified. RC7 remains a pre-release for review. No automatic
update mechanism, RC8 implementation or stable-release approval is included.

The approved packaging-only revision adds the project GPL text, NOTICE and
third-party attribution to the ZIP, retaining the bundled MIT license. Runtime
and offline-helper code are unchanged. The original archive is preserved locally.
The reviewed build recipe is `tools/build-release.py`; see README for usage.
No tag or GitHub Release is created by the repository setup. F03 remains OPEN.
