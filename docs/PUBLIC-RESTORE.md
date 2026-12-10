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
