#!/usr/bin/env python3
"""Disable site-side Kadam campaign writes in generated campaign_851694 engines.

Modes:
  --dry-run (default)  inventory + backup plan, no file changes
  --apply              backup 0600, patch every engine, verify
  --rollback <manifest> restore originals from a previous --apply
"""
import argparse
import datetime as dt
import hashlib
import json
import os
from pathlib import Path
import shutil
import sys

ROOT = Path('/var/www')
REL = Path('cmd/pages/campaign_851694.php')
BACKUP_ROOT = Path('/home/dagi/.hermes/backups')
WRITE_ENDPOINT = b'ads.campaigns.update'
START_VARIANTS = (
    b'function kadam_update(array $ct):array{',
    b'function kadam_update(array $ct): array {',
)
END_MARKER = b'function taco_sleep():void{'
STUB = (
    b"if (!defined('SITE_BUY_ENGINE_READ_ONLY')) define('SITE_BUY_ENGINE_READ_ONLY', true);\r\n"
    b"function kadam_update(array $ct):array{\r\n"
    b"  return ['http'=>0,'err'=>null,'raw'=>'SITE_BUY_ENGINE_READ_ONLY: Kadam updates are managed by FapaCRM/guard only'];\r\n"
    b"}\r\n"
)
APPLY_OLD = b"$upd=$apply && !empty($dec['countryTarget'])?kadam_update($dec['countryTarget']):null;"
APPLY_NEW = b"$upd=null; // SITE_BUY_ENGINE_READ_ONLY: Kadam campaign writes belong to FapaCRM/guard"


def sha256(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()


def discover() -> list[Path]:
    return sorted(p for p in ROOT.glob('**/' + str(REL)) if p.is_file())


def patch_data(data: bytes) -> tuple[bytes, dict]:
    start = next((i for s in START_VARIANTS if (i := data.find(s)) >= 0), -1)
    if start < 0:
        raise ValueError('kadam_update start marker not found')
    end = data.find(END_MARKER, start)
    if end < 0:
        raise ValueError('taco_sleep end marker not found')
    out = data[:start] + STUB + data[end:]
    if APPLY_OLD not in out:
        raise ValueError('apply-call marker not found')
    out = out.replace(APPLY_OLD, APPLY_NEW, 1)
    if WRITE_ENDPOINT in out:
        raise ValueError('write endpoint still present after patch')
    return out, {'kadam_update_block_removed': True, 'apply_call_disabled': True}


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument('--apply', action='store_true')
    ap.add_argument('--rollback')
    args = ap.parse_args()

    if args.rollback:
        manifest = Path(args.rollback)
        data = json.loads(manifest.read_text(encoding='utf-8'))
        restored = 0
        for item in data['files']:
            target = Path(item['path'])
            original = manifest.parent / item['backup']
            raw = original.read_bytes()
            if sha256(raw) != item['sha256_before']:
                raise SystemExit('backup hash mismatch for ' + str(target))
            target.write_bytes(raw)
            os.chmod(target, int(item['mode'], 8))
            restored += 1
        print('ROLLBACK_OK files=' + str(restored))
        return 0

    paths = discover()
    if not paths:
        raise SystemExit('no engine files found')
    stamp = dt.datetime.now(dt.timezone.utc).strftime('%Y%m%dT%H%M%SZ')
    backup_dir = BACKUP_ROOT / ('site-engine-readonly-' + stamp)
    manifest = {
        'created_at': stamp,
        'mode': 'dry-run' if not args.apply else 'apply',
        'root': str(ROOT),
        'relative': str(REL),
        'files': [],
    }
    problems = []
    for path in paths:
        raw = path.read_bytes()
        info = {
            'path': str(path),
            'backup': str(path).lstrip('/').replace('/', '__') + '.bak',
            'sha256_before': sha256(raw),
            'size_before': len(raw),
            'mode': oct(path.stat().st_mode & 0o777)[2:],
            'owner': str(path.stat().st_uid) + ':' + str(path.stat().st_gid),
            'has_write_endpoint': WRITE_ENDPOINT in raw,
        }
        try:
            patched, details = patch_data(raw)
            info.update(details)
            info['sha256_after'] = sha256(patched)
            info['size_after'] = len(patched)
        except Exception as exc:
            info['patch_error'] = type(exc).__name__ + ':' + str(exc)[:120]
            problems.append(str(path))
        manifest['files'].append(info)

    if problems:
        print('PREFLIGHT_FAILED files=' + str(len(problems)))
        for p in problems:
            print('PREFLIGHT_FAIL ' + p)
        return 2

    if not args.apply:
        print('DRY_RUN_OK files=' + str(len(manifest['files'])))
        print('DRY_RUN_WRITE_ENDPOINTS=' + str(sum(1 for f in manifest['files'] if f['has_write_endpoint'])))
        print('DRY_RUN_BACKUP_DIR=' + str(backup_dir))
        return 0

    backup_dir.mkdir(parents=True, exist_ok=True)
    os.chmod(backup_dir, 0o700)
    for item in manifest['files']:
        source = Path(item['path'])
        target = backup_dir / item['backup']
        shutil.copy2(source, target)
        os.chmod(target, 0o600)

    changed = 0
    for item in manifest['files']:
        source = Path(item['path'])
        current = source.read_bytes()
        if sha256(current) != item['sha256_before']:
            raise SystemExit('source changed since preflight: ' + str(source))
        patched, _ = patch_data(current)
        source.write_bytes(patched)
        after = source.read_bytes()
        if sha256(after) != item['sha256_after'] or WRITE_ENDPOINT in after:
            raise SystemExit('verification failed: ' + str(source))
        changed += 1

    manifest_path = backup_dir / 'manifest.json'
    manifest_path.write_text(json.dumps(manifest, ensure_ascii=False, indent=2), encoding='utf-8')
    os.chmod(manifest_path, 0o600)
    print('APPLY_OK files=' + str(changed))
    print('BACKUP_DIR=' + str(backup_dir))
    print('MANIFEST=' + str(manifest_path))
    print('WRITE_ENDPOINTS_AFTER=' + str(sum(1 for p in paths if WRITE_ENDPOINT in p.read_bytes())))
    return 0


if __name__ == '__main__':
    sys.exit(main())
