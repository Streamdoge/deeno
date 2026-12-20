#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
WORK="$(mktemp -d)"
PID=""
cleanup() {
    if [ -n "$PID" ]; then kill "$PID" 2>/dev/null || true; wait "$PID" 2>/dev/null || true; fi
    rm -rf "$WORK"
}
trap cleanup EXIT
trap 'exit 143' TERM INT
bash "$ROOT/tests/copy-site.sh" "$ROOT" "$WORK/site"
php "$ROOT/tests/acceptance-fixture.php" "$WORK/site" http://127.0.0.1:28498
php -S 127.0.0.1:28498 -t "$WORK/site" "$WORK/site/index.php" &
PID=$!
wait "$PID"
