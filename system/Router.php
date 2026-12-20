<?php
declare(strict_types=1);

/**
 * Разбор URL и диспетчеризация запросов.
 * Алгоритм (раздел 7.3 ТЗ):
 *  1. /rss.xml / /sitemap.xml
 *  2. /tag/...
 *  3. /admin/...
 *  4. /media/...
 *  5. Один сегмент → искать в pages, иначе как категория
 *  6. Два сегмента → пост по category + slug
 *  7. 404
 */
class Router
{
    private array $config;
    private ContentManager $cms;
    private ThemeManager $theme;
    private ?CacheManager $cache;
    // Фронт-сессия вошедшего пользователя (мемоизация, чтобы session_start один раз)
    private bool $frontChecked = false;
    private ?array $frontUser = null;
    private ?Security $frontSecurity = null;

    public function __construct(array $config, ContentManager $cms, ThemeManager $theme, ?CacheManager $cache = null)
    {
        $this->config = $config;
        $this->cms    = $cms;
        $this->theme  = $theme;
        $this->cache  = $cache;
    }

    public function dispatch(): void
    {
        $uri = $this->getUri();
        $segments = $this->parseSegments($uri);
        // HTML должен проходить через CMS для актуального контента и учёта просмотров.
        // Внутренний файловый кэш продолжает работать.
        if ($this->cspApplies($segments)) {
            Security::preventCaching();
        }

        // Режим обслуживания: гостю — 503 и exit внутри handleMaintenance;
        // вошедшему админу метод просто возвращается, и обработка продолжается
        // как обычно (иначе у админа был бы пустой экран и лок-аут из настроек).
        if (!empty($this->config['maintenance_mode'])) {
            $this->handleMaintenance();
        }

        if ($this->servePageCache($uri, $segments)) {
            return;
        }

        // Мимо кэша страница выводится потоком, а для CSP нужен готовый HTML:
        // отпечатки инлайн-скриптов считаются по содержимому страницы (см. Csp).
        // Буфер нужен только ради этого и снимается сразу.
        if ($this->cspApplies($segments)) {
            ob_start();
            $this->route($uri, $segments);
            $html = (string)ob_get_clean();
            $this->sendCsp($html);
            echo $html;
        } else {
            $this->route($uri, $segments);
        }
        $this->trackIfCountable($uri);
    }

    /**
     * Нужен ли нашей политике этот маршрут.
     * Админка шлёт свой строгий CSP с nonce (её страницы не кэшируются) —
     * перекрывать его фронтовым нельзя: header() затрёт админский.
     * Медиа и фиды — не HTML, скриптов там нет.
     */
    private function cspApplies(array $segments): bool
    {
        $first     = $segments[0] ?? '';
        $adminPath = (string)($this->config['admin_path'] ?? 'admin');
        return !str_ends_with((string)end($segments), '.xml') && !in_array($first, [$adminPath, 'media'], true);
    }

    /** Отправить Content-Security-Policy, собранный под конкретную страницу */
    private function sendCsp(string $html): void
    {
        if (headers_sent()) return;
        header('Content-Security-Policy: ' . Csp::header($this->config, $html));
    }

    /**
     * Статистика просмотров (раздел 10.1 ТЗ): только успешные GET-ответы
     * контентных страниц от гостей-людей. Никаких персональных данных.
     */
    private function trackIfCountable(string $uri): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') return;
        if (http_response_code() !== 200) return;

        // Служебные разделы не считаем
        $adminPath = (string)($this->config['admin_path'] ?? 'admin');
        $first = explode('/', trim($uri, '/'))[0] ?? '';
        if (str_ends_with(rtrim($uri, '/'), '.xml') || in_array($first, [$adminPath, 'media', 'preview', 'search'], true)) {
            return;
        }

        // Вошедшие в админку и боты не считаются
        if (!empty($_COOKIE[session_name()])) return;
        $ua = strtolower((string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
        if ($ua === '' || preg_match('/bot|crawl|spider|slurp|preview|curl|wget|httpclient|python/', $ua)) {
            return;
        }

        // IP + UA уходят в StatsManager только как сырьё для суточного хэша —
        // ни то, ни другое в файл статистики не попадает (см. шапку класса)
        $visitor = (string)($_SERVER['REMOTE_ADDR'] ?? '') . '|' . $ua;

        (new StatsManager())->track($uri, $visitor);
    }

    /**
     * Полностраничный HTML-кэш для гостей.
     * Возвращает true, если ответ отдан (из кэша или отрендерен и закэширован).
     */
    private function servePageCache(string $uri, array $segments): bool
    {
        if ($this->cache === null || !$this->cache->isEnabled()) return false;
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') return false;

        $first     = $segments[0] ?? '';
        $adminPath = $this->config['admin_path'] ?? 'admin';
        // Мимо кэша: админка, медиа, RSS/sitemap (свои заголовки), авторизованные
        if ($first === $adminPath || $first === 'media') return false;
        if ($first === '' && (string)($this->config['homepage'] ?? '') !== '') return false;
        if (str_ends_with((string)end($segments), '.xml')) return false;
        // Предпросмотр и поиск зависят от query string, а ключ кэша — только путь
        if ($first === 'preview' || $first === 'search') return false;
        if (!empty($_COOKIE[session_name()])) return false;
        $sig = $this->cms->contentSignature($this->theme->signatureDirs());
        // Ключ кэша учитывает язык интерфейса (кука deeno_lang), чтобы RU- и
        // EN-версии страницы не перезатирали друг друга в кэше.
        $lang     = (string)($_COOKIE['deeno_lang'] ?? '');
        $cacheKey = in_array($lang, ['ru', 'en'], true) ? $uri . '@' . $lang : $uri;
        $hit = $this->cache->getPage($cacheKey, $sig);
        if ($hit !== null) {
            http_response_code((int)$hit['status']);
            // Отпечатки считаются по тому же HTML, что уходит посетителю, —
            // поэтому закэшированная страница получает корректный CSP без
            // хранения чего-либо дополнительного рядом с кэшем.
            $this->sendCsp((string)$hit['html']);
            echo $hit['html'];
            $this->trackIfCountable($uri);
            return true;
        }

        ob_start();
        $this->route($uri, $segments);
        $html = (string)ob_get_clean();
        $this->sendCsp($html);
        echo $html;

        // Кэшируем только успешные ответы: 404 не пишем,
        // чтобы перебором мусорных URL нельзя было забить диск
        if (http_response_code() === 200 && $html !== '') {
            $this->cache->setPage($cacheKey, $sig, 200, $html);
        }
        $this->trackIfCountable($uri);
        return true;
    }

    // ----------------------------------------------------------------

    private function getUri(): string
    {
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        // Убираем query string
        $pos = strpos($uri, '?');
        if ($pos !== false) {
            $uri = substr($uri, 0, $pos);
        }
        // Нормализация: trailing slash
        if ($uri !== '/' && !str_ends_with($uri, '/')) {
            $uri .= '/';
        }
        return $uri;
    }

    private function parseSegments(string $uri): array
    {
        $trimmed = trim($uri, '/');
        if ($trimmed === '') return [];
        return explode('/', $trimmed);
    }

    private function route(string $uri, array $segments): void
    {
        $count = count($segments);

        // 1. Служебные файлы
        // /rss.xml обслуживает плагин «rss» (маршрут регистрируется им самим),
        // поэтому здесь остался только sitemap.
        if ($uri === '/sitemap.xml/' || $uri === '/sitemap.xml') {
            $this->handleSitemap();
            return;
        }

        // 2. Главная страница (+ пагинация /page/2/)
        if ($count === 0) {
            // Если в настройках выбрана статическая страница как главная — показываем её.
            // Лента постов при этом остаётся доступной на /page/1/, /page/2/…
            $home = (string)($this->config['homepage'] ?? '');
            if ($home !== '' && ($hp = $this->cms->page($home)) !== null && $this->isPubliclyVisible($hp)) {
                $this->renderPage($hp);
                return;
            }
            $this->handleHome(1);
            return;
        }
        if ($count === 2 && $segments[0] === 'page' && is_numeric($segments[1])) {
            $this->handleHome((int)$segments[1]);
            return;
        }

        // 2a. Поиск
        if ($segments[0] === 'search') {
            $this->handleSearch();
            return;
        }

        // 3. Теги
        if ($segments[0] === 'tag') {
            $tag = rawurldecode($segments[1] ?? '');
            $this->handleTag($tag, $this->pageArg($segments, 2));
            return;
        }

        // 3'. Страницы автора: /author/<логин>/ (+ /page/2/)
        if ($segments[0] === 'author') {
            $this->handleAuthor($segments[1] ?? '', $this->pageArg($segments, 2));
            return;
        }

        // 3a. Живой предпросмотр текущего содержимого редактора (POST формы, без сохранения)
        if ($segments[0] === 'preview' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            $this->handleLivePreview();
            return;
        }

        // 3b. Предпросмотр черновика по секретной ссылке (GET)
        if ($segments[0] === 'preview' && $count === 2 && $segments[1] === 'shared' && isset($_GET['type'])) {
            $this->handleSharedPreview();
            return;
        }
        if ($segments[0] === 'preview' && $count === 2) {
            $this->handlePreview($segments[1]);
            return;
        }

        // 4. Админка — передаётся в admin/index.php
        $adminPath = $this->config['admin_path'] ?? 'admin';
        if ($segments[0] === $adminPath) {
            $this->handleAdmin();
            return;
        }

        // 5. Медиафайлы — отдаём напрямую через Apache, но обработаем на случай
        if ($segments[0] === 'media') {
            $this->handleMedia($segments);
            return;
        }

        // 5a. Приставки адресов (Настройки → SEO). Пока обе пусты — раздел
        // молчит и всё работает как раньше.
        if ($this->routeCategoryPath($segments)) {
            return;
        }

        // 6. Пагинация категории: /category/page/2/
        if ($count === 3 && $segments[1] === 'page' && is_numeric($segments[2])) {
            // Год выигрывает у категории, только если категории с таким именем нет
            if ($this->isArchiveYear($segments[0])) {
                $this->handleArchive((int)$segments[0], null, (int)$segments[2]);
                return;
            }
            if (($this->categoryPrefix() !== '' || (new CategoryManager())->get($segments[0])['parent'] !== '')
                && $this->categoryExists($segments[0])) {
                $this->redirect301($this->categoryUrl($segments[0], (int)$segments[2]));
                return;
            }
            $this->handleCategory($segments[0], (int)$segments[2]);
            return;
        }

        // 6a. Архив месяца: /2026/09/ (+ /page/2/). Стоит выше разбора поста,
        // потому что месяц — две цифры, а slug поста таким не бывает; год при
        // этом всё равно проверяется на конфликт с категорией
        if (($count === 2 || ($count === 4 && $segments[2] === 'page' && is_numeric($segments[3])))
            && $this->isArchiveYear($segments[0]) && preg_match('/^(0[1-9]|1[0-2])$/', $segments[1]) === 1) {
            $this->handleArchive((int)$segments[0], (int)$segments[1], $count === 4 ? (int)$segments[3] : 1);
            return;
        }

        // 7. Один сегмент
        if ($count === 1) {
            $slug = $segments[0];
            // Проверяем страницы (черновик-страница по прямой ссылке — не показываем)
            $page = $this->cms->page($slug);
            if ($page !== null && $this->isPubliclyVisible($page)) {
                $this->renderPage($page);
                return;
            }
            // Приставка задана, а пришли по старому адресу рубрики — 301
            if (($this->categoryPrefix() !== '' || (new CategoryManager())->get($slug)['parent'] !== '') && $this->categoryExists($slug)) {
                $this->redirect301($this->categoryUrl($slug));
                return;
            }
            // Архив года — только если категории с таким именем нет
            if ($this->isArchiveYear($slug)) {
                $this->handleArchive((int)$slug, null, 1);
                return;
            }
            // Иначе — список категории
            $this->handleCategory($slug, 1);
            return;
        }

        // 8. Два сегмента: category/slug
        if ($count === 2) {
            $post = $this->cms->postBySlug($segments[0], $segments[1]);
            // Публично по прямой ссылке — только published/sticky/unlisted.
            // Черновики и ещё не наступившие отложенные — 404 (смотрятся через /preview/токен).
            if ($post !== null && $this->isPubliclyVisible($post)) {
                // Приставка задана — старый адрес поста уводим на новый
                if ($this->postPrefix() !== '' || (new CategoryManager())->get($segments[0])['parent'] !== '') {
                    $this->redirect301($post->url());
                    return;
                }
                $this->renderPost($post);
                return;
            }
        }

        // 9. Вложенная страница (parent/slug)
        if ($count === 2) {
            $page = $this->cms->page($segments[0] . '-' . $segments[1]);
            if ($page !== null && $this->isPubliclyVisible($page)) {
                $this->renderPage($page);
                return;
            }
        }

        $this->handle404();
    }

    // ----------------------------------------------------------------
    // Обработчики
    // ----------------------------------------------------------------

    private function handleHome(int $page): void
    {
        $perPage = (int)($this->config['posts_per_page'] ?? 10);
        $all     = $this->cms->posts(0);
        if (($this->config['theme'] ?? '') === 'deeno-docs') {
            $groups = ContentManager::documentationGroups($all,
                (string)($this->config['category_order'] ?? 'alpha'), (string)($this->config['article_order'] ?? 'manual'));
            $all = array_merge([], ...array_values($groups));
        }
        $total   = count($all);

        if ($page < 1 || ($page > 1 && ($page - 1) * $perPage >= $total)) {
            $this->handle404();
            return;
        }

        $posts = array_slice($all, ($page - 1) * $perPage, $perPage);
        $site  = $this->siteObject();

        $paginationUrl = $this->paginationUrl($site->url . '/', !empty($this->config['homepage']));
        $this->theme->render('index', compact('posts', 'site', 'page', 'total', 'perPage', 'paginationUrl')
            + $this->commonVars());
    }

    private function handleSearch(): void
    {
        $query = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
        $page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($page === false || $page > intdiv(PHP_INT_MAX, 50)) {
            $this->handle404();
            return;
        }
        $perPage = 50;
        $search = new SearchManager($this->cms, $this->cache);
        $result = $search->page($query, ($page - 1) * $perPage, $perPage);
        $posts = $result['posts'];
        $total = $result['total'];
        if ($page > 1 && !$posts) {
            $this->handle404();
            return;
        }
        $site = $this->siteObject();
        $paginationUrl = fn(int $n): string => $site->url . '/search/?' . http_build_query(
            ['q' => $query] + ($n > 1 ? ['page' => $n] : []), '', '&', PHP_QUERY_RFC3986
        );
        $this->theme->render('index', compact('posts', 'site', 'page', 'total', 'perPage', 'paginationUrl') + [
            'searchQuery' => $query,
        ] + $this->commonVars(['noindex' => true, 'title' => 'Поиск']));
    }

    private function paginationUrl(string $base, bool $explicitFirst = false): Closure
    {
        return fn(int $n): string => $n === 1 && !$explicitFirst ? $base : $base . 'page/' . $n . '/';
    }

    private function handleCategory(string $category, int $page): void
    {
        $perPage = (int)($this->config['posts_per_page'] ?? 10);
        // Post::DEFAULT_CATEGORY — виртуальная категория постов без category (так строит
        // URL Post::url()), поэтому сравниваем по той же логике, а не по буквальному полю
        $all = array_values(array_filter(
            $this->cms->posts(),
            fn(Post $p) => ($p->category !== '' ? $p->category : Post::DEFAULT_CATEGORY) === $category
        ));
        if (($this->config['theme'] ?? '') === 'deeno-docs') {
            $all = ContentManager::orderPostsBy($all, (string)($this->config['article_order'] ?? 'manual'));
        }
        $total = count($all);

        // Категория существует, если есть посты ИЛИ явно заведены метаданные
        // (создана в админке без единого поста — пустой архив, а не 404)
        $categories = new CategoryManager();
        $exists     = $total > 0 || $categories->exists($category);
        $pageValid  = $total > 0
            ? ($page >= 1 && ($page - 1) * $perPage < $total)
            : ($page === 1);

        if (!$exists || !$pageValid) {
            $this->handle404();
            return;
        }

        $offset  = ($page - 1) * $perPage;
        $posts   = array_slice($all, $offset, $perPage);
        $site    = $this->siteObject();
        $meta    = $categories->get($category);

        $categoryTitle       = $meta['title'];
        $categoryDescription = $meta['description'];
        $paginationUrl = $this->paginationUrl($this->categoryUrl($category));

        $this->theme->render(
            'index',
            compact('posts', 'site', 'category', 'categoryTitle', 'categoryDescription', 'page', 'total', 'perPage', 'paginationUrl')
                + $this->commonVars(['title' => $categoryTitle, 'description' => $categoryDescription])
        );
    }

    /**
     * Существует ли рубрика с таким слагом. Как в handleCategory(): она есть,
     * если у неё есть посты ИЛИ заведены метаданные в админке. Одного
     * CategoryManager мало — рубрика живёт в поле `category` постов, а
     * метаданные к ней необязательны.
     */
    private function categoryExists(string $slug): bool
    {
        if ($slug === '') {
            return false;
        }
        if ((new CategoryManager())->exists($slug)) {
            return true;
        }
        foreach ($this->cms->posts(0, ['status' => 'all']) as $post) {
            if (($post->category !== '' ? $post->category : Post::DEFAULT_CATEGORY) === $slug) {
                return true;
            }
        }
        return false;
    }

    /** Приставка адресов постов из настроек ('' — без приставки) */
    private function postPrefix(): string
    {
        return ContentManager::normalizePrefix($this->config['post_prefix'] ?? '');
    }

    /** Приставка адресов рубрик из настроек ('' — без приставки) */
    private function categoryPrefix(): string
    {
        return ContentManager::normalizePrefix($this->config['category_prefix'] ?? '');
    }

    /** Адрес рубрики с учётом приставки — зеркало Post::categoryUrl() */
    private function categoryUrl(string $slug, int $page = 1): string
    {
        $base = rtrim((string)($this->config['site_url'] ?? ''), '/');
        $url = $base . (new CategoryManager())->urlPath($slug, $this->categoryPrefix());
        return $page > 1 ? $url . 'page/' . $page . '/' : $url;
    }

    private function redirect301(string $to): void
    {
        header('Location: ' . $to, true, 301);
    }

    /** Вложенные разделы, записи и старые адреса с приставками. */
    private function routeCategoryPath(array $segments): bool
    {
        $manager = new CategoryManager();
        $catPrefix = $this->categoryPrefix();
        $postPrefix = $this->postPrefix();
        $path = '/' . implode('/', $segments) . '/';

        $category = $segments;
        $page = 1;
        if (count($category) >= 3 && $category[count($category) - 2] === 'page'
            && is_numeric(end($category))) {
            $page = (int)array_pop($category);
            array_pop($category);
        }
        $categoryPath = '/' . implode('/', $category) . '/';
        if ($catPrefix === '' || ($category[0] ?? '') === $catPrefix) {
            if ($catPrefix !== '') array_shift($category);
            $slug = (string)end($category);
            if ($slug !== '' && (count($category) > 1 || $catPrefix !== '')) {
                if ($manager->urlPath($slug, $catPrefix) === $categoryPath && $this->categoryExists($slug)) {
                    $this->handleCategory($slug, $page);
                    return true;
                }
                // Старый короткий адрес с приставкой.
                if (count($category) === 1 && $catPrefix !== '' && $manager->get($slug)['parent'] !== '') {
                    $this->redirect301($this->categoryUrl($slug, $page));
                    return true;
                }
            }
        }

        $article = $segments;
        if ($postPrefix === '' || ($article[0] ?? '') === $postPrefix) {
            if ($postPrefix !== '') array_shift($article);
            if (count($article) >= 2 && (count($article) > 2 || $postPrefix !== '')) {
                $slug = (string)array_pop($article);
                $cat = (string)end($article);
                $post = $this->cms->postBySlug($cat, $slug);
                if ($post !== null && $this->isPubliclyVisible($post)) {
                    if ($manager->urlPath($cat, $postPrefix) . $slug . '/' === $path) {
                        $this->renderPost($post);
                        return true;
                    }
                    // До вложенности с приставкой использовался только слаг категории.
                    if (count($article) === 1 && $postPrefix !== '') {
                        $this->redirect301($post->url());
                        return true;
                    }
                }
            }
        }
        // Включение SEO-приставок не делает прежние вложенные адреса недоступными.
        if ($catPrefix !== '' && ($segments[0] ?? '') !== $catPrefix && count($category) > 1) {
            $slug = (string)end($category);
            if ($manager->urlPath($slug) === $categoryPath && $this->categoryExists($slug)) {
                $this->redirect301($this->categoryUrl($slug, $page));
                return true;
            }
        }
        if ($postPrefix !== '' && ($segments[0] ?? '') !== $postPrefix && count($segments) > 2) {
            $article = $segments;
            $slug = (string)array_pop($article);
            $cat = (string)end($article);
            if ($manager->urlPath($cat) . $slug . '/' === $path) {
                $post = $this->cms->postBySlug($cat, $slug);
                if ($post !== null && $this->isPubliclyVisible($post)) {
                    $this->redirect301($post->url());
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Номер страницы из хвоста сегментов: […, 'page', '2'] → 2.
     * $from — с какого сегмента искать пару page/N.
     */
    private function pageArg(array $segments, int $from): int
    {
        if (($segments[$from] ?? '') === 'page' && is_numeric($segments[$from + 1] ?? '')) {
            return (int)$segments[$from + 1];
        }
        return 1;
    }

    /**
     * Похож ли сегмент на год архива. Четыре цифры — ещё не повод: у сайта
     * может быть категория «2026», и она была тут раньше архивов, поэтому
     * при совпадении выигрывает категория.
     */
    private function isArchiveYear(string $segment): bool
    {
        if (preg_match('/^\d{4}$/', $segment) !== 1) {
            return false;
        }
        $year = (int)$segment;
        if ($year < 1970 || $year > 2999) {
            return false;
        }
        return !$this->categoryExists($segment);
    }

    /**
     * Лента одного автора: /author/<логин>/.
     * Автор существует, если у него есть видимые посты — иначе 404: список
     * заведённых логинов посторонним знать незачем.
     */
    private function handleAuthor(string $username, int $page): void
    {
        $perPage = (int)($this->config['posts_per_page'] ?? 10);
        $all     = $username !== '' ? $this->cms->posts(0, ['author' => $username]) : [];
        $total   = count($all);

        if ($total === 0 || $page < 1 || ($page > 1 && ($page - 1) * $perPage >= $total)) {
            $this->handle404();
            return;
        }

        // Имя для заголовка берём из профиля, но самого профиля теме не отдаём:
        // email и роль на публичной странице не нужны
        $profile    = (new UserManager())->find($username);
        $authorName = trim((string)($profile['display_name'] ?? '')) ?: $username;

        $posts = array_slice($all, ($page - 1) * $perPage, $perPage);
        $site  = $this->siteObject();
        $author = ['username' => $username, 'name' => $authorName];
        $paginationUrl = $this->paginationUrl($site->url . '/author/' . rawurlencode($username) . '/');

        $this->theme->render('index', compact('posts', 'site', 'author', 'page', 'total', 'perPage', 'paginationUrl')
            + $this->commonVars(['title' => $authorName]));
    }

    /**
     * Архив по дате: /2026/ и /2026/09/.
     * Пустой архив — 404: ссылок на него ниоткуда нет, а пустая страница
     * с датой выглядит как поломка.
     */
    private function handleArchive(int $year, ?int $month, int $page): void
    {
        $perPage = (int)($this->config['posts_per_page'] ?? 10);
        $filters = ['year' => $year] + ($month !== null ? ['month' => $month] : []);
        $all     = $this->cms->posts(0, $filters);
        $total   = count($all);

        if ($total === 0 || $page < 1 || ($page > 1 && ($page - 1) * $perPage >= $total)) {
            $this->handle404();
            return;
        }

        $posts = array_slice($all, ($page - 1) * $perPage, $perPage);
        $site  = $this->siteObject();
        // Подпись архива формируем здесь: в теме нет ни локали, ни настроек
        $title   = $month !== null
            ? Lang::monthName($month, (string)($this->config['language'] ?? 'ru')) . ' ' . $year
            : (string)$year;
        $archive = ['year' => $year, 'month' => $month, 'title' => $title];
        $paginationUrl = $this->paginationUrl($site->url . '/' . $year . '/' . ($month !== null ? sprintf('%02d', $month) . '/' : ''));

        $this->theme->render('index', compact('posts', 'site', 'archive', 'page', 'total', 'perPage', 'paginationUrl')
            + $this->commonVars(['title' => $title]));
    }

    private function handleTag(string $tag, int $page): void
    {
        $all = $this->cms->posts(0, ['tag' => $tag]);
        $perPage = (int)($this->config['posts_per_page'] ?? 10);
        $total = count($all);

        // Несуществующий тег — 404, а не пустой список
        if ($tag === '' || $total === 0 || $page < 1 || ($page - 1) * $perPage >= $total) {
            $this->handle404();
            return;
        }

        $site  = $this->siteObject();

        $posts = array_slice($all, ($page - 1) * $perPage, $perPage);
        $paginationUrl = $this->paginationUrl($site->url . '/tag/' . rawurlencode($tag) . '/');
        $this->theme->render('index', compact('posts', 'site', 'tag', 'page', 'total', 'perPage', 'paginationUrl')
            + $this->commonVars(['title' => $tag]));
    }

    /**
     * Пользователь админки на фронте (in-page edit).
     * Гостям сессию не создаём — только если cookie уже есть.
     */
    private function frontEditor(): ?array
    {
        if ($this->frontChecked) {
            return $this->frontUser;
        }
        $this->frontChecked = true;
        if (empty($_COOKIE[session_name()])) {
            return $this->frontUser = null;
        }
        $this->frontSecurity = new Security($this->config);
        $this->frontSecurity->startSession();
        return $this->frontUser = $this->frontSecurity->currentUser();
    }

    /** URL редактора для материала, если смотрит вошедший пользователь */
    private function editUrlFor(Post $post, string $type): ?string
    {
        if ($this->frontEditor() === null) {
            return null;
        }
        $adminPath = (string)($this->config['admin_path'] ?? 'admin');
        $section   = $type === 'page' ? 'pages' : 'posts';
        return '/' . $adminPath . '/' . $section . '/edit/?file=' . urlencode(basename($post->filePath));
    }

    /** Виден ли пост публично по прямой ссылке (не в списках — там свой фильтр). */
    private function isPubliclyVisible(Post $post): bool
    {
        return $post->isPubliclyVisible();
    }

    private function renderPost(Post $post, array $extra = []): void
    {
        $site = $this->siteObject();
        $extra['editUrl'] = $extra['editUrl'] ?? $this->editUrlFor($post, 'post');
        $this->theme->render($this->theme->contentTemplate($post->template, 'post'), compact('post', 'site')
            + $extra + $this->commonVars(!empty($extra['isPreview']) ? ['noindex' => true, 'preview' => true] : []));
    }

    private function renderPage(Post $page, array $extra = []): void
    {
        $site = $this->siteObject();
        $tpl = $this->theme->contentTemplate($page->template, 'page');
        $this->theme->render($tpl, ['post' => $page, 'page' => $page, 'site' => $site,
                'editUrl' => $extra['editUrl'] ?? $this->editUrlFor($page, 'page')]
            + $extra + $this->commonVars(!empty($extra['isPreview']) ? ['noindex' => true, 'preview' => true] : []));
    }

    private function handle404(): void
    {
        // Перед 404 — проверка 301-редиректов (смена slug/категории)
        $path     = (string)(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
        $redirect = (new RedirectManager())->find($path);
        if ($redirect !== null) {
            http_response_code(301);
            header('Location: ' . (str_ends_with($redirect, '.xml/') ? rtrim($redirect, '/') : $redirect));
            return;
        }

        // Маршруты плагинов: сюда запрос доходит, только если ядро ничего не
        // нашло, — поэтому плагин добавляет свои URL, но перебить существующий
        // адрес сайта (пост, страницу, категорию) не может.
        if (PluginManager::dispatch($this->parseSegments($this->getUri()))) {
            return;
        }

        http_response_code(404);
        $site = $this->siteObject();
        $this->theme->render('404', compact('site')
            + $this->commonVars(['noindex' => true, 'title' => '404']));
    }

    /** Общие переменные каждого рендера: $cms, $theme, $seo */
    private function commonVars(array $seoCtx = []): array
    {
        // Данные для drag-and-drop расстановки — только вошедшему admin/editor.
        // Флаги manualPosts/manualSections говорят теме, что можно двигать: при
        // сортировке по алфавиту или датам порядок пересчитывается при каждом
        // рендере, поэтому расставлять руками нечего — остаётся только перенос
        // статьи в другой раздел (он меняет категорию и работает всегда).
        $reorder = null;
        $fu = $this->frontEditor();
        if ($fu !== null && in_array((string)($fu['role'] ?? ''), ['admin', 'editor'], true) && $this->frontSecurity !== null) {
            $adminPath = (string)($this->config['admin_path'] ?? 'admin');
            $reorder = [
                'url'            => '/' . $adminPath . '/reorder/',
                'csrf'           => $this->frontSecurity->csrfToken(),
                'version'        => $this->cms->structureVersionForView(),
                'manualPosts'    => (string)($this->config['article_order'] ?? 'manual') === 'manual',
                'manualSections' => (string)($this->config['category_order'] ?? 'alpha') === 'manual',
            ];
        }
        return [
            'cms'     => $this->cms,
            'theme'   => $this->theme->themeObject(),
            'seo'     => new SeoManager($this->config),
            'seoCtx'  => $seoCtx,
            'reorder' => $reorder,
        ];
    }

    /**
     * Предпросмотр поста любого статуса: /preview/<имя-файла-без-.md>/?token=...
     * Токен — HMAC от имени файла, ссылку выдаёт редактор в админке.
     */
    private function handleSharedPreview(): void
    {
        header('X-Robots-Tag: noindex, nofollow');
        Security::preventCaching();
        header('Referrer-Policy: no-referrer');
        $type = $_GET['type'] ?? '';
        $file = $_GET['file'] ?? '';
        $token = $_GET['token'] ?? '';
        $raw = is_string($type) && is_string($file) && is_string($token)
            ? MaterialDraft::shared($type, $file, $token) : null;
        if ($raw === null) {
            http_response_code(404);
            $this->theme->render('404', ['site' => $this->siteObject()] + $this->commonVars(['noindex' => true, 'title' => '404']));
            return;
        }
        $parsed = FrontmatterParser::parse($raw);
        $dir = $type === 'page' ? $this->cms->pagesDir() : $this->cms->postsDir();
        $post = $this->cms->makePost($parsed['meta'], $parsed['body'], $dir . $file);
        $extra = ['isPreview' => true, 'editUrl' => ''];
        if ($type === 'page') $this->renderPage($post, $extra);
        else $this->renderPost($post, $extra);
    }

    private function handlePreview(string $base): void
    {
        $token   = (string)($_GET['token'] ?? '');
        $expires = (int)($_GET['exp'] ?? 0);
        $file    = $base . '.md';

        if (!Security::verifyPreviewToken($file, $token, $expires)) {
            $this->handle404();
            return;
        }
        $post = $this->cms->postByFilename($file);
        if ($post === null) {
            $this->handle404();
            return;
        }

        header('X-Robots-Tag: noindex, nofollow');
        $this->renderPost($post, ['isPreview' => true]);
    }

    /**
     * Живой предпросмотр текущего содержимого редактора: форма постится сюда
     * (POST), пост собирается из полей БЕЗ сохранения на диск и рендерится темой.
     * Доступ — только залогиненному пользователю админки + валидный CSRF.
     * Санитизация HTML — по роли, ровно как при сохранении (не-админам сырой
     * HTML экранируется). Ничего не пишется, страница noindex и не кэшируется.
     */
    private function handleLivePreview(): void
    {
        $security = new Security($this->config);
        $security->startSession();
        $user = $security->currentUser();
        if ($user === null || !$security->verifyCsrf($_POST['csrf'] ?? null)) {
            $this->handle404();
            return;
        }

        $role = (string)($user['role'] ?? 'author');
        $type = ($_POST['type'] ?? 'post') === 'page' ? 'page' : 'post';

        if ($type === 'page' && !in_array($role, ['admin', 'editor'], true)) {
            http_response_code(403);
            return;
        }
        $title = trim((string)($_POST['title'] ?? ''));
        $slug = Slugger::make(trim((string)($_POST['slug'] ?? '')) ?: $title) ?: 'preview';
        if (!empty($this->config['demo_mode'])) $_POST['status'] = 'draft';
        $meta = PostForm::metadata($type, $_POST, $user, $title, $slug);
        $body = FrontmatterParser::parse(FrontmatterSerializer::serialize($meta, (string)($_POST['content'] ?? '')));
        $filename = $type === 'page' ? $slug . '.md' : (basename((string)($_POST['file'] ?? '')) ?: 'preview.md');
        $dir = $type === 'page' ? $this->cms->pagesDir() : $this->cms->postsDir();
        $post = $this->cms->makePost($body['meta'], $body['body'], $dir . $filename);

        header('X-Robots-Tag: noindex, nofollow');
        Security::preventCaching();
        $extra = ['isPreview' => true, 'editUrl' => ''];
        if ($type === 'page') {
            $this->renderPage($post, $extra);
        } else {
            $this->renderPost($post, $extra);
        }
    }

    private function handleSitemap(): void
    {
        if (file_exists(ROOT_DIR . '/system/SitemapManager.php')) {
            require_once ROOT_DIR . '/system/SitemapManager.php';
            $sm = new SitemapManager($this->config, $this->cms);
            $sm->output();
        } else {
            http_response_code(404);
            echo 'Sitemap not available.';
        }
    }

    private function handleAdmin(): void
    {
        $adminIndex = ROOT_DIR . '/admin/index.php';
        if (file_exists($adminIndex)) {
            require $adminIndex;
        } else {
            http_response_code(503);
            echo 'Admin panel not installed.';
        }
    }

    private function handleMedia(array $segments): void
    {
        // Apache уже отдаёт файлы из /media/ напрямую. Этот обработчик — fallback.
        $mediaDir = realpath(ROOT_DIR . '/media');
        $path     = realpath(ROOT_DIR . '/' . implode('/', $segments));

        // realpath схлопывает '..': файл обязан лежать внутри /media/,
        // иначе /media/../config.json отдал бы любой файл сайта
        if ($mediaDir === false || $path === false || !is_file($path)
            || !str_starts_with($path, $mediaDir . DIRECTORY_SEPARATOR)
            || str_contains(substr($path, strlen($mediaDir)), '/.')
            || preg_match('~[.](php|phtml|php[0-9]|phar|cgi|pl|py)([.]|$)~i', basename($path))) {
            $this->handle404();
            return;
        }

        $mime = function_exists('mime_content_type') ? (@mime_content_type($path) ?: 'application/octet-stream') : 'application/octet-stream';
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . (string)filesize($path));
        readfile($path);
    }

    private function handleMaintenance(): void
    {
        // Admin может видеть сайт. Сессию поднимаем через Security — только он
        // знает, где лежат файлы сессий и с каким сроком жизни (свой каталог
        // /system/sessions); голый session_start() искал бы их в системном temp
        // и не находил вошедшего.
        (new Security($this->config))->startSession();
        if (!empty($_SESSION['user_role']) && $_SESSION['user_role'] === 'admin') {
            return; // продолжить нормальную обработку
        }

        http_response_code(503);
        header('Retry-After: 3600');

        $msg = htmlspecialchars(
            (string)($this->config['maintenance_message'] ?? 'Сайт на техническом обслуживании.'),
            ENT_QUOTES,
            'UTF-8'
        );

        $customPage = ROOT_DIR . '/content/static/maintenance.html';
        if (file_exists($customPage)) {
            readfile($customPage);
        } else {
            echo "<!DOCTYPE html><html><head><meta charset='utf-8'><title>Обслуживание</title></head>";
            echo "<body style='font-family:sans-serif;text-align:center;padding:4rem'>";
            echo "<h1>🛠 {$msg}</h1></body></html>";
        }
        exit;
    }

    private function siteObject(): object
    {
        $config = $this->config;
        return new class($config) {
            public string $title;
            public string $tagline;
            public string $description;
            public string $footerText;
            public string $url;
            public string $language;
            /** Путь к логотипу-картинке (пусто — тема показывает только название). */
            public string $logo;
            /** RSS-лента /rss.xml включена в настройках (иначе лента 404-ит). */
            public bool $rss;
            /** Режимы сортировки для тем документации: manual|alpha|created|modified. */
            public string $categoryOrder;
            public string $articleOrder;
            /** @var array<int,array{name:string,url:string}> Ссылки на соцсети (непустые) */
            public array $social;

            /** Приставки адресов из настроек — тема сама их не склеивает */
            private string $postPrefix;
            private string $categoryPrefix;

            public function __construct(array $c) {
                $this->title       = (string)($c['site_title'] ?? '');
                $this->tagline     = (string)($c['site_tagline'] ?? '');
                $this->description = (string)($c['site_description'] ?? '');
                $this->footerText  = (string)($c['footer_text'] ?? '');
                $this->url         = rtrim((string)($c['site_url'] ?? ''), '/');
                $this->language    = (string)($c['language'] ?? 'ru');
                $this->logo        = (string)($c['logo'] ?? '');
                $this->categoryOrder = (string)($c['category_order'] ?? 'alpha');
                $this->articleOrder  = (string)($c['article_order'] ?? 'manual');
                $this->postPrefix     = ContentManager::normalizePrefix($c['post_prefix'] ?? '');
                $this->categoryPrefix = ContentManager::normalizePrefix($c['category_prefix'] ?? '');

                // RSS-лента и ссылки на соцсети приходят от плагинов (rss и
                // social-links). Без них фильтры пусты, и тема просто ничего
                // не рисует — у всех тем эти блоки под условием.
                $this->rss    = (bool)Hooks::filter('site.rss', false);
                $this->social = [];
                foreach ((array)Hooks::filter('site.social', []) as $item) {
                    $name = (string)($item['name'] ?? '');
                    $url  = (string)($item['url'] ?? '');
                    if ($name !== '' && $url !== '') {
                        $this->social[] = ['name' => $name, 'url' => $url];
                    }
                }
            }

            /**
             * Адрес рубрики: /<рубрика>/ или /<приставка>/<рубрика>/, если
             * приставка задана в настройках. Темам не нужно знать про неё —
             * достаточно звать этот метод вместо склейки строк.
             */
            public function categoryUrl(string $slug, int $page = 1): string
            {
                $slug = $slug !== '' ? $slug : Post::DEFAULT_CATEGORY;
                $url  = $this->url . (new CategoryManager())->urlPath($slug, $this->categoryPrefix);
                return $page > 1 ? $url . 'page/' . $page . '/' : $url;
            }
        };
    }
}
