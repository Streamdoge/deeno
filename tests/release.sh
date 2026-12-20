#!/usr/bin/env bash
# Проверка чистой установки, аварийного режима, cron и восстановления поставки.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
WORK="$(mktemp -d)"
SITE="$WORK/site"
ARCHIVES="$WORK/archives"
PORT="${RELEASE_PORT:-8124}"
DIRECT_PORT="${RELEASE_DIRECT_PORT:-8125}"
BASE="http://127.0.0.1:$PORT"
SRV=""
DIRECT=""
cleanup() {
    if [ -n "$SRV" ]; then kill "$SRV" 2>/dev/null || true; wait "$SRV" 2>/dev/null || true; fi
    if [ -n "$DIRECT" ]; then kill "$DIRECT" 2>/dev/null || true; wait "$DIRECT" 2>/dev/null || true; fi
    rm -rf "$WORK"
}
trap cleanup EXIT

bash "$ROOT/tests/copy-site.sh" "$ROOT" "$SITE"
mkdir -p "$ARCHIVES"
for path in admin/views/_media-pick-modal.php admin/views/_related-modal.php system/PostForm.php system/SiteLock.php content/.htaccess users/.htaccess cache/.htaccess backups/.htaccess; do
    test -f "$SITE/$path"
done
test ! -f "$SITE/config.php"
test ! -f "$SITE/system/secret.key"

start() {
    (cd "$SITE" && exec env DEENO_SAFE_MODE="$1" php -d display_errors=0 -d log_errors=1 -S "127.0.0.1:$PORT" index.php) > "$WORK/server.log" 2>&1 &
    SRV=$!
    for _ in $(seq 1 30); do
        kill -0 "$SRV" 2>/dev/null || break
        if curl -s --max-time 1 -o /dev/null "$BASE/"; then return; fi
        sleep 0.1
    done
    cat "$WORK/server.log" >&2
    exit 1
}
stop() { kill "$SRV" 2>/dev/null || true; wait "$SRV" 2>/dev/null || true; SRV=""; }
csrf() { grep -oE 'name="csrf" value="[^"]+"' "$1" | head -1 | sed 's/.*="//;s/"//'; }
config() { php -r 'require $argv[1]."/system/DataFile.php"; $patch=json_decode($argv[2],true); if(!DataFile::update($argv[1]."/config",fn($c)=>array_merge($c,$patch)))exit(1);' "$SITE" "$1"; }

start 0
cat > "$WORK/direct-router.php" <<'PHP'
<?php
if (preg_match('~^/probe-[a-f0-9]+\.json$~', $_SERVER['REQUEST_URI'] ?? '')) { http_response_code(403); exit; }
return false;
PHP
(cd "$SITE" && exec php -S "127.0.0.1:$DIRECT_PORT" "$WORK/direct-router.php") > "$WORK/direct.log" 2>&1 &
DIRECT=$!
for _ in $(seq 1 20); do
    if curl -s --max-time 1 -o /dev/null "http://127.0.0.1:$DIRECT_PORT/admin/"; then break; fi
    sleep 0.1
done
kill -0 "$DIRECT"
curl -fsS --max-time 10 "$BASE/install.php?step=1" > "$WORK/probe-timeout.html"
grep -q 'HTTP-проверка защиты не дала результата' "$WORK/probe-timeout.html"
curl -fsS --max-time 10 -H "Host: 127.0.0.1:$DIRECT_PORT" "$BASE/install.php?step=1" > "$WORK/probe-denied.html"
grep -q '.json/.md закрыты снаружи (HTTP 403)' "$WORK/probe-denied.html"
printf 'Installation probe distinguishes timeout and HTTP 403\n'
JAR="$WORK/install-cookies"
curl -fsS -c "$JAR" "$BASE/install.php?step=2" > "$WORK/setup.html"
TOKEN="$(csrf "$WORK/setup.html")"
curl -fsS -b "$JAR" -c "$JAR" -d "csrf=$TOKEN&do=site&site_title=Release-Demo&site_url=$BASE&language=en&timezone=UTC" "$BASE/install.php" > "$WORK/setup.html"
chmod 0555 "$SITE/users"
curl -fsS -b "$JAR" -c "$JAR" -d "csrf=$TOKEN&do=admin&username=release&password=ReleaseTest123&password2=ReleaseTest123" "$BASE/install.php" > "$WORK/setup-error.html"
chmod 0755 "$SITE/users"
php -r 'require $argv[1]."/system/DataFile.php"; $c=DataFile::read($argv[1]."/config.php"); if(($c["installed"]??null)!==false || count(glob($argv[1]."/users/*.php"))!==0)exit(1);' "$SITE"
curl -fsS -b "$JAR" -c "$JAR" -d "csrf=$TOKEN&do=admin&username=release&password=ReleaseTest123&password2=ReleaseTest123" "$BASE/install.php" > "$WORK/setup.html"
php -r 'require $argv[1]."/system/DataFile.php"; require $argv[1]."/system/version.php"; $c=DataFile::read($argv[1]."/config.php"); if(($c["installed"]??null)!==true || ($c["current_build"]??null)!==DEENO_VERSION || count(glob($argv[1]."/users/*.php"))!==1)exit(1);' "$SITE"
JAR="$WORK/admin-cookies"
curl -fsS -c "$JAR" "$BASE/admin/" > "$WORK/login.html"
TOKEN="$(csrf "$WORK/login.html")"
curl -fsSL -b "$JAR" -c "$JAR" -d "csrf=$TOKEN&username=release&password=ReleaseTest123" "$BASE/admin/" > "$WORK/dashboard.html"
grep -q 'Dashboard\|Overview' "$WORK/dashboard.html"
! find "$SITE/system" -name 'config-before-*' | grep -q .
printf 'Installation failure, retry and first login verified\n'

# Прямой вход /admin/ без корневого маршрутизатора.
curl -fsS "http://127.0.0.1:$DIRECT_PORT/admin/" > "$WORK/direct.html"
grep -q 'name="password"' "$WORK/direct.html"
printf 'Direct admin entry verified\n'

# Транспорт-заглушка принимает письмо или отказывает, без реальной отправки.
MAIL_CHECK='define("ROOT_DIR",$argv[1]);spl_autoload_register(fn($c)=>require ROOT_DIR."/system/$c.php"); $config=DataFile::read(ROOT_DIR."/config.php");$ok=Mailer::send($config,"fixture@example.invalid","test","fixture");if($ok!==($argv[2]==="ok"))exit(1);if((Mailer::lastError()==="")!==$ok)exit(2);'
php -d sendmail_path=/usr/bin/true -r "$MAIL_CHECK" "$SITE" ok
php -d sendmail_path=/usr/bin/false -r "$MAIL_CHECK" "$SITE" fail
php -d disable_functions=mail -r "$MAIL_CHECK" "$SITE" fail
php -d disable_functions=finfo_open -r 'define("ROOT_DIR",$argv[1]);spl_autoload_register(fn($c)=>require ROOT_DIR."/system/$c.php");$r=(new MediaManager)->upload(["name"=>"file.png","tmp_name"=>"", "error"=>UPLOAD_ERR_OK,"size"=>1]);if(!str_contains($r["error"]??"","fileinfo"))exit(1);' "$SITE"
printf 'Mail success, transport failure, disabled mail and missing fileinfo verified\n'
php -d disable_functions=imagecreatetruecolor -r 'define("ROOT_DIR",$argv[1]);spl_autoload_register(fn($c)=>require ROOT_DIR."/system/$c.php"); $f=$argv[2]."/p1-photo.png";file_put_contents($f,base64_decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a0uUAAAAASUVORK5CYII="));$r=(new MediaManager)->upload(["name"=>"photo.png","tmp_name"=>$f,"error"=>UPLOAD_ERR_OK,"size"=>filesize($f)]);if(isset($r["error"])||empty($r["url"]))exit(1);' "$SITE" "$WORK"
printf 'Media upload remains usable with GD optimization disabled\n'


# PHP авария плагина останавливается операторским режимом восстановления.
mkdir -p "$SITE/plugins/p1-broken"
printf '%s' '{"id":"p1-broken","name":"Broken fixture"}' > "$SITE/plugins/p1-broken/plugin.json"
printf '%s' '<?php throw new RuntimeException("controlled release fixture");' > "$SITE/plugins/p1-broken/plugin.php"
config '{"plugins":["rss","social-links","p1-broken"]}'
CODE="$(curl -s -o /dev/null -w '%{http_code}' "$BASE/")"
test "$CODE" = 500
grep -q 'controlled release fixture' "$WORK/server.log"
stop
start 1
curl -fsS -b "$JAR" "$BASE/admin/plugins/" > "$WORK/plugins.html"
grep -q 'Recovery mode' "$WORK/plugins.html"
TOKEN="$(csrf "$WORK/plugins.html")"
curl -fsSL -b "$JAR" -d "csrf=$TOKEN&name=p1-broken" "$BASE/admin/plugins/toggle/" > "$WORK/plugins.html"
php -r 'require $argv[1]."/system/DataFile.php"; $c=DataFile::read($argv[1]."/config.php"); if(in_array("p1-broken",$c["plugins"],true))exit(1);' "$SITE"
stop
start 0
curl -fsS "$BASE/" > /dev/null
printf 'Recovery mode and plugin deactivation verified\n'

# Штатный cron создаёт полный проверяемый архив, восстановление в пустую папку.
mkdir -p "$SITE/plugins/p1-valid"
printf '%s' '{"id":"p1-valid","name":"Valid fixture"}' > "$SITE/plugins/p1-valid/plugin.json"
printf '%s' '<?php' > "$SITE/plugins/p1-valid/plugin.php"
printf '%s' 'release-media' > "$SITE/media/release.bin"
printf '%s\n' '---' 'title: Release test' 'slug: release-test' 'status: published' '---' 'release-content' > "$SITE/content/posts/release-test.md"
php -r 'define("ROOT_DIR",$argv[1]);spl_autoload_register(fn($c)=>require ROOT_DIR."/system/$c.php"); $f="release-test.md";$p=ROOT_DIR."/content/posts/$f";if(!MaterialDraft::write("post",$f,["draft"=>["base"=>hash_file("sha256",$p),"raw"=>"proposed-release-content"]]))exit(1);$removed="release-removed.md";copy($p,ROOT_DIR."/content/posts/$removed");if(!TrashManager::move("post",$removed,new ContentManager([])))exit(2);' "$SITE"
config "{\"plugins\":[\"rss\",\"social-links\",\"p1-valid\"],\"backup_schedule\":\"daily\",\"backups_keep\":1,\"backups_dir\":\"$ARCHIVES\"}"
(cd "$SITE" && php system/cron.php)
ARCHIVE="$(find "$ARCHIVES" -name 'backup-*.zip' -type f | head -1)"
test -n "$ARCHIVE"
RESTORE="$WORK/restore"
mkdir "$RESTORE"
php -r 'define("ROOT_DIR",$argv[1]);spl_autoload_register(fn($c)=>require ROOT_DIR."/system/$c.php");$manager=new BackupManager([]);if(!$manager->verifyArchive($argv[2],true))exit(1);$zip=new ZipArchive;$zip->open($argv[2]);if(!$zip->extractTo($argv[3]))exit(2);' "$SITE" "$ARCHIVE" "$RESTORE"
php -r 'define("ROOT_DIR",$argv[1]);spl_autoload_register(fn($c)=>require ROOT_DIR."/system/$c.php");$c=DataFile::read(ROOT_DIR."/config.php");$u=(new UserManager)->verify("release","ReleaseTest123");if(!$u || PluginManager::enabled($c)!==["rss","social-links","p1-valid"] || file_get_contents(ROOT_DIR."/media/release.bin")!=="release-media" || !str_contains(file_get_contents(ROOT_DIR."/content/posts/release-test.md"),"release-content"))exit(1);' "$RESTORE"
php -r 'define("ROOT_DIR",$argv[1]);spl_autoload_register(fn($c)=>require ROOT_DIR."/system/$c.php");$work=MaterialDraft::read("post","release-test.md");$trash=TrashManager::all("post",["role"=>"admin"]);if(($work["draft"]["raw"]??"")!=="proposed-release-content" || count($trash)!==1 || $trash[0]["file"]!=="release-removed.md")exit(1);' "$RESTORE"
printf 'Full snapshot contains working versions and trash\n'
touch -t 200001010000 "$ARCHIVE"
config '{"plugins":["missing-package"]}'
if (cd "$SITE" && php system/cron.php); then printf 'Cron accepted incomplete snapshot\n' >&2; exit 1; fi
test -f "$ARCHIVE"
printf 'Cron success, full restore and cron failure verified\n'

# Simulate two daily schedule boundaries without changing the system clock.
# Retention must keep the latest confirmed snapshot; a failed run keeps the prior archive.
config '{"plugins":["rss","social-links","p1-valid"],"backups_keep":2}'
(cd "$SITE" && php system/cron.php)
SECOND="$(find "$ARCHIVES" -name 'backup-*.zip' -type f ! -name "$(basename "$ARCHIVE")" | head -1)"
test -n "$SECOND"
test -f "$ARCHIVE"
# A second run before the interval elapses is a no-op.
(cd "$SITE" && php system/cron.php)
test "$(find "$ARCHIVES" -name 'backup-*.zip' -type f | wc -l | tr -d ' ')" = 2
# Age both confirmed archives, with the original older than the second.
touch -t 200001020000 "$SECOND"
mkdir -p "$SITE/cache/pages"
printf '%s' '<?php return [];' > "$SITE/cache/pages/stale.php"
printf '%s' '<?php return [];' > "$SITE/cache/pages/fresh.php"
touch -t 200001010000 "$SITE/cache/pages/stale.php"
(cd "$SITE" && php system/cron.php)
test ! -f "$ARCHIVE"
test -f "$SECOND"
test "$(find "$ARCHIVES" -name 'backup-*.zip' -type f | wc -l | tr -d ' ')" = 2
test ! -f "$SITE/cache/pages/stale.php"
test -f "$SITE/cache/pages/fresh.php"
THIRD="$(find "$ARCHIVES" -name 'backup-*.zip' -type f ! -name "$(basename "$SECOND")" | head -1)"
php -r 'define("ROOT_DIR",$argv[1]);spl_autoload_register(fn($c)=>require ROOT_DIR."/system/$c.php");if(!(new BackupManager([]))->verifyArchive($argv[2],true)||!(new BackupManager([]))->verifyArchive($argv[3],true))exit(1);' "$SITE" "$SECOND" "$THIRD"
printf 'Daily schedule, no-op before due, verified retention and stale cache pruning verified\n'


# P3: каждый комплектный ZIP устанавливается отдельно поверх ядра с default.
config '{"plugins":[],"homepage":"","theme":"default","cache_enabled":false,"backup_schedule":"off"}'
mkdir "$WORK/p3-themes"
mv "$SITE"/themes/* "$WORK/p3-themes/"
themePackage() {
    php -r '
        $dir=$argv[1]; $name=basename($dir);
        $zip=new ZipArchive();
        if($zip->open($argv[2],ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true)exit(1);
        $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS));
        foreach($it as $file) {
            if(!$file->isFile())continue;
            $entry=$name."/".substr($file->getPathname(),strlen($dir)+1);
            if(!$zip->addFile($file->getPathname(),$entry))exit(1);
        }
        if(!$zip->close())exit(1);
    ' "$1" "$2"
}
themeInstall() {
    php -r '
        define("ROOT_DIR",$argv[1]); define("FFC_ADMIN",true);
        spl_autoload_register(fn($c)=>require ROOT_DIR."/system/$c.php");
        require ROOT_DIR."/admin/ThemeInstaller.php";
        $r=(new ThemeInstaller())->install(["tmp_name"=>$argv[2],"size"=>filesize($argv[2]),"error"=>UPLOAD_ERR_OK]);
        if(($r["name"]??null)!==$argv[3]){fwrite(STDERR,json_encode($r));exit(1);}
    ' "$SITE" "$1" "$2"
}
assetBody() {
    local url="$1" type
    type="$(curl -fsS --max-time 10 -o "$WORK/p3-resource" -w '%{content_type}' "$url")" || return 1
    case "${url%%\?*}" in
        *.css) [[ "$type" = text/css* ]] || return 1 ;;
        *.js) [[ "$type" = *javascript* ]] || return 1 ;;
        *.woff2) [[ "$type" = font/woff2* || "$type" = application/font-woff* || "$type" = application/octet-stream* ]] || return 1 ;;
    esac
    php -r 'parse_str((string)parse_url($argv[1],PHP_URL_QUERY),$q);if(($q["v"]??"")!==substr(hash_file("sha256",$argv[2]),0,12))exit(1);' "$url" "$WORK/p3-resource"
}
pageAssets() {
    local html="$1" expected="$2" urls url font fonts
    urls="$(php -r '
        $html=file_get_contents($argv[1]);
        preg_match_all("~(?:href|src)=\"([^\"]+[.](?:css|js)(?:[?][^\"]*)?)\"~",$html,$m);
        echo implode("\n",array_unique($m[1]));
    ' "$html")"
    test "$(printf '%s\n' "$urls" | awk 'NF{n++}END{print n+0}')" = "$expected"
    while IFS= read -r url; do
        case "$url" in
            /*) url="$BASE$url" ;;
        esac
        [[ "$url" = "$BASE/"* ]] || return 1
        assetBody "$url"
        if [[ "${url%%\?*}" = *.css ]]; then
            fonts="$(php -r '
                preg_match_all("~url\\(\"?\x27?([^\x27\"()]+[.]woff2(?:[?][^\x27\"()]*)?)\x27?\"?\\)~",
                    file_get_contents($argv[1]),$m);
                echo implode("\n",array_unique($m[1]));
            ' "$WORK/p3-resource")"
            while IFS= read -r font; do
                [ -n "$font" ] || continue
                case "$font" in
                    /*) font="$BASE$font" ;;
                    *) font="${url%/*}/$font" ;;
                esac
                assetBody "$font"
            done <<< "$fonts"
        fi
    done <<< "$urls"
}
for theme in default example journal deeno-author deeno-mag deeno-docs deeno-news; do
    themePackage "$WORK/p3-themes/$theme" "$WORK/$theme.zip"
    themeInstall "$WORK/$theme.zip" "$theme"
    config "{\"theme\":\"$theme\"}"
    case "$theme" in default|example|journal) expected=1;; *) expected=2;; esac
    curl -fsS "$BASE/" > "$WORK/p3-home.html"
    curl -fsS "$BASE/posts/release-test/" > "$WORK/p3-post.html"
    grep -q 'release-content' "$WORK/p3-post.html"
    pageAssets "$WORK/p3-home.html" "$expected"
    pageAssets "$WORK/p3-post.html" "$expected"
    printf 'P3 standalone theme and versioned resources verified: %s\n' "$theme"
    if [ "$theme" != default ]; then
        config '{"theme":"default"}'
        php -r 'define("ROOT_DIR",$argv[1]);define("FFC_ADMIN",true);require ROOT_DIR."/admin/ThemeInstaller.php";if(!(new ThemeInstaller())->delete($argv[2]))exit(1);' "$SITE" "$theme"
    fi
done
# Панель сохраняет рабочие статические ссылки и при нестандартном admin_path.
curl -fsS -b "$JAR" "$BASE/admin/" > "$WORK/p3-admin.html"
pageAssets "$WORK/p3-admin.html" 2
config '{"admin_path":"p3-panel"}'
curl -fsS -b "$JAR" "$BASE/p3-panel/" > "$WORK/p3-admin-custom.html"
pageAssets "$WORK/p3-admin-custom.html" 2
config '{"admin_path":"admin"}'
printf 'P3 admin resources and custom admin path verified\n'

# Нейтральная диагностика обоих входов при повреждённой конфигурации.
printf '%s' '<?php exit; ?>{"broken":' > "$SITE/config.php"
BEFORE="$(php -r 'echo hash_file("sha256",$argv[1]);' "$SITE/config.php")"
for endpoint in "$BASE/" "$BASE/admin/" "http://127.0.0.1:$DIRECT_PORT/admin/"; do
    CODE="$(curl -s -o "$WORK/damaged.html" -w '%{http_code}' "$endpoint")"
    test "$CODE" = 500
    grep -q 'Config is damaged' "$WORK/damaged.html"
done
test "$BEFORE" = "$(php -r 'echo hash_file("sha256",$argv[1]);' "$SITE/config.php")"
printf 'Damaged configuration preserved at all entry points\n'
