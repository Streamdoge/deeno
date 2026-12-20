#!/usr/bin/env python3
"""Mixed load against the isolated 5,000-post acceptance fixture on loopback."""
import argparse
import concurrent.futures
import hashlib
import http.cookiejar
import json
import math
from pathlib import Path
import re
import statistics
import time
import urllib.error
import urllib.parse
import urllib.request

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('site', type=Path)
parser.add_argument('--port', type=int, default=28491)
parser.add_argument('--seconds', type=int, default=600)
args = parser.parse_args()
base = f'http://127.0.0.1:{args.port}'
site = args.site.resolve()
posts = site / 'content/posts'
private = b'PRIVATE-READINESS-DO-NOT-LEAK'
assert private in (posts / 'private-fixture.md').read_bytes(), 'Use a fresh synthetic acceptance fixture.'
assert len(list(posts.glob('*.md'))) == 5001


def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


def request(path, opener=None, fields=None, expected=200):
    start = time.monotonic()
    body = urllib.parse.urlencode(fields).encode() if fields is not None else None
    req = urllib.request.Request(base + path, data=body, headers={'User-Agent': 'AcceptanceBrowser/1.0'})
    try:
        try:
            response = opener.open(req, timeout=45) if opener else urllib.request.urlopen(req, timeout=45)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            status, data, location = response.code, response.read(), response.headers.get('Location', '')
        ok = status == expected and (path.startswith('/admin/') or private not in data)
        result = {'path': path, 'status': status, 'ok': ok}
    except OSError as error:
        data, location = b'', ''
        result = {'path': path, 'status': 0, 'ok': False, 'error': str(error)}
    result.update(ms=round((time.monotonic() - start) * 1000, 3), start=start)
    return result, data, location


def field(body, name):
    return re.search(rb'name="' + name.encode() + rb'" value="([^"]*)"', body).group(1).decode()


def login(name):
    opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()), NoRedirect())
    row, body, _ = request('/admin/', opener)
    assert row['ok'], row
    row, _, _ = request('/admin/', opener, {'csrf': field(body, 'csrf'), 'username': name,
                                               'password': 'FixtureTestPassword123'}, 302)
    assert row['ok'], row
    return opener


def summary(rows, elapsed):
    times = sorted(row['ms'] for row in rows)
    if not times:
        return {'requests': 0}
    return {'requests': len(rows), 'errors': sum(not row['ok'] for row in rows),
            'median_ms': round(statistics.median(times), 1), 'p95_ms': round(times[math.ceil(.95 * len(times)) - 1], 1),
            'max_ms': round(times[-1], 1), 'requests_per_second': round(len(times) / elapsed, 2)}


untouched = {path: digest(path) for path in posts.glob('*.md') if path.name not in {'post-0.md', 'post-1.md', 'post-2.md'}}
assert request('/')[0]['ok']
editors = [login(f'editor{i + 1}') for i in range(3)]
start = time.monotonic()
deadline = start + args.seconds
paths = ['/', '/section-0/post-0/', '/about/', '/section-1/', '/tag/fixture/', '/', '/section-2/post-2/', '/', '/search/?q=nonexistentword', '/']


def guest(index):
    rows = []
    while time.monotonic() < deadline:
        row, _, _ = request(paths[index % len(paths)])
        rows.append(dict(row, kind='guest'))
        index += 1
        time.sleep(.25 + (index % 5) * .05)
    return rows


def editor(index):
    rows, marker, count = [], '', 0
    while time.monotonic() < deadline:
        count += 1
        marker = f'ACCEPTANCE-SAVE-{index}-{count}'
        filename = f'post-{index}.md'
        try:
            row, form, _ = request('/admin/posts/edit/?file=' + filename, editors[index])
            row['ok'] = row['ok'] and b'id="editor-form"' in form
            rows.append(dict(row, kind='editor-read'))
            if not row['ok']:
                break
            row, _, location = request('/admin/posts/save/', editors[index], {
                'csrf': field(form, 'csrf'), 'edit_version': field(form, 'edit_version'), 'file': filename,
                'type': 'post', 'title': f'Post {index}', 'slug': f'post-{index}', 'category': f'section-{index}',
                'author': f'editor{index + 1}', 'date': '2026-01-01', 'status': 'published',
                'content': marker + '\n' + 'Synthetic content. ' * 160, 'tags': f'fixture, group-{index}',
            }, 302)
            row['ok'] = row['ok'] and 'saved=1' in location
            rows.append(dict(row, kind='editor-save'))
            if not row['ok']:
                break
        except Exception as error:
            rows.append({'kind': 'editor-save', 'ok': False, 'ms': 0, 'start': time.monotonic(), 'error': str(error)})
            break
        time.sleep(.6)
    return rows, {'editor': index + 1, 'attempts': count, 'marker': marker,
                  'persisted': marker in (posts / f'post-{index}.md').read_text() if marker else False}


with concurrent.futures.ThreadPoolExecutor(max_workers=23) as pool:
    guests = [pool.submit(guest, index) for index in range(20)]
    editing = [pool.submit(editor, index) for index in range(3)]
    rows = [row for future in guests for row in future.result()]
    markers = []
    for future in editing:
        editor_rows, marker = future.result()
        rows.extend(editor_rows)
        markers.append(marker)

elapsed = time.monotonic() - start
errors = [row for row in rows if not row['ok']]
changed = [path.name for path, before in untouched.items() if not path.is_file() or digest(path) != before]
minutes = []
for minute in range(math.ceil(elapsed / 60)):
    window = [row for row in rows if minute * 60 <= row['start'] - start < (minute + 1) * 60]
    minutes.append({kind: summary([row for row in window if row['kind'] == kind], min(60, elapsed - minute * 60))
                    for kind in ['guest', 'editor-read', 'editor-save']})
result = {'seconds': round(elapsed, 2), 'groups': {kind: summary([row for row in rows if row['kind'] == kind], elapsed)
          for kind in ['guest', 'editor-read', 'editor-save']}, 'minutes': minutes, 'markers': markers,
          'errors': errors, 'countable_views': sum(row['kind'] == 'guest' and not row['path'].startswith('/search/') for row in rows),
          'unchanged_files_checked': len(untouched), 'unexpected_changes': changed,
          'post_count': len(list(posts.glob('*.md'))), 'media_count': len(list((site / 'media').glob('*.svg')))}
print(json.dumps(result, indent=2))
assert not errors and not changed and all(marker['persisted'] for marker in markers)
assert result['post_count'] == 5001 and result['media_count'] == 1000
