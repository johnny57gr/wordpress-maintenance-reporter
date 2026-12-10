"""Offline RC7 restore verifier/extractor. Python 3.10+, standard library only.
Usage: python restore-compatible.py BACKUP_FOLDER EMPTY_OUTPUT_FOLDER
All input is verified before any output is created. Never imports SQL or runs PHP.
"""
from pathlib import Path, PurePosixPath
import hashlib
import json
import os
import re
import stat
import sys
import zipfile
import unicodedata

MAX_PAYLOAD = 32 * 1024 * 1024
SQL_PAYLOAD = 256 * 1024 * 1024
SQL_RESPONSE = 64 * 1024 * 1024
MAX_METADATA = 16 * 1024 * 1024
BLOCK = 65536

def peak_memory():
    if os.name == 'nt':
        import ctypes
        from ctypes import wintypes
        class Counters(ctypes.Structure):
            _fields_ = [('cb', wintypes.DWORD), ('faults', wintypes.DWORD)] + [(n, ctypes.c_size_t) for n in ('peak', 'working', 'peak_paged', 'paged', 'peak_nonpaged', 'nonpaged', 'pagefile', 'peak_pagefile')]
        counters = Counters(); counters.cb = ctypes.sizeof(counters)
        ctypes.windll.kernel32.GetCurrentProcess.restype = wintypes.HANDLE
        ctypes.windll.psapi.GetProcessMemoryInfo.argtypes = [wintypes.HANDLE, ctypes.c_void_p, wintypes.DWORD]
        ctypes.windll.psapi.GetProcessMemoryInfo.restype = wintypes.BOOL
        if ctypes.windll.psapi.GetProcessMemoryInfo(ctypes.windll.kernel32.GetCurrentProcess(), ctypes.byref(counters), counters.cb):
            return counters.peak
        return None
    import resource
    value = resource.getrusage(resource.RUSAGE_SELF).ru_maxrss
    return value if sys.platform == 'darwin' else value * 1024

def unique_object(pairs):
    result = {}
    for key, value in pairs:
        require(key not in result, 'Duplicate JSON key')
        result[key] = value
    return result

def require(condition, message):
    if not condition:
        raise ValueError(message)

def regular(path):
    s = path.lstat()
    require(stat.S_ISREG(s.st_mode) and not path.is_symlink() and not getattr(s, 'st_file_attributes', 0) & 0x400, 'Linked or non-regular input')
    return s

def safe_path(name):
    require(isinstance(name, str) and len(name.encode('utf-8')) <= 4096, 'Invalid path')
    require(not re.search(r'[\\:*?"<>|\x00-\x1f\x7f]', name), 'Unsafe path')
    pieces = name.split('/')
    require(not PurePosixPath(name).is_absolute() and all(p not in ('', '.', '..') for p in pieces), 'Unsafe path')
    for p in pieces:
        require(not p.endswith(('.', ' ')) and not re.match(r'^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\.|$)', p, re.I), 'Nonportable path')
    return pieces

def digest(path):
    h = hashlib.sha256()
    with path.open('rb') as source:
        for data in iter(lambda: source.read(BLOCK), b''):
            h.update(data)
    return h.hexdigest()

def validate_part(folder, part, job, expected, offsets, seen):
    seq = part['seq']
    is_sql = len(part['ranges']) == 1 and part['ranges'][0]['path'] == 'database.sql'
    payload_limit = SQL_PAYLOAD if is_sql else MAX_PAYLOAD
    require(type(seq) is int and part['file'] == f'part-{seq:06d}.zip', 'Invalid part name')
    path = folder / part['file']
    info = regular(path)
    require(info.st_size == part['bytes'] and info.st_size <= (SQL_RESPONSE if is_sql else MAX_PAYLOAD) + 262144, 'Part size mismatch')
    require(digest(path) == part['sha256'], 'Part SHA-256 mismatch: ' + path.name)
    with zipfile.ZipFile(path) as archive:
        require(archive.namelist() == ['payload.bin', 'part.json'], 'Unexpected or duplicate ZIP entries')
        payload = archive.getinfo('payload.bin')
        meta = archive.getinfo('part.json')
        require(payload.file_size <= payload_limit and meta.file_size <= 262144, 'ZIP member limit')
        require(payload.compress_type in ((zipfile.ZIP_STORED, zipfile.ZIP_DEFLATED) if is_sql else (zipfile.ZIP_STORED,)) and meta.compress_type == zipfile.ZIP_STORED and all(not (e.flag_bits & 1) for e in archive.infolist()), 'Unsupported ZIP encoding')
        description = json.loads(archive.read('part.json'), object_pairs_hook=unique_object)
        require(description == {'job': job, 'seq': seq, 'ranges': part['ranges']}, 'Part descriptor mismatch')
        require(0 < len(part['ranges']) <= 2048, 'Range count limit')
        total = 0
        with archive.open('payload.bin') as stream:
            for entry in part['ranges']:
                name = entry['path']; safe_path(name)
                require(name in expected and type(entry['offset']) is int and type(entry['length']) is int, 'Unknown file or invalid range')
                length = entry['length']
                require(0 <= length <= payload_limit and name not in seen and entry['offset'] == offsets.get(name, 0), 'Duplicate, overlapping or missing range')
                require(entry['offset'] + length <= expected[name], 'Range exceeds file')
                h = hashlib.sha256(); remaining = length
                while remaining:
                    data = stream.read(min(BLOCK, remaining))
                    require(data, 'Truncated payload'); h.update(data); remaining -= len(data)
                require(h.hexdigest() == entry['sha256'], 'Range SHA-256 mismatch')
                offsets[name] = entry['offset'] + length
                if offsets[name] == expected[name]:
                    seen.add(name)
                total += length
            require(total == payload.file_size and not stream.read(1), 'Unassigned payload bytes')

def restore(folder, target):
    folder = Path(folder).absolute(); target = Path(target).absolute()
    # Refuse symlinks/junctions anywhere in the destination chain.
    for component in [target, *target.parents]:
        if component.exists() or component.is_symlink():
            s = component.lstat()
            require(not component.is_symlink() and not getattr(s, 'st_file_attributes', 0) & 0x400, 'Linked output path')
    require(not target.exists() or (target.is_dir() and not any(target.iterdir())), 'Output folder must be empty')
    manifest_path = folder / 'backup-manifest.json'; regular(manifest_path)
    checksum_path = folder / 'backup-manifest.sha256'; regular(checksum_path)
    require(manifest_path.stat().st_size <= MAX_METADATA and checksum_path.stat().st_size <= 256, 'Manifest limit')
    checksum = checksum_path.read_text('ascii').strip()
    require(checksum == digest(manifest_path) + '  backup-manifest.json', 'Manifest SHA-256 mismatch')
    manifest = json.loads(manifest_path.read_text('utf-8'), object_pairs_hook=unique_object)
    require(manifest['format'] == 'mr-compatible-1' and manifest['complete'] is True, 'Incomplete or unknown manifest')
    require(manifest['type'] in ('files', 'database', 'full'), 'Invalid backup type')
    expected = {}; folded = set(); prefixes = {}
    require(len(manifest['files']) <= 50000 and len(manifest['parts']) <= 100000, 'Inventory limit')
    for entry in manifest['files']:
        name = entry['path']; safe_path(name)
        require(name.startswith('wordpress/') and unicodedata.normalize('NFC', name).casefold() not in folded, 'Duplicate or invalid file')
        require(type(entry['size']) is int and entry['size'] >= 0, 'Invalid size')
        expected[name] = entry['size']; folded.add(unicodedata.normalize('NFC', name).casefold())
        pieces = safe_path(name)
        for n in range(1, len(pieces) + 1):
            prefix = '/'.join(pieces[:n]); previous = prefixes.setdefault(unicodedata.normalize('NFC', prefix).casefold(), prefix)
            require(previous == prefix, 'Case-colliding paths')
    if manifest['type'] in ('database', 'full'):
        sql_ranges = [r for p in manifest['parts'] for r in p['ranges'] if r['path'] == 'database.sql']
        require(len(sql_ranges) == 1 and sql_ranges[0]['offset'] == 0 and sql_ranges[0]['length'] <= SQL_PAYLOAD, 'SQL missing, oversized or fragmented')
        expected['database.sql'] = sql_ranges[0]['length']
    require(manifest['type'] != 'database' or not manifest['files'], 'Unexpected files in database backup')
    # File/directory collisions must be rejected before creating any output.
    for name in expected:
        pieces = safe_path(name)
        for n in range(1, len(pieces)):
            require(unicodedata.normalize('NFC', '/'.join(pieces[:n])).casefold() not in folded, 'File/directory collision')
    offsets = {}; seen = set()
    for seq, part in enumerate(manifest['parts'], 1):
        require(part['seq'] == seq, 'Missing or duplicate part')
        validate_part(folder, part, manifest['job'], expected, offsets, seen)
    require(seen == set(expected) and offsets == expected, 'Incomplete file coverage')
    if 'database.sql' in expected:
        part = next(p for p in manifest['parts'] if any(r['path'] == 'database.sql' for r in p['ranges']))
        with zipfile.ZipFile(folder / part['file']) as archive, archive.open('payload.bin') as stream:
            tail = b''
            for data in iter(lambda: stream.read(BLOCK), b''):
                tail = (tail + data)[-128:]
            require(tail.rstrip().endswith(b'-- MR_BACKUP_SQL_COMPLETE'), 'SQL completion marker missing')
    print(f'Verified {len(manifest["parts"])} parts and {len(expected)} files. Extracting...', flush=True)
    target.mkdir(parents=True, exist_ok=True)
    created = set(); hashes = {}
    for part in manifest['parts']:
        # Recheck the whole archive immediately before use; each extracted range is checked again.
        require(digest(folder / part['file']) == part['sha256'], 'Part changed after preflight')
        with zipfile.ZipFile(folder / part['file']) as archive, archive.open('payload.bin') as stream:
            for entry in part['ranges']:
                name = entry['path']; path = target.joinpath(*safe_path(name)); path.parent.mkdir(parents=True, exist_ok=True)
                flags = os.O_WRONLY | getattr(os, 'O_BINARY', 0) | getattr(os, 'O_NOFOLLOW', 0)
                flags |= os.O_CREAT | os.O_EXCL if name not in created else 0
                h = hashlib.sha256(); remaining = entry['length']
                with os.fdopen(os.open(path, flags, 0o600), 'r+b' if name in created else 'wb') as output:
                    output.seek(entry['offset'])
                    while remaining:
                        data = stream.read(min(BLOCK, remaining)); require(data, 'Input changed during extraction')
                        output.write(data); h.update(data); remaining -= len(data)
                require(h.hexdigest() == entry['sha256'], 'Input changed during extraction')
                created.add(name)
    for name, size in expected.items():
        path = target.joinpath(*safe_path(name)); require(path.stat().st_size == size, 'Restored size mismatch')
        hashes[name] = digest(path)
    report = target / 'restore-verification.json'
    require(not report.exists(), 'Verification report collision')
    report.write_text(json.dumps({'job': manifest['job'], 'sha256': hashes, 'sql_imported': False, 'peak_process_bytes': peak_memory()}, indent=2), encoding='utf-8')
    print('Restore verified. SQL has not been imported. See restore-verification.json.')
    return hashes

if __name__ == '__main__':
    try:
        require(len(sys.argv) == 3, 'Usage: python restore-compatible.py BACKUP_FOLDER EMPTY_OUTPUT_FOLDER')
        restore(sys.argv[1], sys.argv[2])
    except Exception as error:
        print('RESTORE FAILED: ' + str(error), file=sys.stderr)
        sys.exit(1)
