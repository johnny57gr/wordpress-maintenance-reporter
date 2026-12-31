# Restore a Compatible Mode backup

Use Python 3.10 or later; no additional packages are needed. Restore into an
isolated test directory and database before changing an existing website.

1. Keep one backup's `part-000001.zip`, subsequent numbered parts,
   `backup-manifest.json` and `backup-manifest.sha256` together in a private folder.
   Keep original filenames and do not mix jobs.
2. Obtain `tools/restore-compatible.py` from this repository, or use the helper
   included in the plugin ZIP's `offline/` directory.
3. Run from the repository root, replacing the relative paths as needed:

   ```sh
   python tools/restore-compatible.py ./private-backup ./empty-restored
   ```

   On Windows, `py -3` can replace `python`. On macOS/Linux, use `python3` if needed.
   The output folder must be empty or absent.
4. The helper verifies the manifest checksum, every ZIP and SHA-256, safe paths,
   byte ranges, coverage and SQL completion marker **before extraction**. It then
   reconstructs files in 64 KiB blocks and writes `restore-verification.json`
   with final file hashes. It supports original STORE and newer compressed SQL
   parts. No manual fragment concatenation is required.
5. Files are restored under `empty-restored/wordpress/`. If `database.sql` is
   present, import it into a **new, empty, isolated MySQL database** using a
   compatible native client. The helper does not import SQL, execute PHP or
   overwrite a running site. Independently configure credentials, site URLs,
   permissions and external dependencies, then verify the restored site.

Input failure before extraction creates no restored files. Disk failure or input
changes during extraction may leave partial output: retry into another empty
folder. SHA-256 detects corruption; it does not authenticate an untrusted backup.
Backups contain credentials and personal data and must never be committed here.

SQL uses one InnoDB snapshot request, limited to 256 MiB final uncompressed SQL
and a 64 MiB compressed response plus 256 KiB ZIP overhead. The existing 8 MiB
raw-row bound also applies. Hosting limits can still prevent completion. An
incomplete SQL/Full backup is a failure, even when some files were downloaded.
Live files and database do not form one atomic snapshot. Pause writes/updates
separately when consistency requires it; the plugin never enables maintenance
mode automatically.

Compatible backups created with the F12 caching fix record `cache_exclusions`
in the manifest. These are deliberately omitted, regenerable artifacts, not
verified or restored files. For an active WP Super Cache using its default
content `cache/` location and `wp-cache-` prefix, the rules cover `supercache/`,
`meta/`, `blogs/`, the cache directory's own `.htaccess` and `index.html`, and
the `wpsc-files` rule below. For active LiteSpeed Cache using the default
content `litespeed/` location, only `css/` and `js/` trees are omitted.

`wpsc-files` matches only immediate children of the recorded cache path with
this case-sensitive basename expression:

```text
^(?:wp-cache-[a-f0-9]{32}\.php|[0-9]+[a-f0-9]{13}\.[0-9]{8}\.tmp|wp_cache_mutex\.lock)$
```

Other cache files/locations, original uploads, plugins, themes, `wp-config.php`,
the site's main `.htaccess`, `advanced-cache.php` and `wp-cache-config.php`
remain included. Unknown files changing during capture or sealing still cause a refusal. Custom cache
locations/prefixes and other LiteSpeed generated trees are not automatically
excluded. Older in-progress jobs retain their original inventory policy.

Before exposing a restored site to visitors, adapt absolute cache configuration
paths to the restored installation and purge/rebuild its caches using the cache
plugin. Cached pages or SQL references may otherwise point to omitted generated
assets. The backup process never disables cache plugins or purges a live cache.
Direct Streaming retains its existing inclusion policy. The manifest's
`restore_verified` flag remains false; an actual restore is assessed separately.


## RC8.5 verified per-file collections

New jobs freeze paths during inventory. File sizes/identities bind at first capture,
not at inventory time. Every range is checked before/after reading, then every byte
range of each completed file is SHA-256 reread before that file is sealed. A final
receipt-only audit requires exact complete coverage of all inventoried files and,
for Full, the one complete SQL export. Nothing inventoried is silently skipped.
After sealing, changes/deletion of a live file do not invalidate the captured bytes.
Paths added after their directory was inventoried are outside this collection.
Inventory itself is bounded and changing directory pagination still fails safely.

The manifest records UTC inventory/capture/database request intervals, strategy and
exclusions. These are capture intervals, not a point-in-time snapshot. Hashes detect
byte mismatches; without writer coordination they cannot make arbitrary concurrent
in-place writes atomic. Files from different moments, plugin update mixtures, and
uploads inconsistent with SQL remain possible. Pause coordinated writes/updates
when application consistency is needed. A continuously changing included file may
still fail; disappearance before capture and mismatched or missing ranges fail.

At most one retry of an unpublished attempt is allowed for a newly bound file with
no earlier pending receipt or acknowledged bytes. Acknowledged prefixes are never
rebound, replaced or duplicated. Pending replay must remain byte-identical.
Local readback/ACK establishes saved part integrity, not a tested WordPress restore.
Use the offline helper, import SQL separately, and test WordPress/data before use.
Older checkpoints retain their original strict final source verification. Finish or
discard new RC8.5 jobs before downgrading. Direct Streaming is unchanged.
