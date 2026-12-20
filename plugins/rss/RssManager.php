<?php
declare(strict_types=1);

/**
 * Генерация /rss.xml — RSS 2.0 (раздел 13 ТЗ).
 * Кэшируется через CacheManager, инвалидация — по подписи контента.
 *
 * Живёт внутри плагина «rss»: лента существует ровно пока плагин включён,
 * отдельной галочки в настройках сайта больше нет.
 */
class RssManager
{
    public function __construct(
        private array $config,
        private ContentManager $cms,
    ) {}

    /**
     * @param string $category слаг рубрики ('' — общая лента сайта)
     */
    public function output(string $category = ''): void
    {
        header('Content-Type: application/rss+xml; charset=UTF-8');

        $cache = new CacheManager($this->config);
        // Рубрика входит в ключ кэша: иначе первая запрошенная лента
        // раздавалась бы под всеми адресами сразу
        $sig   = 'rss:' . ($category !== '' ? $category . ':' : '') . $this->cms->contentSignature();
        $key   = $category !== '' ? 'rss-' . $category : 'rss';
        $xml   = $cache->get($key, $sig);

        if (!is_string($xml)) {
            $xml = $this->build($category);
            $cache->set($key, $sig, $xml);
        }

        echo $xml;
    }

    private function build(string $category = ''): string
    {
        $siteUrl   = rtrim((string)($this->config['site_url'] ?? ''), '/');
        $title     = (string)($this->config['site_title'] ?? '');
        $desc      = (string)($this->config['site_description'] ?? '');
        $lang      = (string)($this->config['language'] ?? 'ru');
        // Сколько записей отдавать — настройка плагина; на установках,
        // обновлённых с 1.0, подхватывается старое значение из config.
        $limit     = max(1, (int)PluginManager::setting('rss', 'items', $this->config['rss_items'] ?? 20));

        if ($category !== '') {
            // Post::DEFAULT_CATEGORY — виртуальная рубрика постов без рубрики:
            // в файлах у них category пустая, а в адресах — /posts/
            $posts = $this->cms->posts($limit, ['category' => $category]);

            $meta  = (new CategoryManager())->get($category);
            $title = ($meta['title'] !== '' ? $meta['title'] : $category) . ' — ' . $title;
            $desc  = $meta['description'] !== '' ? $meta['description'] : $desc;
            $self  = $siteUrl . (new CategoryManager())->urlPath($category) . 'rss.xml';
            $prefix = ContentManager::normalizePrefix($this->config['category_prefix'] ?? '');
            $home  = $siteUrl . (new CategoryManager())->urlPath($category, $prefix);
        } else {
            $posts = $this->cms->posts($limit);
            $self  = $siteUrl . '/rss.xml';
            $home  = $siteUrl . '/';
        }

        $x = fn(string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');

        $out   = [];
        $out[] = '<?xml version="1.0" encoding="UTF-8"?>';
        $out[] = '<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom">';
        $out[] = '<channel>';
        $out[] = '  <title>' . $x($title) . '</title>';
        $out[] = '  <link>' . $x($home) . '</link>';
        $out[] = '  <description>' . $x($desc) . '</description>';
        $out[] = '  <language>' . $x($lang) . '</language>';
        $out[] = '  <lastBuildDate>' . date(DATE_RSS) . '</lastBuildDate>';
        $out[] = '  <generator>deeno</generator>';
        $out[] = '  <atom:link href="' . $x($self) . '" rel="self" type="application/rss+xml"/>';

        foreach ($posts as $post) {
            $url    = $post->url();
            $pubTs  = strtotime($post->dateRaw ?: 'now') ?: time();
            // Описание — HTML-превью в CDATA (CDATA не может содержать "]]>")
            $body   = str_replace(']]>', ']]&gt;', $post->excerpt());

            $out[] = '  <item>';
            $out[] = '    <title>' . $x($post->title) . '</title>';
            $out[] = '    <link>' . $x($url) . '</link>';
            $out[] = '    <guid isPermaLink="true">' . $x($url) . '</guid>';
            $out[] = '    <pubDate>' . date(DATE_RSS, $pubTs) . '</pubDate>';
            if ($post->category !== '') {
                $out[] = '    <category>' . $x($post->category) . '</category>';
            }
            $out[] = '    <description><![CDATA[' . $body . ']]></description>';
            $out[] = '  </item>';
        }

        $out[] = '</channel>';
        $out[] = '</rss>';

        return implode("\n", $out) . "\n";
    }
}
