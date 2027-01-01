"""Build the Stable 1.0.0 plugin ZIP from explicit runtime sources; never overwrite output.

Run from a Git checkout with Python 3.10+:
    python tools/build-release.py --output dist/maintenance-reporter-1.0.0.zip
No network, build framework, site access or functional changes are involved.
"""
from pathlib import Path
import argparse
import hashlib
import json
import re
import subprocess
import zipfile
from check_activation_stamps import check


def build(output):
    root = Path(__file__).resolve().parents[1]
    tracked = set(subprocess.check_output(
        ['git', '-C', str(root), 'ls-files', '-z']).decode('utf-8').split('\0'))
    runtime = sorted({'maintenance-reporter.php', 'uninstall.php'} |
                     {name for name in tracked if name.startswith('src/')} |
                     {'src/GitHubUpdates.php', 'src/BackupHistory.php', 'src/CompatibleFailure.php', 'src/CompatibleMetadata.php', 'assets/icon.svg'} |
                     {p.relative_to(root).as_posix() for p in
                      (root / 'src/Vendor/PluginUpdateChecker').rglob('*') if p.is_file()})
    required = {'LICENSE', 'NOTICE', 'THIRD_PARTY_NOTICES.md',
                'src/Vendor/ZipStream/LICENSE', 'src/Vendor/ZipStream/UPSTREAM.json',
                'tools/restore-compatible.py', 'docs/PUBLIC-RESTORE.md'}
    if not required.issubset(tracked) or len(runtime) < 3:
        raise ValueError('Required reviewed source/license files are not tracked.')
    main = (root / 'maintenance-reporter.php').read_text(encoding='utf-8')
    version = re.search(r'^ \* Version: (.+)$', main, re.M).group(1).strip()
    check(root)  # Reject a version bump that loses the outgoing fresh activation stamp.
    if version != '1.0.0':
        raise ValueError('This packaging recipe targets Stable 1.0.0 only.')
    entries = {}
    for name in runtime + ['LICENSE', 'NOTICE', 'THIRD_PARTY_NOTICES.md']:
        path = root / name
        if path.is_symlink() or not path.is_file():
            raise ValueError('Non-regular input: ' + name)
        data = path.read_bytes()
        # Existing behavior outside the updater/version integration must remain exact.
        if name in runtime and name in tracked and name not in (
                'maintenance-reporter.php', 'src/Bootstrap.php', 'src/Lifecycle.php',
                'src/AdminHistory.php', 'src/AdminPages.php', 'src/BackupCenter.php', 'src/BackupHistory.php',
                'src/Dashboard.php', 'src/GitHubUpdates.php', 'src/Presentation.php',
                'src/Reports.php', 'src/Maintenance.php', 'src/Capture/Recorder.php',
                'src/SchemaDefinition.php', 'src/CompatibleFailure.php', 'src/BackupFiles.php', 'src/CompatibleBackup.php', 'src/CompatibleState.php', 'src/compatible.js',
                'src/admin.css', 'src/report.css') and data != subprocess.check_output(
                ['git', '-C', str(root), 'show', 'HEAD:' + name]):
            raise ValueError('Uncommitted runtime change: ' + name)
        entries['maintenance-reporter/' + name] = data
    entries['maintenance-reporter/README.md'] = (root / 'README.md').read_bytes()
    entries['maintenance-reporter/RELEASE-NOTES.md'] = (root / 'docs/RELEASE-NOTES.md').read_bytes()
    entries['maintenance-reporter/offline/restore-compatible.py'] = (
        root / 'tools/restore-compatible.py').read_bytes()
    entries['maintenance-reporter/GITHUB-UPDATES.md'] = (
        root / 'docs/GITHUB-UPDATES.md').read_bytes()
    entries['maintenance-reporter/ACTIVATION-COMPATIBILITY.md'] = (
        root / 'docs/ACTIVATION-COMPATIBILITY.md').read_bytes()
    guide = (root / 'docs/PUBLIC-RESTORE.md').read_text(encoding='utf-8')
    guide = guide.replace('tools/restore-compatible.py', 'restore-compatible.py')
    guide = guide.replace('Run from the repository root',
                          'Run from the directory containing the helper')
    entries['maintenance-reporter/offline/RESTORE-COMPATIBLE.md'] = guide.encode('utf-8')
    if b'GNU GENERAL PUBLIC LICENSE' not in entries['maintenance-reporter/LICENSE']:
        raise ValueError('Project GPL text missing.')
    if b'GPL-2.0-or-later' not in entries['maintenance-reporter/NOTICE']:
        raise ValueError('Project license notice missing.')
    if b'MIT License' not in entries['maintenance-reporter/src/Vendor/ZipStream/LICENSE']:
        raise ValueError('Dependency license missing.')
    for name in ('license.txt', 'vendor/Parsedown-LICENSE.txt'):
        if b'Permission is hereby granted' not in entries[
                'maintenance-reporter/src/Vendor/PluginUpdateChecker/' + name]:
            raise ValueError('Updater dependency license missing: ' + name)
    output = Path(output).resolve()
    if output.exists():
        raise FileExistsError('Preserve the previous archive before choosing a new output.')
    output.parent.mkdir(parents=True, exist_ok=True)
    with zipfile.ZipFile(output, 'x', zipfile.ZIP_DEFLATED) as archive:
        for name, data in sorted(entries.items()):
            info = zipfile.ZipInfo(name, date_time=(2026, 12, 10, 0, 0, 0))
            info.compress_type = zipfile.ZIP_DEFLATED
            info.create_system = 3
            info.external_attr = 0o100644 << 16
            archive.writestr(info, data)
    with zipfile.ZipFile(output) as archive:
        if archive.testzip() is not None or len(archive.infolist()) != len(entries):
            raise ValueError('ZIP CRC or entry count verification failed.')
        if any(archive.read(name) != data for name, data in entries.items()):
            raise ValueError('ZIP content verification failed.')
    return {'version': version, 'path': str(output), 'entries': len(entries),
            'bytes': output.stat().st_size,
            'sha256': hashlib.sha256(output.read_bytes()).hexdigest()}


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', required=True)
    print(json.dumps(build(parser.parse_args().output)))
