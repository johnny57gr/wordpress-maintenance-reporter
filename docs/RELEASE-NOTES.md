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
