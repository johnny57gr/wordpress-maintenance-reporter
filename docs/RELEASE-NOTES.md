# 1.0.0-rc.7 — review pre-release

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

The original RC7 ZIP was inspected separately for publication. It contains the
runtime and offline helper, but lacks the project's GPL text/NOTICE. Preserve
that reviewed artifact; a later explicitly approved release package must include
the project license notices before public distribution. No GitHub Release is
created by this preparation.
