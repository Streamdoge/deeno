#!/usr/bin/env bash
# ─────────────────────────────────────────────────────────────
# UL CMS — smoke-тесты (интеграция, HTTP).
# Разворачивает ИЗОЛИРОВАННУЮ копию во временной папке (реальные
# content/users/config/media НЕ трогаются), поднимает php -S, дёргает
# реальные URL и проверяет коды. Ловит роутинг/видимость статусов/
# режим обслуживания — то, что юнит-тесты не видят.
# Запуск: bash tests/smoke.sh   (код возврата 0 — всё ок, 1 — падения)
# ─────────────────────────────────────────────────────────────
set -u

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PORT="${SMOKE_PORT:-8123}"
BASE="http://127.0.0.1:$PORT"
TMP="$(mktemp -d)"
JAR="$TMP/cookies.txt"
SRV=""
PASS=0
FAIL=0

cleanup() {
    if [ -n "$SRV" ]; then kill "$SRV" 2>/dev/null || true; wait "$SRV" 2>/dev/null || true; fi
    rm -rf "$TMP"
}
trap cleanup EXIT

# check "описание" ОЖИДАЕМЫЙ_КОД [доп. аргументы curl...]
check() {
    local desc="$1" exp="$2"; shift 2
    local code
    code="$(curl -s --max-time 10 -o /dev/null -w '%{http_code}' "$@")"
    if [ "$code" = "$exp" ]; then
        PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m %s (%s)\n' "$desc" "$code"
    else
        FAIL=$((FAIL + 1)); printf '  \033[31m✗ %s — ожидал %s, получил %s\033[0m\n' "$desc" "$exp" "$code"
    fi
}

# ── 1. Изолированная копия кода ──
if ! bash "$ROOT/tests/copy-site.sh" "$ROOT" "$TMP"; then
    printf 'Failed to prepare test distribution\n' >&2
    exit 1
fi

mkdir -p "$TMP"/content/posts "$TMP"/content/pages "$TMP"/media \
         "$TMP"/cache "$TMP"/backups "$TMP"/users "$TMP"/system/logs
rm -f "$TMP/install.php"   # чтобы не редиректило в мастер установки

GUARD="<?php http_response_code(403); exit('UL CMS'); ?>"

# Версия данных: без неё Migrator посчитает конфиг «старым», выполнит миграции
# и перепишет config.php в pretty-print — sed-подстановки ниже перестанут
# совпадать. Smoke проверяет ТЕКУЩУЮ версию, сценарий обновления — в managers.php.
VER="$(php -r 'require "'"$ROOT"'/system/version.php"; echo DEENO_VERSION;')"

# ── 2. Конфиг ──
cat > "$TMP/config.php" <<EOF
$GUARD
{"site_title":"Smoke","site_url":"$BASE","theme":"default","language":"ru","timezone":"UTC","posts_per_page":10,"cache_enabled":false,"maintenance_mode":false,"sitemap_enabled":true,"current_build":"$VER","plugins":["rss","social-links"]}
EOF

# ── 3. Админ (пароль smoke12345) ──
HASH="$(php -r 'echo password_hash("smoke12345", PASSWORD_BCRYPT, ["cost" => 8]);')"
cat > "$TMP/users/admin.php" <<EOF
$GUARD
{"username":"admin","display_name":"Admin","email":"a@b.c","password":"$HASH","role":"admin","language":"ru","created":"2026-01-01T00:00:00+00:00","active":true}
EOF

# Автор (пароль тот же smoke12345) — для проверок разграничения прав
cat > "$TMP/users/petya.php" <<EOF
$GUARD
{"username":"petya","display_name":"Petya","email":"p@b.c","password":"$HASH","role":"author","language":"ru","created":"2026-01-01T00:00:00+00:00","active":true}
EOF

# ── 4. Тестовые посты ──
# Пост админа — «жертва» в проверках прав ниже. Отдельный файл, а не hello.md:
# тот участвует в тестах расстановки и меняется по ходу прогона.
cat > "$TMP/content/posts/owned-by-admin.md" <<'EOF'
---
title: Пост админа
slug: owned-by-admin
status: published
author: admin
date: 2026-01-01
---
Оригинальный текст. Автор не должен его перезаписать.
EOF
cat > "$TMP/content/posts/hello.md" <<'EOF'
---
title: Привет мир
slug: hello
status: published
category: novosti
date: 2026-01-01
---
Тело опубликованного поста.
EOF
cat > "$TMP/content/posts/archive-me.md" <<'EOF'
---
title: Кандидат в архив
slug: archive-me
status: published
category: novosti
date: 2026-01-02
---
Этот пост уедет в архив и должен исчезнуть с сайта.
EOF
cat > "$TMP/content/posts/draft.md" <<'EOF'
---
title: Черновик
slug: secret-draft
status: draft
date: 2026-01-01
---
Черновик не виден гостям.
EOF
cat > "$TMP/content/posts/future.md" <<'EOF'
---
title: Отложенный
slug: future-post
status: scheduled
scheduled_date: 2099-01-01T09:00
date: 2099-01-01
---
Ещё не время.
EOF
cat > "$TMP/content/posts/link.md" <<'EOF'
---
title: Вне списков
slug: unlisted-post
status: unlisted
date: 2026-01-01
---
Доступен по прямой ссылке.
EOF
cat > "$TMP/content/pages/about.md" <<'EOF'
---
title: О нас
slug: about
status: published
---
Про нас.
EOF
cat > "$TMP/content/pages/hidden.md" <<'EOF'
---
title: Скрытая
slug: hidden-page
status: draft
---
Черновик-страница.
EOF

# ── 5. Старт сервера ──
pushd "$TMP" >/dev/null
php -d display_errors=0 -d log_errors=1 -d error_reporting=32767 -S "127.0.0.1:$PORT" index.php >"$TMP/server.log" 2>&1 &
SRV=$!
popd >/dev/null

# Готов именно наш сервер, а не случайный процесс на занятом порту.
READY=0
for _ in $(seq 1 20); do
    if ! kill -0 "$SRV" 2>/dev/null; then break; fi
    if curl -fsS --max-time 2 "$BASE/novosti/hello/" | grep -q 'Тело опубликованного поста'; then READY=1; break; fi
    sleep 0.3
done
if [ "$READY" -ne 1 ]; then
    cat "$TMP/server.log" >&2
    exit 1
fi

# Защита служебных путей встроенного сервера на синтетических файлах.
mkdir -p "$TMP/.git" "$TMP/system/sessions"
printf 'fixture-secret' > "$TMP/system/probe.key"
printf 'fixture-session' > "$TMP/system/sessions/probe-session"
printf 'fixture-archive' > "$TMP/backups/probe.zip"
printf 'fixture-hidden' > "$TMP/.git/probe"
printf 'fixture-executable' > "$TMP/media/probe.php.jpg"
printf '%s' '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>' > "$TMP/media/probe.svg"
for route in '/system/probe.key' '/system/sessions/probe-session' '/backups/probe.zip' '/.git/probe' '/%2egit/probe' '/media/probe.php.jpg' '/content/posts/draft.md' '/users/admin.php' '/admin/views/layout.php'; do
    check "защита служебного пути $route" 403 --path-as-is "$BASE$route"
done
check "публичное медиа не блокируется" 200 "$BASE/media/probe.svg"
check "CSS панели не блокируется" 200 "$BASE/admin/assets/admin.css"

echo "Публичные маршруты:"
check "главная → 200"            200 "$BASE/"
check "пост → 200"               200 "$BASE/novosti/hello/"
check "категория → 200"          200 "$BASE/novosti/"
check "несуществующее → 404"     404 "$BASE/net/takogo/"
check "rss.xml → 200"            200 "$BASE/rss.xml"
check "sitemap.xml → 200"        200 "$BASE/sitemap.xml"

echo "Видимость по статусу:"
check "черновик-пост скрыт → 404"    404 "$BASE/posts/secret-draft/"
check "отложенный (будущее) → 404"   404 "$BASE/posts/future-post/"
check "unlisted по ссылке → 200"     200 "$BASE/posts/unlisted-post/"
check "страница published → 200"     200 "$BASE/about/"

# Архивы по датам и ленты авторов (посты фикстур датированы 2026-01-01)
check "архив года → 200"             200 "$BASE/2026/"
check "архив месяца → 200"           200 "$BASE/2026/01/"
check "пустой архив года → 404"      404 "$BASE/1999/"
check "пустой архив месяца → 404"    404 "$BASE/2026/07/"
check "несуществующий месяц → 404"   404 "$BASE/2026/13/"
check "лента автора → 200"           200 "$BASE/author/admin/"
check "лента чужого логина → 404"    404 "$BASE/author/nobody/"
check "лента автора без имени → 404" 404 "$BASE/author/"
check "страница архива вне диапазона → 404"  404 "$BASE/2026/01/page/9/"
# Черновик автора в его ленту не попадает: у petya все посты — черновики
check "лента автора без публикаций → 404"    404 "$BASE/author/petya/"
check "черновик-страница → 404"      404 "$BASE/hidden-page/"

echo "Авторизация и защита:"
CSRF="$(curl -s -c "$JAR" "$BASE/admin/" | grep -oE 'name="csrf" value="[^"]+"' | head -1 | sed 's/.*value="//; s/"//')"
curl -s -b "$JAR" -c "$JAR" -o /dev/null -X POST "$BASE/admin/" \
    --data-urlencode "csrf=$CSRF" --data-urlencode "username=admin" --data-urlencode "password=smoke12345"
check "админ вошёл: /admin/ → 200"          200 -b "$JAR" "$BASE/admin/"
check "CSRF: POST без токена → 403"          403 -b "$JAR" -X POST "$BASE/admin/settings/"

# Экран входа — на языке браузера: там ещё некому было выбрать язык, а настройка
# сайта к постороннему посетителю отношения не имеет
if curl -s -H 'Accept-Language: en-US,en;q=0.9' "$BASE/admin/" | grep -q '>Log in<'; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m вход: английский браузер → английский экран\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ вход: английский браузер получил не английский экран\033[0m\n'
fi
if curl -s -H 'Accept-Language: ru-RU,ru;q=0.9' "$BASE/admin/" | grep -q '>Войти<'; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m вход: русский браузер → русский экран\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ вход: русский браузер получил не русский экран\033[0m\n'
fi
if curl -s -H 'Accept-Language: de-DE,de;q=0.9' "$BASE/admin/" | grep -q '>Войти<'; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m вход: незнакомый язык → язык сайта\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ вход: незнакомый язык не откатился на язык сайта\033[0m\n'
fi

# Личные настройки панели (тема и язык) переехали из сайдбара в Настройки.
# Раздел теперь открыт всем ролям, но не-админ видит только эту карточку.
SET_HTML="$(curl -s -b "$JAR" "$BASE/admin/settings/")"
if printf '%s' "$SET_HTML" | grep -q 'name="admin_theme"' && printf '%s' "$SET_HTML" | grep -q 'name="admin_lang"'; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m настройки: карточка «Панель управления» на месте\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ настройки: нет полей темы/языка\033[0m\n'
fi
if printf '%s' "$(curl -s -b "$JAR" "$BASE/admin/")" | grep -q 'id="theme-toggle"'; then
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ сайдбар: старый переключатель темы не убран\033[0m\n'
else
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m сайдбар: переключатели убраны\n'
fi
# Выбор темы и языка сохраняется В ПРОФИЛЬ, а не только в сессию.
# Сохранение настроек перезаписывает config целиком, поэтому бэкапим и возвращаем —
# иначе следующие проверки поедут на изменённом конфиге.
cp "$TMP/config.php" "$TMP/config.before-ui.php"
curl -s -b "$JAR" -o /dev/null -X POST "$BASE/admin/settings/" \
    --data-urlencode "csrf=$CSRF" --data-urlencode "admin_theme=dark" --data-urlencode "admin_lang=en" \
    --data-urlencode "site_title=Smoke" --data-urlencode "posts_per_page=10"
if grep -qE '"admin_theme": *"dark"' "$TMP/users/admin.php" \
   && grep -qE '"language": *"en"' "$TMP/users/admin.php"; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m тема и язык записались в профиль пользователя\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ тема/язык не сохранились в профиль\033[0m\n'
fi
mv "$TMP/config.before-ui.php" "$TMP/config.php"

echo "Расстановка (drag-and-drop):"
curl -s -b "$JAR" -o /dev/null -X POST "$BASE/admin/categories/create/" \
    --data-urlencode "csrf=$CSRF" --data-urlencode 'title=Tech' --data-urlencode 'slug=tech'
structureVersion() { curl -s -b "$JAR" "$BASE/admin/structure/" | grep -oE 'data-version="[^"]+"' | head -1 | sed 's/.*="//;s/"//'; }
TREE_VERSION="$(structureVersion)"

check "reorder без CSRF → 403"   403 -b "$JAR" -X POST "$BASE/admin/reorder/" \
    --data-urlencode 'data={"sections":[{"category":"tech","posts":["hello.md"]}]}'
check "reorder с CSRF → 200"     200 -b "$JAR" -X POST "$BASE/admin/reorder/" \
    --data-urlencode "csrf=$CSRF" \
    --data-urlencode "data={\"version\":\"$TREE_VERSION\",\"sections\":[{\"category\":\"tech\",\"posts\":[\"hello.md\"]}]}"
check "reorder устаревшая версия → 409" 409 -b "$JAR" -X POST "$BASE/admin/reorder/" \
    --data-urlencode "csrf=$CSRF" --data-urlencode "data={\"version\":\"$TREE_VERSION\",\"sections\":[{\"category\":\"novosti\",\"posts\":[\"hello.md\"]}]}"
if grep -q 'category: tech' "$TMP/content/posts/hello.md"; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m reorder: пост перенесён в tech (файл обновлён)\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ reorder: категория поста не изменилась в файле\033[0m\n'
fi
check "reorder-редирект старого URL → 301"   301 "$BASE/novosti/hello/"

# Номера пишутся только при ручном порядке: иначе дерево всё равно рендерится
# расчётом (алфавит/даты) и записанный position молча игнорировался бы.
# Перенос в другой раздел обязан работать при любом режиме.
# Явно задаём заведомый номер в фикстуре. При нулевой исходной позиции
# перемещение больше не обязано переписывать неизменённое поле.
php -r 'require $argv[1]."/system/FrontmatterParser.php"; require $argv[1]."/system/FrontmatterSerializer.php";
$p=$argv[1]."/content/posts/hello.md"; $d=FrontmatterParser::parse(file_get_contents($p)); $d["meta"]["position"]=7;
file_put_contents($p, FrontmatterSerializer::serialize($d["meta"],$d["body"]));' "$TMP"
POS_BEFORE="$(grep -E '^position:' "$TMP/content/posts/hello.md" | head -1)"
sed -i.bak 's/"posts_per_page":10/"posts_per_page":10,"article_order":"alpha"/' "$TMP/config.php"
curl -s -b "$JAR" -o /dev/null -X POST "$BASE/admin/reorder/" \
    --data-urlencode "csrf=$CSRF" \
    --data-urlencode "data={\"version\":\"$(structureVersion)\",\"sections\":[{\"category\":\"novosti\",\"posts\":[\"hello.md\"]}]}"
POS_AFTER="$(grep -E '^position:' "$TMP/content/posts/hello.md" | head -1)"
if [ "$POS_BEFORE" = "position: 7" ] && [ "$POS_AFTER" = "position: 7" ]; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m не ручной порядок: position в файле не переписан\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ не ручной порядок: position изменился (%s → %s)\033[0m\n' "$POS_BEFORE" "$POS_AFTER"
fi
if grep -q 'category: novosti' "$TMP/content/posts/hello.md"; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m не ручной порядок: перенос между разделами всё равно работает\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ не ручной порядок: категория не изменилась\033[0m\n'
fi
# Тема должна получить признак режима: 0 — расставлять номера нельзя, дерево
# рендерится расчётом; 1 — ручной порядок, перетаскивание внутри раздела имеет смысл
sed -i.bak 's/"theme":"default"/"theme":"deeno-docs"/' "$TMP/config.php"
if curl -s -b "$JAR" "$BASE/" | grep -q 'data-reorder-manual="0"'; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m тема deeno-docs получила data-reorder-manual="0"\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ тема не получила признак не-ручного порядка\033[0m\n'
fi
sed -i.bak 's/,"article_order":"alpha"/,"article_order":"manual"/' "$TMP/config.php"
if curl -s -b "$JAR" "$BASE/" | grep -q 'data-reorder-manual="1"'; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m при ручном порядке признак меняется на "1"\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ при ручном порядке признак не стал "1"\033[0m\n'
fi
if curl -s "$BASE/" | grep -q 'data-reorder-manual'; then
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ гостю отдаются данные для расстановки\033[0m\n'
else
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m гостю дерево отдаётся без данных расстановки\n'
fi
sed -i.bak 's/"theme":"deeno-docs"/"theme":"default"/; s/,"article_order":"manual"//' "$TMP/config.php"

echo "Content-Security-Policy:"
CSP_HDR="$(curl -s -D- -o /dev/null "$BASE/" | grep -i '^content-security-policy:')"
CSP_SCRIPT="$(printf '%s' "$CSP_HDR" | grep -oiE "script-src[^;]*")"
if printf '%s' "$CSP_HDR" | grep -q .; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m заголовок отдаётся публичной частью\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ CSP-заголовок не отдаётся\033[0m\n'
fi
# Главный смысл ужесточения: чужой скрипт не выполнится ни со стороннего
# домена, ни из тела страницы. Раньше политика разрешала и то, и другое.
if printf '%s' "$CSP_SCRIPT" | grep -q "unsafe-inline"; then
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ script-src разрешает unsafe-inline\033[0m\n'
else
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m script-src без unsafe-inline\n'
fi
if printf '%s' "$CSP_SCRIPT" | grep -qE "https:( |;|$)"; then
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ script-src разрешает любой https-домен\033[0m\n'
else
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m script-src не разрешает произвольные домены\n'
fi
# Отпечаток обязан быть в кавычках: без них браузер игнорирует токен и
# блокирует инлайн-скрипт темы (анти-мигание тёмной темы). Ошибки в консоли
# при этом нет — сайт просто перестаёт применять сохранённую тему.
#
# Проверяем на deeno-news: в теме default инлайн-скриптов нет, отпечатку
# взяться неоткуда и проверка была бы бессмысленно зелёной (или ложно красной).
sed -i.bak 's/"theme":"default"/"theme":"deeno-news"/' "$TMP/config.php"
CSP_INLINE="$(curl -s -D- -o /dev/null "$BASE/" | grep -i '^content-security-policy:' | grep -oiE "script-src[^;]*")"
if printf '%s' "$CSP_INLINE" | grep -qE "'sha256-[A-Za-z0-9+/]+={0,2}'"; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m отпечаток инлайн-скрипта в кавычках (иначе браузер его игнорирует)\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ отпечаток без кавычек или отсутствует: %s\033[0m\n' "$CSP_INLINE"
fi
sed -i.bak 's/"theme":"deeno-news"/"theme":"default"/' "$TMP/config.php"
# Видео вставляется движком как iframe на youtube-nocookie/vimeo — политика
# обязана их пропускать, иначе ролики в статьях перестанут проигрываться
if printf '%s' "$CSP_HDR" | grep -q "youtube-nocookie.com" && printf '%s' "$CSP_HDR" | grep -q "player.vimeo.com"; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m frame-src пропускает видео YouTube/Vimeo\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ frame-src не пропускает видео — ролики сломаются\033[0m\n'
fi
# Домены из настройки должны попадать в политику, иначе счётчик молча не работает
sed -i.bak 's/"cache_enabled":false/"cache_enabled":false,"external_scripts":"mc.yandex.ru"/' "$TMP/config.php"
if curl -s -D- -o /dev/null "$BASE/" | grep -i '^content-security-policy:' | grep -q "https://mc.yandex.ru"; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m домен счётчика из настроек попадает в политику\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ домен счётчика не попал в политику\033[0m\n'
fi
sed -i.bak 's/,"external_scripts":"mc.yandex.ru"//' "$TMP/config.php"
# У админки своя политика с nonce (её страницы не кэшируются). Фронтовый
# заголовок не должен её перекрывать — header() затёр бы админскую.
if curl -s -D- -o /dev/null -b "$JAR" "$BASE/admin/" | grep -i '^content-security-policy:' | grep -q "nonce-"; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m админка сохраняет свой CSP с nonce\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ админка потеряла свой CSP с nonce\033[0m\n'
fi

echo "Архивация статей:"
# hello.md опубликован и виден на сайте — убираем его в архив кнопкой из списка
CSRF="$(curl -s -b "$JAR" "$BASE/admin/posts/" | grep -oE 'name="csrf" value="[^"]+"' | head -1 | sed 's/.*value="//; s/"//')"
curl -s -b "$JAR" -o /dev/null -X POST "$BASE/admin/posts/archive/" \
    --data-urlencode "csrf=$CSRF" --data-urlencode "file=archive-me.md"

if grep -q 'status: archived' "$TMP/content/posts/archive-me.md"; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m кнопка «в архив» сменила статус в файле\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ статус archived в файле не выставлен\033[0m\n'
fi
if grep -q 'должен исчезнуть с сайта' "$TMP/content/posts/archive-me.md"; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m материал не удалён — тело на месте\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ архивация испортила тело материала\033[0m\n'
fi

check "архивный пост по прямой ссылке → 404"  404 "$BASE/novosti/archive-me/"
if curl -s "$BASE/" | grep -q 'Кандидат в архив'; then
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ архивный пост остался в ленте на главной\033[0m\n'
else
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m архивного поста нет в ленте на главной\n'
fi
if curl -s "$BASE/sitemap.xml" | grep -q '/novosti/archive-me/'; then
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ архивный пост остался в Sitemap\033[0m\n'
else
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m архивного поста нет в Sitemap\n'
fi
if curl -s "$BASE/rss.xml" | grep -q '/novosti/archive-me/'; then
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ архивный пост остался в RSS\033[0m\n'
else
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m архивного поста нет в RSS\n'
fi

check "архивация без CSRF → 403"  403 -b "$JAR" -X POST "$BASE/admin/posts/archive/" \
    --data-urlencode "file=archive-me.md"

# Возврат из архива — всегда в черновик, а не обратно в публикацию
CSRF="$(curl -s -b "$JAR" "$BASE/admin/posts/" | grep -oE 'name="csrf" value="[^"]+"' | head -1 | sed 's/.*value="//; s/"//')"
curl -s -b "$JAR" -o /dev/null -X POST "$BASE/admin/posts/archive/" \
    --data-urlencode "csrf=$CSRF" --data-urlencode "file=archive-me.md"
if grep -q 'status: draft' "$TMP/content/posts/archive-me.md"; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m возврат из архива даёт черновик (не тихую публикацию)\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ возврат из архива не дал черновик\033[0m\n'
fi
check "пост из архива публично недоступен (черновик) → 404"  404 "$BASE/novosti/archive-me/"

echo "История версий:"
# Первое сохранение существующего поста должно унести прежнюю версию в историю.
CSRF="$(curl -s -b "$JAR" "$BASE/admin/posts/edit/?file=hello.md" | grep -oE 'name="csrf" value="[^"]+"' | head -1 | sed 's/.*value="//; s/"//')"
curl -s -b "$JAR" -o /dev/null -X POST "$BASE/admin/posts/save/" \
    --data-urlencode "csrf=$CSRF" --data-urlencode "file=hello.md" --data-urlencode "edit_version=$(php -r 'echo hash_file("sha256", $argv[1]);' "$TMP/content/posts/hello.md")" \
    --data-urlencode "title=Привет мир" --data-urlencode "slug=hello" \
    --data-urlencode "category=novosti" --data-urlencode "status=published" \
    --data-urlencode "date=2026-01-01" --data-urlencode "content=Текст после первой правки."

REV_ID="$(ls -1 "$TMP/content/revisions/posts/hello/" 2>/dev/null | head -1 | sed 's/\.md$//')"
if [ -n "$REV_ID" ]; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m версия создана при сохранении (%s)\n' "$REV_ID"
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ версия при сохранении не создана\033[0m\n'
fi

if grep -q 'Тело опубликованного поста' "$TMP/content/revisions/posts/hello/$REV_ID.md" 2>/dev/null; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m в версии лежит ПРЕЖНИЙ текст\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ в версии не прежний текст\033[0m\n'
fi

check "просмотр версии → 200"             200 -b "$JAR" "$BASE/admin/posts/revision/?file=hello.md&rev=$REV_ID"
check "несуществующая версия → 404"       404 -b "$JAR" "$BASE/admin/posts/revision/?file=hello.md&rev=20990101-000000-000-x"
check "восстановление без CSRF → 403"     403 -b "$JAR" -X POST "$BASE/admin/posts/restore/" \
    --data-urlencode "file=hello.md" --data-urlencode "rev=$REV_ID"

CSRF="$(curl -s -b "$JAR" "$BASE/admin/posts/edit/?file=hello.md" | grep -oE 'name="csrf" value="[^"]+"' | head -1 | sed 's/.*value="//; s/"//')"
curl -s -b "$JAR" -o /dev/null -X POST "$BASE/admin/posts/restore/" \
    --data-urlencode "csrf=$CSRF" --data-urlencode "file=hello.md" --data-urlencode "rev=$REV_ID" --data-urlencode "edit_version=$(php -r 'echo hash_file("sha256", $argv[1]);' "$TMP/content/posts/hello.md")"
if grep -q 'Тело опубликованного поста' "$TMP/content/posts/hello.md"; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m восстановление вернуло прежний текст в файл\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ восстановление не изменило файл\033[0m\n'
fi
# Откат обратим: состояние до отката тоже должно уйти в историю
if [ "$(ls -1 "$TMP/content/revisions/posts/hello/" | wc -l | tr -d ' ')" = "2" ]; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m состояние до отката сохранено (откат обратим)\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ состояние до отката не сохранено\033[0m\n'
fi

# Удаление материала уносит и его историю с диска.
# Сначала правим черновик, чтобы история у него появилась.
CSRF="$(curl -s -b "$JAR" "$BASE/admin/posts/edit/?file=draft.md" | grep -oE 'name="csrf" value="[^"]+"' | head -1 | sed 's/.*value="//; s/"//')"
curl -s -b "$JAR" -o /dev/null -X POST "$BASE/admin/posts/save/" \
    --data-urlencode "csrf=$CSRF" --data-urlencode "file=draft.md" --data-urlencode "edit_version=$(php -r 'echo hash_file("sha256", $argv[1]);' "$TMP/content/posts/draft.md")" \
    --data-urlencode "title=Черновик" --data-urlencode "slug=secret-draft" \
    --data-urlencode "status=draft" --data-urlencode "date=2026-01-01" \
    --data-urlencode "content=Черновик после правки."
if [ -d "$TMP/content/revisions/posts/draft" ]; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m у черновика появилась история\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ история черновика не создана\033[0m\n'
fi

CSRF="$(curl -s -b "$JAR" "$BASE/admin/posts/" | grep -oE 'name="csrf" value="[^"]+"' | head -1 | sed 's/.*value="//; s/"//')"
curl -s -b "$JAR" -o /dev/null -X POST "$BASE/admin/posts/delete/" \
    --data-urlencode "csrf=$CSRF" --data-urlencode "file=draft.md"
if [ ! -d "$TMP/content/revisions/posts/draft" ]; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m удаление материала унесло его историю с диска\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ история удалённого материала осталась на диске\033[0m\n'
fi
check "история удалённого материала недоступна" 403 -b "$JAR" "$BASE/admin/posts/revision/?file=draft.md&rev=$REV_ID"

echo "Разграничение прав (роль author):"
JAR2="$TMP/cookies-author.txt"
CSRF_A="$(curl -s -c "$JAR2" "$BASE/admin/" | grep -oE 'name="csrf" value="[^"]+"' | head -1 | sed 's/.*value="//; s/"//')"
curl -s -b "$JAR2" -c "$JAR2" -o /dev/null -X POST "$BASE/admin/" \
    --data-urlencode "csrf=$CSRF_A" --data-urlencode "username=petya" --data-urlencode "password=smoke12345"
check "author вошёл: /admin/ → 200"   200 -b "$JAR2" "$BASE/admin/"

# Чужой пост нельзя перезаписать, подставив его имя файла в форму. До фикса
# маршрут сохранения проверял только CSRF: author затирал любой пост и
# становился его автором. Проверка на открытие редактора этого не ловила —
# форму можно не открывать, а отправить POST напрямую.
check "author: сохранение ЧУЖОГО поста → 403"   403 -b "$JAR2" -X POST "$BASE/admin/posts/save/" \
    --data-urlencode "csrf=$CSRF_A" --data-urlencode "file=owned-by-admin.md" \
    --data-urlencode "title=ВЗЛОМАНО" --data-urlencode "content=подменено" --data-urlencode "status=published"
if grep -q 'title: Пост админа' "$TMP/content/posts/owned-by-admin.md" \
   && grep -q 'author: admin' "$TMP/content/posts/owned-by-admin.md"; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m чужой пост не изменился (заголовок и автор на месте)\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ чужой пост перезаписан автором\033[0m\n'
fi
check "author: удаление ЧУЖОГО поста → 403"     403 -b "$JAR2" -X POST "$BASE/admin/posts/delete/" \
    --data-urlencode "csrf=$CSRF_A" --data-urlencode "file=owned-by-admin.md"
if [ -f "$TMP/content/posts/owned-by-admin.md" ]; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m чужой пост не удалён\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ автор удалил чужой пост\033[0m\n'
fi

# Обратная сторона: собственная работа автора не должна пострадать от проверки
check "author: свой новый пост сохраняется → 302"  302 -b "$JAR2" -X POST "$BASE/admin/posts/save/" \
    --data-urlencode "csrf=$CSRF_A" --data-urlencode "file=" \
    --data-urlencode "title=Пост автора" --data-urlencode "content=текст" --data-urlencode "status=draft"
if ls "$TMP"/content/posts/*post-avtora*.md >/dev/null 2>&1; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m свой пост создан (файл на диске)\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ автор не смог создать свой пост\033[0m\n'
fi

# Разделы, закрытые для роли author по модели прав (раздел 10 ТЗ)
check "author: страницы закрыты → 403"       403 -b "$JAR2" "$BASE/admin/pages/"
check "author: категории закрыты → 403"      403 -b "$JAR2" "$BASE/admin/categories/"
check "author: пользователи закрыты → 403"   403 -b "$JAR2" "$BASE/admin/users/"
check "author: плагины закрыты → 403"        403 -b "$JAR2" "$BASE/admin/plugins/"
check "author: темы закрыты → 403"           403 -b "$JAR2" "$BASE/admin/themes/"
check "author: бэкапы закрыты → 403"         403 -b "$JAR2" "$BASE/admin/backups/"
check "author: журнал закрыт → 403"          403 -b "$JAR2" "$BASE/admin/activity/"
check "author: структура закрыта → 403"      403 -b "$JAR2" "$BASE/admin/structure/"
check "author: расстановка закрыта → 403"    403 -b "$JAR2" -X POST "$BASE/admin/reorder/" \
    --data-urlencode "csrf=$CSRF_A" --data-urlencode 'data={"sections":[]}'
# Личные настройки панели открыты всем ролям — это не дыра, а осознанное решение
check "author: настройки панели доступны → 200"  200 -b "$JAR2" "$BASE/admin/settings/"

echo "Структура (расстановка в админке):"
check "структура: админ → 200"   200 -b "$JAR" "$BASE/admin/structure/"
# Дерево должно нести данные для сохранения и сам материал
STRUCT="$(curl -s -b "$JAR" "$BASE/admin/structure/")"
if printf '%s' "$STRUCT" | grep -q 'data-url="/admin/reorder/"' \
   && printf '%s' "$STRUCT" | grep -q 'data-file="hello.md"' \
   && printf '%s' "$STRUCT" | grep -q 'data-category="novosti"'; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m структура: дерево несёт файл, раздел и адрес сохранения\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ структура: в дереве нет нужных data-атрибутов\033[0m\n'
fi
# Непубличные материалы в дереве видны (это рабочий инструмент, а не витрина):
# у smoke к этому месту остаются отложенный и unlisted
if printf '%s' "$STRUCT" | grep -q 'badge badge--'; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m структура: непубличные материалы тоже в дереве\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ структура: непубличных материалов нет в дереве\033[0m\n'
fi

echo "Журнал действий:"
check "журнал: админ → 200"   200 -b "$JAR" "$BASE/admin/activity/"
# Вход админа выше по файлу обязан был оставить след
if grep -q '"event":"auth.login"' "$TMP/system/logs/activity.log" 2>/dev/null; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m журнал: вход админа записан\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ журнал: входа админа нет в activity.log\033[0m\n'
fi
# Правка контента тоже попадает в журнал (сохранения постов были выше)
if grep -q '"event":"post.saved"' "$TMP/system/logs/activity.log" 2>/dev/null; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m журнал: сохранение поста записано\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ журнал: сохранения поста нет в activity.log\033[0m\n'
fi
check "журнал: очистка без CSRF → 403"  403 -b "$JAR" -X POST "$BASE/admin/activity/clear/"

echo "Плагины v2 (настройки и маршруты):"
# Тестовый плагин: объявляет настройки в plugin.json и свой маршрут в plugin.php.
mkdir -p "$TMP/plugins/smoke-demo"
cat > "$TMP/plugins/smoke-demo/plugin.json" <<'EOF'
{
  "name": "Smoke demo",
  "version": "1.0",
  "settings": [
    { "key": "greeting", "label": "Приветствие", "type": "text", "default": "hi" },
    { "key": "loud", "label": "Громко", "type": "checkbox", "default": false }
  ]
}
EOF
cat > "$TMP/plugins/smoke-demo/plugin.php" <<'EOF'
<?php
declare(strict_types=1);
PluginManager::route('smoke-hello', function (): void {
    $g = (string)PluginManager::setting('smoke-demo', 'greeting');
    if (PluginManager::setting('smoke-demo', 'loud')) $g = strtoupper($g);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'PLUGIN-ROUTE:' . $g;
});
EOF
# Включаем плагин в конфиге
sed -i.bak 's/"social-links"\]/"social-links","smoke-demo"]/' "$TMP/config.php"

# Кнопка настроек и модалка появляются только у плагина со схемой
PL_HTML="$(curl -s -b "$JAR" "$BASE/admin/plugins/")"
if printf '%s' "$PL_HTML" | grep -q 'js-plugin-settings' && printf '%s' "$PL_HTML" | grep -q 'id="plugin-settings-smoke-demo"'; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m плагины: шестерёнка и модалка настроек отрисованы\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ плагины: нет кнопки настроек или модалки\033[0m\n'
fi

# Маршрут плагина работает и отдаёт значение по умолчанию
if curl -s "$BASE/smoke-hello/" | grep -q 'PLUGIN-ROUTE:hi'; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m маршрут плагина отвечает (значение по умолчанию)\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ маршрут плагина не отвечает\033[0m\n'
fi

# Сохранение настроек через форму админки
curl -s -o /dev/null -b "$JAR" -X POST "$BASE/admin/plugins/settings/" \
    --data-urlencode "csrf=$CSRF" --data-urlencode "name=smoke-demo" \
    --data-urlencode "greeting=privet" --data-urlencode "loud=1"
if grep -q '"greeting": *"privet"' "$TMP/system/plugin-data.php" 2>/dev/null; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m настройки плагина сохранены в system/plugin-data.php\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ настройки плагина не сохранились\033[0m\n'
fi
# Сохранённое значение реально применяется на маршруте (loud=1 → верхний регистр)
if curl -s "$BASE/smoke-hello/" | grep -q 'PLUGIN-ROUTE:PRIVET'; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m плагин читает сохранённые настройки (checkbox применён)\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ плагин не видит сохранённые настройки\033[0m\n'
fi
# Плагин не может перебить существующий адрес сайта: маршрут ядра сильнее.
# (Маршруты плагинов спрашиваются внутри handle404 — то есть только когда ядро
# ничего не нашло; /about/ — реальная страница из фикстур.)
if curl -s "$BASE/about/" | grep -q 'PLUGIN-ROUTE'; then
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ плагин перебил существующую страницу\033[0m\n'
else
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m маршруты плагина не перебивают адреса ядра\n'
fi
sed -i.bak 's/,"smoke-demo"\]/]/' "$TMP/config.php"
rm -rf "$TMP/plugins/smoke-demo" "$TMP/system/plugin-data.php"

echo "RSS и соцсети как плагины:"
# Лента и ссылки на соцсети переехали в плагины rss и social-links.
# Ядро о них не знает: выключили плагин — функции нет вообще.
if curl -s "$BASE/rss.xml" | grep -q '<rss'; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m плагин rss отдаёт валидную ленту\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ плагин rss не отдал ленту\033[0m\n'
fi
# Автодискавери-<link> добавляет плагин через site.head
check "лента рубрики → 200"          200 "$BASE/novosti/rss.xml"
check "лента чужой рубрики → 404"    404 "$BASE/net-takoy-rubriki/rss.xml"
if curl -s "$BASE/novosti/rss.xml" | grep -q '<atom:link href="[^"]*novosti/rss.xml"'; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m лента рубрики ссылается сама на себя\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ в ленте рубрики неверный atom:link self\033[0m\n'
fi
# В ленте рубрики только её посты: hello.md лежит в novosti, about — страница
if curl -s "$BASE/novosti/rss.xml" | grep -q '/novosti/hello/'; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m лента рубрики содержит её посты\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ лента рубрики не содержит постов рубрики\033[0m\n'
fi
if curl -s "$BASE/novosti/" | grep -q 'novosti/rss.xml'; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m страница рубрики объявляет свою ленту\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ на странице рубрики нет автодискавери её ленты\033[0m\n'
fi
# На обычной странице ссылки на «ленту рубрики» быть не должно
if curl -s "$BASE/about/" | grep -q 'about/rss.xml'; then
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ страница притворяется рубрикой (лишний rss-link)\033[0m\n'
else
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m у обычной страницы ленты рубрики нет\n'
fi
if curl -s "$BASE/" | grep -q 'application/rss+xml'; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m автодискавери RSS в <head> (от плагина)\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ нет автодискавери RSS в <head>\033[0m\n'
fi
# Ссылки на соцсети: пока не заданы — тема ничего не рисует
if curl -s "$BASE/" | grep -q 'aria-label="telegram"'; then
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ соцсети показаны, хотя адрес не задан\033[0m\n'
else
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m соцсети не показаны, пока адреса не заданы\n'
fi
# Задаём адрес через настройки плагина — ссылка появляется в подвале
curl -s -o /dev/null -b "$JAR" -X POST "$BASE/admin/plugins/settings/" \
    --data-urlencode "csrf=$CSRF" --data-urlencode "name=social-links" \
    --data-urlencode "telegram=https://t.me/deeno" --data-urlencode "vk=не-ссылка"
HOME_HTML="$(curl -s "$BASE/")"
if printf '%s' "$HOME_HTML" | grep -q 'https://t.me/deeno'; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m заданная соцсеть появилась на сайте\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ заданная соцсеть не появилась\033[0m\n'
fi
# Мусор вместо URL в подвал не пускаем (в теме — только http(s))
if printf '%s' "$HOME_HTML" | grep -q 'не-ссылка'; then
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ не-URL просочился в разметку\033[0m\n'
else
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m значение без http(s) отброшено\n'
fi
# Настройки RSS и соцсетей больше не живут в «Настройках сайта»
SET2="$(curl -s -b "$JAR" "$BASE/admin/settings/")"
if printf '%s' "$SET2" | grep -qE 'name="rss_enabled"|name="social\['; then
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ в Настройках остались поля RSS/соцсетей\033[0m\n'
else
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m Настройки сайта очищены от RSS и соцсетей\n'
fi
# Выключаем оба плагина — функции пропадают полностью
sed -i.bak 's/"plugins":\["rss","social-links"\]/"plugins":[]/' "$TMP/config.php"
rm -rf "$TMP/cache/pages"
check "без плагина rss.xml → 404"   404 "$BASE/rss.xml"
OFF_HTML="$(curl -s "$BASE/")"
if printf '%s' "$OFF_HTML" | grep -q 'application/rss+xml'; then
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ автодискавери остался после выключения плагина\033[0m\n'
else
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m без плагина автодискавери исчез\n'
fi
if printf '%s' "$OFF_HTML" | grep -q 'https://t.me/deeno'; then
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ соцсети остались после выключения плагина\033[0m\n'
else
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m без плагина соцсети исчезли\n'
fi
sed -i.bak 's/"plugins":\[\]/"plugins":["rss","social-links"]/' "$TMP/config.php"
rm -rf "$TMP/cache/pages"

echo "Демо-режим:"
# Публичная песочница: изменяющие действия запрещены на СЕРВЕРЕ (не только в UI),
# создание/правка контента и личные настройки панели — разрешены.
sed -i.bak 's/"cache_enabled":false/"cache_enabled":false,"demo_mode":true/' "$TMP/config.php"

# Запрещённое: создание пользователя. Проверяем и редирект на ?demo=1, и что
# файл пользователя НЕ появился (доказывает серверный отказ, а не только UI).
DEMO_LOC="$(curl -s -o /dev/null -D- -b "$JAR" -X POST "$BASE/admin/users/save/" \
    --data-urlencode "csrf=$CSRF" --data-urlencode "username=hacker" \
    --data-urlencode "password=hacker12345" --data-urlencode "role=admin" | grep -i '^location:')"
if printf '%s' "$DEMO_LOC" | grep -q 'demo=1' && [ ! -f "$TMP/users/hacker.php" ]; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m демо: создание пользователя заблокировано (редирект ?demo=1, файла нет)\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ демо: пользователь создан или не было отказа\033[0m\n'
fi

# Запрещённое: удаление поста. Файл должен уцелеть.
curl -s -o /dev/null -b "$JAR" -X POST "$BASE/admin/posts/delete/" \
    --data-urlencode "csrf=$CSRF" --data-urlencode "file=owned-by-admin.md"
if [ -f "$TMP/content/posts/owned-by-admin.md" ]; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m демо: удаление поста заблокировано (файл на месте)\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ демо: пост удалён под демо-режимом\033[0m\n'
fi

# Запрещённое: архивация. Гость убрал бы чужой пост с публичной витрины.
curl -s -o /dev/null -b "$JAR" -X POST "$BASE/admin/posts/archive/" \
    --data-urlencode "csrf=$CSRF" --data-urlencode "file=owned-by-admin.md"
if grep -q 'status: published' "$TMP/content/posts/owned-by-admin.md"; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m демо: архивация заблокирована (пост остался опубликованным)\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ демо: пост убран в архив под демо-режимом\033[0m\n'
fi

# Разрешённое, но принудительно в draft: гость шлёт status=published, а файл
# ОБЯЗАН сохраниться черновиком — на публичный фронт контент гостя не попадает.
curl -s -o /dev/null -b "$JAR" -X POST "$BASE/admin/posts/save/" \
    --data-urlencode "csrf=$CSRF" --data-urlencode "file=" \
    --data-urlencode "title=Демо пост" --data-urlencode "content=текст" --data-urlencode "status=published"
DEMO_POST="$(ls "$TMP"/content/posts/*demo-post*.md 2>/dev/null | head -1)"
if [ -n "$DEMO_POST" ] && grep -qE '^status: draft' "$DEMO_POST"; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m демо: пост создаётся, но принудительно в draft (не публичен)\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ демо: пост не создан или не ушёл в draft (status=%s)\033[0m\n' "$(grep -oE '^status: .*' "$DEMO_POST" 2>/dev/null)"
fi


# Published content stays identical; edits become a working copy.
DEMO_LIVE="$TMP/content/posts/owned-by-admin.md"
DEMO_VERSION="$(php -r 'echo hash_file("sha256",$argv[1]);' "$DEMO_LIVE")"
curl -s -o /dev/null -b "$JAR" -X POST "$BASE/admin/posts/save/" \
    --data-urlencode "csrf=$CSRF" --data-urlencode "file=owned-by-admin.md" \
    --data-urlencode "edit_version=$DEMO_VERSION" --data-urlencode "work_version=" \
    --data-urlencode "title=Demo working copy" --data-urlencode "content=DEMO_WORKING_TEXT" \
    --data-urlencode "status=published"
if [ "$(php -r 'echo hash_file("sha256",$argv[1]);' "$DEMO_LIVE")" = "$DEMO_VERSION" ] &&
   curl -s -b "$JAR" "$BASE/admin/posts/edit/?file=owned-by-admin.md" | grep -q 'DEMO_WORKING_TEXT'; then
    PASS=$((PASS + 1)); printf '  ✓ demo: published material unchanged and working copy saved\n'
else
    FAIL=$((FAIL + 1)); printf '  ✗ demo: published material or working copy invalid\n'
fi
# English login regardless of browser language.
if curl -s -H 'Accept-Language: ru-RU,ru;q=0.9' "$BASE/admin/" | grep -q '>Log in<'; then
    PASS=$((PASS + 1)); printf '  ✓ demo: English login with Russian browser\n'
else
    FAIL=$((FAIL + 1)); printf '  ✗ demo: login is not English\n'
fi
check "demo password reset unavailable" 302 "$BASE/admin/reset/"
check "demo backup download unavailable" 302 -b "$JAR" "$BASE/admin/backups/download/?file=probe.zip"
check "demo backup schedule unavailable" 302 -b "$JAR" -X POST "$BASE/admin/backups/schedule/" --data-urlencode "csrf=$CSRF"
DEMO_CONFIG="$(php -r 'echo hash_file("sha256",$argv[1]);' "$TMP/config.php")"
DEMO_PROFILE="$(php -r 'echo hash_file("sha256",$argv[1]);' "$TMP/users/admin.php")"
curl -s -o /dev/null -b "$JAR" -X POST "$BASE/admin/settings/" --data-urlencode "csrf=$CSRF" \
    --data-urlencode "admin_lang=ru" --data-urlencode "admin_theme=dark" --data-urlencode "site_url=https://invalid.example"
if [ "$(php -r 'echo hash_file("sha256",$argv[1]);' "$TMP/config.php")" = "$DEMO_CONFIG" ] &&
   [ "$(php -r 'echo hash_file("sha256",$argv[1]);' "$TMP/users/admin.php")" = "$DEMO_PROFILE" ] &&
   curl -s -b "$JAR" "$BASE/admin/settings/" | grep -q 'lang="ru" data-theme="dark"'; then
    PASS=$((PASS + 1)); printf '  ✓ demo: personal settings only affect the session\n'
else
    FAIL=$((FAIL + 1)); printf '  ✗ demo: session or shared settings invalid\n'
fi

# Запрещённое: загрузка медиа (AJAX-эндпоинт) — 403 JSON, не редирект.
UP_CODE="$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" -X POST "$BASE/admin/media/upload/" \
    --data-urlencode "csrf=$CSRF")"
if [ "$UP_CODE" = "403" ]; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m демо: загрузка медиа заблокирована (403)\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ демо: загрузка медиа не заблокирована (код %s)\033[0m\n' "$UP_CODE"
fi

# Запрещённое: правка категории (её название видно на фронте) → редирект ?demo=1.
CAT_LOC="$(curl -s -o /dev/null -D- -b "$JAR" -X POST "$BASE/admin/categories/save/" \
    --data-urlencode "csrf=$CSRF" --data-urlencode "slug=novosti" \
    --data-urlencode "title=ВЗЛОМ" | grep -i '^location:')"
if printf '%s' "$CAT_LOC" | grep -q 'demo=1'; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m демо: правка категории заблокирована (редирект ?demo=1)\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ демо: правка категории не заблокирована\033[0m\n'
fi

# Настройки сайта видны в отключённых полях, личная карточка — доступна.
DEMO_SET="$(curl -s -b "$JAR" "$BASE/admin/settings/")"
if printf '%s' "$DEMO_SET" | grep -q 'name="admin_theme"' && printf '%s' "$DEMO_SET" | grep -q 'name="site_url"' && printf '%s' "$DEMO_SET" | grep -q '<fieldset disabled'; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m демо: настройки сайта отключены, карточка панели доступна\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ демо: настройки сайта не отключены у демо-админа\033[0m\n'
fi

# Плашка «демо-режим» видна в шапке админки.
if printf '%s' "$(curl -s -b "$JAR" "$BASE/admin/")" | grep -q 'demo-banner'; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m демо: плашка в шапке админки\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ демо: плашки в шапке нет\033[0m\n'
fi
sed -i.bak 's/,"demo_mode":true//' "$TMP/config.php"

echo "«Запомнить меня»:"
# Отдельный jar: логинимся с галочкой, потом выбрасываем сессионную куку и
# проверяем, что в панель пускает одна лишь remember-кука.
JAR_R="$TMP/cookies-remember.txt"
CSRF_R="$(curl -s -c "$JAR_R" "$BASE/admin/" | grep -oE 'name="csrf" value="[^"]+"' | head -1 | sed 's/.*value="//; s/"//')"
curl -s -b "$JAR_R" -c "$JAR_R" -o /dev/null -X POST "$BASE/admin/" \
    --data-urlencode "csrf=$CSRF_R" --data-urlencode "username=admin" \
    --data-urlencode "password=smoke12345" --data-urlencode "remember=1"
REM="$(grep deeno_remember "$JAR_R" | awk '{print $7}')"
if [ -n "$REM" ]; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m вход с галочкой выдал remember-куку\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ remember-куки нет после входа с галочкой\033[0m\n'
fi
# Токен должен лежать в профиле хешем, а не как есть
if grep -q '"remember"' "$TMP/users/admin.php" && ! grep -qF "${REM#*:}" "$TMP/users/admin.php"; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m токен в профиле хранится хешем\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ токен в профиле хранится не хешем\033[0m\n'
fi
check "только remember-кука → вход восстановлен" 200 -b "deeno_remember=$REM" "$BASE/admin/users/"
check "чужая remember-кука → форма входа"        200 -b "deeno_remember=000000000000000000:$(printf '0%.0s' $(seq 1 64))" "$BASE/admin/"
if curl -s -b "deeno_remember=000000000000000000:$(printf '0%.0s' $(seq 1 64))" "$BASE/admin/" | grep -q 'name="password"'; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m подделанная кука не пускает (показана форма входа)\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ подделанная кука пустила в панель\033[0m\n'
fi
# Вход без галочки куку не выдаёт
JAR_N="$TMP/cookies-noremember.txt"
CSRF_N="$(curl -s -c "$JAR_N" "$BASE/admin/" | grep -oE 'name="csrf" value="[^"]+"' | head -1 | sed 's/.*value="//; s/"//')"
curl -s -b "$JAR_N" -c "$JAR_N" -o /dev/null -X POST "$BASE/admin/" \
    --data-urlencode "csrf=$CSRF_N" --data-urlencode "username=admin" --data-urlencode "password=smoke12345"
if grep -q deeno_remember "$JAR_N"; then
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ кука выдана без галочки\033[0m\n'
else
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m без галочки remember-куки нет\n'
fi
# Выход забывает устройство: кука после logout не должна пускать обратно
JAR_L="$TMP/cookies-logout.txt"
CSRF_L="$(curl -s -c "$JAR_L" "$BASE/admin/" | grep -oE 'name="csrf" value="[^"]+"' | head -1 | sed 's/.*value="//; s/"//')"
curl -s -b "$JAR_L" -c "$JAR_L" -o /dev/null -X POST "$BASE/admin/" \
    --data-urlencode "csrf=$CSRF_L" --data-urlencode "username=admin" \
    --data-urlencode "password=smoke12345" --data-urlencode "remember=1"
REM_L="$(grep deeno_remember "$JAR_L" | awk '{print $7}')"
CSRF_L2="$(curl -s -b "$JAR_L" "$BASE/admin/" | grep -oE 'name="csrf" value="[^"]+"' | head -1 | sed 's/.*value="//; s/"//')"
curl -s -b "$JAR_L" -c "$JAR_L" -o /dev/null -X POST "$BASE/admin/logout/" --data-urlencode "csrf=$CSRF_L2"
if curl -s -b "deeno_remember=$REM_L" "$BASE/admin/" | grep -q 'name="password"'; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m выход забывает устройство\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ после выхода remember-кука всё ещё пускает\033[0m\n'
fi

echo "Приставки адресов (SEO-префиксы):"
# Включаем приставки прямо в конфиге: в UI это Настройки → «Адреса».
sed -i.bak 's/"sitemap_enabled":true/"sitemap_enabled":true,"post_prefix":"blog","category_prefix":"category"/' "$TMP/config.php"
rm -rf "$TMP"/cache/pages
check "пост под приставкой → 200"        200 "$BASE/blog/novosti/hello/"
check "рубрика под приставкой → 200"     200 "$BASE/category/novosti/"
check "старый адрес поста → 301"         301 "$BASE/novosti/hello/"
check "старый адрес рубрики → 301"       301 "$BASE/novosti/"
check "голая приставка постов → 404"     404 "$BASE/blog/"
check "приставка + мусор → 404"          404 "$BASE/blog/novosti/net-takogo/"
# Куда именно уводит 301 — важнее самого кода ответа
LOC="$(curl -s -o /dev/null -D- "$BASE/novosti/hello/" | grep -i '^location:' | tr -d '\r' | sed 's/[Ll]ocation: //')"
if [ "$LOC" = "$BASE/blog/novosti/hello/" ]; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m приставки: 301 ведёт на новый адрес поста\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ приставки: 301 ведёт не туда (%s)\033[0m\n' "$LOC"
fi
# Sitemap и ссылки в теме должны переехать вместе с адресами
if curl -s "$BASE/sitemap.xml" | grep -q "$BASE/blog/novosti/hello/"; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m приставки: sitemap отдаёт новые адреса\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ приставки: в sitemap остались старые адреса\033[0m\n'
fi
# Служебное слово приставкой быть не может — адреса остаются прежними
sed -i.bak 's/"post_prefix":"blog","category_prefix":"category"/"post_prefix":"admin","category_prefix":"tag"/' "$TMP/config.php"
rm -rf "$TMP"/cache/pages
check "служебная приставка не применяется" 200 "$BASE/novosti/hello/"
sed -i.bak 's/,"post_prefix":"admin","category_prefix":"tag"//' "$TMP/config.php"
rm -rf "$TMP"/cache/pages

echo "Режим обслуживания:"
sed -i.bak 's/"maintenance_mode":false/"maintenance_mode":true/' "$TMP/config.php"
check "обслуживание: гость → 503"            503 "$BASE/"
check "обслуживание: админ проходит → 200"   200 -b "$JAR" "$BASE/"


echo "Планировщик бэкапов:"
curl -s -b "$JAR" "$BASE/admin/backups/" > "$TMP/backup-legacy-warning.html"
if grep -Eq "ZIP-архивы в /backups/ могут быть доступны|ZIP archives in /backups/ may be accessible" "$TMP/backup-legacy-warning.html"; then PASS=$((PASS+1)); printf '  ✓ предупреждение о старых ZIP в веб-корне\n'; else FAIL=$((FAIL+1)); printf '  ✗ предупреждение о старых ZIP отсутствует\n'; fi
check "расписание без CSRF → 403"  403 -b "$JAR" -X POST "$BASE/admin/backups/schedule/"
CSRF_B="$(curl -s -b "$JAR" "$BASE/admin/backups/" | grep -oE 'name="csrf" value="[^"]+"' | head -1 | sed 's/.*value="//; s/"//')"
cfgValue() { php -r '$c = json_decode(preg_replace("/^<\?php.*?\?>/s", "", file_get_contents($argv[1])), true); echo (string)($c[$argv[2]] ?? "");' "$TMP/config.php" "$1"; }

curl -s -o /dev/null -b "$JAR" -X POST "$BASE/admin/backups/schedule/" \
    --data-urlencode "csrf=$CSRF_B" --data-urlencode "backup_auto=1" \
    --data-urlencode "backup_schedule=weekly" --data-urlencode "backups_keep=3"
if [ "$(cfgValue backup_schedule)" = "weekly" ] && [ "$(cfgValue backups_keep)" = "3" ]; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m расписание и лимит сохранены в конфиг\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ расписание в конфиг не записалось (%s / %s)\033[0m\n' "$(cfgValue backup_schedule)" "$(cfgValue backups_keep)"
fi

# Мусорное значение расписания и лимит за пределами — приводятся к безопасным
curl -s -o /dev/null -b "$JAR" -X POST "$BASE/admin/backups/schedule/" \
    --data-urlencode "csrf=$CSRF_B" --data-urlencode "backup_auto=1" \
    --data-urlencode "backup_schedule=каждую-минуту" --data-urlencode "backups_keep=999"
if [ "$(cfgValue backup_schedule)" = "off" ] && [ "$(cfgValue backups_keep)" = "100" ]; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m незнакомое расписание → «выключено», лимит обрезан\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ мусорное расписание попало в конфиг\033[0m\n'
fi

# Выключенный тумблер гасит расписание, даже если период в форме остался
curl -s -o /dev/null -b "$JAR" -X POST "$BASE/admin/backups/schedule/" \
    --data-urlencode "csrf=$CSRF_B" --data-urlencode "backup_schedule=daily" --data-urlencode "backups_keep=5"
if [ "$(cfgValue backup_schedule)" = "off" ] && [ "$(cfgValue backups_keep)" = "5" ]; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m тумблер выключен → расписание off, лимит сохранён\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ выключенный тумблер не выключил расписание\033[0m\n'
fi

# Крон-скрипт запускается только из командной строки
if php -r 'echo (int)(strpos(file_get_contents($argv[1]), "PHP_SAPI !== \x27cli\x27") !== false);' "$ROOT/system/cron.php" | grep -q 1; then
    PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m cron.php отказывается работать не из CLI\n'
else
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ в cron.php нет запрета на запуск из веба\033[0m\n'
fi

echo "P0 — защита данных и прав:"
php -r 'require $argv[1]."/system/DataFile.php"; DataFile::update($argv[1]."/config",fn($c)=>array_merge($c,["maintenance_mode"=>false]));' "$TMP"
mark() {
    local description="$1"; shift
    if "$@"; then
        PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m %s\n' "$description"
    else
        FAIL=$((FAIL + 1)); printf '  \033[31m✗ %s\n' "$description"
    fi
}
CSRF="$(curl -s -b "$JAR" "$BASE/admin/posts/new/" | grep -oE 'name="csrf" value="[^"]+"' | head -1 | sed 's/.*value="//; s/"//')"
for slug in p0-first p0-last; do
    curl -s -b "$JAR" -o /dev/null -X POST "$BASE/admin/pages/save/" \
        --data-urlencode "csrf=$CSRF" --data-urlencode "title=$slug" --data-urlencode "slug=$slug" \
        --data-urlencode "status=published" --data-urlencode "content=$slug-unique-body"
done
cp "$TMP/content/pages/p0-first.md" "$TMP/p0-first.before"
cp "$TMP/content/pages/p0-last.md" "$TMP/p0-last.before"
VER_FIRST="$(php -r 'echo hash_file("sha256",$argv[1]);' "$TMP/content/pages/p0-first.md")"
curl -s -b "$JAR" -o /dev/null -X POST "$BASE/admin/pages/save/" \
    --data-urlencode "csrf=$CSRF" --data-urlencode "file=p0-first.md" --data-urlencode "edit_version=$VER_FIRST" \
    --data-urlencode "title=collision" --data-urlencode "slug=p0-last" --data-urlencode "content=overwritten"
mark "коллизия: исходная страница сохранена" cmp -s "$TMP/content/pages/p0-first.md" "$TMP/p0-first.before"
mark "коллизия: целевая страница сохранена" cmp -s "$TMP/content/pages/p0-last.md" "$TMP/p0-last.before"

# Выбор страницы главной и последующий перевод в черновик с прогретым кешем.
php -r 'require $argv[1]."/system/DataFile.php"; DataFile::update($argv[1]."/config",fn($c)=>array_merge($c,["homepage"=>"p0-first","cache_enabled"=>true]));' "$TMP"
curl -s "$BASE/" > "$TMP/p0-home-before.html"
mark "опубликованная главная видна" grep -q 'p0-first-unique-body' "$TMP/p0-home-before.html"
curl -s -b "$JAR" -o /dev/null -X POST "$BASE/admin/pages/save/" \
    --data-urlencode "csrf=$CSRF" --data-urlencode "file=p0-first.md" --data-urlencode "edit_version=$VER_FIRST" \
    --data-urlencode "title=p0-first" --data-urlencode "slug=p0-first" --data-urlencode "status=draft" \
    --data-urlencode "content=p0-private-marker"
mark "нельзя снять с публикации выбранную главную" cmp -s "$TMP/content/pages/p0-first.md" "$TMP/p0-first.before"
curl -s -b "$JAR" -o /dev/null -X POST "$BASE/admin/pages/delete/" \
    --data-urlencode "csrf=$CSRF" --data-urlencode "file=p0-first.md"
mark "нельзя удалить выбранную главную" test -f "$TMP/content/pages/p0-first.md"
# Внешняя правка не должна раскрывать черновик даже при некорректном значении настроек.
php -r 'require $argv[1]."/system/FrontmatterParser.php"; require $argv[1]."/system/FrontmatterSerializer.php"; $file=$argv[1]."/content/pages/p0-first.md"; $p=FrontmatterParser::parse(file_get_contents($file)); $p["meta"]["status"]="draft"; file_put_contents($file, FrontmatterSerializer::serialize($p["meta"],"p0-private-marker"));' "$TMP"
check "снятая страница по собственному URL → 404" 404 "$BASE/p0-first/"
curl -s "$BASE/" > "$TMP/p0-home-after.html"
mark "главная не раскрывает текст черновика" test -z "$(grep -E 'p0-private-marker|p0-first-unique-body' "$TMP/p0-home-after.html")"

# Старая форма с тем же исходным хешем не возвращает опубликованный статус.
curl -s -b "$JAR" -o /dev/null -X POST "$BASE/admin/pages/save/" \
    --data-urlencode "csrf=$CSRF" --data-urlencode "file=p0-first.md" --data-urlencode "edit_version=$VER_FIRST" \
    --data-urlencode "title=p0-first" --data-urlencode "slug=p0-first" --data-urlencode "status=published" \
    --data-urlencode "content=stale-marker"
mark "устаревшая форма не перезаписала более свежий текст" grep -q 'p0-private-marker' "$TMP/content/pages/p0-first.md"
check "устаревшая форма не опубликовала черновик" 404 "$BASE/p0-first/"

# Создание с уже занятым логином не меняет запись.
cp "$TMP/users/petya.php" "$TMP/p0-petya.before"
curl -s -b "$JAR" -o /dev/null -X POST "$BASE/admin/users/save/" \
    --data-urlencode "csrf=$CSRF" --data-urlencode "username=PETYA" --data-urlencode "display_name=Replacement" \
    --data-urlencode "role=admin" --data-urlencode "active=1" --data-urlencode "password=another12345"
mark "новый пользователь не перезаписывает существующий логин" cmp -s "$TMP/users/petya.php" "$TMP/p0-petya.before"

P0_JAR="$TMP/p0-petya-cookies.txt"
P0_CSRF="$(curl -s -c "$P0_JAR" "$BASE/admin/" | grep -oE 'name="csrf" value="[^"]+"' | head -1 | sed 's/.*value="//; s/"//')"
curl -s -b "$P0_JAR" -c "$P0_JAR" -o /dev/null -X POST "$BASE/admin/" \
    --data-urlencode "csrf=$P0_CSRF" --data-urlencode "username=petya" --data-urlencode "password=smoke12345"
curl -s -b "$JAR" -o /dev/null -X POST "$BASE/admin/users/save/" \
    --data-urlencode "csrf=$CSRF" --data-urlencode "username=petya" --data-urlencode "original_username=petya" \
    --data-urlencode "display_name=Petya" --data-urlencode "role=author"
curl -s -b "$P0_JAR" "$BASE/admin/posts/" > "$TMP/p0-disabled.html"
mark "отключённый пользователь видит форму входа" grep -q 'name="password"' "$TMP/p0-disabled.html"


echo "P1 — кеш, XML, ссылки и предпросмотр:"
cfgPatch() { php -r 'require $argv[1]."/system/DataFile.php"; $patch=json_decode($argv[2],true); if(!DataFile::update($argv[1]."/config",fn($c)=>array_merge($c,$patch)))exit(1);' "$TMP" "$1"; }
cfgPatch '{"cache_enabled":true,"homepage":"","theme":"default","post_prefix":"","category_prefix":"","plugins":["rss","social-links","share-buttons"]}'
cat > "$TMP/content/posts/p1-matrix.md" <<'MARKDOWN'
---
title: P1-MATRIX-A
slug: p1-matrix
category: p1-category
status: published
date: 2025-01-03
tags: [синий, new york, c#, red, 2026]
---
P1-CONTENT-BODY
MARKDOWN
curl -fsS -D "$TMP/p1-public-headers" "$BASE/p1-category/p1-matrix/" > "$TMP/p1-post-before.html"
mark "прогретая публикация видна" grep -q 'P1-MATRIX-A' "$TMP/p1-post-before.html"
mark "динамическая страница запрещает внешний кэш" grep -qi '^Cache-Control: no-store, private' "$TMP/p1-public-headers"
mark "динамическая страница запрещает кэш nginx" grep -qi '^X-Accel-Expires: 0' "$TMP/p1-public-headers"
mark "динамическая страница не допускает повторную выдачу прокси" grep -qi '^Vary: \*' "$TMP/p1-public-headers"
curl -fsS -D "$TMP/p1-warm-headers" "$BASE/p1-category/p1-matrix/" > /dev/null
mark "запрет внешнего кэша сохраняется при попадании во внутренний" grep -qi '^Cache-Control: no-store, private' "$TMP/p1-warm-headers"
curl -fsS -b "$JAR" -D "$TMP/p1-admin-headers" "$BASE/admin/" > /dev/null
mark "админка запрещает кэш nginx" grep -qi '^X-Accel-Expires: 0' "$TMP/p1-admin-headers"
mark "админка запрещает внешний кэш" grep -qi '^Cache-Control: no-store, private' "$TMP/p1-admin-headers"
php -r '$f=$argv[1];$time=filemtime($f);file_put_contents($f,str_replace("P1-MATRIX-A","P1-MATRIX-B",file_get_contents($f)));touch($f,$time);' "$TMP/content/posts/p1-matrix.md"
curl -fsS "$BASE/p1-category/p1-matrix/" > "$TMP/p1-post-after.html"
mark "внешняя правка в том же размере и mtime видна сразу" grep -q 'P1-MATRIX-B' "$TMP/p1-post-after.html"
for n in 1 2 3; do
    curl -fsS -D "$TMP/p1-headers" -o "$TMP/p1-feed" "$BASE/p1-category/rss.xml"
    mark "RSS рубрики Content-Type при запросе $n" grep -qi '^Content-Type: application/rss+xml' "$TMP/p1-headers"
done
curl -s -b "$JAR" -o /dev/null -X POST "$BASE/admin/categories/save/" \
    --data-urlencode "csrf=$CSRF" --data-urlencode "version=$(structureVersion)" --data-urlencode 'from=p1-category' --data-urlencode 'slug=p1-category' --data-urlencode 'title=P1-RUBRIC-NAME'
curl -fsS "$BASE/p1-category/rss.xml" > "$TMP/p1-feed"
mark "RSS обновляет название рубрики сразу" grep -q 'P1-RUBRIC-NAME' "$TMP/p1-feed"
php -r 'define("ROOT_DIR",$argv[1]);spl_autoload_register(fn($c)=>require ROOT_DIR."/system/$c.php");PluginManager::saveSettings("rss",["items"=>1]);' "$TMP"
curl -fsS "$BASE/rss.xml" > "$TMP/p1-feed"
mark "лимит RSS сразу 1" test "$(grep -c '<item>' "$TMP/p1-feed")" = 1
php -r 'define("ROOT_DIR",$argv[1]);spl_autoload_register(fn($c)=>require ROOT_DIR."/system/$c.php");PluginManager::saveSettings("rss",["items"=>2]);' "$TMP"
curl -fsS "$BASE/rss.xml" > "$TMP/p1-feed"
mark "лимит RSS сразу 2" test "$(grep -c '<item>' "$TMP/p1-feed")" = 2
php -r 'define("ROOT_DIR",$argv[1]);spl_autoload_register(fn($c)=>require ROOT_DIR."/system/$c.php");PluginManager::saveSettings("rss",["items"=>20]);' "$TMP"

# Временная граница без изменения исходного файла.
php -r 'require $argv[1]."/system/FrontmatterSerializer.php";file_put_contents($argv[1]."/content/posts/p1-scheduled.md",FrontmatterSerializer::serialize(["title"=>"P1-SCHEDULED-MARKER","slug"=>"p1-scheduled","category"=>"p1-category","status"=>"scheduled","date"=>date("Y-m-d"),"scheduled_date"=>date("Y-m-d H:i:s",time()+8)],"Scheduled"));' "$TMP"
for endpoint in /p1-category/ /rss.xml /p1-category/rss.xml /sitemap.xml; do
    curl -fsS "$BASE$endpoint" > "$TMP/p1-before-scheduled"
    mark "$endpoint до публикации не раскрывает запись" test -z "$(grep -E 'p1-scheduled|P1-SCHEDULED-MARKER' "$TMP/p1-before-scheduled")"
done
check "прямой URL до времени публикации → 404" 404 "$BASE/p1-category/p1-scheduled/"
sleep 9
check "прямой URL после времени публикации → 200" 200 "$BASE/p1-category/p1-scheduled/"
for endpoint in /p1-category/ /rss.xml /p1-category/rss.xml /sitemap.xml; do
    curl -fsS "$BASE$endpoint" > "$TMP/p1-after-scheduled"
    mark "$endpoint видит наступившую публикацию без правки файла" grep -q 'p1-scheduled' "$TMP/p1-after-scheduled"
done

for theme in default example journal deeno-author deeno-docs deeno-mag deeno-news; do
    for prefix in 0 1; do
        if [ "$prefix" = 0 ]; then cfgPatch "{\"theme\":\"$theme\",\"post_prefix\":\"\",\"category_prefix\":\"\"}"; else cfgPatch "{\"theme\":\"$theme\",\"post_prefix\":\"blog\",\"category_prefix\":\"category\"}"; fi
        for tag in '%D1%81%D0%B8%D0%BD%D0%B8%D0%B9' 'new%20york' 'c%23' red 2026; do
            check "тема $theme, префикс $prefix, тег $tag" 200 "$BASE/tag/$tag/"
        done
    done
done
cfgPatch '{"theme":"default","post_prefix":"blog","category_prefix":"category"}'
curl -fsS "$BASE/about/" > "$TMP/p1-share.html"
ENCODE_PAGE="$(php -r 'echo rawurlencode($argv[1]);' "$BASE/about/")"
mark "поделиться страницей ведёт на её URL" grep -q "url=$ENCODE_PAGE" "$TMP/p1-share.html"
curl -fsS "$BASE/blog/p1-category/p1-matrix/" > "$TMP/p1-share-post.html"
ENCODE_POST="$(php -r 'echo rawurlencode($argv[1]);' "$BASE/blog/p1-category/p1-matrix/")"
mark "поделиться постом ведёт на его URL" grep -q "url=$ENCODE_POST" "$TMP/p1-share-post.html"

curl -fsS -b "$JAR" -X POST "$BASE/preview/" \
    --data-urlencode "csrf=$CSRF" --data-urlencode 'type=post' --data-urlencode 'title=P1 Preview' \
    --data-urlencode 'slug=p1-preview' --data-urlencode 'category=p1-category' --data-urlencode 'date=2025-01-03' \
    --data-urlencode 'tags=001, c#' --data-urlencode 'seo_title=P1-PREVIEW-SEO' --data-urlencode 'content=P1-PREVIEW-BODY' > "$TMP/p1-preview.html"
mark "предпросмотр видит пользовательский SEO" grep -q 'P1-PREVIEW-SEO' "$TMP/p1-preview.html"
mark "предпросмотр видит введённый текст" grep -q 'P1-PREVIEW-BODY' "$TMP/p1-preview.html"
mark "предпросмотр видит дату из формы" grep -q '03.01.2025' "$TMP/p1-preview.html"
mark "предпросмотр не создаёт материал" test -z "$(find "$TMP/content/posts" -name '*p1-preview*' -print)"

# Дерево из 100 записей: обмен двух соседей меняет только их файлы.
cfgPatch '{"article_order":"manual","category_order":"manual","theme":"deeno-docs"}'
php -r 'define("ROOT_DIR",$argv[1]);spl_autoload_register(fn($c)=>require ROOT_DIR."/system/$c.php");$cm=new CategoryManager;for($c=0;$c<5;$c++){ $cat="p1-sort-".$c;$cm->save($cat,$cat,"",$c);for($i=0;$i<20;$i++) { $slug=$cat."-".$i;file_put_contents(ROOT_DIR."/content/posts/".$slug.".md",FrontmatterSerializer::serialize(["title"=>$slug,"slug"=>$slug,"status"=>"published","category"=>$cat,"position"=>$i],"fixture"));}}' "$TMP"
fileState() { php -r '$out=[];foreach(glob($argv[1]."/content/posts/p1-sort-*.md") as $f) $out[basename($f)]=[hash_file("sha256",$f),fileinode($f)];echo json_encode($out);' "$TMP"; }
fileState > "$TMP/p1-tree-before.json"
TREE_VERSION="$(structureVersion)"
SORT_DATA="{\"version\":\"$TREE_VERSION\",\"sections\":[{\"category\":\"p1-sort-0\",\"posts\":[{\"file\":\"p1-sort-0-0.md\",\"position\":1},{\"file\":\"p1-sort-0-1.md\",\"position\":0}]}]}"
check "перестановка двух соседей → 200" 200 -b "$JAR" -X POST "$BASE/admin/reorder/" --data-urlencode "csrf=$CSRF" --data-urlencode "data=$SORT_DATA"
fileState > "$TMP/p1-tree-after.json"
mark "из 100 файлов изменились ровно 2" php -r '$a=json_decode(file_get_contents($argv[1]),true);$b=json_decode(file_get_contents($argv[2]),true);$diff=[];foreach($a as $k=>$v)if($v!==$b[$k])$diff[]=$k;sort($diff);if($diff!==["p1-sort-0-0.md","p1-sort-0-1.md"])exit(1);' "$TMP/p1-tree-before.json" "$TMP/p1-tree-after.json"
check "конкурирующая перестановка со старой версией → 409" 409 -b "$JAR" -X POST "$BASE/admin/reorder/" --data-urlencode "csrf=$CSRF" --data-urlencode "data=$SORT_DATA"
TREE_VERSION="$(structureVersion)"
SORT_DATA="{\"version\":\"$TREE_VERSION\",\"sections\":[{\"category\":\"p1-sort-0\",\"posts\":[{\"file\":\"p1-sort-0-0.md\",\"position\":1},{\"file\":\"p1-sort-0-1.md\",\"position\":0}]}]}"
check "повтор порядка с актуальной версией → 200" 200 -b "$JAR" -X POST "$BASE/admin/reorder/" --data-urlencode "csrf=$CSRF" --data-urlencode "data=$SORT_DATA"
fileState > "$TMP/p1-tree-repeat.json"
mark "повтор не переписывает файлы" cmp -s "$TMP/p1-tree-after.json" "$TMP/p1-tree-repeat.json"
chmod 0444 "$TMP/content/posts/p1-sort-0-1.md"
TREE_VERSION="$(structureVersion)"
SORT_DATA="{\"version\":\"$TREE_VERSION\",\"sections\":[{\"category\":\"p1-sort-0\",\"posts\":[{\"file\":\"p1-sort-0-0.md\",\"position\":0},{\"file\":\"p1-sort-0-1.md\",\"position\":1}]}]}"
check "недоступная статья останавливает перестановку → 409" 409 -b "$JAR" -X POST "$BASE/admin/reorder/" --data-urlencode "csrf=$CSRF" --data-urlencode "data=$SORT_DATA"
chmod 0644 "$TMP/content/posts/p1-sort-0-1.md"
fileState > "$TMP/p1-tree-failed.json"
mark "при ошибке все файлы дерева остались прежними" cmp -s "$TMP/p1-tree-after.json" "$TMP/p1-tree-failed.json"

# Права третьей роли и применение новой роли без повторного входа.
curl -s -b "$JAR" -o /dev/null -X POST "$BASE/admin/users/save/" \
    --data-urlencode "csrf=$CSRF" --data-urlencode 'username=p1-editor' --data-urlencode 'display_name=Editor' \
    --data-urlencode 'role=editor' --data-urlencode 'active=1' --data-urlencode 'password=editor12345'
EDITOR_JAR="$TMP/p1-editor-cookies"
EDITOR_CSRF="$(curl -s -c "$EDITOR_JAR" "$BASE/admin/" | grep -oE 'name="csrf" value="[^"]+"' | head -1 | sed 's/.*value="//;s/"//')"
curl -s -b "$EDITOR_JAR" -c "$EDITOR_JAR" -o /dev/null -X POST "$BASE/admin/" \
    --data-urlencode "csrf=$EDITOR_CSRF" --data-urlencode 'username=p1-editor' --data-urlencode 'password=editor12345'
for route in pages categories structure; do check "editor: $route доступен" 200 -b "$EDITOR_JAR" "$BASE/admin/$route/"; done
for route in users plugins themes backups; do check "editor: $route закрыт" 403 -b "$EDITOR_JAR" "$BASE/admin/$route/"; done
curl -s -b "$JAR" -o /dev/null -X POST "$BASE/admin/users/save/" \
    --data-urlencode "csrf=$CSRF" --data-urlencode 'username=p1-editor' --data-urlencode 'original_username=p1-editor' \
    --data-urlencode 'role=author' --data-urlencode 'active=1' --data-urlencode 'display_name=Editor'
check "editor после понижения: категории закрыты без повторного входа" 403 -b "$EDITOR_JAR" "$BASE/admin/categories/"

# P2: real result slices and navigation in all bundled themes.
cfgPatch '{"cache_enabled":false,"homepage":"p2matrix-page","post_prefix":"","category_prefix":"","posts_per_page":10,"theme":"default"}'
php -r 'define("ROOT_DIR",$argv[1]);require ROOT_DIR."/system/FrontmatterSerializer.php";
for($i=0;$i<50;$i++){ $slug="p2matrix-post-".$i; file_put_contents(ROOT_DIR."/content/posts/$slug.md",FrontmatterSerializer::serialize(["title"=>"p2matrix ".$i,"slug"=>$slug,"status"=>"published","category"=>"p2matrix-cat","author"=>"p1-editor","tags"=>["p2matrix-tag"],"date"=>"2024-01-01"],"fixture")); }
foreach(["published"=>"page","draft"=>"draft"] as $status=>$suffix) file_put_contents(ROOT_DIR."/content/pages/p2matrix-$suffix.md",FrontmatterSerializer::serialize(["title"=>"p2matrix $suffix","status"=>$status],"fixture"));
file_put_contents(ROOT_DIR."/content/posts/p2matrix-private.md",FrontmatterSerializer::serialize(["title"=>"p2matrix private","status"=>"draft","author"=>"admin"],"private"));' "$TMP"

resultIds() {
    php -r '$html=file_get_contents($argv[1]);preg_match("~<main\\b[^>]*>(.*?)</main>~s",$html,$main);preg_match_all("~href=\"[^\"]*/(p2matrix-post-[0-9]+|p2matrix-page)/\"~",$main[1]??"",$m);$ids=array_unique($m[1]);sort($ids);echo implode("\n",$ids);' "$1"
}
verifySearch() {
    local first second
    first="$(resultIds "$TMP/p2-search-first.html")"
    second="$(resultIds "$TMP/p2-search-second.html")"
    [ "$(printf '%s\n' "$first" | wc -l | tr -d ' ')" = 50 ] &&
        [ -n "$second" ] && [ "$(printf '%s\n' "$second" | wc -l | tr -d ' ')" = 1 ] &&
        ! printf '%s\n' "$first" | grep -Fxq "$second" &&
        grep -q 'p2matrix.*page=2' "$TMP/p2-search-first.html" &&
        ! grep -q 'p2matrix-private' "$TMP/p2-search-first.html"
}
for theme in default example journal deeno-author deeno-docs deeno-mag deeno-news; do
    cfgPatch "{\"theme\":\"$theme\"}"
    curl -s "$BASE/search/?q=p2matrix" > "$TMP/p2-search-first.html"
    curl -s "$BASE/search/?q=p2matrix&page=2" > "$TMP/p2-search-second.html"
    mark "P2 $theme: 50 + 1 результат, без дублей и черновика" verifySearch
    check "P2 $theme: третья страница поиска → 404" 404 "$BASE/search/?q=p2matrix&page=3"
    curl -s "$BASE/page/2/" > "$TMP/p2-home-second.html"
    mark "P2 $theme: назад к ленте /page/1/" grep -q "href=\"$BASE/page/1/\"" "$TMP/p2-home-second.html"
    for route in p2matrix-cat tag/p2matrix-tag author/p1-editor 2024; do
        curl -s "$BASE/$route/" > "$TMP/p2-filter-first.html"
        curl -s "$BASE/$route/page/2/" > "$TMP/p2-filter-second.html"
        mark "P2 $theme: фильтр $route показывает 10 записей" test "$(resultIds "$TMP/p2-filter-first.html" | awk 'NF{n++}END{print n+0}')" = 10
        mark "P2 $theme: фильтр $route, следующая страница без дублей" test "$( (resultIds "$TMP/p2-filter-first.html"; printf '\n'; resultIds "$TMP/p2-filter-second.html") | sort -u | awk 'NF{n++}END{print n+0}')" = 20
    done
done
# Lookup has a server-side role boundary, not just a hidden client item.
curl -s -b "$EDITOR_JAR" "$BASE/admin/lookup/?kind=jump&q=p2matrix" > "$TMP/p2-author-lookup.json"
mark "P2 автор: 50 своих записей, чужой черновик и страницы исключены" php -r '$r=json_decode(file_get_contents($argv[1]),true);if(($r["total"]??0)!==50 || count($r["items"]??[])!==50)exit(1);foreach($r["items"] as $item)if(!str_contains($item["url"],"p2matrix-post-"))exit(1);' "$TMP/p2-author-lookup.json"
curl -s -b "$JAR" "$BASE/admin/lookup/?kind=jump&q=p2matrix&page=2" > "$TMP/p2-admin-lookup.json"
mark "P2 админ: пагинация палитры включает все 53 материала" php -r '$r=json_decode(file_get_contents($argv[1]),true);if(($r["total"]??0)!==53 || count($r["items"]??[])!==3)exit(1);' "$TMP/p2-admin-lookup.json"
curl -s -b "$JAR" "$BASE/admin/lookup/?kind=related&q=p2matrix&except=p2matrix-post-0.md" > "$TMP/p2-related.json"
mark "P2 связи: 49 опубликованных записей без текущей" php -r '$r=json_decode(file_get_contents($argv[1]),true);if(($r["total"]??0)!==49)exit(1);foreach($r["items"] as $item)if($item["slug"]==="p2matrix-post-0.md"||$item["slug"]==="p2matrix-private.md")exit(1);' "$TMP/p2-related.json"

# Market P1: published work, immutable review links, trash.
cfgPatch '{"theme":"default","cache_enabled":true}'
cat > "$TMP/content/posts/market-p1.md" <<'EOF'
---
title: Market P1
slug: market-p1
status: published
author: admin
date: 2026-01-01
---
MARKET-PUBLIC-100
EOF
WF=market-p1.md
PUBLIC="$BASE/posts/market-p1/"
EDIT="$BASE/admin/posts/edit/?file=$WF"
WVER="$(php -r 'echo hash_file("sha256",$argv[1]);' "$TMP/content/posts/$WF")"
CSRF="$(curl -s -b "$JAR" "$EDIT" | grep -oE 'name="csrf" value="[^"]+"' | head -1 | sed 's/.*value="//;s/"//')"
mark "Market: editor offers working status" bash -c 'curl -s -b "$1" "$2" | grep -q "value=\"working\""' _ "$JAR" "$EDIT"
curl -s "$PUBLIC" > "$TMP/market-public.html"
mark "Market: published original visible" grep -q MARKET-PUBLIC-100 "$TMP/market-public.html"
marketSave() {
    curl -s -b "$JAR" -o /dev/null -X POST "$BASE/admin/posts/save/" \
        --data-urlencode "csrf=$CSRF" --data-urlencode "file=$WF" --data-urlencode "edit_version=$WVER" \
        --data-urlencode "work_version=$1" --data-urlencode "status=$2" --data-urlencode "content=$3" \
        --data-urlencode 'title=Market P1' --data-urlencode 'slug=market-p1' --data-urlencode 'date=2026-01-01' --data-urlencode 'author=admin'
}
workVersion() {
    curl -s -b "$JAR" "$EDIT" | grep -oE 'name="work_version" value="[^"]*"' | sed 's/.*value="//;s/"//'
}
marketSave '' working MARKET-WORK-120
mark "Market: working save leaves published Markdown identical" test "$WVER" = "$(php -r 'echo hash_file("sha256",$argv[1]);' "$TMP/content/posts/$WF")"
curl -s -b "$JAR" "$EDIT" > "$TMP/market-edit.html"
mark "Market: editor loads saved working copy" grep -q MARKET-WORK-120 "$TMP/market-edit.html"
mark "Market: working selected in editor" grep -q 'value="working" selected' "$TMP/market-edit.html"
WV="$(workVersion)"
mark "Market: working version recorded" test -n "$WV"
marketSave '' working MARKET-STALE-999
curl -s -b "$JAR" "$EDIT" > "$TMP/market-edit.html"
mark "Market: stale editor cannot replace working changes" grep -q MARKET-WORK-120 "$TMP/market-edit.html"
check "Market: author cannot issue link for someone else's post" 403 -b "$EDITOR_JAR" -X POST "$BASE/admin/posts/share/" --data-urlencode "csrf=$(curl -s -b "$EDITOR_JAR" "$BASE/admin/posts/" | grep -oE 'name="csrf" value="[^"]+"' | head -1 | sed 's/.*value="//;s/"//')" --data-urlencode "file=$WF"
curl -s -b "$JAR" -o /dev/null -X POST "$BASE/admin/posts/share/" --data-urlencode "csrf=$CSRF" --data-urlencode "file=$WF" --data-urlencode "edit_version=$WVER" --data-urlencode "work_version=$WV" --data-urlencode share_action=create
TOKEN="$(php -r 'require $argv[1]."/system/DataFile.php";echo DataFile::read($argv[1]."/content/working/posts/market-p1.md.php")["share"]["token"]??"";' "$TMP")"
SHARE="$BASE/preview/shared/?type=post&file=$WF&token=$TOKEN"
check "Market: review link available without login" 200 "$SHARE"
curl -s -D "$TMP/market-share-headers" "$SHARE" > "$TMP/market-shared.html"
mark "Market: review links are never cached" grep -qi 'Cache-Control: no-store' "$TMP/market-share-headers"
mark "Market: review link shows saved copy" grep -q MARKET-WORK-120 "$TMP/market-shared.html"
marketSave "$WV" working MARKET-WORK-130
WV="$(workVersion)"
curl -s "$SHARE" > "$TMP/market-shared.html"
mark "Market: later edit does not alter shared copy" grep -q MARKET-WORK-120 "$TMP/market-shared.html"
curl -s "$PUBLIC" > "$TMP/market-public.html"
mark "Market: visitors still see original in warm cache" grep -q MARKET-PUBLIC-100 "$TMP/market-public.html"
marketSave "$WV" published MARKET-WORK-130
curl -s "$PUBLIC" > "$TMP/market-public.html"
mark "Market: publication replaces public content" grep -q MARKET-WORK-130 "$TMP/market-public.html"
curl -s "$SHARE" > "$TMP/market-shared.html"
mark "Market: published changes do not replace shared snapshot" grep -q MARKET-WORK-120 "$TMP/market-shared.html"
curl -s -b "$JAR" -o /dev/null -X POST "$BASE/admin/posts/share/" --data-urlencode "csrf=$CSRF" --data-urlencode "file=$WF" --data-urlencode share_action=revoke
check "Market: revoked review link returns 404" 404 "$SHARE"
curl -s -b "$JAR" -o /dev/null -X POST "$BASE/admin/posts/delete/" --data-urlencode "csrf=$CSRF" --data-urlencode "file=$WF"
check "Market: deleted post no longer public" 404 "$PUBLIC"
TRASH_ID="$(php -r 'require $argv[1]."/system/DataFile.php";foreach(glob($argv[1]."/content/trash/*/item.php") as $p)if((DataFile::read($p)["file"]??"")==="market-p1.md")echo basename(dirname($p));' "$TMP")"
mark "Market: deleted post retains history" test -d "$TMP/content/trash/$TRASH_ID/history"
check "Market: trash view available to admin" 200 -b "$JAR" "$BASE/admin/trash/"
curl -s -b "$JAR" -o /dev/null -X POST "$BASE/admin/posts/recover/" --data-urlencode "csrf=$CSRF" --data-urlencode "id=$TRASH_ID"
mark "Market: restoration recovers history" test -d "$TMP/content/revisions/posts/market-p1"
mark "Market: recovered original is a draft" grep -q 'status: draft' "$TMP/content/posts/$WF"
check "Market: recovered draft is private" 404 "$PUBLIC"
curl -s -b "$JAR" -o /dev/null -X POST "$BASE/admin/posts/delete/" --data-urlencode "csrf=$CSRF" --data-urlencode "file=$WF"
TRASH_ID="$(php -r 'require $argv[1]."/system/DataFile.php";foreach(glob($argv[1]."/content/trash/*/item.php") as $p)if((DataFile::read($p)["file"]??"")==="market-p1.md")echo basename(dirname($p));' "$TMP")"
ROLE_CSRF="$(curl -s -b "$EDITOR_JAR" "$BASE/admin/trash/" | grep -oE 'name="csrf" value="[^"]+"' | head -1 | sed 's/.*value="//;s/"//')"
check "Market: author cannot permanently delete" 403 -b "$EDITOR_JAR" -X POST "$BASE/admin/trash/purge/" --data-urlencode "csrf=$ROLE_CSRF" --data-urlencode "id=$TRASH_ID"
curl -s -b "$JAR" -o /dev/null -X POST "$BASE/admin/users/save/" --data-urlencode "csrf=$CSRF" --data-urlencode username=p1-editor --data-urlencode original_username=p1-editor --data-urlencode role=editor --data-urlencode active=1 --data-urlencode display_name=Editor
check "Market: promoted editor can open pages" 200 -b "$EDITOR_JAR" "$BASE/admin/pages/"
check "Market: editor cannot permanently delete" 403 -b "$EDITOR_JAR" -X POST "$BASE/admin/trash/purge/" --data-urlencode "csrf=$ROLE_CSRF" --data-urlencode "id=$TRASH_ID"
mark "Market: denied permanent deletes leave item intact" test -f "$TMP/content/trash/$TRASH_ID/material.md"
check "Market: admin permanent delete requires CSRF" 403 -b "$JAR" -X POST "$BASE/admin/trash/purge/" --data-urlencode "id=$TRASH_ID"
curl -s -b "$JAR" -o /dev/null -X POST "$BASE/admin/trash/purge/" --data-urlencode "csrf=$CSRF" --data-urlencode "id=$TRASH_ID"
mark "Market: permanent delete removes material and history" test ! -d "$TMP/content/trash/$TRASH_ID"
check "Market: purged material cannot be restored" 403 -b "$JAR" -X POST "$BASE/admin/posts/recover/" --data-urlencode "csrf=$CSRF" --data-urlencode "id=$TRASH_ID"



# P2 contact form: public submission, private inbox, expiry and disabled plugin.
echo "Contact form:"
php -r 'require $argv[1]."/system/DataFile.php"; DataFile::update($argv[1]."/config",fn($c)=>array_merge($c,["plugins"=>array_values(array_unique(array_merge($c["plugins"]??[],["contact-form"])))]));' "$TMP"
cat > "$TMP/content/pages/contact-p2.md" <<'EOF'
---
title: Contact
slug: contact-p2
status: published
---
[contact-form]
EOF
curl -s "$BASE/contact-p2/" > "$TMP/contact-p2.html"
mark "Contact form appears on a published page" grep -q 'data-contact-form' "$TMP/contact-p2.html"
check "Cross-site inquiry rejected" 403 -X POST -H 'Origin: https://unrelated.invalid' "$BASE/_contact-form/submit/" --data-urlencode 'name=Visitor' --data-urlencode 'email=visitor@example.invalid' --data-urlencode 'message=Hello'
check "Invalid inquiry rejected" 422 -X POST -H "Origin: $BASE" "$BASE/_contact-form/submit/" --data-urlencode 'name=Visitor' --data-urlencode 'email=invalid' --data-urlencode 'message=Hello'
check "Honeypot submission ignored" 200 -X POST -H "Origin: $BASE" "$BASE/_contact-form/submit/" --data-urlencode 'website=spam'
check "Valid inquiry submitted" 200 -X POST -H "Origin: $BASE" "$BASE/_contact-form/submit/" --data-urlencode 'name=P2 Visitor' --data-urlencode 'email=visitor@example.invalid' --data-urlencode 'message=P2 INQUIRY CONTENT'
INQUIRY="$(find "$TMP/system/inquiries" -type f -name '*.php' | head -1)"
ID="$(basename "$INQUIRY" .php)"
mark "Contact form stores exactly one inquiry" test "$(find "$TMP/system/inquiries" -type f -name '*.php' | wc -l | tr -d ' ')" = 1
check "Inquiry data file protected" 403 "$BASE/system/inquiries/$ID.php"
curl -s -b "$JAR" "$BASE/admin/inquiries/?id=$ID" > "$TMP/inquiry-p2.html"
mark "Admin inbox shows submitted content" grep -q 'P2 INQUIRY CONTENT' "$TMP/inquiry-p2.html"
check "Editor can view inbox" 200 -b "$EDITOR_JAR" "$BASE/admin/inquiries/"
check "Editor cannot delete inquiries" 403 -b "$EDITOR_JAR" -X POST "$BASE/admin/inquiries/delete/" --data-urlencode "csrf=$ROLE_CSRF" --data-urlencode "id=$ID"
curl -s -b "$JAR" -o /dev/null -X POST "$BASE/admin/users/save/" --data-urlencode "csrf=$CSRF" --data-urlencode username=p1-editor --data-urlencode original_username=p1-editor --data-urlencode role=author --data-urlencode active=1 --data-urlencode display_name=Editor
check "Author cannot view inbox" 403 -b "$EDITOR_JAR" "$BASE/admin/inquiries/"
check "Delete inquiry requires CSRF" 403 -b "$JAR" -X POST "$BASE/admin/inquiries/delete/" --data-urlencode "id=$ID"
mark "Inquiry expires after 90 days" php -r 'define("ROOT_DIR",$argv[1]);spl_autoload_register(fn($c)=>require ROOT_DIR."/system/$c.php");$time=time()-91*86400;$p=ROOT_DIR."/system/inquiries/".$time."-0123456789abcdef.php";DataFile::write($p,["time"=>$time]);InquiryManager::prune();exit(is_file($p)?1:0);' "$TMP"
mark "Expired inquiry removed and current inquiry preserved" test -f "$INQUIRY"
php -r 'require $argv[1]."/system/DataFile.php";DataFile::update($argv[1]."/config",fn($c)=>array_merge($c,["plugins"=>array_values(array_diff($c["plugins"]??[],["contact-form"]))]));' "$TMP"
check "Disabled contact plugin no longer serves inbox" 404 -b "$JAR" "$BASE/admin/inquiries/"
curl -s -b "$JAR" "$BASE/admin/" > "$TMP/inquiries-disabled.html"
if grep -q 'href="/admin/inquiries/"' "$TMP/inquiries-disabled.html"; then
    FAIL=$((FAIL+1)); printf '  ✗ Disabled contact plugin still visible\n'
else
    PASS=$((PASS+1)); printf '  ✓ Disabled contact plugin hidden\n'
fi
mark "Disabling contact plugin preserves inquiries" test -f "$INQUIRY"


echo "Nested categories and canonical URLs:"
cfgPatch '{"theme":"deeno-docs","post_prefix":"","category_prefix":"","homepage":"","posts_per_page":1,"cache_enabled":true}'
php -r 'define("ROOT_DIR",$argv[1]);spl_autoload_register(fn($c)=>require ROOT_DIR."/system/$c.php");$c=new CategoryManager();$c->save("nested-docs","Docs","");$c->save("nested-install","Install","",0,"","","nested-docs");$c->save("nested-language","Language","",0,"","","nested-install");$c->save("nested-support","Support","");foreach(["article","second"] as $slug)file_put_contents(ROOT_DIR."/content/posts/nested-".$slug.".md",FrontmatterSerializer::serialize(["title"=>"Nested ".$slug,"slug"=>$slug,"category"=>"nested-language","status"=>"published","author"=>"admin","date"=>"2026-01-01"],"NESTED BODY ".$slug));file_put_contents(ROOT_DIR."/content/posts/nested-hidden.md",FrontmatterSerializer::serialize(["title"=>"Hidden nested","slug"=>"hidden","category"=>"nested-language","status"=>"draft","author"=>"admin"],"NESTED HIDDEN"));' "$TMP"
OLD_TREE="/nested-docs/nested-install/nested-language"
NEW_TREE="/nested-support/nested-install/nested-language"
FINAL_TREE="/nested-help/nested-install/nested-language"
redirectPath() {
    curl -s -o /dev/null -D- "$BASE$1" | awk 'BEGIN{IGNORECASE=1} tolower($1)=="location:" {sub(/^[^:]*:[[:space:]]*/, ""); sub(/\r$/, ""); print; exit}' | sed "s#^$BASE##"
}
check "Canonical nested article" 200 "$BASE$OLD_TREE/article/"
check "Canonical nested category" 200 "$BASE$OLD_TREE/"
check "Canonical nested pagination" 200 "$BASE$OLD_TREE/page/2/"
check "Hidden nested article excluded" 404 "$BASE$OLD_TREE/hidden/"
mark "Short article path redirects to nested path" test "$(redirectPath /nested-language/article/)" = "$OLD_TREE/article/"
mark "Short category path redirects to nested path" test "$(redirectPath /nested-language/)" = "$OLD_TREE/"
check "Nested RSS feed" 200 "$BASE$OLD_TREE/rss.xml"
curl -s "$BASE/sitemap.xml" > "$TMP/nested-sitemap.xml"
mark "Sitemap uses nested canonical article paths" grep -Fq "$BASE$OLD_TREE/article/" "$TMP/nested-sitemap.xml"
curl -s "$BASE$OLD_TREE/article/" > "$TMP/nested-article.html"
mark "Nested article renders full category breadcrumb" grep -Fq "$BASE/nested-docs/nested-install/" "$TMP/nested-article.html"

categoryVersion() {
    curl -s -b "$JAR" "$BASE/admin/categories/" | grep -oE 'name="version" value="[^"]+"' | head -1 | sed 's/.*value="//;s/"//'
}
changeCategory() {
    curl -s -b "$JAR" -o /dev/null -D- -X POST "$BASE/admin/categories/save/" \
      --data-urlencode "csrf=$CSRF" --data-urlencode "version=$(categoryVersion)" \
      --data-urlencode "from=$1" --data-urlencode "title=$2" --data-urlencode "slug=$3" --data-urlencode "parent=$4" | tr -d '\r'
}
changeCategory nested-install 'Install' nested-install nested-support > "$TMP/nested-change"
mark "Moving a branch succeeds" grep -q 'saved=1' "$TMP/nested-change"
check "Nested article reachable in moved branch" 200 "$BASE$NEW_TREE/article/"
mark "Original article redirects to moved branch" test "$(redirectPath "$OLD_TREE/article/")" = "$NEW_TREE/article/"
mark "Original category redirects to moved branch" test "$(redirectPath "$OLD_TREE/")" = "$NEW_TREE/"
mark "Original pagination redirects to moved branch" test "$(redirectPath "$OLD_TREE/page/2/")" = "$NEW_TREE/page/2/"
mark "Original RSS redirects to moved branch" test "$(redirectPath "$OLD_TREE/rss.xml")" = "$NEW_TREE/rss.xml"
changeCategory nested-support 'Help' nested-help '' > "$TMP/nested-change"
mark "Renaming a parent succeeds" grep -q 'saved=1' "$TMP/nested-change"
check "Descendant article after ancestor rename" 200 "$BASE$FINAL_TREE/article/"
mark "Old link redirects in one hop after second move" test "$(redirectPath "$OLD_TREE/article/")" = "$FINAL_TREE/article/"
mark "Intermediate link redirects after rename" test "$(redirectPath "$NEW_TREE/article/")" = "$FINAL_TREE/article/"
changeCategory nested-help 'Help' nested-help nested-language > "$TMP/nested-change"
mark "Cycle is rejected" grep -q 'error=1' "$TMP/nested-change"
check "Cycle rejection preserves canonical article" 200 "$BASE$FINAL_TREE/article/"
curl -s -b "$JAR" -o /dev/null -D- -X POST "$BASE/admin/categories/delete/" \
  --data-urlencode "csrf=$CSRF" --data-urlencode "version=$(categoryVersion)" --data-urlencode 'from=nested-help' > "$TMP/nested-delete"
mark "Parent deletion is rejected" grep -q 'error=1' "$TMP/nested-delete"
cfgPatch '{"post_prefix":"blog","category_prefix":"category"}'
check "Nested article with configured prefix" 200 "$BASE/blog$FINAL_TREE/article/"
check "Nested category with configured prefix" 200 "$BASE/category$FINAL_TREE/"
check "Nested prefixed pagination" 200 "$BASE/category$FINAL_TREE/page/2/"
# The short pre-prefix links remain available and canonical.
mark "Prefix-aware old article alias" test "$(redirectPath /nested-language/article/)" = "/blog$FINAL_TREE/article/"
mark "Unprefixed nested article redirects to prefixed canonical" test "$(redirectPath "$FINAL_TREE/article/")" = "/blog$FINAL_TREE/article/"
mark "Unprefixed nested category redirects to prefixed canonical" test "$(redirectPath "$FINAL_TREE/")" = "/category$FINAL_TREE/"
MOVED_ARTICLE="/blog/nested-help/nested-install/article/"
RENAMED_ARTICLE="/blog/nested-help/nested-install/article-renamed/"
NESTED_VERSION="$(curl -s -b "$JAR" "$BASE/admin/structure/" | grep -oE 'data-version="[^"]+"' | head -1 | sed 's/.*value="//;s/^data-version="//;s/"//')"
NESTED_MOVE="{\"version\":\"$NESTED_VERSION\",\"sections\":[{\"category\":\"nested-install\",\"posts\":[{\"file\":\"nested-article.md\",\"position\":0}]}]}"
check "Reorder can move a nested article" 200 -b "$JAR" -X POST "$BASE/admin/reorder/" --data-urlencode "csrf=$CSRF" --data-urlencode "data=$NESTED_MOVE"
check "Moved nested article is available" 200 "$BASE$MOVED_ARTICLE"
mark "Reorder preserves previous nested URL" test "$(redirectPath "/blog$FINAL_TREE/article/")" = "$MOVED_ARTICLE"
NESTED_EDIT="$(php -r 'echo hash_file("sha256",$argv[1]);' "$TMP/content/posts/nested-article.md")"
curl -s -b "$JAR" -o /dev/null -D- -X POST "$BASE/admin/posts/save/" \
  --data-urlencode "csrf=$CSRF" --data-urlencode 'file=nested-article.md' --data-urlencode "edit_version=$NESTED_EDIT" \
  --data-urlencode 'work_version=' --data-urlencode 'status=published' --data-urlencode 'title=Nested article' \
  --data-urlencode 'slug=article-renamed' --data-urlencode 'category=nested-install' --data-urlencode 'content=NESTED BODY UPDATED' \
  --data-urlencode 'date=2026-01-01' --data-urlencode 'author=admin' > "$TMP/nested-edit"
mark "Nested article rename saved" grep -q 'saved=1' "$TMP/nested-edit"
check "Renamed nested article is available" 200 "$BASE$RENAMED_ARTICLE"
mark "Article redirect chain goes directly to final nested URL" test "$(redirectPath "/blog$FINAL_TREE/article/")" = "$RENAMED_ARTICLE"


if grep -E 'PHP (Warning|Deprecated|Fatal error|Parse error|Notice)' "$TMP/server.log"; then
    FAIL=$((FAIL + 1)); printf '  \033[31m✗ PHP server diagnostics\033[0m\n'
fi

echo ""
if [ "$FAIL" -eq 0 ]; then
    printf '\033[32mSmoke: все %d проверок прошли ✓\033[0m\n' "$PASS"
    exit 0
else
    printf '\033[31mSmoke: %d из %d упали ✗\033[0m\n' "$FAIL" "$((PASS + FAIL))"
    exit 1
fi
