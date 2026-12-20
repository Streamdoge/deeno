<?php
declare(strict_types=1);

/**
 * Тесты файловых менеджеров deeno в ПЕСОЧНИЦЕ.
 * ROOT_DIR указывает на временную папку (пути данных), а классы грузятся с
 * реального system/+admin/ — поэтому реальные content/users/media НЕ трогаются.
 * Запуск: php tests/managers.php   (0 — все прошли, 1 — падения). В CI.
 */

$REAL = dirname(__DIR__);
$TMP  = sys_get_temp_dir() . '/deeno_mgr_' . bin2hex(random_bytes(4));
foreach (['content/posts', 'content/pages', 'media/thumbnails', 'cache', 'backups', 'users', 'system/logs', 'plugins'] as $d) {
    @mkdir("$TMP/$d", 0755, true);
}

function rrmdir(string $dir): void
{
    if (!is_dir($dir)) return;
    foreach (scandir($dir) ?: [] as $f) {
        if ($f === '.' || $f === '..') continue;
        $p = "$dir/$f";
        is_dir($p) ? rrmdir($p) : @unlink($p);
    }
    @rmdir($dir);
}
register_shutdown_function(fn() => rrmdir($GLOBALS['TMP']));
$GLOBALS['TMP'] = $TMP;

define('ROOT_DIR', $TMP);            // пути данных менеджеров → песочница
define('FFC_ADMIN', true);           // admin/* классы (PostController) защищены этой константой
spl_autoload_register(function (string $c) use ($REAL): void {
    foreach (["$REAL/system/$c.php", "$REAL/admin/$c.php"] as $f) {
        if (is_file($f)) { require_once $f; return; }
    }
});

// ── раннер ──
$GLOBALS['__t'] = 0; $GLOBALS['__f'] = 0;
function ok(bool $c, string $m): void {
    $GLOBALS['__t']++;
    echo $c ? "  \033[32m✓\033[0m $m\n" : "  \033[31m✗ $m\033[0m\n";
    if (!$c) $GLOBALS['__f']++;
}
function eq($e, $a, string $m): void {
    ok($e === $a, $m . ($e === $a ? '' : " (ждал " . var_export($e, true) . ", получил " . var_export($a, true) . ")"));
}
function section(string $s): void { echo "\n\033[1m$s\033[0m\n"; }

// ── помощники фикстур ──
function writePost(string $slug, array $meta, string $body = 'Тело поста.'): void
{
    $meta = ['slug' => $slug] + $meta;
    file_put_contents(ROOT_DIR . "/content/posts/$slug.md", FrontmatterSerializer::serialize($meta, $body));
}
function writePage(string $slug, array $meta, string $body = 'Тело страницы.'): void
{
    $meta = ['slug' => $slug] + $meta;
    file_put_contents(ROOT_DIR . "/content/pages/$slug.md", FrontmatterSerializer::serialize($meta, $body));
}

// ────────────────────────────────────────────────────────────
section('ContentManager — фильтры, сортировка, отложенные, related');

writePost('a', ['title' => 'A', 'status' => 'published', 'category' => 'novosti', 'tags' => ['php', 'cms', 'news'], 'author' => 'admin', 'date' => '2026-01-10']);
writePost('b', ['title' => 'B', 'status' => 'published', 'category' => 'novosti', 'tags' => ['cms', 'news'], 'author' => 'petya', 'date' => '2026-01-05']);
writePost('c', ['title' => 'C', 'status' => 'draft', 'category' => 'novosti', 'author' => 'admin', 'date' => '2026-01-08']);
writePost('d', ['title' => 'D', 'status' => 'sticky', 'category' => 'tech', 'tags' => ['php'], 'author' => 'admin', 'date' => '2026-01-01']);
writePost('e', ['title' => 'E', 'status' => 'scheduled', 'scheduled_date' => '2020-01-01T00:00', 'category' => 'tech', 'date' => '2020-01-01']);
writePost('f', ['title' => 'F', 'status' => 'scheduled', 'scheduled_date' => '2099-01-01T00:00', 'category' => 'tech', 'date' => '2099-01-01']);

$cfg = ['site_url' => 'https://s.ru', 'order_by' => 'date'];
$cms = new ContentManager($cfg);

$vis = array_map(fn($p) => $p->slug, $cms->posts());
sort($vis);
eq(['a', 'b', 'd', 'e'], $vis, 'posts() по умолчанию: published+sticky+дозревший scheduled (без draft/будущего)');
eq('d', $cms->posts()[0]->slug, 'сортировка: sticky первым');
eq(6, count($cms->posts(0, ['status' => 'all'])), 'status=all → все 6');
$summaryCms = new ContentManager($cfg);
$summary = $summaryCms->postStatusCounts();
ksort($summary);
eq(['draft' => 1, 'published' => 3, 'scheduled' => 1, 'sticky' => 1], $summary,
    'P3: сводка из индекса учитывает наступившую публикацию');
$ownSummary = $summaryCms->postStatusCounts('admin');
ksort($ownSummary);
eq(['draft' => 1, 'published' => 1, 'sticky' => 1], $ownSummary,
    'P3: сводка автора считает только его записи');
eq([], $summaryCms->postStatusCounts('unknown-author'), 'P3: пустая сводка автора без записей');

eq(['a', 'b'], (function () use ($cms) { $s = array_map(fn($p) => $p->slug, $cms->posts(0, ['category' => 'novosti'])); sort($s); return $s; })(), 'фильтр по категории (только видимые)');
eq(['a', 'd'], (function () use ($cms) { $s = array_map(fn($p) => $p->slug, $cms->posts(0, ['tag' => 'php'])); sort($s); return $s; })(), 'фильтр по тегу');
eq(['a', 'c', 'd'], (function () use ($cms) { $s = array_map(fn($p) => $p->slug, $cms->posts(0, ['status' => 'all', 'author' => 'admin'])); sort($s); return $s; })(), 'фильтр по автору (среди всех)');
eq('B', $cms->related($cms->postBySlug('novosti', 'a'), 3)[0]->title ?? null, 'related(): по общему тегу cms → B');
ok($cms->hasScheduled(), 'hasScheduled(): есть будущий отложенный → true');
eq('A', $cms->postBySlug('novosti', 'a')->title ?? null, 'postBySlug(): находит пост');
$cats = $cms->categories();
eq(2, $cats['novosti'] ?? 0, 'categories(): novosti = 2 (только видимые)');

writePage('about', ['title' => 'О нас', 'status' => 'published']);
eq('О нас', $cms->page('about')->title ?? null, 'page(): находит страницу');

// ────────────────────────────────────────────────────────────
section('UserManager — учётки, роли, авторизация');

$um = new UserManager();
$hash = fn(string $p) => password_hash($p, PASSWORD_BCRYPT, ['cost' => 8]);
$um->save(['username' => 'admin', 'password' => $hash('adminpass'), 'role' => 'admin', 'active' => true]);
$um->save(['username' => 'ed', 'password' => $hash('edpass'), 'role' => 'editor', 'active' => true]);

eq(2, $um->count(), 'count() = 2');
eq(1, $um->activeAdmins(), 'activeAdmins() = 1 (защита «последнего админа» — на нём)');
ok($um->find('admin') !== null, 'find(admin) найден');
ok($um->find('nope') === null, 'find(несуществующий) → null');
ok($um->verify('admin', 'adminpass') !== null, 'verify: правильный пароль');
ok($um->verify('admin', 'wrong') === null, 'verify: неверный пароль → null');
ok($um->save(['username' => 'Bad Name!', 'password' => 'x', 'role' => 'admin']) === false, 'save: невалидный username отклонён');
ok($um->save(['username' => 'x', 'password' => 'x', 'role' => 'superhero']) === false, 'save: неизвестная роль отклонена');
ok($um->delete('ed') === true, 'delete(ed) → true');
eq(1, $um->count(), 'после удаления = 1');

// ────────────────────────────────────────────────────────────
section('StatsManager — учёт просмотров');

$sm = new StatsManager();
$sm->track('/x/'); $sm->track('/x/'); $sm->track('/y/');
eq(3, $sm->totalViews(1), 'totalViews(сегодня) = 3');
$top = $sm->topPages(1);
eq(2, $top['/x/'] ?? 0, 'topPages: /x/ = 2');
eq(1, $top['/y/'] ?? 0, 'topPages: /y/ = 1');

// Уникальные: суточный хэш IP+UA, без cookie и без хранения IP
eq(0, $sm->uniqueVisitors(1), 'uniqueVisitors: без признака посетителя не считаются');

$sm->track('/x/', '10.0.0.1|Mozilla');
$sm->track('/y/', '10.0.0.1|Mozilla');   // тот же посетитель, вторая страница
eq(1, $sm->uniqueVisitors(1), 'один и тот же IP+UA за день = 1 уникальный');

$sm->track('/x/', '10.0.0.1|Chrome');    // тот же IP, другой UA
$sm->track('/x/', '10.0.0.2|Mozilla');   // другой IP, тот же UA
eq(3, $sm->uniqueVisitors(1), 'разные IP или UA считаются раздельно');

$today = date('Y-m-d');
$daily = $sm->dailyUniques(3);
eq(3, $daily[$today] ?? 0, 'dailyUniques: сегодня = 3');
eq(3, count($daily), 'dailyUniques(3): три дня, включая пустые');
eq(0, $daily[date('Y-m-d', strtotime('-2 days'))] ?? -1, 'dailyUniques: позавчера = 0');

// Просмотры считаются независимо от уникальных
eq(7, $sm->totalViews(1), 'totalViews учитывает все заходы, а не только уникальные');

// В файл не должны попадать ни IP, ни User-Agent — только усечённые хэши
$raw = (string)@file_get_contents(ROOT_DIR . '/cache/stats.php');
if ($raw === '') $raw = (string)@file_get_contents(ROOT_DIR . '/cache/stats.json');
ok($raw !== '', 'stats-файл записан');
ok(!str_contains($raw, '10.0.0.1') && !str_contains($raw, 'Mozilla'),
   'в stats-файле нет ни IP, ни User-Agent');

// Хэш привязан к дате: за другой день тот же посетитель даёт другой идентификатор
$idToday = new ReflectionMethod(StatsManager::class, 'visitorId');
// До PHP 8.1 приватный метод без этого не вызвать; с 8.5 вызов помечен deprecated
if (PHP_VERSION_ID < 80100) $idToday->setAccessible(true);
$a = $idToday->invoke($sm, '10.0.0.1|Mozilla', '2026-07-20');
$b = $idToday->invoke($sm, '10.0.0.1|Mozilla', '2026-07-21');
ok($a !== $b, 'суточная соль: один посетитель в разные дни — разные хэши');
eq(12, strlen($a), 'хэш посетителя усечён до 12 символов');

// Список на дашборде не должен разрастаться: показываем топ-5, скролл не нужен.
// Идёт последним в секции — эти заходы сдвигают счётчики просмотров выше.
foreach (['/a/', '/b/', '/c/', '/d/', '/e/', '/f/', '/g/'] as $i => $p) {
    for ($k = 0; $k <= $i; $k++) $sm->track($p);
}
eq(5, count($sm->topPages(1)), 'topPages: не больше 5 страниц по умолчанию');
eq('/g/', array_key_first($sm->topPages(1)), 'topPages: первым самый посещаемый');

// ── Журнал: просмотр дописывает строку, а не переписывает агрегат ──
// Раньше каждый просмотр читал и перезаписывал файл целиком (~19 мс на
// заполненном окне), причём и при отдаче страницы из кэша.
$logFile = ROOT_DIR . '/cache/stats-raw.log';
$aggFile = ROOT_DIR . '/cache/stats.php';
$sm->totalViews(1);                                   // свернуть всё накопленное
ok(!is_file($logFile) || filesize($logFile) === 0, 'после чтения журнал свёрнут и пуст');

$aggBefore = (int)@filemtime($aggFile);
$sizeBefore = (int)@filesize($aggFile);
clearstatcache();
$sm->track('/svezhiy/', 'ip|ua');
ok((int)@filesize($logFile) > 0, 'просмотр попал в журнал');
eq($sizeBefore, (int)@filesize($aggFile), 'агрегат при просмотре НЕ переписывается');

// Свежий просмотр обязан быть виден сразу, ещё до свёртки по расписанию
$fresh = new StatsManager();
ok(array_key_exists('/svezhiy/', $fresh->topPages(1, 50)), 'непросвёрнутый просмотр виден при чтении');
ok(!is_file($logFile) || filesize($logFile) === 0, 'чтение свернуло журнал');

// Параллельные просмотры не должны затирать друг друга: раньше это был
// read-modify-write без блокировки, и часть заходов терялась.
$before = $sm2 = null;
$counter = new StatsManager();
$was = $counter->topPages(1, 100)['/parallel/'] ?? 0;
for ($i = 0; $i < 20; $i++) {
    (new StatsManager())->track('/parallel/', "ip-$i|ua");   // разные экземпляры = разные запросы
}
eq($was + 20, (new StatsManager())->topPages(1, 100)['/parallel/'] ?? 0, '20 отдельных просмотров учтены все до одного');

// P2: итог не должен зависеть от ограничения списка адресов.
DataFile::write($aggFile, ['days' => [], 'uniq' => []]);
$many = new StatsManager();
for ($i = 0; $i < 500; $i++) $many->track('/p2-path-' . $i . '/');
for ($i = 0; $i < 100; $i++) $many->track('/p2-hot/');
eq(600, $many->totalViews(1), 'точный итог при 501 адресе');
for ($i = 0; $i < 8; $i++) $many->track('/p2-pending/');
chmod($aggFile, 0444);
clearstatcache();
(new StatsManager())->totalViews(1);
chmod($aggFile, 0644);
clearstatcache();
eq(608, (new StatsManager())->totalViews(1), 'восемь просмотров восстановлены после отказа записи');
eq(608, (new StatsManager())->totalViews(1), 'повторная свёртка не удваивает просмотры');

// Повтор после сбоя между публикацией агрегата и удалением файла.
[$committed] = DataFile::readWithLegacy(ROOT_DIR . '/cache/stats');
$committedFile = ROOT_DIR . '/cache/' . $committed['last_batch'];
file_put_contents($committedFile, date('Y-m-d') . "\t/p2-pending/\t\n");
file_put_contents($logFile . '.0000000000000000.merging', date('Y-m-d') . "\t/p2-new/\t\n");
eq(609, (new StatsManager())->totalViews(1), 'после перезапуска уже записанная порция пропущена даже при наличии новой');
ok(!is_file($committedFile), 'обработанная порция удалена');
$today = date('Y-m-d');
$yesterday = date('Y-m-d', strtotime('-1 day'));
$old = date('Y-m-d', strtotime('-31 days'));
$rows = '';
for ($i = 0; $i < 5001; $i++) $rows .= "$today\t/p2-unique/\t" . sprintf('%012x', $i) . "\n";
$rows .= "$yesterday\t/p2-unique/\t000000000000\n$old\t/old/\t000000000000\n";
file_put_contents($logFile, $rows);
$stats = new StatsManager();
eq(5000, $stats->uniqueVisitors(1), 'суточная детализация ограничена 5000 хэшами');
eq(5001, $stats->uniqueVisitors(2), 'уникальные складываются по дням');
eq(5610, $stats->totalViews(1), 'лимит уникальных не меняет точный итог');
eq(5611, $stats->totalViews(31), 'предыдущий день учтён, вышедший за 31 день исключён');

// ────────────────────────────────────────────────────────────
section('MediaManager — валидация загрузки');

$mm = new MediaManager([]);
ok(str_contains($mm->upload(['error' => UPLOAD_ERR_INI_SIZE])['error'] ?? '', 'лимит сервера'), 'код ошибки 1 → «лимит сервера»');
ok(str_contains($mm->upload(['error' => 0, 'size' => 11 * 1024 * 1024, 'name' => 'big.jpg', 'tmp_name' => '/x'])['error'] ?? '', '10 МБ'), 'слишком большой → «больше 10 МБ»');
ok(str_contains($mm->upload(['error' => 0, 'size' => 100, 'name' => 'virus.exe', 'tmp_name' => '/x'])['error'] ?? '', 'Недопустимый тип'), 'плохое расширение → отклонено');

// подделка: .png с текстовым содержимым → MIME не совпадёт
$fake = ROOT_DIR . '/fake.png';
file_put_contents($fake, "это не картинка");
ok(str_contains($mm->upload(['error' => 0, 'size' => filesize($fake), 'name' => 'fake.png', 'tmp_name' => $fake])['error'] ?? '', 'не соответствует'), 'MIME ≠ расширение → отклонено');

// валидный PNG (через GD) → сохранён
$png = ROOT_DIR . '/real.png';
$img = imagecreatetruecolor(4, 4); imagepng($img, $png);
$res = $mm->upload(['error' => 0, 'size' => filesize($png), 'name' => 'Фото Тест.png', 'tmp_name' => $png]);
ok(isset($res['url']) && !isset($res['error']), 'валидный PNG (кириллица+пробел в имени) → загружен');
ok(isset($res['url']) && is_file(ROOT_DIR . $res['url']), 'файл реально сохранён в media/');

// Превью. optimize() отдаёт готовый GD-ресурс в makeThumbnail(), чтобы не
// декодировать файл дважды — проверяем, что превью при этом реально создаётся.
ok(isset($res['thumb']) && $res['thumb'] !== $res['url'], 'PNG: превью сгенерировано (не подменено оригиналом)');
ok(isset($res['thumb']) && is_file(ROOT_DIR . $res['thumb']), 'PNG: файл превью лежит в media/thumbnails/');

// JPEG идёт по своей ветке optimize() (progressive, quality) — тоже с ресурсом.
$jpg = ROOT_DIR . '/real.jpg';
$img = imagecreatetruecolor(8, 6); imagejpeg($img, $jpg);
$resJ = $mm->upload(['error' => 0, 'size' => filesize($jpg), 'name' => 'photo.jpg', 'tmp_name' => $jpg]);
ok(isset($resJ['thumb']) && is_file(ROOT_DIR . $resJ['thumb']), 'JPEG: превью сгенерировано');

// GIF — optimize() выходит на первой же строке и отдаёт null, поэтому
// makeThumbnail() обязан сам прочитать файл с диска. Страховка от того,
// что передача ресурса сломает превью для необрабатываемых форматов.
$gif = ROOT_DIR . '/real.gif';
$img = imagecreatetruecolor(8, 6); imagegif($img, $gif);
$resG = $mm->upload(['error' => 0, 'size' => filesize($gif), 'name' => 'anim.gif', 'tmp_name' => $gif]);
ok(isset($resG['thumb']) && is_file(ROOT_DIR . $resG['thumb']), 'GIF (optimize пропускает): превью всё равно создано');

// ── SVG и ICO: подсказки настроек обещали их для логотипа и favicon,
//    а загрузчик отклонял. Разрешены с 2026-07-20, SVG — только после чистки.
$svgPath = ROOT_DIR . '/logo.svg';
file_put_contents($svgPath, <<<'SVG'
<?xml version="1.0"?>
<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="64" height="64">
  <script>alert(document.cookie)</script>
  <rect width="64" height="64" fill="#4F6EF7" onload="alert(1)"/>
  <a xlink:href="javascript:alert(2)"><circle cx="32" cy="32" r="20" fill="#fff"/></a>
  <foreignObject><body xmlns="http://www.w3.org/1999/xhtml">html внутри svg</body></foreignObject>
</svg>
SVG);
$resS  = $mm->upload(['error' => 0, 'size' => filesize($svgPath), 'name' => 'logo.svg', 'tmp_name' => $svgPath]);
$saved = isset($resS['url']) ? (string)@file_get_contents(ROOT_DIR . $resS['url']) : '';
ok(isset($resS['url']) && !isset($resS['error']), 'SVG загружается (логотип/favicon)');
ok($saved !== '' && !str_contains($saved, '<script'), 'SVG: тег script вырезан');
ok($saved !== '' && !str_contains(strtolower($saved), 'onload'), 'SVG: обработчик onload вырезан');
ok($saved !== '' && !str_contains(strtolower($saved), 'javascript:'), 'SVG: ссылка javascript: вырезана');
ok($saved !== '' && !str_contains(strtolower($saved), 'foreignobject'), 'SVG: foreignObject вырезан');
ok(str_contains($saved, '<rect') && str_contains($saved, '#4F6EF7'), 'SVG: сама графика сохранена');
ok(isset($resS['thumb']) && $resS['thumb'] === $resS['url'], 'SVG: превью не генерируется (GD его не читает)');

// Не-XML под видом svg: DOM не разберёт → файл не должен остаться в медиатеке
$badSvg = ROOT_DIR . '/broken.svg';
file_put_contents($badSvg, '<svg><rect'); // оборванная разметка
$resBad = $mm->upload(['error' => 0, 'size' => filesize($badSvg), 'name' => 'broken.svg', 'tmp_name' => $badSvg]);
ok(isset($resBad['error']), 'битый SVG отклонён');

// ICO: содержимое не исполняется, чистка не нужна, превью нет
$icoPath = ROOT_DIR . '/favicon.ico';
file_put_contents($icoPath, "\x00\x00\x01\x00\x01\x00\x10\x10\x00\x00\x01\x00\x20\x00" . str_repeat("\x00", 64));
$resI = $mm->upload(['error' => 0, 'size' => filesize($icoPath), 'name' => 'favicon.ico', 'tmp_name' => $icoPath]);
ok(isset($resI['url']) && !isset($resI['error']), 'ICO загружается (favicon)');

// finfo не знает формат ICO и отдаёт для него application/octet-stream —
// то есть «просто байты». Без проверки сигнатуры под видом иконки прошёл бы
// любой неопознанный бинарник, поэтому заголовок ICONDIR проверяется отдельно.
$junkIco = ROOT_DIR . '/junk.ico';
file_put_contents($junkIco, random_bytes(200));
ok(isset($mm->upload(['error' => 0, 'size' => 200, 'name' => 'junk.ico', 'tmp_name' => $junkIco])['error']),
   'произвольный бинарник под именем .ico отклоняется');
file_put_contents($junkIco, "\x00\x00\x01\x00\x00\x00" . str_repeat("\x00", 64));   // 0 изображений
ok(isset($mm->upload(['error' => 0, 'size' => 70, 'name' => 'empty.ico', 'tmp_name' => $junkIco])['error']),
   'ICO без единого изображения отклоняется');
file_put_contents($junkIco, "\x00\x00\x02\x00\x01\x00\x10\x10\x00\x00\x01\x00\x20\x00" . str_repeat("\x00", 64));
ok(!isset($mm->upload(['error' => 0, 'size' => 78, 'name' => 'cursor.ico', 'tmp_name' => $junkIco])['error']),
   'курсор (тип 2) — валидный ICO, принимается');

// Опасные форматы по-прежнему закрыты
ok(str_contains($mm->upload(['error' => 0, 'size' => 10, 'name' => 'shell.php', 'tmp_name' => '/x'])['error'] ?? '', 'Недопустимый тип'), 'php по-прежнему отклоняется');
ok(str_contains($mm->upload(['error' => 0, 'size' => 10, 'name' => 'page.html', 'tmp_name' => '/x'])['error'] ?? '', 'Недопустимый тип'), 'html по-прежнему отклоняется');

// Файлы появились в списке медиатеки
$names = array_column($mm->all(), 'name');
ok((bool)preg_grep('~\.svg$~', $names), 'SVG виден в медиатеке');
ok((bool)preg_grep('~\.ico$~', $names), 'ICO виден в медиатеке');

// ── Медиатека видит файлы на ЛЮБОЙ глубине ──
// Раньше стояли два жёстких шаблона (корень и ровно media/ГОД/МЕСЯЦ/файл),
// поэтому демо-контент в media/demo/ и всё, залитое по FTP в свою папку,
// в медиатеке не показывалось: ни выбрать в модалке, ни удалить.
@mkdir(ROOT_DIR . '/media/demo', 0755, true);
@mkdir(ROOT_DIR . '/media/2020/01', 0755, true);
@mkdir(ROOT_DIR . '/media/arhiv/staryy-sayt/kartinki', 0755, true);
file_put_contents(ROOT_DIR . '/media/demo/cover.jpg', 'x');
file_put_contents(ROOT_DIR . '/media/2020/01/old.jpg', 'x');
file_put_contents(ROOT_DIR . '/media/arhiv/staryy-sayt/kartinki/deep.png', 'x');
file_put_contents(ROOT_DIR . '/media/thumbnails/demo_cover.jpg', 'x');   // превью — не контент

$urls = array_column($mm->all(), 'url');
ok(in_array('/media/demo/cover.jpg', $urls, true), 'виден файл в подпапке второго уровня (media/demo/)');
ok(in_array('/media/2020/01/old.jpg', $urls, true), 'виден файл в структуре год/месяц');
ok(in_array('/media/arhiv/staryy-sayt/kartinki/deep.png', $urls, true), 'виден файл на четвёртом уровне вложенности');
eq([], array_values(preg_grep('~/media/thumbnails/~', $urls)), 'миниатюры в список медиатеки НЕ попадают');

file_put_contents(ROOT_DIR . '/media/demo/probe.php.jpg', 'fixture');
file_put_contents(ROOT_DIR . '/media/demo/.hidden.jpg', 'fixture');
$urls = array_column($mm->all(), 'url');
ok(!in_array('/media/demo/probe.php.jpg', $urls, true), 'исполняемый путь с двойным расширением исключён из медиатеки');
ok(!in_array('/media/demo/.hidden.jpg', $urls, true), 'скрытый файл исключён из медиатеки');

// Раз файл виден — он должен и удаляться, иначе список врёт пользователю
ok($mm->delete('/media/demo/cover.jpg'), 'файл из подпапки удаляется');
ok(!$mm->delete('/media/thumbnails/demo_cover.jpg'), 'миниатюру напрямую удалить нельзя');
ok(!$mm->delete('/media/../../config.php'), 'выход за пределы /media/ отклоняется');

// ────────────────────────────────────────────────────────────
section('Post::coverSrc — метка ?v для сброса кэша обложек');

// Обложки в /media/ отдаются с 30-дневным кэшем: заменённая картинка (то же
// имя, новое содержимое) месяц показывалась бы из кэша браузера. coverSrc()
// дописывает ?v=<mtime> к <img> в темах. КЛЮЧЕВОЕ: сырой $post->cover при этом
// НЕ меняется — из него берётся og:image/JSON-LD, и метка там нежелательна.
@mkdir(ROOT_DIR . '/media/2026/07', 0755, true);
file_put_contents(ROOT_DIR . '/media/2026/07/cover.jpg', 'x');
$mt = filemtime(ROOT_DIR . '/media/2026/07/cover.jpg');

$coverPost = new Post(['cover' => '/media/2026/07/cover.jpg'], 'body', ROOT_DIR . '/content/posts/x.md');
eq('/media/2026/07/cover.jpg?v=' . $mt, $coverPost->coverSrc(), 'coverSrc: локальному файлу дописана ?v=<mtime>');
eq('/media/2026/07/cover.jpg', $coverPost->cover, 'сырой cover НЕ тронут (для og:image/JSON-LD)');

$mkCover = fn(string $c) => (new Post(['cover' => $c], 'b', ROOT_DIR . '/content/posts/x.md'))->coverSrc();
eq('/media/2026/07/net.jpg', $mkCover('/media/2026/07/net.jpg'), 'несуществующий файл → без метки (не битый ?v=false)');
eq('https://cdn.example/pic.jpg', $mkCover('https://cdn.example/pic.jpg'), 'внешний URL → без метки');
eq('', $mkCover(''), 'пустой cover → пусто');
eq('/assets/logo.png', $mkCover('/assets/logo.png'), 'путь вне /media/ → без метки');
eq('/media/2026/07/cover.jpg?v=' . $mt, $mkCover('/media/2026/07/cover.jpg?x=1'), 'существующая query отбрасывается, ставится своя ?v');

// SeoManager должен взять ЧИСТЫЙ cover в og:image — без ?v
$seo = new SeoManager(['site_url' => 'https://s.ru']);
$seoHtml = $seo->head($coverPost);
ok(str_contains($seoHtml, 'og:image" content="https://s.ru/media/2026/07/cover.jpg"'), 'og:image без метки ?v (чистый URL для соцсетей)');
ok(!preg_match('~og:image[^>]*\?v=~', $seoHtml), 'в og:image нет ?v ни при каких условиях');

// ────────────────────────────────────────────────────────────
section('PostController — сохранение статуса, slug, отложенное');

$pc = new PostController($cms, new Security($cfg), $cfg);
$admin = ['username' => 'admin', 'role' => 'admin'];
$statusOf = function (array $res) use ($cms): ?string {
    if (!isset($res['filename'])) return $res['error'] ?? null;
    $raw = @file_get_contents($cms->postsDir() . $res['filename']);
    return $raw === false ? null : (string)(FrontmatterParser::parse($raw)['meta']['status'] ?? '');
};

eq('draft', $statusOf($pc->save(['type' => 'post', 'title' => 'Черновик тест', 'status' => 'draft', 'content' => 'x'], $admin)), 'draft сохраняется');
eq('sticky', $statusOf($pc->save(['type' => 'post', 'title' => 'Закреп тест', 'status' => 'sticky', 'content' => 'x'], $admin)), 'sticky НЕ теряется (регресс)');
eq('published', $statusOf($pc->save(['type' => 'post', 'title' => 'Опубл тест', 'status' => 'published', 'content' => 'x'], $admin)), 'published сохраняется');
eq('unlisted', $statusOf($pc->save(['type' => 'post', 'title' => 'Вне списков тест', 'status' => 'unlisted', 'content' => 'x'], $admin)), 'unlisted сохраняется');
eq('scheduled', $statusOf($pc->save(['type' => 'post', 'title' => 'Будущее тест', 'status' => 'scheduled', 'scheduled_date' => '2099-01-01T00:00', 'content' => 'x'], $admin)), 'отложенный (будущее) → scheduled');
eq('published', $statusOf($pc->save(['type' => 'post', 'title' => 'Прошлое тест', 'status' => 'scheduled', 'scheduled_date' => '2020-01-01T00:00', 'content' => 'x'], $admin)), 'отложенный (прошлое) → авто-published');
eq('draft', $statusOf($pc->save(['type' => 'post', 'title' => 'Мусор', 'status' => 'invalid-status', 'content' => 'x'], $admin)), 'неизвестный статус → draft (не published)');

$rslug = $pc->save(['type' => 'post', 'title' => 'Мой Новый Пост', 'status' => 'draft', 'content' => 'x'], $admin);
$slugMeta = (string)(FrontmatterParser::parse((string)file_get_contents($cms->postsDir() . $rslug['filename']))['meta']['slug'] ?? '');
eq('moy-novyy-post', $slugMeta, 'slug транслитерируется из заголовка');

ok(isset($pc->save(['type' => 'post', 'title' => '', 'content' => 'x'], $admin)['error']), 'пустой заголовок → ошибка');

// ── Права: author работает только со своими постами ──
// Проверка на уровне контроллера (открытие редактора). Запрет на ЗАПИСЬ чужого
// поста живёт в маршруте admin/index.php (requireOwnPost) и проверяется
// по HTTP в smoke.sh — здесь до него не достать.
$author  = ['username' => 'petya', 'role' => 'author'];
$foreign = $pc->save(['type' => 'post', 'title' => 'Пост админа', 'status' => 'draft', 'content' => 'x'], $admin);
$mine    = $pc->save(['type' => 'post', 'title' => 'Пост автора', 'status' => 'draft', 'content' => 'x'], $author);

ok(!empty($pc->editorData($foreign['filename'], $author, 'post')['denied']), 'editorData: чужой пост автору → denied');
ok(empty($pc->editorData($mine['filename'], $author, 'post')['denied']), 'editorData: свой пост автору открывается');
ok(empty($pc->editorData($foreign['filename'], $admin, 'post')['denied']), 'editorData: админу доступен любой пост');

$mineMeta = FrontmatterParser::parse((string)file_get_contents($cms->postsDir() . $mine['filename']))['meta'];
eq('petya', (string)($mineMeta['author'] ?? ''), 'author пишет под своим именем');
ok(!empty($mineMeta['safe_html']), 'посту не-админа принудительно ставится safe_html');

// ────────────────────────────────────────────────────────────
section('DataFile — атомарная запись и update()');

$dfBase = ROOT_DIR . '/cache/dftest';
$dfPath = $dfBase . '.php';

// Права целевого файла не должны сбрасываться на umask при каждой записи:
// админ мог выставить 600 на config.php, и сохранение настроек не имеет
// права открыть файл всему серверу.
DataFile::write($dfPath, ['a' => 1]);
chmod($dfPath, 0600);
DataFile::write($dfPath, ['a' => 2]);
clearstatcache();
eq('600', substr(sprintf('%o', fileperms($dfPath)), -3), 'права файла сохраняются при перезаписи');

// Нечитаемые данные (ресурс не сериализуется в JSON) не должны обнулять файл:
// раньше file_put_contents записал бы пустоту поверх рабочего config.php.
$fh = fopen('php://memory', 'r');
ok(DataFile::write($dfPath, ['bad' => $fh]) === false, 'несериализуемые данные → write возвращает false');
fclose($fh);
eq(2, DataFile::read($dfPath)['a'] ?? null, 'при неудачной записи прежнее содержимое цело');
eq([], glob(ROOT_DIR . '/cache/*.tmp') ?: [], 'временные файлы не остаются на диске');

// update(): цикл «прочитал → изменил → записал» под блокировкой
DataFile::update($dfBase, fn(array $d) => ['n' => 0]);
for ($i = 0; $i < 25; $i++) {
    DataFile::update($dfBase, function (array $d) { $d['n'] = ($d['n'] ?? 0) + 1; return $d; });
}
[$dfRes] = DataFile::readWithLegacy($dfBase);
eq(25, $dfRes['n'] ?? -1, 'update(): 25 последовательных изменений не теряются');
ok(DataFile::update($dfBase, fn(array $d) => 'не массив') === false, 'update(): мутатор вернул не массив → записи нет');
eq(25, DataFile::readWithLegacy($dfBase)[0]['n'] ?? -1, 'после отказа мутатора данные не изменились');
$brokenPath = $dfBase . '-broken';
file_put_contents($brokenPath . '.php', '{');
ok(!DataFile::update($brokenPath, fn(array $d) => ['new' => true]), 'повреждённые данные нельзя перезаписать через update');
eq('{', file_get_contents($brokenPath . '.php'), 'повреждённый оригинал сохранён');

// Security использует update() — счётчик попыток должен расти монотонно
$secCfg = new Security([]);
for ($i = 0; $i < 3; $i++) $secCfg->registerFailure('10.1.1.1', 'bob');
ok(!$secCfg->isBlocked('10.1.1.1'), '3 попытки — блокировки ещё нет');
for ($i = 0; $i < 7; $i++) $secCfg->registerFailure('10.1.1.1', 'bob');
ok($secCfg->isBlocked('10.1.1.1'), '10 попыток — IP заблокирован (счётчик не терялся)');
$secCfg->clearFailures('10.1.1.1');
ok(!$secCfg->isBlocked('10.1.1.1'), 'clearFailures снимает блокировку');

// ── Задержка по аккаунту (защита от перебора с разных адресов) ──
// Все попытки ниже идут с РАЗНЫХ IP: лимит по адресу их не видит,
// именно этот сценарий (ботнет, IPv6-подсеть) и закрывает задержка.
$secDelay = new Security([]);
eq(0, $secDelay->loginDelay('victim'), 'до попыток задержки нет');
for ($i = 1; $i <= 5; $i++) $secDelay->registerFailure("172.16.0.$i", 'victim');
eq(0, $secDelay->loginDelay('victim'), '5 попыток — ещё без задержки (человек ошибается)');
$secDelay->registerFailure('172.16.0.6', 'victim');
eq(1, $secDelay->loginDelay('victim'), '6-я попытка → задержка 1 с');
$secDelay->registerFailure('172.16.0.7', 'victim');
eq(2, $secDelay->loginDelay('victim'), '7-я → 2 с (растёт)');
for ($i = 8; $i <= 15; $i++) $secDelay->registerFailure("172.16.0.$i", 'victim');
eq(3, $secDelay->loginDelay('victim'), 'задержка упирается в потолок 3 с (не превращается в отказ)');

ok(!$secDelay->isBlocked('172.16.0.9'), 'аккаунт НЕ блокируется: иначе атакующий запер бы владельца');
eq(0, $secDelay->loginDelay('drugoy'), 'счётчик привязан к логину, соседние не страдают');

// Несуществующий логин копит задержку так же — иначе время ответа
// подсказывало бы, какие имена заведены в системе
for ($i = 1; $i <= 8; $i++) $secDelay->registerFailure("172.17.0.$i", 'takogo-net');
eq(3, $secDelay->loginDelay('takogo-net'), 'несуществующий логин ведёт себя одинаково с существующим');

$secDelay->clearFailures('172.16.0.1', 'victim');
eq(0, $secDelay->loginDelay('victim'), 'успешный вход обнуляет задержку');
eq(0, $secDelay->loginDelay(''), 'пустой логин — без задержки и без записи');

// ── Смена пароля помечается временем (SEC-7) ──
// Отметку читает Security::startSession(): сессии, открытые ДО смены,
// завершаются. Сценарий — «сессию увели, владелец сменил пароль».
$pwUser = UserManager::withNewPassword(['username' => 'pw', 'role' => 'author'], 'НовыйПароль123');
ok(($pwUser['password_changed_at'] ?? 0) > 0, 'withNewPassword проставляет отметку времени');
ok(password_verify('НовыйПароль123', $pwUser['password']), 'пароль при этом действительно записан');
ok(!isset($pwUser['password_changed_at']) || $pwUser['password_changed_at'] <= time(), 'отметка не из будущего');

// ── Секретный ключ (SEC-6) ──
ok(Security::secretKeyOk() === is_file(ROOT_DIR . '/system/secret.key'), 'secretKeyOk отражает наличие файла ключа');
$sk1 = Security::appSecret();
ok(strlen($sk1) === 64, 'appSecret вернул 64-символьный ключ');
eq($sk1, Security::appSecret(), 'ключ стабилен между вызовами (иначе ломаются все подписи)');
ok(Security::secretKeyOk(), 'после первого вызова ключ сохранён на диск');
eq('600', substr(sprintf('%o', fileperms(ROOT_DIR . '/system/secret.key')), -3), 'ключ закрыт правами 600');

// ────────────────────────────────────────────────────────────
section('Security — CSRF');

$_SESSION = [];
$sec = new Security($cfg);
$tok = $sec->csrfToken();
ok(strlen($tok) >= 32, 'токен достаточной длины');
eq($tok, $sec->csrfToken(), 'повторный вызов — тот же токен в рамках сессии');
ok($sec->verifyCsrf($tok) === true, 'verifyCsrf: верный токен');
ok($sec->verifyCsrf('поддельный') === false, 'verifyCsrf: неверный токен');
ok($sec->verifyCsrf(null) === false, 'verifyCsrf: null');

// ── Сессии: из админки выбрасывало раньше своего таймаута ──
// PHP чистит файлы сессий по session.gc_maxlifetime (по умолчанию 1440 с),
// а не по SESSION_TIMEOUT, и держит их в общем temp, где чужой сборщик мусора
// на shared-хостинге удаляет их своими сроками. startSession() поднимает срок
// и уводит сессии в свой каталог; Router обязан идти той же дорогой.
// startSession() трогает save_path и заголовки, поэтому проверяем её в отдельном
// процессе: в самом раннере вывод уже начался и PHP менять путь не даст.
$code = 'define("ROOT_DIR", ' . var_export(ROOT_DIR, true) . ');'
      . 'foreach (["Security","DataFile"] as $c) require ' . var_export($REAL . '/system/', true) . ' . $c . ".php";'
      . '(new Security([]))->startSession();'
      . 'echo json_encode(["path" => session_save_path(), "gc" => (int)ini_get("session.gc_maxlifetime")]);';
$out  = (string)@shell_exec(PHP_BINARY . ' -r ' . escapeshellarg($code) . ' 2>/dev/null');
$info = json_decode($out, true) ?: [];

$sessDir = ROOT_DIR . '/system/sessions';
ok(is_dir($sessDir), 'startSession: каталог /system/sessions создаётся');
ok(is_file($sessDir . '/.htaccess'), 'каталог сессий закрыт от HTTP (.htaccess)');
eq('0700', substr(sprintf('%o', fileperms($sessDir)), -4), 'права каталога сессий — 0700');
eq($sessDir, (string)($info['path'] ?? ''), 'сессии живут в своём каталоге, а не в общем temp');
eq(3600, (int)($info['gc'] ?? 0), 'gc_maxlifetime поднят до SESSION_TIMEOUT (1 ч), а не 1440 с');

// Смена User-Agent НЕ должна разлогинивать: эмуляция устройства в DevTools и
// обновление браузера меняют строку UA, а раньше это считалось угоном сессии.
$code2 = 'define("ROOT_DIR", ' . var_export(ROOT_DIR, true) . ');'
       . 'foreach (["Security","DataFile"] as $c) require ' . var_export($REAL . '/system/', true) . ' . $c . ".php";'
       . '$_SERVER["HTTP_USER_AGENT"] = "Mozilla/5.0 (Macintosh) Chrome/140";'
       . '$s = new Security([]); $s->startSession();'
       . '$s->loginUser(["username" => "u", "role" => "admin"]);'
       . '$_SERVER["HTTP_USER_AGENT"] = "Mozilla/5.0 (iPhone) Mobile/15E148";' // DevTools-эмуляция
       . '$s2 = new Security([]); $s2->startSession();'
       . 'echo json_encode(["user" => $s2->currentUser()["username"] ?? null, "ua_hash" => isset($_SESSION["ua_hash"])]);';
$out2  = (string)@shell_exec(PHP_BINARY . ' -r ' . escapeshellarg($code2) . ' 2>/dev/null');
$info2 = json_decode($out2, true) ?: [];
eq('u', $info2['user'] ?? null, 'смена User-Agent (DevTools-эмуляция) не выбрасывает из сессии');
ok(($info2['ua_hash'] ?? true) === false, 'ua_hash в сессию больше не пишется');

// ────────────────────────────────────────────────────────────
section('RedirectManager — цепочки 301');

$rm = new RedirectManager();
$rm->add('/staryy-url/', '/novyy-url/');
eq('/novyy-url/', $rm->find('/staryy-url/'), 'редирект: старый → новый');
ok($rm->find('/net-takogo/') === null, 'неизвестный путь → null');
$rm->add('/a/', '/b/');
$rm->add('/b/', '/c/'); // при добавлении /b/→/c/ старая цель /a/→/b/ должна расплестись в /a/→/c/
eq('/c/', $rm->find('/a/'), 'цепочка расплетена: /a/ ведёт сразу на /c/');
ok($rm->find('/b/') !== '/b/', 'нет само-редиректа');
$many = [];
for ($i = 0; $i < 600; $i++) $many["/old-branch/article-$i/"] = "/new-branch/article-$i/";
ok($rm->addMany($many), 'a large branch can be redirected in one operation');
eq('/new-branch/article-0/', $rm->find('/old-branch/article-0/'), 'first link survives a batch larger than the previous limit');
eq('/c/', $rm->find('/a/'), 'moving a large branch preserves earlier redirects');


// ────────────────────────────────────────────────────────────
section('SearchManager — поиск и ранжирование');

writePost('srch', ['title' => 'Уникальный Заголовок', 'status' => 'published', 'tags' => ['findme'], 'date' => '2026-02-01']);
$search = new SearchManager(new ContentManager($cfg));
eq('Уникальный Заголовок', $search->search('уникальный')[0]->title ?? null, 'находит по слову из заголовка');
ok(count($search->search('findme')) >= 1, 'находит по тегу');
eq([], $search->search('несуществующееслово'), 'нет совпадений → пусто');

// ────────────────────────────────────────────────────────────
section('CacheManager — подпись и инвалидация');

$cache = new CacheManager(['cache_enabled' => true]);
ok($cache->isEnabled(), 'isEnabled() при включённом кэше');
$cache->set('k1', 'sig-a', ['v' => 42]);
eq(['v' => 42], $cache->get('k1', 'sig-a'), 'get() с верной подписью');
eq(null, $cache->get('k1', 'sig-b'), 'get() с чужой подписью → null (инвалидация)');
ok(!(new CacheManager(['cache_enabled' => false]))->isEnabled(), 'isEnabled() false при выключенном кэше');

$cachePost = ROOT_DIR . '/content/posts/p1-cache.md';
writePost('p1-cache', ['title' => 'Cache A', 'status' => 'published'], 'Body A');
$oldTime = filemtime($cachePost);
$oldSignature = (new ContentManager($cfg, $cache))->contentSignature();
(new ContentManager($cfg, $cache))->posts();
file_put_contents($cachePost, str_replace(['Cache A', 'Body A'], ['Cache B', 'Body B'], file_get_contents($cachePost)));
touch($cachePost, $oldTime);
clearstatcache();
$newCms = new ContentManager($cfg, $cache);
ok($oldSignature !== $newCms->contentSignature(), 'правка того же размера и mtime меняет подпись');
eq('Cache B', $newCms->postBySlug(Post::DEFAULT_CATEGORY, 'p1-cache')?->title, 'индекс обновляется после внешней правки');
// Прогретая карта должна оставаться корректной и после изменений старых файлов.
if (PHP_OS_FAMILY !== 'Windows') {
    sleep(3);
    $warmCms = new ContentManager($cfg, $cache);
    $warmSignature = $warmCms->contentSignature();
    $savedIndex = $cache->get('posts-index', 'file-digests-v1');
    eq(hash_file('sha256', $cachePost), $savedIndex[$cachePost]['hash'] ?? null, 'стабильный файл входит в карту с точным SHA-256');
    eq($warmSignature, (new ContentManager($cfg, $cache))->contentSignature(), 'прогретая карта сохраняет подпись');
    $warmCms->posts();
    eq($warmCms->structureVersion(), $warmCms->structureVersionForView(), 'версия дерева совпадает с полной проверкой файлов');
    file_put_contents($cachePost, str_replace(['Cache B', 'Body B'], ['Cache C', 'Body C'], file_get_contents($cachePost)));
    touch($cachePost, $oldTime);
    $externalCms = new ContentManager($cfg, $cache);
    ok($warmSignature !== $externalCms->contentSignature(), 'внешняя правка старого файла меняет подпись');
    eq('Cache C', $externalCms->postBySlug(Post::DEFAULT_CATEGORY, 'p1-cache')?->title, 'внешняя правка старого файла обновляет метаданные');
    $recentIndex = $cache->get('posts-index', 'file-digests-v1');
    ok(!isset($recentIndex[$cachePost]), 'недавно изменённый файл исключён из карты');
    file_put_contents($cachePost, str_replace(['Cache C', 'Body C'], ['Cache D', 'Body D'], file_get_contents($cachePost)));
    touch($cachePost, $oldTime);
    eq('Cache D', (new ContentManager($cfg, $cache))->postBySlug(Post::DEFAULT_CATEGORY, 'p1-cache')?->title, 'повторная правка недавно изменённого файла видна');
}
unlink($cachePost);
$beforeCategory = (new ContentManager($cfg, $cache))->contentSignature();
(new CategoryManager())->save('p1-cache-category', 'Cache category', '');
ok($beforeCategory !== (new ContentManager($cfg, $cache))->contentSignature(), 'изменение названия рубрики меняет подпись');
(new CategoryManager())->delete('p1-cache-category');
$cache->setPage('/old/', 'test', 200, 'old page');
$cache->setPage('/fresh/', 'test', 200, 'fresh page');
touch(ROOT_DIR . '/cache/pages/' . md5('/old/') . '.php', time() - 8 * 86400);
clearstatcache();
eq(1, $cache->pruneStalePages(), 'старые HTML-копии удаляются');
eq(null, $cache->getPage('/old/', 'test'), 'устаревшая запись исчезла');
eq('fresh page', $cache->getPage('/fresh/', 'test')['html'] ?? null, 'актуальная запись осталась');
file_put_contents(ROOT_DIR . '/cache/k1.php', '<?php return [');
try {
    eq(null, $cache->get('k1', 'sig-a'), 'повреждённый кеш считается промахом');
} catch (Throwable $e) {
    ok(false, 'повреждённый кеш приводит к исключению');
}


// ────────────────────────────────────────────────────────────
section('Migrator — обновление данных между версиями');

// Код обновляют заменой файлов, данные остаются от старой версии. Проверяем
// сценарий 1.0.0 → 1.1.0: RSS и соцсети уехали в плагины, и без миграции лента
// и иконки молча исчезли бы с сайта.
if (!defined('DEENO_VERSION')) define('DEENO_VERSION', '1.1.0');
@mkdir(ROOT_DIR . '/plugins/rss', 0755, true);
@mkdir(ROOT_DIR . '/plugins/social-links', 0755, true);

$writeCfg = function (array $cfg): void {
    DataFile::writeMigrating(ROOT_DIR . '/config', $cfg);
};
$readCfg = function (): array {
    [$c] = DataFile::readWithLegacy(ROOT_DIR . '/config');
    return is_array($c) ? $c : [];
};

// Установка с 1.0: current_build нет, RSS был включён, соцсети заполнены
$writeCfg(['site_title' => 'Old', 'rss_enabled' => true, 'plugins' => [],
           'social' => ['telegram' => 'https://t.me/x', 'vk' => '']]);
$done = Migrator::run($readCfg());
$after = $readCfg();
eq(['1.1.0'], $done, 'выполнен шаг 1.1.0');
ok(in_array('rss', (array)$after['plugins'], true), 'RSS-плагин включён — лента не пропала');
ok(in_array('social-links', (array)$after['plugins'], true), 'плагин соцсетей включён — иконки не пропали');
eq(DEENO_VERSION, $after['current_build'] ?? '', 'current_build проставлен');
ok(is_file(ROOT_DIR . '/backups/.htaccess'), 'миграция вернула защитный .htaccess');

// Повторный запуск ничего не делает: шаги обязаны быть идемпотентными
$secondRun = Migrator::run($readCfg());
eq([], $secondRun, 'повторный запуск: обновлять нечего');
eq(2, count((array)$readCfg()['plugins']), 'плагины не продублировались');

// RSS был выключен вручную — уважаем выбор, плагин не навязываем
$writeCfg(['rss_enabled' => false, 'plugins' => [], 'social' => []]);
Migrator::run($readCfg());
$off = $readCfg();
ok(!in_array('rss', (array)$off['plugins'], true), 'выключенный RSS не включается обратно');
ok(!in_array('social-links', (array)$off['plugins'], true), 'без заполненных соцсетей плагин не включается');

// Свежая установка (current_build уже актуален) — миграции не гоняются
$writeCfg(['current_build' => DEENO_VERSION, 'plugins' => [], 'rss_enabled' => true]);
eq([], Migrator::run($readCfg()), 'на новой установке шагов нет');
ok(!in_array('rss', (array)$readCfg()['plugins'], true), 'новая установка не трогается миграцией');

// ────────────────────────────────────────────────────────────
section('BackupManager — ZIP-бэкап');

// Хранилище вынесено за пределы сайта (2026-07-30): по умолчанию класс уходит
// в домашний каталог аккаунта. В тестах это создало бы мусор в реальном $HOME,
// поэтому HOME на время подменяем несуществующим путём, а каталог задаём явно.
$homeBefore = getenv('HOME');
putenv('HOME=/nonexistent-deeno-test');
$extBackups = sys_get_temp_dir() . '/deeno_bk_' . bin2hex(random_bytes(4));
register_shutdown_function(function () use ($extBackups, $homeBefore) {
    if (is_dir($extBackups)) {
        rrmdir($extBackups);
    }
    if ($homeBefore !== false) putenv('HOME=' . $homeBefore);
});

if (class_exists('ZipArchive')) {
    $bk = new BackupManager(['backups_dir' => $extBackups]);
    $res = $bk->create();
    ok(!isset($res['error']), 'create() без ошибки');
    ok(count($bk->all()) >= 1, 'all(): созданный бэкап в списке');

    // Архив с users/ и config.php не должен лежать в веб-корне
    ok($bk->isOutsideWebRoot(), 'хранилище вынесено за пределы сайта');
    ok(!str_starts_with($bk->dir(), ROOT_DIR . '/'), 'каталог архивов вне docroot');
    ok(is_file(rtrim($bk->dir(), '/') . '/.htaccess'), 'рядом с архивами положен deny-.htaccess');
    ok(is_file(rtrim($extBackups, '/') . '/' . ($res['file'] ?? 'нет')), 'файл создан именно в заданном каталоге');
    ok(!is_file(ROOT_DIR . '/backups/' . ($res['file'] ?? 'нет')), 'в старом каталоге сайта архива нет');

    // Регресс (2026-07-30): имя бэкапа было предсказуемым — backup-ДАТА-ВРЕМЯ.zip.
    // На хостингах, где статику отдаёт nginx мимо Apache, .htaccess в /backups/
    // не применяется, и архив с bcrypt-хешами скачивался перебором имени.
    // Случайный суффикс делает адрес неугадываемым.
    $name = (string)($res['file'] ?? '');
    ok((bool)preg_match('/^backup-\d{4}-\d{2}-\d{2}-\d{6}-[0-9a-f]{12}\.zip$/', $name),
        "имя бэкапа содержит случайный суффикс ($name)");

    $second = $bk->create();
    ok(($second['file'] ?? '') !== $name, 'два бэкапа подряд — разные имена');

    // Скачивание своих файлов не сломалось, чужое по-прежнему отвергается
    ok($bk->path($name) !== null, 'path(): новый файл со суффиксом скачивается');
    ok($bk->path('backup-2026-01-01-000000.zip') === null, 'path(): несуществующий файл → null');
    ok($bk->path('../config.php') === null, 'path(): выход за каталог отвергнут');

    // Регресс (2026-07-30): каталог создавался в конструкторе, поэтому пустая
    // папка появлялась в домашнем каталоге при КАЖДОМ заходе в админку (виджет
    // «Последний бэкап» тоже создаёт объект) — даже у тех, кто бэкапы не делает.
    $lazyDir = sys_get_temp_dir() . '/deeno_lazy_' . bin2hex(random_bytes(4));
    $lazy    = new BackupManager(['backups_dir' => $lazyDir]);
    eq(rtrim($lazyDir, '/') . '/', $lazy->dir(), 'каталог выбран из настройки');
    ok(!is_dir($lazyDir), 'создание объекта не создаёт каталог на диске');
    ok(count($lazy->all()) === 0, 'all() на несуществующем каталоге не падает');
    ok($lazy->path('backup-2020-01-01-000000.zip') === null, 'path() на несуществующем каталоге не падает');

    // Архивы, созданные до переезда, остаются видимыми и скачиваемыми
    @mkdir(ROOT_DIR . '/backups', 0755, true);
    ok(!$bk->hasLegacyArchives(), 'пока старых архивов в веб-корне нет');
    $old = 'backup-2020-01-02-030405.zip';
    file_put_contents(ROOT_DIR . '/backups/' . $old, 'legacy-zip');
    ok($bk->hasLegacyArchives(), 'наличие старого ZIP в веб-корне обнаруживается');
    $names = array_column((new BackupManager(['backups_dir' => $extBackups]))->all(), 'name');
    ok(in_array($old, $names, true), 'старый архив из /backups/ виден в списке');
    ok((new BackupManager(['backups_dir' => $extBackups]))->path($old) !== null,
        'старый архив скачивается после переезда хранилища');

    // Кандидат внутри сайта отвергается: иначе архив снова оказался бы в вебе.
    // Путь намеренно НЕ совпадает с фоллбэком (/backups/), иначе проверка была бы
    // бесполезной — она проходила бы и со снятой защитой. HOME подменён
    // несуществующим, маркера /public_html/ в пути песочницы нет, поэтому
    // единственный оставшийся вариант — фоллбэк внутрь сайта.
    $inside = new BackupManager(['backups_dir' => ROOT_DIR . '/content/sneaky-backups']);
    eq(ROOT_DIR . '/backups/', $inside->dir(), 'путь внутри сайта отвергнут → фоллбэк на /backups/');
    ok(!is_dir(ROOT_DIR . '/content/sneaky-backups'), 'отвергнутый каталог даже не создаётся');
    ok(!$inside->isOutsideWebRoot(), 'фоллбэк честно сообщает, что хранилище в вебе');
} else {
    echo "  (расширение zip не установлено — BackupManager пропущен)\n";
}

// ────────────────────────────────────────────────────────────
section('Защита папок с данными (.htaccess в дистрибутиве)');

// Регресс (2026-07-30): .htaccess этих папок не попадали в git из-за правил
// вида «/backups/*», и у всех, кто скачал deeno с GitHub, каталоги были
// открыты. Проверяем НЕ песочницу, а реальный репозиторий.
$repo = dirname(__DIR__);
foreach (['backups', 'users', 'cache', 'content', 'system/logs'] as $dir) {
    $file = $repo . '/' . $dir . '/.htaccess';
    $body = is_file($file) ? (string)file_get_contents($file) : '';
    ok($body !== '' && str_contains($body, 'Require all denied'),
        "$dir/.htaccess есть в дистрибутиве и запрещает доступ");
}
// Медиатеке доступ нужен (картинки), но исполнение PHP — нет
$mediaHt = (string)@file_get_contents($repo . '/media/.htaccess');
ok(str_contains($mediaHt, 'engine off') && str_contains($mediaHt, 'php'),
    'media/.htaccess запрещает исполнение PHP, но не отдачу файлов');
ok(!preg_match('/^\s*Require all denied/m', str_replace('FilesMatch', '', $mediaHt)) || str_contains($mediaHt, 'FilesMatch'),
    'media/.htaccess не блокирует картинки целиком');

// ────────────────────────────────────────────────────────────
section('ThemeManager — наследование шаблонов');

@mkdir(ROOT_DIR . '/themes/default', 0755, true);
@mkdir(ROOT_DIR . '/themes/custom', 0755, true);
file_put_contents(ROOT_DIR . '/themes/default/layout.php', "<?php\n");
file_put_contents(ROOT_DIR . '/themes/default/post.php', "<?php\n");
file_put_contents(ROOT_DIR . '/themes/custom/theme.json', '{"name":"custom"}');
file_put_contents(ROOT_DIR . '/themes/custom/layout.php', "<?php\n");
$tm = new ThemeManager(['theme' => 'custom']);
ok(str_ends_with((string)$tm->resolve('layout'), 'custom/layout.php'), 'resolve: свой файл активной темы');
ok(str_ends_with((string)$tm->resolve('post'), 'default/post.php'), 'resolve: недостающий файл наследуется из default');
eq(null, $tm->resolve('nonexistent'), 'resolve: нет нигде → null');

// Имя шаблона приходит из поля «Шаблон» редактора, то есть его задаёт автор
// поста. Без проверки render() подключил бы посторонний .php вне темы —
// например /install.php. Приманка кладётся ровно туда, куда указывал бы
// './themes/custom/../../bait.php', поэтому тест краснеет, если проверку убрать.
// Приманка нужна под КАЖДЫЙ случай: без реального файла по целевому пути
// resolve() вернул бы null и без всякой защиты, и тест был бы зелёным впустую.
@mkdir(ROOT_DIR . '/themes/custom/sub', 0755, true);
file_put_contents(ROOT_DIR . '/bait.php', "<?php\n");                      // ../../bait
file_put_contents(ROOT_DIR . '/themes/bait.php', "<?php\n");               // ../bait
file_put_contents(ROOT_DIR . '/themes/custom/sub/tpl.php', "<?php\n");     // sub/tpl
file_put_contents(ROOT_DIR . '/themes/custom/.php', "<?php\n");            // пустое имя
eq(null, $tm->resolve('../../bait'), 'resolve: выход за пределы темы → null');
eq(null, $tm->resolve('../bait'), 'resolve: путь вверх → null');
eq(null, $tm->resolve('sub/tpl'), 'resolve: подкаталог запрещён');
eq(null, $tm->resolve(''), 'resolve: пустое имя → null');

// ────────────────────────────────────────────────────────────
section('Csp — политика безопасности публичной части');

// Отпечаток должен совпадать с тем, что считает браузер: sha256 от точного
// содержимого между тегами, base64. Эталон получен независимо (openssl).
// Кавычки вокруг отпечатка обязательны по грамматике CSP. Без них браузер
// не распознаёт токен, молча игнорирует и БЛОКИРУЕТ скрипт — на сайте это
// выглядит как «переключатель темы перестал работать», без ошибок в консоли.
// Поймано только проверкой в браузере, поэтому проверяется точным сравнением.
eq(["'sha256-gaaMFNHZyRta8zB2VHkWLMP4tMxJ+d8v3dTW7nw2r6M='"], Csp::scriptHashes('<script>var a=1;</script>'), 'отпечаток инлайн-скрипта: эталон + обязательные кавычки');
eq([], Csp::scriptHashes('<script src="/main.js"></script>'), 'внешний скрипт отпечатка не требует (его покрывает self)');
eq([], Csp::scriptHashes('<script type="application/ld+json">{"a":1}</script>'), 'JSON-LD пропускается — браузер его не исполняет');
eq(1, count(Csp::scriptHashes('<script>x</script><script>x</script>')), 'одинаковые скрипты дают один отпечаток');
eq(2, count(Csp::scriptHashes('<script>a</script><script>b</script>')), 'разные скрипты — разные отпечатки');

eq(['https://mc.yandex.ru'], Csp::allowedHosts(['external_scripts' => 'mc.yandex.ru']), 'домен без схемы → https');
eq(['https://www.googletagmanager.com'], Csp::allowedHosts(['external_scripts' => 'https://www.googletagmanager.com/gtag/js?id=X']), 'из полного адреса берётся только хост');
eq([], Csp::allowedHosts(['external_scripts' => '']), 'пустая настройка → пусто');
eq([], Csp::allowedHosts(['external_scripts' => "*\n' unsafe-inline'"]), 'подстановки и кавычки отбрасываются');
eq(['https://a.ru', 'https://b.ru'], Csp::allowedHosts(['external_scripts' => "a.ru\nb.ru\na.ru"]), 'дубли схлопываются, порядок сохраняется');

eq('https://deeno.tech', Csp::ownOrigin(['site_url' => 'https://Deeno.Tech/blog/']), 'ownOrigin: схема+хост, без пути, в нижнем регистре');
eq('', Csp::ownOrigin(['site_url' => 'не адрес']), 'ownOrigin: мусор → пусто');

$cspH = Csp::header(['site_url' => 'https://deeno.tech', 'external_scripts' => 'mc.yandex.ru'], '<script>x</script>');
ok(str_contains($cspH, "script-src 'self' https://deeno.tech 'sha256-"), 'script-src: свои + отпечаток в кавычках');
ok((bool)preg_match("~script-src[^;]*'sha256-[A-Za-z0-9+/]+={0,2}'~", $cspH), 'отпечаток в script-src имеет корректный синтаксис CSP');
ok(str_contains($cspH, 'https://mc.yandex.ru'), 'script-src: разрешённый домен счётчика');
// Именно директива script-src, а не весь хвост заголовка: в style-src
// 'unsafe-inline' присутствует законно и не должен путать проверку.
preg_match('~script-src([^;]*)~', $cspH, $mScript);
ok(!str_contains((string)($mScript[1] ?? ''), "'unsafe-inline'"), "script-src БЕЗ 'unsafe-inline' — главный смысл политики");
ok(str_contains($cspH, "style-src 'self' https://deeno.tech 'unsafe-inline'"), "style-src сохраняет 'unsafe-inline' (инлайн-стили тем)");
ok(str_contains($cspH, 'https://www.youtube-nocookie.com') && str_contains($cspH, 'https://player.vimeo.com'), 'frame-src: видео YouTube/Vimeo не сломано');
ok(str_contains($cspH, "object-src 'none'") && str_contains($cspH, "base-uri 'self'"), 'object-src и base-uri закрыты');

// ────────────────────────────────────────────────────────────
section('PluginManager — список и включённые');

@mkdir(ROOT_DIR . '/plugins/pa', 0755, true);
@mkdir(ROOT_DIR . '/plugins/pb', 0755, true);
file_put_contents(ROOT_DIR . '/plugins/pa/plugin.json', '{"name":"Плагин A"}');
file_put_contents(ROOT_DIR . '/plugins/pa/plugin.php', "<?php\n");
file_put_contents(ROOT_DIR . '/plugins/pb/plugin.json', '{"name":"Плагин B"}');
file_put_contents(ROOT_DIR . '/plugins/pb/plugin.php', "<?php\n");
$all = PluginManager::all();
ok(isset($all['pa']) && isset($all['pb']), 'all(): оба плагина в списке');
eq(['pa'], array_values(PluginManager::enabled(['plugins' => ['pa']])), 'enabled(): фильтр по config');

// ────────────────────────────────────────────────────────────
section('PluginManager — настройки плагина (плагины v2)');

// Плагин со схемой настроек. Манифест приходит из ZIP, поэтому среди годных
// полей намеренно лежит мусор: он должен молча отбрасываться, а не ломать
// страницу «Плагины».
@mkdir(ROOT_DIR . '/plugins/pc', 0755, true);
file_put_contents(ROOT_DIR . '/plugins/pc/plugin.php', "<?php\n");
file_put_contents(ROOT_DIR . '/plugins/pc/plugin.json', json_encode([
    'name'     => 'Плагин C',
    'settings' => [
        ['key' => 'title',  'label' => 'Заголовок', 'type' => 'text',     'default' => 'привет', 'hint' => 'подсказка'],
        ['key' => 'count',  'label' => 'Сколько',   'type' => 'number',   'default' => 3],
        ['key' => 'shown',  'label' => 'Показать',  'type' => 'checkbox', 'default' => true],
        ['key' => 'mode',   'label' => 'Режим',     'type' => 'select',   'default' => 'a', 'options' => ['a' => 'A', 'b' => 'B']],
        ['key' => 'bad',    'label' => 'Пароль',    'type' => 'password'],                 // неизвестный тип
        ['key' => '',       'label' => 'Без ключа', 'type' => 'text'],                     // пустой ключ
        ['key' => 'bad key', 'label' => 'Пробел',   'type' => 'text'],                     // недопустимый ключ
        ['key' => 'nosel',  'label' => 'Селект',    'type' => 'select'],                   // select без options
        'мусор',                                                                            // вообще не поле
    ],
], JSON_UNESCAPED_UNICODE));

$schema = PluginManager::schema('pc');
eq(4, count($schema), 'схема: негодные поля отброшены, годные остались');
eq('title,count,shown,mode', implode(',', array_column($schema, 'key')), 'схема: порядок полей сохранён');
eq('подсказка', $schema[0]['hint'], 'схема: hint читается из манифеста');
ok(PluginManager::hasSettings('pc'), 'hasSettings(): у pc настройки есть');
ok(!PluginManager::hasSettings('pa'), 'hasSettings(): у pa настроек нет');
eq([], PluginManager::schema('pa'), 'schema(): без настроек — пустой массив');

// Пока ничего не сохраняли — значения равны default из манифеста
eq('привет', PluginManager::setting('pc', 'title'), 'setting(): значение по умолчанию');
eq(3, PluginManager::setting('pc', 'count'), 'setting(): число по умолчанию');
ok(PluginManager::setting('pc', 'shown') === true, 'setting(): checkbox по умолчанию true');
eq(null, PluginManager::setting('pc', 'нет-такого'), 'setting(): неизвестный ключ → null');
eq('запас', PluginManager::setting('pc', 'нет-такого', 'запас'), 'setting(): fallback для неизвестного ключа');

// Сохранение: типы приводятся по схеме, чужие ключи в файл не попадают
ok(PluginManager::saveSettings('pc', [
    'title'   => '  Новый  ',      // строки тримятся
    'count'   => '42',             // number → int
    'shown'   => '',               // пусто → false
    'mode'    => 'b',
    'чужое'   => 'не должно попасть',
]), 'saveSettings(): сохранение прошло');
eq('Новый', PluginManager::setting('pc', 'title'), 'saveSettings(): строка обрезана по краям');
ok(PluginManager::setting('pc', 'count') === 42, 'saveSettings(): number приведён к int');
ok(PluginManager::setting('pc', 'shown') === false, 'saveSettings(): checkbox без значения → false');
eq('b', PluginManager::setting('pc', 'mode'), 'saveSettings(): select сохранён');

$stored = (array)(DataFile::readWithLegacy(ROOT_DIR . '/system/plugin-data')[0]['pc'] ?? []);
ok(!array_key_exists('чужое', $stored), 'saveSettings(): ключ вне схемы в файл не записан');
ok(is_file(ROOT_DIR . '/system/plugin-data.php'), 'значения лежат в guard-файле system/plugin-data.php');

// select со значением вне списка вариантов откатывается к default
PluginManager::saveSettings('pc', ['mode' => 'подделка', 'title' => 'x', 'count' => 1]);
eq('a', PluginManager::setting('pc', 'mode'), 'saveSettings(): чужой вариант select → default');

ok(!PluginManager::saveSettings('pa', ['x' => 1]), 'saveSettings(): у плагина без схемы сохранять нечего');

// Удаление плагина забывает его настройки, чужие не трогает
PluginManager::saveSettings('pc', ['title' => 'останется', 'count' => 7, 'mode' => 'a']);
PluginManager::forget('pc');
eq('привет', PluginManager::setting('pc', 'title'), 'forget(): значения стёрты, вернулся default');

// ────────────────────────────────────────────────────────────
section('PluginManager — маршруты плагинов');

PluginManager::route('hello', function (array $segments) { echo 'HELLO:' . implode('/', $segments); });
PluginManager::route('deep/path/', function () { echo 'DEEP'; });   // лишние слэши срезаются
ok(in_array('hello', PluginManager::routes(), true), 'route(): маршрут зарегистрирован');
ok(in_array('deep/path', PluginManager::routes(), true), 'route(): путь нормализован без слэшей');

// Подстановка в первом сегменте: '*/rss.xml' ловит ленту любой рубрики
PluginManager::route('*/rss.xml', function (array $segments) { echo 'FEED:' . ($segments[0] ?? ''); });

ob_start();
$hit = PluginManager::dispatch(['hello']);
$out = (string)ob_get_clean();
ok($hit, 'dispatch(): свой маршрут перехвачен');
eq('HELLO:hello', $out, 'dispatch(): обработчик получил сегменты и напечатал ответ');

ob_start();
$wild = PluginManager::dispatch(['novosti', 'rss.xml']);
$wildOut = (string)ob_get_clean();
ok($wild, 'dispatch(): маршрут с подстановкой перехватывает');
eq('FEED:novosti', $wildOut, 'dispatch(): в обработчик пришёл реальный первый сегмент');

// Точное совпадение важнее подстановки
PluginManager::route('exact/rss.xml', function () { echo 'EXACT'; });
ob_start();
PluginManager::dispatch(['exact', 'rss.xml']);
eq('EXACT', (string)ob_get_clean(), 'dispatch(): точный маршрут выигрывает у подстановки');

// Подстановка работает только в первом сегменте и только при двух и более
ob_start();
$oneSeg = PluginManager::dispatch(['rss.xml']);
ob_end_clean();
ok(!$oneSeg, 'dispatch(): один сегмент подстановкой не ловится');

ob_start();
$miss = PluginManager::dispatch(['ничего', 'такого']);
ob_end_clean();
ok(!$miss, 'dispatch(): чужой путь не перехватывается (уйдёт в 404)');

// ────────────────────────────────────────────────────────────
section('CategoryManager — порядок, даты, сортировка');

$cm = new CategoryManager();
$cm->save('2026', '2026', '');
eq(['2026'], $cm->ordered(array_keys(['2026' => true]), 'alpha'), 'числовой ключ категории становится строкой');
$cm->delete('2026');
$cm->save('guide', 'Руководство', '', 2, '/media/i.svg');
usleep(1000);
$cm->save('intro', 'Введение', '', 1);
$g = $cm->get('guide');
ok($g['position'] === 2 && $g['created'] !== '' && $g['modified'] !== '', 'save(): position + created/modified записаны');
ok($g['icon'] === '/media/i.svg', 'save(): icon записан');
$cm->save('guide', 'Руководство 2', '', 5);
ok($cm->get('guide')['created'] === $g['created'], 'created сохраняется при повторной правке');
ok($cm->get('guide')['position'] === 5, 'position обновляется');

eq(['intro', 'guide'], $cm->ordered(['guide', 'intro'], 'manual'), 'ordered manual: position 1 (intro), 5 (guide)');
eq(['guide', 'intro'], $cm->ordered(['guide', 'intro'], 'created'), 'ordered created: guide создан раньше intro');
eq(['intro', 'guide'], $cm->ordered(['guide', 'intro'], 'alpha'), 'ordered alpha: «Введение» < «Руководство 2»');

$cm->setPosition('guide', 0);
ok($cm->get('guide')['position'] === 0, 'setPosition(): позиция обновлена');
ok($cm->get('guide')['title'] === 'Руководство 2', 'setPosition(): остальные поля не тронуты');
$cm->setPosition('net-takoy', 3);
ok(!$cm->exists('net-takoy'), 'setPosition() по несуществующему slug: no-op');

$controller = new CategoryController(new ContentManager($cfg), $cfg);
ok(isset($controller->create('P2 Root', 'p2-root', '')['ok']), 'nested categories: root created');
ok(isset($controller->create('P2 Child', 'p2-child', '', 0, '', 'p2-root')['ok']), 'nested categories: child assigned');
ok(isset($controller->create('P2 Leaf', 'p2-leaf', '', 0, '', 'p2-child')['ok']), 'nested categories: third level assigned');
writePost('p2-collision', ['slug' => 'p2-collision', 'title' => 'Collision test', 'category' => 'p2-root', 'status' => 'draft']);
ok(isset($controller->create('P2 Collision', 'p2-collision', '', 0, '', 'p2-root')['error']), 'child category cannot take an existing article address');
ok((new ContentManager($cfg))->postAddressTaken('p2-root', 'p2-child'), 'article cannot take the address of a child category');
ok(isset($controller->create('P2 Other', 'p2-other', '')['ok']), 'nested categories: second root created');
writePost('p2-child', [ 'title' => 'Collision test', 'category' => 'p2-other', 'status' => 'draft']);
ok(isset($controller->save('p2-child', 'P2 Child', 'p2-child', '', 0, '', '', 'p2-other')['error']), 'moving a child into an occupied address fails');
eq('p2-root', $cm->get('p2-child')['parent'], 'a rejected move preserves the existing parent');
unlink(ROOT_DIR . '/content/posts/p2-collision.md');
unlink(ROOT_DIR . '/content/posts/p2-child.md');
ok($controller->delete('p2-other'), 'nested categories: independent root removed');

eq(['p2-root', 'p2-child', 'p2-leaf'], $cm->lineage('p2-leaf'), 'nested categories: complete lineage');
eq(['p2-root' => 0, 'p2-child' => 1, 'p2-leaf' => 2], $cm->hierarchy(['p2-leaf'], 'alpha'), 'nested categories: preorder includes ancestors');
ok(isset($controller->save('p2-root', 'P2 Root', 'p2-root', '', 0, '', '', 'p2-leaf')['error']), 'nested categories: cyclic parent rejected');
ok(!$controller->delete('p2-root'), 'nested categories: parent cannot be deleted with children');
ok(isset($controller->save('p2-root', 'P2 Renamed', 'p2-renamed', '', 0, '', '', '')['ok']), 'nested categories: parent renamed');
eq(['p2-renamed', 'p2-child', 'p2-leaf'], $cm->lineage('p2-leaf'), 'nested categories: rename preserves child links');
ok($controller->delete('p2-leaf') && $controller->delete('p2-child') && $controller->delete('p2-renamed'), 'nested categories: empty branches may be removed');


// ────────────────────────────────────────────────────────────
section('ContentManager — расстановка (drag-and-drop): updatePostMeta, orderPostsBy');

$cms->updatePostMeta('a.md', ['position' => 3, 'category' => 'tech']);
$moved = $cms->postByFilename('a.md');
ok($moved !== null && $moved->position === 3 && $moved->category === 'tech', 'updatePostMeta(): position + category перезаписаны');
ok(str_contains((string)file_get_contents(ROOT_DIR . '/content/posts/a.md'), 'Тело поста.'), 'updatePostMeta(): тело поста сохранено');
ok($cms->updatePostMeta('../evil.md', ['position' => 1]) === false, 'updatePostMeta(): path traversal отклонён');
ok($cms->updatePostMeta('net-takogo.md', ['position' => 1]) === false, 'updatePostMeta(): несуществующий файл → false');
$cms->updatePostMeta('a.md', ['position' => 0, 'category' => 'novosti']); // вернуть

$p2 = fn(string $s, int $pos, string $title) => new Post(['slug' => $s, 'position' => $pos, 'title' => $title], 'x', "$s.md");
$list = [$p2('x', 2, 'Бета'), $p2('y', 0, 'Альфа'), $p2('z', 1, 'Гамма')];
eq(['y', 'z', 'x'], array_map(fn($p) => $p->slug, ContentManager::orderPostsBy($list, 'manual')), 'orderPostsBy manual: по position 0,1,2');
eq(['y', 'x', 'z'], array_map(fn($p) => $p->slug, ContentManager::orderPostsBy($list, 'alpha')), 'orderPostsBy alpha: Альфа<Бета<Гамма');

// ────────────────────────────────────────────────────────────
section('RevisionManager — история версий');

$revCfg = $cfg + ['revisions_keep' => 3];
$rm     = new RevisionManager($revCfg);
$revDir = ROOT_DIR . '/content/revisions/posts/';

ok($rm->enabled(), 'история включена при revisions_keep > 0');
ok(!(new RevisionManager($cfg + ['revisions_keep' => 0]))->enabled(), 'revisions_keep = 0 выключает историю');
eq(10, (new RevisionManager([]))->keep(), 'без настройки — 10 версий по умолчанию');
eq(0, RevisionManager::normalizeKeep(-5), 'отрицательное значение зажимается в 0');
eq(RevisionManager::MAX_KEEP, RevisionManager::normalizeKeep(9999), 'слишком большое значение зажимается в MAX_KEEP');
eq(10, RevisionManager::normalizeKeep('мусор'), 'нечисловое значение → дефолт');

writePost('rev-test', ['title' => 'Версия 1', 'status' => 'draft'], 'Тело первой версии.');
$id1 = $rm->snapshot('post', 'rev-test.md', 'admin');
ok($id1 !== null, 'snapshot(): снимок существующего поста создан');
eq(1, count($rm->all('post', 'rev-test.md')), 'история: одна версия');

// Тот же файл без изменений — дубликат не пишем
ok($rm->snapshot('post', 'rev-test.md', 'admin') === null, 'snapshot(): неизменившийся файл не дублируется');
eq(1, count($rm->all('post', 'rev-test.md')), 'история: дубликат не добавился');

$restored = $rm->read('post', 'rev-test.md', $id1);
ok($restored !== null && str_contains($restored, 'Тело первой версии.'), 'read(): содержимое версии читается целиком');
$parsed = $rm->parsed('post', 'rev-test.md', $id1);
eq('Версия 1', (string)($parsed['meta']['title'] ?? ''), 'parsed(): YAML-шапка версии разбирается');

// Глубина хранения: при keep = 3 остаются три свежие версии
foreach (['Версия 2', 'Версия 3', 'Версия 4', 'Версия 5'] as $i => $title) {
    writePost('rev-test', ['title' => $title, 'status' => 'draft'], "Тело: $title.");
    // Секунда — минимальный шаг в id, иначе снимки склеятся в одну секунду
    $rm->snapshot('post', 'rev-test.md', 'admin');
}
$kept = $rm->all('post', 'rev-test.md');
eq(3, count($kept), 'prune(): хранятся только последние keep версий');
ok(count(glob($revDir . 'rev-test/*.md') ?: []) === 3, 'prune(): лишние файлы удалены с диска');

$titles = array_map(fn($r) => (string)($rm->parsed('post', 'rev-test.md', $r['id'])['meta']['title'] ?? ''), $kept);
eq('Версия 5', $titles[0], 'all(): свежая версия первая');
ok(!in_array('Версия 1', $titles, true), 'вытесненная версия из истории убрана');

$meta = $kept[0];
ok($meta['time'] > 0, 'all(): время версии разобрано из id');
eq('admin', $meta['author'], 'all(): автор версии разобран из id');
ok($meta['size'] > 0, 'all(): размер версии посчитан');

// Путь и id не должны выводить за пределы каталога истории.
// Имя с «../» не отвергается, а нормализуется до basename — проверяем, что
// снимок лёг ВНУТРИ хранилища, а рядом с /content/ ничего не появилось.
writePost('normalize-me', ['title' => 'Нормализация', 'status' => 'draft'], 'Тело.');
ok($rm->snapshot('post', '../../normalize-me.md', 'admin') !== null, 'snapshot(): имя с «../» приводится к basename и снимок делается');
ok(is_dir($revDir . 'normalize-me'), 'snapshot(): снимок лёг внутрь хранилища истории');
ok(!is_dir(ROOT_DIR . '/content/normalize-me') && !is_dir(dirname(ROOT_DIR) . '/normalize-me'), 'snapshot(): каталогов вне хранилища не создано');
eq(1, count($rm->all('post', 'normalize-me.md')), 'история доступна по нормальному имени');
$rm->forget('post', 'normalize-me.md');

// id с «../» не должен доставать реально существующий файл по соседству
file_put_contents(ROOT_DIR . '/content/revisions/posts/secret.md', 'СЕКРЕТ');
ok(is_file(ROOT_DIR . '/content/revisions/posts/secret.md'), 'фикстура: файл рядом с каталогом версий создан');
ok($rm->read('post', 'rev-test.md', '../secret') === null, 'read(): id с «../» не достаёт файл вне каталога версий');
ok($rm->read('post', 'rev-test.md', '20260101-000000-000/../../secret') === null, 'read(): traversal за валидным префиксом id отклонён');
@unlink(ROOT_DIR . '/content/revisions/posts/secret.md');

// Тип материала ограничен posts|pages: чужой каталог не читаем и не создаём
@mkdir(ROOT_DIR . '/content/evil-type', 0755, true);
file_put_contents(ROOT_DIR . '/content/evil-type/x.md', FrontmatterSerializer::serialize(['title' => 'X'], 'тело'));
ok($rm->snapshot('evil-type', 'x.md', 'admin') === null, 'snapshot(): неизвестный тип отклонён');
ok(!is_dir(ROOT_DIR . '/content/revisions/evil-type'), 'snapshot(): хранилище для чужого типа не создано');
ok($rm->read('evil-type', 'x.md', $id1) === null, 'read(): неизвестный тип отклонён');
ok($rm->snapshot('post', 'net-takogo.md', 'admin') === null, 'snapshot(): несуществующий файл → null');

// Страница сменила slug — история переезжает вместе с файлом
writePage('staraya', ['title' => 'Старая', 'status' => 'published'], 'Тело страницы.');
$rm->snapshot('page', 'staraya.md', 'admin');
eq(1, count($rm->all('page', 'staraya.md')), 'история страницы создана');
ok($rm->rename('page', 'staraya.md', 'novaya.md'), 'rename(): история переехала под новое имя');
eq(0, count($rm->all('page', 'staraya.md')), 'rename(): под старым именем истории нет');
eq(1, count($rm->all('page', 'novaya.md')), 'rename(): под новым именем история на месте');

ok($rm->size() > 0, 'size(): история занимает место на диске');
ok($rm->forget('post', 'rev-test.md'), 'forget(): история материала удалена');
eq(0, count($rm->all('post', 'rev-test.md')), 'forget(): версий не осталось');
ok(!is_dir($revDir . 'rev-test'), 'forget(): каталог истории удалён');

// ── Интеграция с PostController: снимок при сохранении и восстановление ──
section('PostController — снимки версий и восстановление');

$pcRev = new PostController($cms, new Security($revCfg), $revCfg);
$created = $pcRev->save(['type' => 'post', 'title' => 'Материал с историей', 'status' => 'draft', 'content' => 'Первый текст.'], $admin);
$revFile = (string)($created['filename'] ?? '');

ok($revFile !== '', 'пост создан');
eq(0, count($pcRev->revisions()->all('post', $revFile)), 'у нового поста истории нет');

$pcRev->save(['type' => 'post', 'file' => $revFile, 'title' => 'Материал с историей', 'status' => 'draft', 'content' => 'Второй текст.'], $admin);
$revs = $pcRev->revisions()->all('post', $revFile);
eq(1, count($revs), 'сохранение существующего поста кладёт прежнюю версию в историю');
ok(str_contains((string)$pcRev->revisions()->read('post', $revFile, $revs[0]['id']), 'Первый текст.'), 'в истории лежит именно ПРЕЖНИЙ текст');
ok(str_contains((string)file_get_contents($cms->postsDir() . $revFile), 'Второй текст.'), 'в живом файле — новый текст');

$back = $pcRev->restore('post', $revFile, $revs[0]['id'], $admin);
ok(!isset($back['error']), 'restore(): версия восстановлена без ошибки');
ok(str_contains((string)file_get_contents($cms->postsDir() . $revFile), 'Первый текст.'), 'restore(): текст вернулся к прежней версии');
eq(2, count($pcRev->revisions()->all('post', $revFile)), 'restore(): текущее состояние тоже ушло в историю (откат обратим)');

ok(isset($pcRev->restore('post', $revFile, 'net-takoy-versii', $admin)['error']), 'restore(): несуществующая версия → ошибка');
ok(isset($pcRev->restore('post', '../../evil.md', $revs[0]['id'], $admin)['error']), 'restore(): path traversal → ошибка');
ok(isset($pcRev->restore('post', 'net-takogo-fayla.md', $revs[0]['id'], $admin)['error']), 'restore(): нет материала → ошибка');

// Демо-режим: восстановленная версия не должна попасть на публичный фронт.
// Сначала пост становится published, затем уходит в draft — тогда САМАЯ СВЕЖАЯ
// версия в истории именно published, её и восстанавливаем.
$statusInFile = fn(): string => (string)(FrontmatterParser::parse((string)file_get_contents($cms->postsDir() . $revFile))['meta']['status'] ?? '');
$pcRev->save(['type' => 'post', 'file' => $revFile, 'title' => 'Материал с историей', 'status' => 'published', 'content' => 'Публичный текст.'], $admin);
$pcRev->save(['type' => 'post', 'file' => $revFile, 'title' => 'Материал с историей', 'status' => 'draft', 'content' => 'Черновой текст.'], $admin);
$pubRev = $pcRev->revisions()->all('post', $revFile)[0]['id'];
eq('published', (string)($pcRev->revisions()->parsed('post', $revFile, $pubRev)['meta']['status'] ?? ''), 'в истории лежит опубликованная версия');

$pcRev->restore('post', $revFile, $pubRev, $admin);
eq('published', $statusInFile(), 'обычное восстановление возвращает статус версии как есть');

$pcRev->save(['type' => 'post', 'file' => $revFile, 'title' => 'Материал с историей', 'status' => 'draft', 'content' => 'Снова черновик.'], $admin);
$pubRev2 = $pcRev->revisions()->all('post', $revFile)[0]['id'];
$pcRev->restore('post', $revFile, $pubRev2, $admin, true);
eq('draft', $statusInFile(), 'restore() в демо-режиме принудительно ставит draft');

// История выключена настройкой — снимки не создаются
$pcOff = new PostController($cms, new Security($cfg + ['revisions_keep' => 0]), $cfg + ['revisions_keep' => 0]);
$offFile = (string)($pcOff->save(['type' => 'post', 'title' => 'Без истории', 'status' => 'draft', 'content' => 'a'], $admin)['filename'] ?? '');
$pcOff->save(['type' => 'post', 'file' => $offFile, 'title' => 'Без истории', 'status' => 'draft', 'content' => 'b'], $admin);
eq(0, count($pcOff->revisions()->all('post', $offFile)), 'при revisions_keep = 0 снимки не создаются');

// ────────────────────────────────────────────────────────────
section('Архивация статей — статус archived');

// Архивный пост не удалён, но исчезает отовсюду: ленты, агрегаты, поиск,
// RSS/Sitemap (они ходят через posts()) и прямая ссылка (404 через Router).
writePost('arhivnyy', [
    'title' => 'Архивная статья', 'status' => 'archived',
    'category' => 'novosti', 'tags' => ['arhiv-tag'], 'date' => '2026-01-01',
], 'Тело архивной статьи.');
$cmsArc = new ContentManager($cfg);

$feedSlugs = array_map(fn(Post $p) => $p->slug, $cmsArc->posts());
ok(!in_array('arhivnyy', $feedSlugs, true), 'archived не попадает в ленту постов');
ok(!isset($cmsArc->tags()['arhiv-tag']), 'archived не попадает в облако тегов');

$arcPost = $cmsArc->postByFilename('arhivnyy.md');
ok($arcPost !== null, 'archived материал НЕ удалён — файл на месте');
ok($arcPost !== null && !$arcPost->isPubliclyVisible(), 'archived не отдаётся по прямой ссылке (404)');
eq('archived', $arcPost?->status, 'статус в файле — archived');

$adminList = array_map(fn(Post $p) => $p->slug, $cmsArc->posts(0, ['status' => 'all']));
ok(in_array('arhivnyy', $adminList, true), 'archived виден в админском списке (status=all)');
$onlyArchived = array_map(fn(Post $p) => $p->slug, $cmsArc->posts(0, ['status' => 'archived']));
eq(['arhivnyy'], $onlyArchived, 'фильтр «Архив» отбирает только архивные');

// Поиск не должен находить архивное
$searchArc = new SearchManager(new ContentManager($cfg));
$found = array_map(fn(Post $p) => $p->slug, $searchArc->search('Архивная'));
ok(!in_array('arhivnyy', $found, true), 'archived не находится поиском по сайту');

// Sitemap строится из posts() — архивного URL там быть не должно
ob_start();
(new SitemapManager($cfg + ['site_url' => 'https://s.ru', 'sitemap_enabled' => true, 'cache_enabled' => false], $cmsArc))->output();
$sitemapXml = (string)ob_get_clean();
ok(str_contains($sitemapXml, '<urlset'), 'Sitemap сгенерирован');
ok(!str_contains($sitemapXml, '/arhivnyy/'), 'archived нет в Sitemap');

// Контроллер принимает статус из селекта редактора
$pcArc = new PostController($cmsArc, new Security($cfg), $cfg);
$arcSaved = $pcArc->save(['type' => 'post', 'title' => 'Через редактор', 'status' => 'archived', 'content' => 'x'], $admin);
$arcMeta = FrontmatterParser::parse((string)file_get_contents($cmsArc->postsDir() . $arcSaved['filename']))['meta'];
eq('archived', (string)($arcMeta['status'] ?? ''), 'редактор сохраняет статус archived');

// Переключение статуса делает updatePostMeta — тело материала не должно пострадать
ok($cmsArc->updatePostMeta('arhivnyy.md', ['status' => 'draft']), 'возврат из архива: статус переписан');
$back = $cmsArc->postByFilename('arhivnyy.md');
eq('draft', $back?->status, 'возврат из архива даёт черновик, а не публикацию');
ok(str_contains((string)file_get_contents($cmsArc->postsDir() . 'arhivnyy.md'), 'Тело архивной статьи.'), 'тело материала при смене статуса сохранено');

// ────────────────────────────────────────────────────────────
section('Хук post.saved — состав данных (контракт для плагинов)');

// В PLUGINS.md обещаны ключи file/meta/new/type. Раньше дока обещала 'filename',
// которого в payload нет, и пример из неё молча ничего не делал.
$captured = [];
Hooks::add('post.saved', function (array $p) use (&$captured): void { $captured[] = $p; });

$pcHook = new PostController($cms, new Security($cfg), $cfg);
$hookNew = $pcHook->save(['type' => 'post', 'title' => 'Хук новый', 'status' => 'draft', 'content' => 'x'], $admin);
$last = end($captured) ?: [];
ok(isset($last['file']) && $last['file'] === $hookNew['filename'], 'post.saved: ключ file = имя файла');
ok(isset($last['meta']['status']), 'post.saved: meta содержит записанную шапку');
eq(true, $last['new'] ?? null, 'post.saved: new = true при первом сохранении');
eq('post', $last['type'] ?? null, 'post.saved: type = post');

$pcHook->save(['type' => 'post', 'file' => $hookNew['filename'], 'title' => 'Хук новый', 'status' => 'draft', 'content' => 'y'], $admin);
eq(false, (end($captured) ?: [])['new'] ?? null, 'post.saved: new = false при повторном сохранении');

$hookPage = $pcHook->save(['type' => 'page', 'title' => 'Хук страница', 'status' => 'draft', 'content' => 'x'], $admin);
eq('page', (end($captured) ?: [])['type'] ?? null, 'post.saved: type = page для страницы');

// Восстановление версии тоже проходит через хук и помечается id версии
$hookRevs = $pcHook->revisions()->all('post', $hookNew['filename']);
if ($hookRevs !== []) {
    $pcHook->restore('post', $hookNew['filename'], $hookRevs[0]['id'], $admin);
    ok(isset((end($captured) ?: [])['restored']), 'post.saved: при откате есть ключ restored');
} else {
    ok(false, 'фикстура: у поста должна быть версия для отката');
}

// ────────────────────────────────────────────────────────────
section('Планировщик бэкапов');

$bkDir = $extBackups . '/scheduled/';
@mkdir($bkDir, 0700, true);
$cleanBackups = function () use ($bkDir): void {
    foreach (glob($bkDir . '*.zip') ?: [] as $f) { @unlink($f); }
};
$fakeBackup = function (string $name, int $age) use ($bkDir): void {
    if (class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        $zip->open($bkDir . $name, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('config.php', 'test');
        $zip->addFromString('deeno-backup-manifest.json', json_encode(['version' => 2,
            'files' => ['config.php' => hash('sha256', 'test')]]));
        $zip->close();
    } else {
        file_put_contents($bkDir . $name, 'zip');
    }
    @touch($bkDir . $name, time() - $age);
};
// Новые полные архивы создаются только вне веб-корня.
$bkCfg = ['backups_dir' => $bkDir];

foreach (glob($TMP . '/backups/*.zip') ?: [] as $oldArchive) @unlink($oldArchive);
$cleanBackups();
$off = new BackupManager($bkCfg + ['backup_schedule' => 'off']);
eq('off', $off->schedule(), 'расписание по умолчанию выключено');
eq(false, $off->scheduleDue(), 'выключенное расписание никогда не «пора»');
eq(BackupManager::DEFAULT_KEEP, $off->keep(), 'лимит хранения по умолчанию');

$bad = new BackupManager($bkCfg + ['backup_schedule' => 'каждую минуту']);
eq('off', $bad->schedule(), 'незнакомое расписание читается как «выключено»');

$daily = new BackupManager($bkCfg + ['backup_schedule' => 'daily']);
eq(true, $daily->scheduleDue(), 'ни одного архива — пора делать первый');
file_put_contents($bkDir . 'backup-2026-09-01-120001-aaaaaaaaaaaa.zip', '');
eq(true, $daily->scheduleDue(), 'пустой архив не блокирует следующий запуск');
unlink($bkDir . 'backup-2026-09-01-120001-aaaaaaaaaaaa.zip');

$fakeBackup('backup-2026-09-01-120000-aaaaaaaaaaaa.zip', 3600);
eq(!class_exists('ZipArchive'), $daily->scheduleDue(), 'свежий архив есть — ждём сутки, если его можно проверить');
$cleanBackups();
$fakeBackup('backup-2026-08-30-120000-bbbbbbbbbbbb.zip', 90000);
eq(true, $daily->scheduleDue(), 'архив старше суток — снова пора');

$weekly = new BackupManager($bkCfg + ['backup_schedule' => 'weekly']);
eq(!class_exists('ZipArchive'), $weekly->scheduleDue(), 'для недельного расписания сутки — не срок');

// Ротация: лишние удаляются, начиная с самых старых
$cleanBackups();
foreach ([10, 20, 30, 40, 50] as $i => $age) {
    $fakeBackup(sprintf('backup-2026-08-%02d-120000-%012d.zip', $i + 1, $i), $age * 1000);
}
$keeper = new BackupManager($bkCfg + ['backups_keep' => 2]);
eq(5, count($keeper->all()), 'фикстура: пять архивов');
eq(3, $keeper->prune(), 'ротация удалила лишние');
$left = array_map(fn(array $b) => $b['name'], $keeper->all());
eq(2, count($left), 'осталось ровно столько, сколько велено хранить');
ok(strpos($left[0], '-000000000000.zip') !== false, 'остались самые свежие');

$noPrune = new BackupManager($bkCfg + ['backups_keep' => 0]);
eq(0, $noPrune->prune(), 'ноль в настройке — ничего не удаляем');
eq(2, count($noPrune->all()), 'архивы на месте');

// runScheduled: не пора → ничего не делает
$cleanBackups();
$fakeBackup('backup-2026-09-02-120000-cccccccccccc.zip', 60);
$res = (new BackupManager($bkCfg + ['backup_schedule' => 'daily']))->runScheduled();
ok(class_exists('ZipArchive') ? isset($res['skipped']) : isset($res['error']), 'не пора — runScheduled() молчит, если ZIP можно проверить');
eq(1, count((new BackupManager($bkCfg))->all()), 'лишнего архива не появилось');

// runScheduled: пора → архив создан и ротация применена
if (class_exists('ZipArchive')) {
    $cleanBackups();
    foreach ([1, 2, 3] as $i) {
        // Суффикс имени — hex: другие имена BackupManager своими не считает
        $fakeBackup(sprintf('backup-2026-07-%02d-120000-%012d.zip', $i, 900 + $i), 900000 + $i);
    }
    $runner = new BackupManager($bkCfg + ['backup_schedule' => 'daily', 'backups_keep' => 2]);
    $res = $runner->runScheduled();
    ok(isset($res['file']), 'пора — архив создан');
    eq(2, count($runner->all()), 'после создания сработала ротация');
    ok(is_file($bkDir . (string)($res['file'] ?? '')), 'новый архив лежит на диске');
} else {
    ok(true, '(ZipArchive недоступен — создание архива пропущено)');
    ok(true, '(ротация после создания пропущена)');
    ok(true, '(проверка файла пропущена)');
}
$cleanBackups();

// ────────────────────────────────────────────────────────────
section('«См. также» — ручные связи между постами');

$relDir = $TMP . '/content/posts';
foreach (glob($relDir . '/*.md') ?: [] as $f) { @unlink($f); }
$mkRel = function (string $file, string $slug, string $tags = '', string $related = '') use ($relDir): void {
    $head = "---\ntitle: {$slug}\nslug: {$slug}\nstatus: published\ncategory: novosti\ndate: 2026-09-01\n";
    if ($tags !== '')    $head .= "tags: [{$tags}]\n";
    if ($related !== '') $head .= "related: [{$related}]\n";
    file_put_contents($relDir . '/' . $file, $head . "---\nТекст.\n");
};
$mkRel('r1.md', 'alpha',   'php', 'gamma, beta');
$mkRel('r2.md', 'beta',    'php');
$mkRel('r3.md', 'gamma',   'cms');
$mkRel('r4.md', 'delta',   'php');
$mkRel('r5.md', 'broken',  '',    'net-takogo, delta');
$mkRel('r6.md', 'selfref', '',    'selfref');

$relCms = new ContentManager(['site_url' => 'https://example.test']);
$byName = [];
foreach ($relCms->posts() as $rp) { $byName[$rp->slug] = $rp; }

eq(['gamma', 'beta'], $byName['alpha']->relatedSlugs, 'слаги «См. также» прочитаны из шапки');
eq([], $byName['beta']->relatedSlugs, 'без поля список пуст');

$rel = array_map(fn(Post $p) => $p->slug, $relCms->related($byName['alpha'], 3));
eq(['gamma', 'beta', 'delta'], $rel, 'ручные идут первыми в своём порядке, добор — по тегам');

$relLimited = array_map(fn(Post $p) => $p->slug, $relCms->related($byName['alpha'], 1));
eq(['gamma'], $relLimited, 'лимит режет список, ручная связь важнее тега');

$relBroken = array_map(fn(Post $p) => $p->slug, $relCms->related($byName['broken'], 3));
eq(['delta'], $relBroken, 'несуществующий слаг пропускается, а не ломает блок');

$relSelf = array_map(fn(Post $p) => $p->slug, $relCms->related($byName['selfref'], 3));
eq([], $relSelf, 'ссылка поста на себя игнорируется');

// Тегового добора не происходит, если ручных уже хватает
$mkRel('r7.md', 'full', 'php', 'beta, gamma, delta');
$relCms2 = new ContentManager(['site_url' => 'https://example.test']);
$full = null;
foreach ($relCms2->posts() as $rp) { if ($rp->slug === 'full') $full = $rp; }
eq(['beta', 'gamma', 'delta'], array_map(fn(Post $p) => $p->slug, $relCms2->related($full, 3)),
   'при полном ручном списке добор по тегам не нужен');

// Сохранение через контроллер: слаги чистятся, дубли и сам пост убираются
$relPc = new PostController($relCms2, new Security([]), []);
$saved = $relPc->save([
    'type' => 'post', 'title' => 'Связанный', 'slug' => 'linked', 'status' => 'published',
    'content' => 'текст', 'related' => ' Beta , beta,  linked , Гамма Дельта , ',
], ['username' => 'admin', 'role' => 'admin']);
$linkedMeta = FrontmatterParser::parse((string)file_get_contents($relDir . '/' . $saved['filename']))['meta'];
eq(['beta', 'gamma-delta'], (array)($linkedMeta['related'] ?? []),
   'контроллер: регистр приведён, дубль и ссылка на себя убраны, текст превращён в слаг');

foreach (glob($relDir . '/*.md') ?: [] as $f) { @unlink($f); }

// ────────────────────────────────────────────────────────────
section('«Запомнить меня» — токены долгого входа');

$remSec   = new Security([]);
$remUsers = new UserManager();
$mkUser = function (string $login, bool $active = true) use ($remUsers): void {
    $remUsers->save(UserManager::withNewPassword([
        'username' => $login, 'display_name' => $login, 'email' => $login . '@b.c',
        'role' => 'admin', 'active' => $active, 'created' => date('c'),
    ], 'sandbox12345'));
};
$mkUser('anna');
$mkUser('boris');

$cookie = $remSec->issueRememberToken('anna');
ok((bool)preg_match('/^[a-f0-9]{18}:[a-f0-9]{64}$/', $cookie), 'кука вида селектор:валидатор');

$stored = $remUsers->find('anna');
eq(1, count((array)($stored['remember'] ?? [])), 'токен записан в профиль');
$token = $stored['remember'][0];
ok(strpos($cookie, (string)$token['hash']) === false, 'в профиле хеш, а не сам валидатор');
eq(hash('sha256', explode(':', $cookie)[1]), (string)$token['hash'], 'в профиле именно sha256 валидатора');

eq('anna', $remSec->rememberTokenOwner($cookie), 'владелец токена определяется');
eq(null, $remSec->rememberTokenOwner(''), 'пустая кука — никто');
eq(null, $remSec->rememberTokenOwner('мусор'), 'мусорная кука — никто');
[$sel, $val] = explode(':', $cookie);
eq(null, $remSec->rememberTokenOwner($sel . ':' . str_repeat('0', 64)), 'подделанный валидатор не проходит');
eq(null, $remSec->rememberTokenOwner(str_repeat('a', 18) . ':' . $val), 'чужой селектор не проходит');

// Токен одного пользователя не открывает чужой аккаунт
$borisCookie = $remSec->issueRememberToken('boris');
eq('boris', $remSec->rememberTokenOwner($borisCookie), 'у каждого свой владелец');
eq('anna', $remSec->rememberTokenOwner($cookie), 'чужой токен не перебивает свой');

// Отзыв: один токен и все сразу
$second = $remSec->issueRememberToken('anna');
eq(2, count((array)($remUsers->find('anna')['remember'] ?? [])), 'второе устройство — второй токен');
$remSec->revokeRememberToken('anna', $cookie);
eq(null, $remSec->rememberTokenOwner($cookie), 'отозванный токен больше не работает');
eq('anna', $remSec->rememberTokenOwner($second), 'второе устройство осталось');
$remSec->revokeRememberToken('anna');
eq(null, $remSec->rememberTokenOwner($second), 'отзыв без куки гасит все устройства');

// Просроченный токен
$expired = $remSec->issueRememberToken('anna');
$rec = $remUsers->find('anna');
$rec['remember'][0]['expires'] = time() - 10;
$remUsers->save($rec);
eq(null, $remSec->rememberTokenOwner($expired), 'просроченный токен не пускает');

// Потолок устройств: помним последние пять
$remSec->revokeRememberToken('anna');
$last = '';
for ($i = 0; $i < 7; $i++) { $last = $remSec->issueRememberToken('anna'); }
eq(5, count((array)($remUsers->find('anna')['remember'] ?? [])), 'храним не больше пяти устройств');
eq('anna', $remSec->rememberTokenOwner($last), 'последний токен жив');

// Смена пароля выгоняет запомненные устройства
$live = $remSec->issueRememberToken('anna');
$remUsers->save(UserManager::withNewPassword((array)$remUsers->find('anna'), 'newpassword123'));
eq([], (array)($remUsers->find('anna')['remember'] ?? []), 'смена пароля стирает токены');
eq(null, $remSec->rememberTokenOwner($live), 'после смены пароля кука не пускает');

// Отключённый пользователь
$offCookie = $remSec->issueRememberToken('boris');
$off = $remUsers->find('boris');
$off['active'] = false;
$remUsers->save($off);
eq(null, $remSec->rememberTokenOwner($offCookie), 'отключённый аккаунт не пускает');

eq('', $remSec->issueRememberToken('../evil'), 'мусорный логин токена не получает');

foreach (['anna', 'boris'] as $login) { $remUsers->delete($login); }

// ────────────────────────────────────────────────────────────
section('Приставки адресов (SEO-префиксы)');

eq('blog', ContentManager::normalizePrefix('blog'), 'обычная приставка');
eq('blog', ContentManager::normalizePrefix('/blog/'), 'слэши обрезаются');
eq('blog', ContentManager::normalizePrefix('  BLOG '), 'регистр и пробелы');
eq('', ContentManager::normalizePrefix(''), 'пусто — без приставки');
eq('', ContentManager::normalizePrefix('two words'), 'пробел внутри — отказ');
eq('', ContentManager::normalizePrefix('blog/news'), 'два сегмента — отказ');
eq('', ContentManager::normalizePrefix('../etc'), 'путь наружу — отказ');
eq('', ContentManager::normalizePrefix('admin'), 'служебное слово — отказ');
eq('', ContentManager::normalizePrefix('tag'), 'служебное слово tag — отказ');
eq('', ContentManager::normalizePrefix('2026'), 'год — отказ (это адрес архива)');
eq('', ContentManager::normalizePrefix('posts'), 'виртуальная рубрика — отказ');

$prefDir = $TMP . '/content/posts';
foreach (glob($prefDir . '/*.md') ?: [] as $f) { @unlink($f); }
file_put_contents($prefDir . '/p1.md',
    "---\ntitle: Пост\nslug: hello\nstatus: published\ncategory: novosti\ndate: 2026-09-02\n---\nТекст.\n");
file_put_contents($prefDir . '/p2.md',
    "---\ntitle: Без рубрики\nslug: loose\nstatus: published\ndate: 2026-09-02\n---\nТекст.\n");

$plain = (new ContentManager(['site_url' => 'https://example.test']))->posts();
eq('https://example.test/novosti/hello/', $plain[0]->url(), 'без приставки адрес прежний');
eq('https://example.test/novosti/', $plain[0]->categoryUrl(), 'адрес рубрики без приставки');

$prefCfg = ['site_url' => 'https://example.test', 'post_prefix' => 'blog', 'category_prefix' => 'category'];
$pref = (new ContentManager($prefCfg))->posts();
$bySlug = [];
foreach ($pref as $post) { $bySlug[$post->slug] = $post; }
eq('https://example.test/blog/novosti/hello/', $bySlug['hello']->url(), 'приставка в адресе поста');
eq('https://example.test/category/novosti/', $bySlug['hello']->categoryUrl(), 'приставка в адресе рубрики');
eq('https://example.test/blog/posts/loose/', $bySlug['loose']->url(), 'пост без рубрики тоже под приставкой');
eq('https://example.test/category/posts/', $bySlug['loose']->categoryUrl(), 'виртуальная рубрика под приставкой');

// Мусорная приставка в конфиге не должна ломать адреса
$junk = (new ContentManager(['site_url' => 'https://example.test', 'post_prefix' => '../evil']))->posts();
eq('https://example.test/novosti/hello/', $junk[0]->url(), 'мусорная приставка игнорируется');

foreach (glob($prefDir . '/*.md') ?: [] as $f) { @unlink($f); }

// ────────────────────────────────────────────────────────────
section('Архивы по датам и ленты авторов');

$arcCfg = ['site_url' => 'https://example.test', 'date_format' => 'd.m.Y'];
$arcDir = $TMP . '/content/posts';
foreach (glob($arcDir . '/*.md') ?: [] as $f) { @unlink($f); }
$mk = function (string $file, string $date, string $author, string $status = 'published') use ($arcDir): void {
    file_put_contents($arcDir . '/' . $file, "---\ntitle: {$file}\nslug: " . basename($file, '.md')
        . "\nstatus: {$status}\nauthor: {$author}\ncategory: novosti\ndate: {$date}\n---\nТекст.\n");
};
$mk('a1.md', '2026-09-02', 'admin');
$mk('a2.md', '2026-09-20', 'admin');
$mk('a3.md', '2026-08-15', 'petya');
$mk('a4.md', '2025-12-01', 'petya');
$mk('a5.md', '2026-09-30', 'petya', 'draft');

$arcCms = new ContentManager($arcCfg);
eq(2, count($arcCms->posts(0, ['year' => 2026, 'month' => 9])), 'архив месяца: два опубликованных (черновик отсеян)');
eq(3, count($arcCms->posts(0, ['year' => 2026])), 'архив года: сентябрь + август, без черновика');
eq(1, count($arcCms->posts(0, ['year' => 2025])), 'прошлый год отделён от текущего');
eq(0, count($arcCms->posts(0, ['year' => 2024])), 'год без постов пуст');
eq(2, count($arcCms->posts(0, ['author' => 'admin'])), 'лента автора: только его посты');
eq(0, count($arcCms->posts(0, ['author' => 'admin', 'year' => 2025])), 'фильтры складываются');

// Черновик не должен попадать ни в архив, ни в ленту автора
$draftInArchive = array_filter($arcCms->posts(0, ['year' => 2026, 'month' => 9]),
    fn(Post $p) => $p->status === 'draft');
eq([], array_values($draftInArchive), 'черновик не попадает в архив');

$one = $arcCms->posts(0, ['year' => 2026, 'month' => 9])[0];
eq('https://example.test/author/admin/', $arcCms->posts(0, ['author' => 'admin'])[0]->authorUrl(), 'Post::authorUrl()');
eq('https://example.test/2026/09/', $one->archiveUrl(), 'Post::archiveUrl(): месяц по умолчанию');
eq('https://example.test/2026/', $one->archiveUrl('year'), 'Post::archiveUrl(year)');

$noAuthor = new Post(['title' => 'x', 'slug' => 'x', 'date' => '2026-09-01'], 'body', $arcDir . '/x.md');
eq('', $noAuthor->authorUrl(), 'без автора ссылки на ленту нет');
$noDate = new Post(['title' => 'x', 'slug' => 'x'], 'body', $arcDir . '/x.md');
eq('', $noDate->archiveUrl(), 'без даты ссылки на архив нет');

eq('Сентябрь', Lang::monthName(9), 'название месяца по-русски');
eq('September', Lang::monthName(9, 'en'), 'название месяца по-английски');
eq('', Lang::monthName(13), 'несуществующий месяц — пусто');

foreach (glob($arcDir . '/*.md') ?: [] as $f) { @unlink($f); }

// ────────────────────────────────────────────────────────────
section('ActivityLog — журнал действий');

$logFile = $TMP . '/system/logs/activity.log';
@unlink($logFile);

$log = new ActivityLog([], ['username' => 'admin', 'role' => 'admin'], '203.0.113.7');
$log->record('post.saved', '2026-09-02-hello.md', ['status' => 'published', 'empty' => '']);
$log->record('media.uploaded', '/media/2026/09/pic.jpg');
$log->record('auth.login');

ok(is_file($logFile), 'журнал создан в system/logs/');
$lines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
eq(3, count($lines), 'три события — три строки');

$first = json_decode($lines[0], true);
eq('post.saved', $first['event'] ?? null, 'событие записано');
eq('admin', $first['user'] ?? null, 'автор записан');
eq('203.0.113.7', $first['ip'] ?? null, 'адрес записан');
eq('published', $first['meta']['status'] ?? null, 'мелочи записаны');
ok(!array_key_exists('empty', $first['meta'] ?? []), 'пустые мелочи отброшены');

$page = $log->page(0, 50);
eq(3, $page['total'], 'page(): всего три записи');
eq('auth.login', $page['rows'][0]['event'] ?? null, 'новые записи идут первыми');

eq(1, $log->page(0, 50, ['group' => 'media'])['total'], 'фильтр по группе');
eq(0, $log->page(0, 50, ['group' => 'post'])['total'] - 1, 'фильтр по группе: пост один');
eq(3, $log->page(0, 50, ['user' => 'admin'])['total'], 'фильтр по пользователю');
eq(0, $log->page(0, 50, ['user' => 'petya'])['total'], 'чужой пользователь — пусто');
eq(1, $log->page(0, 50, ['q' => 'PIC.JPG'])['total'], 'поиск по объекту без учёта регистра');
eq(2, count($log->page(0, 2)['rows']), 'страница ограничена лимитом');
eq(1, count($log->page(2, 2)['rows']), 'вторая страница — остаток');
eq(['admin'], $log->actors(), 'список авторов для фильтра');

// Битая строка (обрыв записи на диске) не должна ронять чтение
file_put_contents($logFile, "{ не json\n", FILE_APPEND);
eq(3, $log->page(0, 50)['total'], 'битая строка пропущена');

// Выключенный журнал не пишет
$off = new ActivityLog(['activity_log' => false], ['username' => 'admin'], '');
$off->record('settings.saved');
eq(false, $off->isEnabled(), 'выключенный журнал знает об этом');
eq(3, $log->page(0, 50)['total'], 'выключенный журнал не пишет');

// Ключа нет (установка до 1.2) → журнал включён
eq(true, (new ActivityLog([], [], ''))->isEnabled(), 'без ключа в конфиге журнал включён');

// Ротация: журнал больше 1 МБ уезжает в .1, история остаётся читаемой
file_put_contents($logFile, str_repeat('x', 1048577));
$log->record('backup.created', 'backup.zip');
ok(is_file($logFile . '.1'), 'при переполнении журнал уехал в .1');
eq('backup.created', ($log->page(0, 1)['rows'][0]['event'] ?? null), 'после ротации пишем в новый файл');

$log->clear();
eq(0, $log->page(0, 50)['total'], 'очистка убирает и журнал, и архив ротации');
ok(!is_file($logFile . '.1'), 'архив ротации удалён');

$log->record('auth.login');
$log->page();
file_put_contents($logFile, json_encode(['ts' => time(), 'event' => 'auth.login', 'user' => 'other']) . "\n", FILE_APPEND);
eq(['admin'], $log->actors(), 'выдача и список акторов используют один снимок журнала');
eq(['admin', 'other'], (new ActivityLog())->actors(), 'следующий запрос читает свежий журнал');
$log->clear();

// Подписи: у каждой группы есть события, у каждого события — подпись
$groups = ActivityLog::groups();
$labels = ActivityLog::eventLabels();
$orphan = [];
foreach (array_keys($labels) as $event) {
    if (!isset($groups[explode('.', $event)[0]])) $orphan[] = $event;
}
eq([], $orphan, 'у каждого события есть группа в фильтре');


// ────────────────────────────────────────────────────────────
section('P0 — конфликты адресов, версии, ссылки, архив');

$p0User = ['username' => 'admin', 'role' => 'admin'];
$p0Controller = new PostController(new ContentManager($cfg), new Security($cfg), $cfg);
$p0a = $p0Controller->save(['type' => 'page', 'title' => 'P0 A', 'slug' => 'p0-first', 'status' => 'published', 'content' => 'A'], $p0User);
$p0b = $p0Controller->save(['type' => 'page', 'title' => 'P0 B', 'slug' => 'p0-last', 'status' => 'published', 'content' => 'B'], $p0User);
$aPath = ROOT_DIR . '/content/pages/' . $p0a['filename'];
$bPath = ROOT_DIR . '/content/pages/' . $p0b['filename'];
$beforeA = file_get_contents($aPath);
$beforeB = file_get_contents($bPath);
$collision = $p0Controller->save(['type' => 'page', 'file' => $p0a['filename'], 'title' => 'Collision', 'slug' => 'p0-last', 'content' => 'X'], $p0User);
ok(isset($collision['error']), 'смена адреса на занятый отклонена');
eq($beforeA, file_get_contents($aPath), 'исходная страница не изменена');
eq($beforeB, file_get_contents($bPath), 'страница назначения не изменена');
ok(isset($p0Controller->save(['type' => 'page', 'title' => 'Search', 'slug' => 'search'], $p0User)['error']), 'служебный адрес страницы занят');

$draft = ['title' => 'P0 Post', 'slug' => 'p0-post', 'category' => 'p0-category', 'content' => 'First', 'status' => 'published'];
$postResult = $p0Controller->save($draft, $p0User);
$postFile = $postResult['filename'];
$version = $p0Controller->editorData($postFile, $p0User)['editVersion'];
ok(isset($p0Controller->save($draft, $p0User)['error']), 'дублирующая публикация отклонена даже с другим именем файла');
$draft['file'] = $postFile;
$draft['edit_version'] = $version;
$draft['content'] = 'Second';
ok(isset($p0Controller->save($draft, $p0User)['filename']), 'первая правка версии сохранена');
$draft['content'] = 'Old edit';
ok(isset($p0Controller->save($draft, $p0User)['error']), 'устаревшая правка отклонена');
ok(str_contains(file_get_contents(ROOT_DIR . '/content/posts/' . $postFile), 'Second'), 'свежая правка сохранилась');
(new ContentManager($cfg))->deletePostFile($postFile);
ok(isset($p0Controller->save($draft, $p0User)['error']), 'устаревшая форма не воссоздаёт удалённый материал');

$revOne = new RevisionManager(['revisions_keep' => 1]);
for ($i = 1; $i <= 5; $i++) {
    writePost('p0-revision', ['title' => 'Version ' . $i, 'status' => 'draft']);
    $revOne->snapshot('post', 'p0-revision.md', 'admin');
}
$lastRevision = $revOne->all('post', 'p0-revision.md')[0]['id'];
eq('Version 5', $revOne->parsed('post', 'p0-revision.md', $lastRevision)['meta']['title'], 'лимит 1 сохраняет свежую ревизию');

$p0Log = new ActivityLog([], ['username' => '2026', 'role' => 'admin']);
$p0Log->record('post.saved', 'test');
ok(in_array('2026', $p0Log->actors(), true), 'числовой логин в журнале остаётся строкой');

foreach (['a' => 'Intro A', 'b' => 'Intro B'] as $category => $title) {
    file_put_contents(ROOT_DIR . '/content/posts/p0-intro-' . $category . '.md',
        FrontmatterSerializer::serialize(['slug' => 'intro', 'title' => $title, 'category' => $category, 'status' => 'published'], 'Text'));
}
writePost('p0-linked', ['title' => 'Links', 'status' => 'published', 'related' => ['p0-intro-b.md', 'p0-intro-a.md']]);
$linkedCms = new ContentManager($cfg);
$linked = $linkedCms->postByFilename('p0-linked.md');
eq(['Intro B', 'Intro A'], array_map(fn(Post $p) => $p->title, $linkedCms->related($linked)),
    'одноимённые посты из разных рубрик выбираются независимо');

if (class_exists('ZipArchive')) {
    foreach (['admin', 'themes/default', 'system/sessions', 'plugins/p0-fixture'] as $dir) if (!is_dir(ROOT_DIR . '/' . $dir)) mkdir(ROOT_DIR . '/' . $dir, 0755, true);
    foreach (['index.php', 'admin/index.php', 'system/Router.php', 'system/version.php', 'themes/default/index.php',
        'themes/default/theme.json', 'plugins/p0-fixture/plugin.php', 'plugins/p0-fixture/plugin.json', 'system/sessions/sess_test',
        'cache/stats-raw.log', 'cache/stats-raw.log.test.merging'] as $file) file_put_contents(ROOT_DIR . '/' . $file, 'fixture');
    DataFile::writeMigrating(ROOT_DIR . '/config', ['installed' => true, 'theme' => 'default', 'plugins' => ['p0-fixture']]);
    DataFile::write(ROOT_DIR . '/users/p0-archive-user.php', ['username' => 'p0-archive-user', 'remember' => [['selector' => 'test-only']]]);
    $inquiryId = InquiryManager::create(['name' => 'Test', 'email' => 'test@example.invalid', 'message' => 'Backup test']);
    $snapshot = new BackupManager(['backups_dir' => $extBackups, 'backups_keep' => 0]);
    $result = $snapshot->create();
    $snapshotPath = $snapshot->path($result['file'] ?? '');
    ok($snapshotPath !== null && $snapshot->verifyArchive($snapshotPath, true), 'полный снимок проходит проверку всех файлов' . (isset($result['error']) ? ': ' . $result['error'] : ''));
    if ($snapshotPath !== null) {
        $zip = new ZipArchive();
        $zip->open($snapshotPath);
        foreach (['index.php', 'admin/index.php', 'plugins/p0-fixture/plugin.php', 'system/logs/activity.log', 'cache/stats-raw.log', 'cache/stats-raw.log.test.merging'] as $entry) {
            ok($zip->locateName($entry) !== false, 'в полном снимке есть ' . $entry);
        }
        ok($inquiryId !== null && $zip->locateName('system/inquiries/' . $inquiryId . '.php') !== false, 'полный снимок включает заявки');
        ok($zip->locateName('system/sessions/sess_test') === false, 'активные сессии исключены из архива');
        $archivedUser = json_decode(preg_replace('/^<\?php.*?\?>/s', '', $zip->getFromName('users/p0-archive-user.php')), true);
        eq([], $archivedUser['remember'], 'токены долговременного входа не возвращаются из архива');
        ok(DataFile::read(ROOT_DIR . '/users/p0-archive-user.php')['remember'] !== [], 'резервное копирование не отзывает рабочий токен');
        $zip->close();
        DataFile::update(ROOT_DIR . '/config', fn(array $c) => array_merge($c, ['plugins' => ['missing-plugin']]));
        ok(isset($snapshot->create()['error']), 'отсутствие активного плагина останавливает создание снимка');
        ok($snapshot->verifyArchive($snapshotPath, true), 'предыдущий подтверждённый архив сохранён после отказа');
    }
}

section('P1 — история, пакетные операции и метаданные');
$defer = new RevisionManager(['revisions_keep' => 1]);
writePost('p1-history', ['title' => 'Revision 1']);
$first = $defer->snapshot('post', 'p1-history.md', 'admin');
writePost('p1-history', ['title' => 'Revision 2']);
ok($defer->snapshotRequired('post', 'p1-history.md', 'admin'), 'снимок подготовлен перед сохранением');
eq(2, count($defer->all('post', 'p1-history.md')), 'старая версия сохраняется до подтверждения записи');
eq('Revision 1', $defer->parsed('post', 'p1-history.md', $first)['meta']['title'] ?? null, 'старый снимок доступен после отказа записи');
writePost('p1-history', ['title' => 'Revision 3']);
$defer->prune('post', 'p1-history.md');
eq(1, count($defer->all('post', 'p1-history.md')), 'после подтверждённой записи действует лимит истории');

$redirectPath = ROOT_DIR . '/system/redirects.json';
$oldMap = is_file($redirectPath) ? file_get_contents($redirectPath) : null;
$redirects = new RedirectManager();
ok(!$redirects->addMany(['/p1-before/' => '/p1-after/'], fn() => false), 'отказ основной операции отменяет пакет редиректов');
eq($oldMap, is_file($redirectPath) ? file_get_contents($redirectPath) : null, 'карта редиректов восстановлена побайтно');

$meta = PostForm::metadata('post', ['date' => '2025-01-03', 'related' => 'r1.md', 'tags' => '001, c#',
    'cf_key' => ['x'], 'cf_value' => ['value'], 'seo_title' => 'SEO', 'category' => 'tech'],
    ['username' => 'editor', 'role' => 'editor'], 'Preview', 'preview');
$preview = (new ContentManager(['site_url' => 'https://s.ru', 'post_prefix' => 'blog', 'date_format' => 'Y-m-d']))
    ->makePost($meta, 'body', ROOT_DIR . '/content/posts/preview.md');
eq('https://s.ru/blog/tech/preview/', $preview->url(), 'предпросмотр получает приставки URL');
eq('2025-01-03', $preview->date(), 'предпросмотр получает дату и формат сайта');
eq(['001', 'c#'], $preview->tags, 'предпросмотр сохраняет теги');
eq(['r1.md'], $preview->relatedSlugs, 'предпросмотр сохраняет ручные связи');
eq('value', $preview->customFields['x'], 'предпросмотр сохраняет пользовательские поля');
eq('SEO', $preview->seoTitle, 'предпросмотр сохраняет SEO');
ok($preview->safeHtml, 'предпросмотр использует ту же обработку HTML');
$pagePreview = (new ContentManager(['site_url' => 'https://s.ru']))->makePost(['slug' => 'about'], '', ROOT_DIR . '/content/pages/about.md');
eq('https://s.ru/about/', $pagePreview->url(), 'URL страницы не содержит категорию постов');
writePost('p1-default-a', ['status' => 'published', 'category' => '']);
writePost('p1-default-b', ['status' => 'published', 'category' => Post::DEFAULT_CATEGORY]);
$defaultPosts = array_map(fn(Post $p) => $p->slug, (new ContentManager($cfg))->posts(0, ['category' => Post::DEFAULT_CATEGORY]));
ok(in_array('p1-default-a', $defaultPosts, true) && in_array('p1-default-b', $defaultPosts, true), 'виртуальная рубрика включает оба варианта хранения');

if (class_exists('ZipArchive')) {
    $installer = new PluginInstaller();
    $archive = ROOT_DIR . '/p1-package.zip';
    $package = function (array $files) use ($archive, $installer): array {
        $zip = new ZipArchive();
        $zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($files as $name => $body) $zip->addFromString($name, $body);
        $zip->close();
        clearstatcache();
        return $installer->install(['name' => 'p1-package.zip', 'tmp_name' => $archive, 'error' => UPLOAD_ERR_OK, 'size' => filesize($archive)]);
    };
    ok(isset($package(['plugin.json' => '{broken', 'plugin.php' => '<?php'])['error']), 'битый манифест пакета отклоняется');
    ok(isset($package(['plugin.json' => '{"id":"p1-package","name":"Package"}'])['error']), 'пакет без точки входа отклоняется');
    ok(!is_dir(ROOT_DIR . '/plugins/p1-package'), 'отклонённый пакет не создаёт установленный каталог');
    DataFile::update(ROOT_DIR . '/config', fn(array $c) => array_merge($c, ['plugins' => ['p1-package']]));
    $valid = $package(['plugin.json' => '{"id":"p1-package","name":"Display Name"}', 'plugin.php' => '<?php']);
    eq('p1-package', $valid['name'] ?? null, 'идентификатор пакета сохраняется отдельно от названия');
    [$config] = DataFile::readWithLegacy(ROOT_DIR . '/config');
    ok(!in_array('p1-package', $config['plugins'], true), 'установленный пакет остаётся выключенным');
    ok($installer->delete('p1-package'), 'установленный пакет удаляется штатно');

    $themeInstaller = new ThemeInstaller();
    $zip = new ZipArchive();
    $zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('theme.json', '{"id":"p1-package-theme","name":"Test theme"}');
    $zip->close();
    clearstatcache();
    ok(isset($themeInstaller->install(['name' => 'theme.zip', 'tmp_name' => $archive, 'error' => UPLOAD_ERR_OK, 'size' => filesize($archive)])['error']),
        'тема без обязательных файлов отклонена');
    $zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('theme.json', '{"id":"p1-package-theme","name":"Test theme"}');
    $zip->addFromString('assets/style.css', 'body{}');
    foreach (['index','post','page','404'] as $template) $zip->addFromString($template . '.php', '<?php');
    $zip->close();
    clearstatcache();
    $themeResult = $themeInstaller->install(['name' => 'theme.zip', 'tmp_name' => $archive, 'error' => UPLOAD_ERR_OK, 'size' => filesize($archive)]);
    eq('p1-package-theme', $themeResult['name'] ?? null, 'полная тема принята');
    ok($themeInstaller->isValid('p1-package-theme'), 'установленная тема разрешена для активации');
    ok($themeInstaller->delete('p1-package-theme'), 'тема удалена');

}

mkdir(ROOT_DIR . '/themes/p1-theme/assets', 0755, true);
$style = ROOT_DIR . '/themes/p1-theme/assets/style.css';
file_put_contents($style, 'p {color:red}');
$mtime = filemtime($style);
$theme = new ThemeManager(['theme' => 'p1-theme', 'site_url' => 'https://s.ru']);
$assetBefore = $theme->themeObject()->asset('style.css');
file_put_contents($style, 'p {color:tan}');
touch($style, $mtime);
clearstatcache();
ok($assetBefore !== $theme->themeObject()->asset('style.css'), 'версия CSS зависит от содержимого даже при прежнем mtime');
eq('post', $theme->contentTemplate('missing-template', 'post'), 'пропавший шаблон материала заменяется базовым');
eq('page', $theme->contentTemplate('layout', 'page'), 'служебный шаблон не используется как страница');

section('Готовность релиза — проверка адресов и обновление индекса');
$file = ROOT_DIR . '/content/posts/2026-01-01-readiness-address.md';
file_put_contents($file, FrontmatterSerializer::serialize(['title'=>'Readiness', 'status'=>'draft',
    'category'=>'readiness-category'], 'fixture'));
$addressCms = new ContentManager($cfg);
ok($addressCms->postAddressTaken('readiness-category', 'readiness-address'), 'адрес черновика без явного slug занят');
ok(!$addressCms->postAddressTaken('readiness-category', 'readiness-address', basename($file)), 'собственный файл исключён из проверки коллизии');
eq(1, $addressCms->adminPostCounts()['readiness-category'] ?? 0, 'индекс содержит тестовую рубрику');
$addressCms->posts(0, ['status'=>'all']);
ok($addressCms->updatePostMeta(basename($file), ['category'=>'readiness-moved', 'status'=>'published']), 'метаданные изменены');
eq(0, $addressCms->adminPostCounts()['readiness-category'] ?? 0, 'старой рубрики больше нет в индексе того же экземпляра');
eq(1, $addressCms->adminPostCounts()['readiness-moved'] ?? 0, 'новая рубрика сразу доступна в индексе');
ok($addressCms->postAddressTaken('readiness-moved', 'readiness-address'), 'проверка адреса читает новое состояние файла');
ok($addressCms->deletePostFile(basename($file)), 'тестовый материал удалён');
eq(0, $addressCms->adminPostCounts()['readiness-moved'] ?? 0, 'удалённого материала нет в индексе');
ok(!$addressCms->postAddressTaken('readiness-moved', 'readiness-address'), 'освобождённый адрес больше не занят');

section('P2 — поиск, стабильные страницы, Unicode');
for ($i = 0; $i < 999; $i++) {
    writePost('p2-search-' . $i, ['title' => 'p2matrix ' . $i, 'status' => 'published',
        'date' => '2026-02-01'], 'fixture');
    if ($i === 0 || $i === 48 || $i === 49 || $i === 50) {
        $current = new SearchManager(new ContentManager($cfg));
        eq($i + 1, $current->page('p2matrix', 0)['total'], 'точный итог поиска ' . ($i + 1));
    }
}
writePage('p2-search-page', ['title' => 'p2matrix page', 'status' => 'published'], 'fixture');
writePage('p2-search-draft', ['title' => 'p2matrix draft', 'status' => 'draft'], 'private');
writePost('p2-search-private', ['title' => 'p2matrix private', 'status' => 'unlisted']);
$search = new SearchManager(new ContentManager($cfg));
eq(1000, $search->page('p2matrix', 0)['total'], 'все 1000 публичных совпадений, без черновиков');
$files = [];
for ($offset = 0; $offset < 1000; $offset += 50) {
    $result = $search->page('p2matrix', $offset);
    eq(50, count($result['posts']), '50 результатов на странице ' . (1 + $offset / 50));
    foreach ($result['posts'] as $post) $files[] = $post->filePath;
}
eq(1000, count(array_unique($files)), 'нет дублей между 20 страницами');
ok(in_array(ROOT_DIR . '/content/pages/p2-search-page.md', $files, true), 'статическая страница доступна поиску');
eq(0, $search->page('p2matrix-inexistent', 0)['total'], 'пустой поиск');
$searchCache = new CacheManager(['cache_enabled' => true]);
$cachedSearch = fn() => new SearchManager(new ContentManager($cfg, $searchCache), $searchCache);
writePost('p2-search-0', ['title' => 'p2matrix 0', 'status' => 'published', 'date' => '2026-02-01'], 'Unique body Alpha');
writePost('p2-search-private', ['title' => 'p2matrix private', 'status' => 'unlisted'], 'Unique body Alpha');
writePage('p2-search-page', ['title' => 'p2matrix page', 'status' => 'published'], 'Unique body Alpha');
$paths = fn($result) => array_map(fn($p) => $p->filePath, $result['posts']);
$expected = $paths((new SearchManager(new ContentManager($cfg)))->page('unique body alpha', 0));
eq(2, count($expected), 'полнотекстовое совпадение в посте и странице, без скрытого поста');
eq($expected, $paths($cachedSearch()->page('unique body alpha', 0)), 'холодный поисковый кэш сохраняет ранжирование');
eq($expected, $paths($cachedSearch()->page('unique body alpha', 0)), 'прогретый поисковый кэш сохраняет все совпадения');
$searchFiles = glob(ROOT_DIR . '/cache/search-bodies-*.php') ?: [];
$beforeHashes = array_map(fn($file) => hash_file('sha256', $file), $searchFiles);
$edited = ROOT_DIR . '/content/posts/p2-search-0.md';
$mtime = filemtime($edited);
file_put_contents($edited, str_replace('Alpha', 'Bravo', file_get_contents($edited)));
touch($edited, $mtime);
eq(1, $cachedSearch()->page('unique body alpha', 0)['total'], 'внешняя правка удаляет старое полнотекстовое совпадение');
eq(1, $cachedSearch()->page('unique body bravo', 0)['total'], 'внешняя правка того же размера сразу находится');
$changedChunks = 0;
foreach ($searchFiles as $i => $chunk) if ($beforeHashes[$i] !== hash_file('sha256', $chunk)) $changedChunks++;
eq(1, $changedChunks, 'изменение поста обновляет только одну часть поискового кэша');
writePost('p2-search-0', ['title' => 'p2matrix 0', 'status' => 'draft', 'date' => '2026-02-01'], 'Unique body Bravo');
eq(0, $cachedSearch()->page('unique body bravo', 0)['total'], 'после снятия с публикации текст исчезает из поиска');
$reading = new Post(['title' => 'Чтение'], str_repeat('слово ', 1000), 'reading.md');
eq(5, $reading->readingMinutes(), '1000 слов Unicode — 5 минут');

section('Market P1 — корзина, доработка, отзыв ссылки');
$marketCms = new ContentManager($cfg);
$marketController = new PostController($marketCms, new Security($cfg), $cfg);
$marketUser = ['role' => 'admin', 'username' => 'admin'];
$marketAuthor = ['role' => 'author', 'username' => 'petya'];
$marketFile = 'market-page.md';
writePage('market-page', ['title' => 'Market page', 'status' => 'published', 'author' => 'admin'], 'original');
$edit = $marketController->editorData($marketFile, $marketUser, 'page', true);
$form = ['type' => 'page', 'file' => $marketFile, 'title' => 'Market page', 'slug' => 'market-page', 'status' => 'working',
    'content' => 'proposed', 'author' => 'admin', 'edit_version' => $edit['editVersion'], 'work_version' => ''];
ok(isset($marketController->save($form, $marketUser)['filename']), 'опубликованная страница принимает Доработку');
$edit = $marketController->editorData($marketFile, $marketUser, 'page', true);
eq('working', $edit['meta']['status'], 'доработка отображается в редакторе');
eq('original', trim($marketCms->page('market-page')->rawBody()), 'публичная страница не меняется');
$state = MaterialDraft::read('page', $marketFile);
$state['share'] = ['token' => str_repeat('a', 64), 'expires' => time() + 1, 'raw' => $state['draft']['raw']];
ok(MaterialDraft::write('page', $marketFile, $state), 'ссылка на сохранённую доработку записана');
ok(MaterialDraft::shared('page', $marketFile, str_repeat('a', 64)) !== null, 'действующая ссылка доступна');
$state['share']['expires'] = time() - 1;
MaterialDraft::write('page', $marketFile, $state);
eq(null, MaterialDraft::shared('page', $marketFile, str_repeat('a', 64)), 'истёкшая ссылка недоступна');
MaterialDraft::prune();
ok(isset(MaterialDraft::read('page', $marketFile)['draft']) && !isset(MaterialDraft::read('page', $marketFile)['share']), 'очистка ссылки сохраняет доработку');
// Simulate an independent live edit. The persisted working copy can never silently replace it.
writePage('market-page', ['title' => 'Market page', 'status' => 'published', 'author' => 'admin'], 'external');
$edit = $marketController->editorData($marketFile, $marketUser, 'page', true);
ok($edit['workConflict'], 'редактор показывает изменение опубликованной версии');
$form['status'] = 'published'; $form['work_version'] = $edit['workVersion']; $form['edit_version'] = $edit['editVersion'];
ok(isset($marketController->save($form, $marketUser)['error']), 'публикация устаревшей доработки без подтверждения отклонена');
$form['rebase_work'] = '1';
ok(isset($marketController->save($form, $marketUser)['filename']), 'после подтверждения новая редакция опубликована');
ok(!isset(MaterialDraft::read('page', $marketFile)['draft']), 'сохранённая доработка очищена после публикации');
$fresh = new ContentManager($cfg);
ok(TrashManager::move('page', $marketFile, $fresh), 'страница с историей помещена в корзину');
$items = TrashManager::all('page', $marketUser);
$item = array_values(array_filter($items, fn($i) => $i['file'] === $marketFile))[0];
ok(!TrashManager::allowed($item, $marketAuthor), 'автор не может восстановить страницу');
ok(in_array($marketFile, array_column(TrashManager::all('', $marketUser), 'file'), true), 'общая корзина содержит страницу');
ok(!in_array($marketFile, array_column(TrashManager::all('', $marketAuthor), 'file'), true), 'общая корзина не раскрывает страницу автору');
writePage('market-page', ['title' => 'Collision', 'status' => 'draft'], 'keep');
ok(!TrashManager::restore($item, new ContentManager($cfg), $cfg), 'занятый адрес блокирует восстановление');
eq('keep', trim((new ContentManager($cfg))->page('market-page')->rawBody()), 'конфликт не меняет чужую страницу');
unlink(ROOT_DIR . '/content/pages/' . $marketFile);
ok(TrashManager::restore($item, new ContentManager($cfg), $cfg), 'свободный адрес позволяет восстановить материал');
eq('draft', (new ContentManager($cfg))->page('market-page')->status, 'восстановление не публикует страницу');
ok((new RevisionManager($cfg))->all('page', $marketFile) !== [], 'история восстановлена вместе со страницей');
ok(TrashManager::move('page', $marketFile, new ContentManager($cfg)), 'страница снова помещена в корзину');
$items = TrashManager::all('page', $marketUser);
$item = array_values(array_filter($items, fn($i) => $i['file'] === $marketFile))[0];
$trashDir = ROOT_DIR . '/content/trash/' . $item['id'];
DataFile::write($trashDir . '/item.php', ['type' => 'page', 'file' => $marketFile, 'deleted' => time() - TrashManager::TTL - 1]);
ok(!TrashManager::restore(TrashManager::read($item['id']), new ContentManager($cfg), $cfg), 'после 30 дней восстановить материал нельзя');
TrashManager::prune();
ok(!is_dir($trashDir), 'автоматическая очистка удаляет просроченный материал');
writePage('market-page', ['title' => 'Old', 'status' => 'draft'], 'old');
ok(TrashManager::move('page', $marketFile, new ContentManager($cfg)), 'материал для окончательного удаления помещён в корзину');
$item = array_values(array_filter(TrashManager::all('page', $marketUser), fn($i) => $i['file'] === $marketFile))[0];
writePage('market-page', ['title' => 'New', 'status' => 'published'], 'new');
ok(TrashManager::purge($item['id']), 'окончательное удаление прошло');
eq(null, TrashManager::read($item['id']), 'окончательно удалённый материал не восстанавливается');
eq('new', trim((new ContentManager($cfg))->page('market-page')->rawBody()), 'новый материал по прежнему адресу не затронут');
ok(!TrashManager::purge('../pages'), 'произвольный путь для окончательного удаления отклонён');


echo "\n";
if ($GLOBALS['__f'] === 0) {
    echo "\033[32mManagers: все {$GLOBALS['__t']} проверок прошли ✓\033[0m\n";
    exit(0);
}
echo "\033[31mManagers: {$GLOBALS['__f']} из {$GLOBALS['__t']} упали ✗\033[0m\n";
exit(1);
