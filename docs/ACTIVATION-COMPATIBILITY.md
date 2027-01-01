# Stable 1.0.0 activation compatibility

1.0.0 retains every explicit RC7-through-RC8.5 activation stamp and adds its own
fresh 1.0.0 stamp. Native active RC8.5 upgrade must initialize on a new process
without reactivation/stamp rewriting and preserve history/settings/Client Access.
Schema, authority, policy, checkpoints and restore format are unchanged.
The release gates below continue to apply. Historical F08/deferred dispositions
are not silently closed by Stable approval. F03/F09 are owner-accepted non-blocking
open limitations for 1.0.0; F12 is CLOSED - VERIFIED. Earlier approval/blocker
statements below refer to their historical releases.

# Activation compatibility and the native upgrade release gate

## RC8.5

RC8.5 retains all earlier activation stamps and its own explicit fresh stamp.
Native active RC8.4 upgrades initialize without reactivation or outgoing stamp
rewriting and preserve history/settings/rights/Client Access. Schema is unchanged.
Only newly created jobs use `verified-per-file-v1`; existing plain or compact
checkpoints are never reinterpreted. Their pending replay, ACK, strict final source
verification, authorization and cleanup continue under the previous contract.
Do not downgrade with an active new RC8.5 job: older runtimes do not understand its
sealing phase. Finish or discard it first. Completed offline restore format stays
`mr-compatible-1` and the existing helper remains compatible.

## RC8.4

RC8.4 retains all previous stamps and its own explicit fresh activation stamp.
Native active RC8.3 upgrades preserve initialization/history/settings/Client Access
without reactivation. Only new Compatible jobs exclude the exact configured
WP Super Cache debug-log viewer at its default cache location. Existing frozen
policies, diagnostics, metadata/SHA-256 verification and restore format are retained.

## RC8.3

RC8.3 retains RC8.2 and every earlier explicit compatible activation stamp,
including its own fresh RC8.3 stamp. Native active RC8.2 upgrades must preserve
the outgoing stamp, history, settings and Client Access without reactivation.
Only targeted Compatible source diagnostics change; schema, restore format,
cache policy, integrity checks and ACK semantics remain unchanged.

## RC8.2

RC8.2 carries the unchanged RC7 schema/protocol/settings contract and explicitly
retains RC7, RC7.1, RC7.2, RC8 and RC8.1 activation stamps, plus its own RC8.2
fresh-activation stamp. Native replacement must retain the outgoing activation
stamp and all history/settings/Client Access rights without reactivation.
F12 changes only recognized disposable cache inclusion policy in new Compatible
jobs; older inventories remain strict. Finish or discard F12 policy jobs before
returning to an older build. Completed restore format is unchanged.

## Compatibility rule

`maintenance_reporter_version` records the release that last completed explicit
activation. It is not the installed code version or a schema migration number.
Native replacement/upgrading can preserve this stamp across several releases.

A release must explicitly accept **every activation stamp whose initialization
contract it still supports**, including stamps inherited through earlier upgrades.
Accepting `Bootstrap::VERSION` implicitly only covers a fresh activation of the
current release: that acceptance disappears when the next release changes VERSION.
Before each version bump, carry the outgoing release's fresh-activation stamp into
the successor's explicit compatibility list. Retain the older supported stamps.

Acceptance is valid only when the existing primary authority, exact schema,
dataset, active gate, initialization markers and normalized policy/digest checks
also pass. Unknown, malformed, missing, pending or incompatible initialization
must fail closed. Do not replace these checks with a broad version range, rewrite
an activation stamp during a read, silently reactivate, or auto-repair state.
A contract/schema change requires its own reviewed migration and release gates.

## Required native regression before every release

Run on every supported PHP version, using isolated WordPress and the actual final
installation ZIP. No unrelated large/quota/stress rerun is required.

1. Freshly install and explicitly activate the outgoing release. Verify that its
   stored activation stamp equals that release, rather than an older inherited
   stamp. Seed records and non-default settings; snapshot dataset, records/facts,
   settings, roles and capability/client-grant rows.
2. Update the active plugin through the native Plugins-screen upgrader and ZIP
   overwrite paths. Do not run activation again, edit options or refresh the stamp
   to make the test pass. Verify the fixed plugin basename/directory.
3. On a **new request/process**, verify successful initialization, no initialization
   notice and an unchanged, supported activation stamp. Confirm Dashboard, History,
   a bounded backup smoke, updater metadata and preservation of original snapshots.
   Expected appended native operation records and login metadata are separate.
4. Repeat with installations carrying each older supported activation stamp,
   including transitive upgrades. Test a fresh installation of the candidate too.
5. Confirm that unknown/future stamps, missing authority/schema/markers, policy or
   dataset drift, and paused/pending gates are rejected without repair or writes.
6. As a forward check, make a **local-only version-bump fixture** from the candidate
   ZIP (header and Bootstrap version only), then natively upgrade an installation
   freshly activated on the candidate. A failure is a publication blocker. This
   fixture is not a release and must never be published. Restore the approved ZIP.

Keep distinct evidence for initial failures, corrected test oracles and retries.
Publication requires all applicable gates to pass; a finite list still needs this
maintenance and regression gate on every subsequent release.

## RC7.2 pre-publication finding and approved correction

The first RC7.2 candidate explicitly listed RC7 and RC7.1; RC7.2 was accepted only
through the current VERSION. Changing only VERSION to RC7.3 dropped acceptance of a fresh
RC7.2 stamp, while an inherited RC7 stamp would still pass. This is the same
class of initialization failure as F08. Native PHP 8.2/8.3 checks reproduced it;
the initial failure evidence is retained separately.

The approved correction adds `1.0.0-rc.7.2` explicitly, preserving RC7 and RC7.1.
`python tools/check_activation_stamps.py` checks header/runtime agreement and
requires the current release in the explicit list. The ZIP builder runs this
gate before packaging. A future version bump without its explicit stamp fails
packaging; implicit acceptance through VERSION is insufficient for release.
Every future release must apply the carry-forward rule above; this is not a claim
that arbitrary future schemas or releases are compatible.

## RC8 UI release

RC8 explicitly retains RC7, RC7.1 and RC7.2 and adds its own RC8 activation stamp.
Schema, stored policy, authority and initialization/recovery logic are unchanged.
The legacy reporting timezone remains stored for data preservation; display and
calendar periods now use WordPress timezone APIs without rewriting that policy.

F03 remains OPEN. The owner reports restored live operation after reactivation;
F08's definitive resolution remains required before stable. No push, tag or
GitHub Release is authorized as part of RC8 delivery.
