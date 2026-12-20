<?php
declare(strict_types=1);

defined('FFC_ADMIN') or exit;

/**
 * Контроллер постов и статичных страниц: форма редактора и сохранение.
 * Тип 'post' — /content/posts/ (имя файла с датой),
 * тип 'page' — /content/pages/ (имя файла = slug.md, определяет URL).
 * При смене slug/категории добавляет 301-редирект.
 */
class PostController
{
    private RevisionManager $revisions;

    public function __construct(
        private ContentManager $cms,
        private Security $security,
        private array $config,
    ) {
        $this->revisions = new RevisionManager($config);
    }

    public function revisions(): RevisionManager
    {
        return $this->revisions;
    }

    /**
     * Данные для формы редактора. $filename === '' — новый материал.
     */
    public function editorData(string $filename, array $currentUser, string $type = 'post', bool $withWork = false): array
    {
        $meta = [];
        $body = '';
        $version = '';
        $dir  = $type === 'page' ? $this->cms->pagesDir() : $this->cms->postsDir();

        if ($filename !== '') {
            $path = $dir . $filename;
            if (!preg_match('/^[\w\-.]+\.md$/u', $filename) || str_contains($filename, '..')) {
                return ['denied' => true];
            }
            if (is_file($path)) {
                $raw = @file_get_contents($path);
                if ($raw === false) return ['denied' => true];
                $version = hash('sha256', $raw);
                $parsed = FrontmatterParser::parse($raw);
                $meta   = $parsed['meta'];
                $body   = $parsed['body'];
                // Author не может открыть чужой материал
                if (($currentUser['role'] ?? '') === 'author'
                    && (string)($meta['author'] ?? '') !== (string)($currentUser['username'] ?? '')) {
                    return ['denied' => true, 'filename' => '', 'type' => $type, 'meta' => [], 'body' => '',
                            'previewToken' => '', 'previewExp' => 0, 'isNew' => true,
                            'author' => (string)($currentUser['username'] ?? '')];
                }
                // Отложенный пост, чья дата прошла — фактически published
                if (($meta['status'] ?? '') === 'scheduled'
                    && !empty($meta['scheduled_date'])
                    && strtotime((string)$meta['scheduled_date']) <= time()) {
                    $meta['status'] = 'published';
                }
                if ($type === 'page' && ($meta['slug'] ?? '') === '') {
                    $meta['slug'] = basename($filename, '.md');
                }
            }
        }

        $work = $version !== '' ? MaterialDraft::read($type, $filename) : [];
        $canWork = $version !== '' && (in_array($meta['status'] ?? '', ['published', 'sticky', 'unlisted'], true) || isset($work['draft']));
        $workConflict = isset($work['draft']) && !hash_equals($version, (string)$work['draft']['base']);
        $publicLink = $version !== '' && in_array($meta['status'] ?? '', ['published', 'sticky', 'unlisted'], true)
            ? $this->cms->makePost($meta, $body, $dir . $filename)->url() : '';
        if ($withWork && isset($work['draft'])) {
            $parsed = FrontmatterParser::parse($work['draft']['raw']);
            $meta = $parsed['meta'];
            $body = $parsed['body'];
            $meta['status'] = 'working';
        }
        $previewExp = time() + Security::PREVIEW_TTL;

        return [
            'filename'     => $filename,
            'editVersion'  => $version,
            'workVersion'  => MaterialDraft::version($work),
            'canWork'      => $canWork,
            'workConflict' => $workConflict,
            'publicLink'   => $publicLink,
            'share'        => ($work['share']['expires'] ?? 0) > time() ? $work['share'] : [],
            'missing'      => $filename !== '' && $version === '',
            'type'         => $type,
            'meta'         => $meta,
            'body'         => $body,
            'previewToken' => ($type === 'post' && $filename !== '') ? Security::previewToken($filename, $previewExp) : '',
            'previewExp'   => $previewExp,
            'isNew'        => $filename === '',
            'author'       => (string)($meta['author'] ?? ($currentUser['username'] ?? '')),
        ];
    }

    /**
     * Сохранить пост или страницу из POST-формы.
     * Возвращает ['filename' => ...] или ['error' => ...].
     */
    public function save(array $post, array $currentUser): array
    {
        if (!SiteLock::acquire()) return ['error' => Lang::t('Не удалось сохранить изменения.')];
        try {
            return $this->saveLocked($post, $currentUser);
        } finally {
            SiteLock::release();
        }
    }

    private function saveLocked(array $post, array $currentUser): array
    {
        $type = ($post['type'] ?? 'post') === 'page' ? 'page' : 'post';

        $title = trim((string)($post['title'] ?? ''));
        if ($title === '') {
            return ['error' => Lang::t('Заголовок обязателен.')];
        }

        $slug = trim((string)($post['slug'] ?? ''));
        $slug = $slug !== '' ? Slugger::make($slug) : Slugger::make($title);
        if ($slug === '') {
            return ['error' => Lang::t('Не удалось сформировать slug.')];
        }

        $filename = trim((string)($post['file'] ?? ''));
        $isNew    = $filename === '';

        if (!$isNew && (!preg_match('/^[\w\-.]+\.md$/u', $filename) || str_contains($filename, '..'))) {
            return ['error' => Lang::t('Некорректное имя файла.')];
        }

        if (!$isNew) {
            $dir = $type === 'page' ? $this->cms->pagesDir() : $this->cms->postsDir();
            if (!is_file($dir . $filename) || !is_readable($dir . $filename)) {
                return ['error' => Lang::t('Материал не найден.')];
            }
            if (array_key_exists('edit_version', $post)) {
                $actual = @hash_file('sha256', $dir . $filename);
                if ($actual === false || !hash_equals($actual, (string)$post['edit_version'])) {
                    return ['error' => Lang::t('Материал изменился. Проверьте текущую версию перед сохранением.')];
                }
            }
        }

        $work = $isNew ? [] : MaterialDraft::read($type, $filename);
        if (!empty($work['damaged'])) return ['error' => Lang::t('Не удалось сохранить изменения.')];
        if (!hash_equals(MaterialDraft::version($work), (string)($post['work_version'] ?? ''))) {
            return ['error' => Lang::t('Материал изменился. Проверьте текущую версию перед сохранением.')];
        }
        if (!$isNew && isset($work['draft']) && !hash_equals((string)$work['draft']['base'], (string)($post['edit_version'] ?? ''))
            && empty($post['rebase_work'])) {
            return ['error' => Lang::t('Опубликованная версия изменилась. Сначала проверьте её.')];
        }

        $template = trim((string)($post['template'] ?? ''));
        if ($template !== '' && !in_array($template, (new ThemeManager($this->config))->contentTemplates($type), true)) {
            return ['error' => Lang::t('Выбранный шаблон темы недоступен.')];
        }

        $keys = [];
        foreach ((array)($post['cf_key'] ?? []) as $i => $key) {
            $key = trim((string)$key);
            $value = trim((string)($post['cf_value'][$i] ?? ''));
            if ($key === '' && $value === '') continue;
            if (!preg_match('/^\w+$/', $key) || isset($keys[$key]) || $value === '') {
                return ['error' => Lang::t('Проверьте ключи и значения кастомных полей.')];
            }
            $keys[$key] = true;
        }

        if (!empty($this->config['demo_mode'])) {
            $live = $isNew ? [] : $this->editorData($filename, $currentUser, $type);
            $post['status'] = !empty($live['canWork']) ? 'working' : 'draft';
        }

        if (($post['status'] ?? '') === 'working') {
            if ($isNew) return ['error' => Lang::t('Материал не найден.')];
            $live = $this->editorData($filename, $currentUser, $type);
            if (empty($live['canWork']) || !empty($live['denied']) || !hash_equals($live['editVersion'], (string)($post['edit_version'] ?? ''))) {
                return ['error' => Lang::t('Материал изменился. Проверьте текущую версию перед сохранением.')];
            }
            $post['status'] = $live['meta']['status'] ?? 'draft';
            $meta = PostForm::metadata($type, $post, $currentUser, $title, $slug);
            $work['draft'] = ['base' => $live['editVersion'], 'raw' => FrontmatterSerializer::serialize($meta, str_replace("\r\n", "\n", (string)($post['content'] ?? '')))];
            return MaterialDraft::write($type, $filename, $work) ? ['filename' => $filename]
                : ['error' => Lang::t('Не удалось сохранить изменения.')];
        }

        $result = $type === 'page'
            ? $this->savePage($post, $currentUser, $title, $slug, $filename, $isNew)
            : $this->savePost($post, $currentUser, $title, $slug, $filename, $isNew);
        if (isset($result['filename']) && !$isNew && $work !== []) {
            unset($work['draft']);
            if ($result['filename'] !== $filename) $work = [];
            if (!MaterialDraft::write($type, $filename, $work)) $result['work_cleanup_failed'] = true;
        }
        return $result;
    }

    // ----------------------------------------------------------------
    // Посты
    // ----------------------------------------------------------------

    private function savePost(array $post, array $user, string $title, string $slug, string $filename, bool $isNew): array
    {
        $meta = PostForm::metadata('post', $post, $user, $title, $slug);
        $date = $meta['date'];
        if ($meta['status'] === 'scheduled' && strtotime((string)$meta['scheduled_date']) === false) {
            return ['error' => Lang::t('Укажите корректную дату отложенной публикации.')];
        }

        $fresh = new ContentManager($this->config);
        $category = $meta['category'] !== '' ? $meta['category'] : Post::DEFAULT_CATEGORY;
        if ($fresh->postAddressTaken($category, $slug, $filename)
            || ContentManager::reservedSegment($category, $this->config, true)
            || $fresh->page($category) !== null) {
            return ['error' => Lang::t('Этот адрес уже занят или зарезервирован.')];
        }

        $old = $isNew ? null : $this->loadOldMeta($this->cms->postsDir() . $filename);

        $body    = str_replace("\r\n", "\n", (string)($post['content'] ?? ''));
        $content = FrontmatterSerializer::serialize($meta, $body);

        if ($isNew) {
            $filename = $this->uniqueFilename($date, $slug);
        } else {
            // Снимок предыдущего состояния — до того, как файл будет перезаписан
            if (!$this->revisions->snapshotRequired('post', $filename, (string)($user['username'] ?? ''))) {
                return ['error' => Lang::t('Не удалось сохранить историю материала.')];
            }
        }

        if ($isNew && is_file(MaterialDraft::path('post', $filename))) return ['error' => Lang::t('Этот адрес уже занят или зарезервирован.')];
        if (!DataFile::writeText($this->cms->postsDir() . $filename, $content)) {
            return ['error' => Lang::t('Не удалось записать файл поста (права на /content/posts/?).')];
        }

        if ($old !== null && ($old['slug'] ?? '') !== '') {
            $this->addRedirect((string)($old['category'] ?? ''), (string)$old['slug'], $meta['category'], $slug);
        }

        if (!$isNew) $this->revisions->prune('post', $filename);
        Hooks::run('post.saved', ['file' => $filename, 'meta' => $meta, 'new' => $isNew, 'type' => 'post']);

        return ['filename' => $filename];
    }

    // ----------------------------------------------------------------
    // Статичные страницы
    // ----------------------------------------------------------------

    private function savePage(array $post, array $user, string $title, string $slug, string $filename, bool $isNew): array
    {
        $meta = PostForm::metadata('page', $post, $user, $title, $slug);
        if (!$isNew && $filename === ($this->config['homepage'] ?? '') . '.md' && $meta['status'] !== 'published') {
            return ['error' => Lang::t('Сначала назначьте другую главную страницу или ленту в настройках.')];
        }

        $newFilename = $slug . '.md';
        $pagesDir    = $this->cms->pagesDir();
        if (!is_dir($pagesDir)) {
            @mkdir($pagesDir, 0755, true);
        }

        if (($isNew || $filename !== $newFilename) && is_file($pagesDir . $newFilename)) {
            return ['error' => sprintf(Lang::t('Страница со slug «%s» уже существует.'), $slug)];
        }
        if ($isNew || $filename !== $newFilename) {
            $categories = new CategoryManager();
            $fresh = new ContentManager($this->config);
            if (ContentManager::reservedSegment($slug, $this->config) || $categories->exists($slug)
                || isset($fresh->adminPostCounts()[$slug])
                || (preg_match('/^\d{4}$/', $slug) && $fresh->posts(0, ['year' => (int)$slug]) !== [])
                || $this->revisions->all('page', $newFilename) !== []) {
                return ['error' => Lang::t('Этот адрес уже занят или зарезервирован.')];
            }
        }

        $body    = str_replace("\r\n", "\n", (string)($post['content'] ?? ''));
        $content = FrontmatterSerializer::serialize($meta, $body);

        // Снимок предыдущего состояния — пока старый файл ещё на месте
        if (!$isNew) {
            if (!$this->revisions->snapshotRequired('page', $filename, (string)($user['username'] ?? ''))) {
                return ['error' => Lang::t('Не удалось сохранить историю материала.')];
            }
        }

        if (($isNew || $filename !== $newFilename) && is_file(MaterialDraft::path('page', $newFilename))) return ['error' => Lang::t('Этот адрес уже занят или зарезервирован.')];
        if (!DataFile::writeText($pagesDir . $newFilename, $content)) {
            return ['error' => Lang::t('Не удалось записать файл страницы (права на /content/pages/?).')];
        }

        // Смена slug: имя файла страницы = URL, старый файл удаляем + 301
        if (!$isNew && $filename !== $newFilename) {
            $oldSlug = basename($filename, '.md');
            $hasHistory = $this->revisions->all('page', $filename) !== [];
            if ($hasHistory && !$this->revisions->rename('page', $filename, $newFilename)) {
                @unlink($pagesDir . $newFilename);
                return ['error' => Lang::t('Не удалось сохранить историю материала.')];
            }
            $wasHome = ($this->config['homepage'] ?? '') === $oldSlug;
            if ($wasHome) {
                $root = defined('ROOT_DIR') ? ROOT_DIR : dirname(__DIR__);
                if (!DataFile::update($root . '/config', function (array $config) use ($oldSlug, $slug): array {
                    if (($config['homepage'] ?? '') === $oldSlug) $config['homepage'] = $slug;
                    return $config;
                })) {
                    if ($hasHistory) $this->revisions->rename('page', $newFilename, $filename);
                    @unlink($pagesDir . $newFilename);
                    return ['error' => Lang::t('Не удалось сохранить изменения.')];
                }
            }
            if (!@unlink($pagesDir . $filename)) {
                if ($wasHome) {
                    DataFile::update($root . '/config', function (array $config) use ($oldSlug, $slug): array {
                        if (($config['homepage'] ?? '') === $slug) $config['homepage'] = $oldSlug;
                        return $config;
                    });
                }
                if ($hasHistory) $this->revisions->rename('page', $newFilename, $filename);
                @unlink($pagesDir . $newFilename);
                return ['error' => Lang::t('Не удалось сохранить изменения.')];
            }

            (new RedirectManager())->add('/' . $oldSlug . '/', '/' . $slug . '/');
        }

        if (!$isNew) $this->revisions->prune('page', $newFilename);
        Hooks::run('post.saved', ['file' => $newFilename, 'meta' => $meta, 'new' => $isNew, 'type' => 'page']);

        return ['filename' => $newFilename];
    }

    // ----------------------------------------------------------------
    // История версий
    // ----------------------------------------------------------------

    /**
     * Вернуть материал к сохранённой версии.
     * Текущее состояние тоже уходит в историю, поэтому откат обратим.
     * Возвращает ['filename' => ...] или ['error' => ...].
     */
    public function restore(string $type, string $filename, string $id, array $user, bool $forceDraft = false): array
    {
        if (!SiteLock::acquire()) return ['error' => Lang::t('Не удалось сохранить изменения.')];
        try {
            return $this->restoreLocked($type, $filename, $id, $user, $forceDraft);
        } finally {
            SiteLock::release();
        }
    }

    private function restoreLocked(string $type, string $filename, string $id, array $user, bool $forceDraft): array
    {
        $type = $type === 'page' ? 'page' : 'post';

        if (!preg_match('/^[\w\-.]+\.md$/u', $filename) || str_contains($filename, '..')) {
            return ['error' => Lang::t('Некорректное имя файла.')];
        }

        $dir  = $type === 'page' ? $this->cms->pagesDir() : $this->cms->postsDir();
        $path = $dir . $filename;
        if (!is_file($path)) {
            return ['error' => Lang::t('Материал не найден.')];
        }

        $parsed = $this->revisions->parsed($type, $filename, $id);
        if ($parsed === null) {
            return ['error' => Lang::t('Версия не найдена.')];
        }

        $meta = $this->restorationMeta($type, $filename, $parsed['meta'], $user, $forceDraft);
        $old = $this->loadOldMeta($path);
        if ($old === null) return ['error' => Lang::t('Не удалось сохранить изменения.')];

        $category = (string)($meta['category'] ?? '');
        if ($type === 'post' && ((new ContentManager($this->config))->postAddressTaken(
            (string)($meta['category'] ?? ''), (string)($meta['slug'] ?? ''), $filename
        ) || ContentManager::reservedSegment($category !== '' ? $category : Post::DEFAULT_CATEGORY, $this->config, true))) {
            return ['error' => Lang::t('Этот адрес уже занят или зарезервирован.')];
        }
        if ($type === 'page' && $filename === ($this->config['homepage'] ?? '') . '.md'
            && ($meta['status'] ?? 'published') !== 'published') {
            return ['error' => Lang::t('Сначала назначьте другую главную страницу или ленту в настройках.')];
        }

        // Текущее состояние — в историю, иначе откат затрёт его безвозвратно
        if (!$this->revisions->snapshotRequired($type, $filename, (string)($user['username'] ?? ''))) {
            return ['error' => Lang::t('Не удалось сохранить историю материала.')];
        }

        $content = FrontmatterSerializer::serialize($meta, $parsed['body']);
        if (!DataFile::writeText($path, $content)) {
            return ['error' => Lang::t('Не удалось записать файл.')];
        }

        // У поста URL зависит от slug/категории в шапке — как и при обычном
        // сохранении, старый адрес отправляем 301-м на новый
        if ($type === 'post' && ($old['slug'] ?? '') !== '' && ($meta['slug'] ?? '') !== '') {
            $this->addRedirect((string)($old['category'] ?? ''), (string)$old['slug'],
                (string)($meta['category'] ?? ''), (string)$meta['slug']);
        }

        $this->revisions->prune($type, $filename);
        Hooks::run('post.saved', ['file' => $filename, 'meta' => $meta, 'new' => false, 'type' => $type, 'restored' => $id]);

        return ['filename' => $filename];
    }

    /** Метаданные, которые фактически будут записаны при восстановлении. */
    public function restorationMeta(string $type, string $filename, array $meta, array $user, bool $forceDraft = false): array
    {
        if ($type === 'page') $meta['slug'] = basename($filename, '.md');
        $meta['date_modified'] = date('Y-m-d');
        if ($forceDraft) {
            $meta['status'] = 'draft';
            $meta['scheduled_date'] = '';
        }
        if (($user['role'] ?? '') === 'author') $meta['author'] = (string)($user['username'] ?? '');
        if (($user['role'] ?? '') !== 'admin') $meta['safe_html'] = true;
        return $meta;
    }

    // ----------------------------------------------------------------

    /** Метаданные существующего файла (для сравнения slug/категории) */
    private function loadOldMeta(string $path): ?array
    {
        if (!is_file($path)) return null;
        $raw = @file_get_contents($path);
        return $raw === false ? null : FrontmatterParser::parse($raw)['meta'];
    }

    /** Имя файла YYYY-MM-DD-slug.md; при коллизии — суффикс -2, -3… */
    private function uniqueFilename(string $date, string $slug): string
    {
        $day  = date('Y-m-d', strtotime($date) ?: time());
        $base = $day . '-' . $slug;
        $name = $base . '.md';
        $i    = 2;
        while (is_file($this->cms->postsDir() . $name)) {
            $name = $base . '-' . $i . '.md';
            $i++;
        }
        return $name;
    }

    /**
     * Путь поста для таблицы 301-редиректов: /рубрика/слаг/ или
     * /приставка/рубрика/слаг/, если приставка задана в настройках.
     * Зеркало Post::url(), только без домена.
     */
    private function postPath(string $category, string $slug): string
    {
        $prefix = ContentManager::normalizePrefix($this->config['post_prefix'] ?? '');
        $cat = $category !== '' ? $category : Post::DEFAULT_CATEGORY;
        return '/' . ($prefix !== '' ? $prefix . '/' : '') . $cat . '/' . $slug . '/';
    }

    /**
     * Записать 301 со старого адреса на новый. При заданной приставке кладём
     * ещё и бесприставочный вариант старого адреса: ссылки, розданные до
     * включения приставки, ведут туда же.
     */
    private function addRedirect(string $oldCategory, string $oldSlug, string $newCategory, string $newSlug): void
    {
        $oldUrl = $this->postPath($oldCategory, $oldSlug);
        $newUrl = $this->postPath($newCategory, $newSlug);
        if ($oldUrl === $newUrl) {
            return;
        }
        $redirects = new RedirectManager();
        $redirects->add($oldUrl, $newUrl);

        $bare = '/' . ($oldCategory !== '' ? $oldCategory : Post::DEFAULT_CATEGORY) . '/' . $oldSlug . '/';
        if ($bare !== $oldUrl && $bare !== $newUrl) {
            $redirects->add($bare, $newUrl);
        }
    }

}
