<?php
declare(strict_types=1);

/**
 * Поиск по сайту: заголовки, теги, категория, анонс, текст поста.
 * Ранжирование: заголовок > теги > категория > анонс > тело.
 * Каждое слово запроса обязано найтись хотя бы в одном поле.
 */
class SearchManager
{
    private const MIN_QUERY = 2;
    private const CACHE_BUCKETS = 32;
    private const CACHE_MIN_POSTS = 512;
    private const CACHE_BUCKET_BYTES = 2 * 1024 * 1024;

    public function __construct(private ContentManager $cms, private ?CacheManager $cache = null) {}

    /** @return Post[] отсортированные по релевантности */
    public function search(string $query, int $limit = 50): array
    {
        return $this->page($query, 0, $limit)['posts'];
    }

    /** @return array{posts: Post[], total: int} */
    public function page(string $query, int $offset, int $limit = 50): array
    {
        $query = trim($query);
        if (mb_strlen($query) < self::MIN_QUERY) return ['posts' => [], 'total' => 0];

        $terms = preg_split('/\s+/u', mb_strtolower($query, 'UTF-8')) ?: [];
        $terms = array_values(array_filter($terms, fn($t) => mb_strlen($t) >= self::MIN_QUERY));
        if ($terms === []) return ['posts' => [], 'total' => 0];

        $posts = $this->cms->posts();
        $scored = [];
        if ($this->cache?->isEnabled() && count($posts) >= self::CACHE_MIN_POSTS) {
            $digests = $this->cms->postDigests();
            $groups = [];
            foreach ($posts as $post) {
                $groups[crc32($post->filePath) & (self::CACHE_BUCKETS - 1)][] = $post;
            }
            foreach ($groups as $bucket => $group) {
                $bodies = null;
                $this->scorePosts($group, $terms, $scored, function (Post $post) use (&$bodies, $bucket, $group, $digests): string {
                    $bodies ??= $this->cachedBodies($bucket, $group, $digests);
                    return $bodies[$post->filePath] ?? mb_strtolower($post->rawBody(false), 'UTF-8');
                });
            }
        } else {
            $this->scorePosts($posts, $terms, $scored);
        }
        $this->scorePosts($this->cms->pages(), $terms, $scored);

        usort($scored, fn($a, $b) => ($b['score'] <=> $a['score'])
            ?: strcmp($b['post']->dateRaw, $a['post']->dateRaw)
            ?: strcmp($a['post']->filePath, $b['post']->filePath));
        return ['posts' => array_map(fn($s) => $s['post'], array_slice($scored, $offset, $limit)),
            'total' => count($scored)];
    }

    private function scorePosts(array $posts, array $terms, array &$scored, ?Closure $bodyLookup = null): void
    {
        foreach ($posts as $post) {
            if (!in_array($post->status, ['published', 'sticky'], true)) continue;
            $score = $this->score($post, $terms, $bodyLookup);
            if ($score > 0) {
                $scored[] = ['post' => $post, 'score' => $score];
            }
        }
    }

    /** Кэш частей индекса обновляется только при изменении файлов в соответствующей части. */
    private function cachedBodies(int $bucket, array $posts, array $digests): array
    {
        $parts = [];
        foreach ($posts as $post) {
            $digest = $digests[$post->filePath] ?? null;
            if (!is_string($digest)) return [];
            $parts[$post->filePath] = $digest;
        }
        ksort($parts, SORT_STRING);
        $signature = hash('sha256', serialize($parts));
        $key = 'search-bodies-' . $bucket;
        $cached = $this->cache->get($key, $signature);
        if (is_array($cached) && count($cached) === count($parts)
            && array_filter($cached, fn($body) => !is_string($body)) === []
            && array_diff_key($parts, $cached) === []) return $cached;

        $bodies = [];
        $bytes = 0;
        foreach ($parts as $file => $digest) {
            $raw = @file_get_contents($file);
            // Если файл изменился между чтением метаданных и тела, не сохраняем несовместимый снимок.
            if ($raw === false || $bytes + strlen($raw) > self::CACHE_BUCKET_BYTES
                || hash('sha256', $raw) !== $digest) return [];
            $body = mb_strtolower(FrontmatterParser::parse($raw, false)['body'], 'UTF-8');
            $bytes += strlen($body);
            if ($bytes > self::CACHE_BUCKET_BYTES) return [];
            $bodies[$file] = $body;
        }
        $this->cache->set($key, $signature, $bodies);
        return $bodies;
    }

    // ----------------------------------------------------------------

    /** 0 — если хотя бы одно слово запроса не найдено нигде */
    private function score(Post $post, array $terms, ?Closure $bodyLookup = null): int
    {
        $title    = mb_strtolower($post->title, 'UTF-8');
        $tags     = mb_strtolower(implode(' ', $post->tags), 'UTF-8');
        $category = mb_strtolower($post->category, 'UTF-8');
        $excerpt  = mb_strtolower($post->excerpt_raw, 'UTF-8');
        $body     = null;

        $total = 0;
        foreach ($terms as $term) {
            $termScore = 0;
            if (str_contains($title, $term))    $termScore += 10;
            if (str_contains($tags, $term))     $termScore += 5;
            if (str_contains($category, $term)) $termScore += 3;
            if (str_contains($excerpt, $term))  $termScore += 2;

            if ($termScore === 0) {
                $body ??= $bodyLookup !== null ? $bodyLookup($post) : mb_strtolower($post->rawBody(false), 'UTF-8');
                if (str_contains($body, $term)) $termScore += 1;
            }

            if ($termScore === 0) return 0; // слово не найдено — пост не подходит
            $total += $termScore;
        }
        return $total;
    }
}
