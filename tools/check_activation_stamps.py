"""Release gate: every release must explicitly carry its fresh activation stamp."""
from pathlib import Path
import json
import re


def check_sources(plugin, bootstrap, lifecycle):
    header = re.search(r'^ \* Version: (.+)$', plugin, re.M)
    runtime = re.search(r"public const VERSION\s*=\s*'([^']+)'", bootstrap)
    explicit = re.search(r'private const COMPATIBLE_ACTIVATIONS\s*=\s*\[([^\]]*)\]\s*;', lifecycle)
    if not header or not runtime or not explicit:
        raise ValueError('Missing version or explicit activation compatibility declaration.')
    version = header.group(1).strip()
    stamps = re.findall(r"'([^']+)'", explicit.group(1))
    if version != runtime.group(1):
        raise ValueError('Plugin header and Bootstrap::VERSION disagree.')
    if not stamps or len(stamps) != len(set(stamps)) or version not in stamps:
        raise ValueError('Release blocked: current version must appear explicitly in COMPATIBLE_ACTIVATIONS; retain older supported stamps too.')
    return {'version': version, 'explicit_activation_stamps': stamps, 'all_pass': True}


def check(root):
    root = Path(root)
    return check_sources(*[(root / name).read_text(encoding='utf-8') for name in (
        'maintenance-reporter.php', 'src/Bootstrap.php', 'src/Lifecycle.php')])


if __name__ == '__main__':
    print(json.dumps(check(Path(__file__).resolve().parents[1])))
