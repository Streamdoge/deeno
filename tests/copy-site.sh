#!/usr/bin/env bash
# Копия файлов поставки без данных конкретной установки.
set -euo pipefail
ROOT="$1"
DEST="$2"
mkdir -p "$DEST"
rsync -a \
    --include='.htaccess' --include='.gitkeep' \
    --exclude='/content/posts/*' --exclude='/content/pages/*' --exclude='/content/revisions/*' --exclude='/content/trash/' --exclude='/content/working/' \
    --exclude='/media/*' --exclude='/cache/*' --exclude='/backups/*' --exclude='/users/*' \
    --exclude='/system/inquiries/' --exclude='/system/inquiry-rate.php' --exclude='/system/logs/*' --exclude='/system/sessions/' \
    --exclude='/system/secret.key' --exclude='/system/security-data.php' --exclude='/system/security.json' \
    --exclude='/system/categories.php' --exclude='/system/categories.json' --exclude='/system/redirects.json' \
    --exclude='/system/plugin-data.php' --exclude='/system/plugin-data.json' --exclude='/system/config-before-*.php' \
    --exclude='*.lock' --exclude='*.tmp' --exclude='.tmp-*' --exclude='.removed-*' --exclude='.DS_Store' \
    "$ROOT/admin" "$ROOT/system" "$ROOT/content" "$ROOT/media" "$ROOT/users" \
    "$ROOT/cache" "$ROOT/backups" "$ROOT/themes" "$ROOT/plugins" \
    "$ROOT/index.php" "$ROOT/install.php" "$ROOT/.htaccess" "$ROOT/config.sample.json" \
    "$ROOT/nginx.conf.example" "$ROOT/composer.json" "$ROOT/LICENSE" "$DEST/"
