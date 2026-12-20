<?php
declare(strict_types=1);

/** Общие правила формы при сохранении и живом предпросмотре. */
final class PostForm
{
    public static function metadata(string $type, array $post, array $user, string $title, string $slug): array
    {
        return $type === 'page' ? self::page($post, $user, $title, $slug) : self::post($post, $user, $title, $slug);
    }

    private static function post(array $post, array $user, string $title, string $slug): array
    {
        // Статус берётся напрямую из селекта — единственный источник правды.
        $status  = (string)($post['status'] ?? 'draft');
        $allowed = ['published', 'draft', 'sticky', 'scheduled', 'unlisted', 'archived'];
        if (!in_array($status, $allowed, true)) $status = 'draft';

        $date = trim((string)($post['date'] ?? ''));
        if ($date === '' || strtotime($date) === false) {
            $date = date('Y-m-d');
        }

        // Author пишет только под своим именем; чужой пост ему не отдаст editorData
        $role   = (string)($user['role'] ?? 'author');
        $author = $role === 'author'
            ? (string)($user['username'] ?? '')
            : (string)($post['author'] ?? ($user['username'] ?? ''));

        $meta = [
            'title'          => $title,
            'slug'           => $slug,
            'date'           => $date,
            'date_modified'  => date('Y-m-d'),
            'author'         => $author,
            'status'         => $status,
            'scheduled_date' => $status === 'scheduled' ? trim((string)($post['scheduled_date'] ?? '')) : '',
            'category'       => Slugger::make((string)($post['category'] ?? '')),
            'tags'           => self::parseTags((string)($post['tags'] ?? '')),
            'related'        => self::parseRelated((string)($post['related'] ?? ''), $slug),
            'cover'          => trim((string)($post['cover'] ?? '')),
            'excerpt'        => trim((string)($post['excerpt'] ?? '')),
            'template'       => trim((string)($post['template'] ?? '')),
            'position'       => (int)($post['position'] ?? 0) ?: '',
            'icon'           => trim((string)($post['icon'] ?? '')),
        ] + self::seoMeta($post) + [
            'custom_fields'  => self::parseCustomFields($post),
        ];

        // Санитизация HTML (раздел 14 ТЗ): контент не-админов рендерится
        // в safe mode Parsedown — сырой HTML/скрипты экранируются
        if ($role !== 'admin') {
            $meta['safe_html'] = true;
        }

        // Отложенный пост с прошедшей датой — сразу published (актуализация в файле)
        if ($status === 'scheduled') {
            $ts = strtotime((string)$meta['scheduled_date']);
            if ($ts !== false && $ts <= time()) {
                $meta['status'] = 'published';
                $meta['scheduled_date'] = '';
            }
        }

        return $meta;
    }

    private static function page(array $post, array $user, string $title, string $slug): array
    {
        // Статус страницы — из селекта (у страниц только draft/published).
        $status = (string)($post['status'] ?? 'draft');
        if (!in_array($status, ['published', 'draft'], true)) $status = 'draft';
        $meta = [
            'title'         => $title,
            'slug'          => $slug,
            'date'          => trim((string)($post['date'] ?? '')) ?: date('Y-m-d'),
            'date_modified' => date('Y-m-d'),
            'author'        => (string)($post['author'] ?? ($user['username'] ?? '')),
            'status'        => $status,
            'template'      => trim((string)($post['template'] ?? '')),
            'position'      => (int)($post['position'] ?? 0) ?: '',
            'icon'          => trim((string)($post['icon'] ?? '')),
            // show_in_menu по умолчанию true — пишем только явное false (bool)
            'show_in_menu'  => empty($post['show_in_menu']) ? false : '',
        ] + self::seoMeta($post) + [
            'custom_fields' => self::parseCustomFields($post),
        ];
        if (($user['role'] ?? '') !== 'admin') $meta['safe_html'] = true;
        return $meta;
    }

    /** Общие SEO-поля формы */
    private static function seoMeta(array $post): array
    {
        return [
            'seo_title'       => trim((string)($post['seo_title'] ?? '')),
            'seo_description' => trim((string)($post['seo_description'] ?? '')),
            'seo_noindex'     => !empty($post['seo_noindex']) ? true : '',
            'canonical'       => trim((string)($post['canonical'] ?? '')),
            'og_title'        => trim((string)($post['og_title'] ?? '')),
            'og_image'        => trim((string)($post['og_image'] ?? '')),
            'og_description'  => trim((string)($post['og_description'] ?? '')),
        ];
    }

    /**
     * Слаги «См. также» из строки формы. Приводим тем же Slugger, что и адреса,
     * убираем дубли и сам материал: ссылка поста на себя — единственный способ
     * получить бесконечную карусель «читайте также».
     *
     * @return string[]
     */
    private static function parseRelated(string $raw, string $selfSlug): array
    {
        $slugs = array_map('trim', explode(',', $raw));
        $slugs = array_filter($slugs, fn($s) => $s !== '');
        $slugs = array_map(fn($s) => preg_match('/^[\w\-.]+\.md$/u', $s) && !str_contains($s, '..')
            ? $s : Slugger::make($s), $slugs);
        $slugs = array_filter($slugs, fn($s) => $s !== '' && $s !== $selfSlug);
        return array_values(array_unique($slugs));
    }

    private static function parseTags(string $raw): array
    {
        $tags = array_map('trim', explode(',', $raw));
        $tags = array_filter($tags, fn($t) => $t !== '');
        $tags = array_map(fn($t) => mb_strtolower($t, 'UTF-8'), $tags);
        return array_values(array_unique($tags));
    }

    /** Пары key/value из полей cf_key[] / cf_value[] */
    private static function parseCustomFields(array $post): array
    {
        $keys   = (array)($post['cf_key'] ?? []);
        $values = (array)($post['cf_value'] ?? []);
        $fields = [];
        foreach ($keys as $i => $key) {
            $key = trim((string)$key);
            $val = trim((string)($values[$i] ?? ''));
            if ($key === '' || $val === '' || !preg_match('/^\w+$/', $key)) continue;
            $fields[$key] = $val;
        }
        return $fields;
    }

}
