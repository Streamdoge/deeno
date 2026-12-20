<?php
declare(strict_types=1);

// Только новая тестовая копия, подготовленная tests/copy-site.sh.
$root = realpath($argv[1] ?? '');
if (!$root || !is_file($root . '/index.php') || is_file($root . '/config.php')
    || is_file($root . '/config.json') || glob($root . '/users/*.php') || glob($root . '/content/posts/*.md')) {
    fwrite(STDERR, "A clean, isolated site copy is required.\n");
    exit(1);
}
define('ROOT_DIR', $root);
spl_autoload_register(fn($class) => require ROOT_DIR . '/system/' . $class . '.php');
require ROOT_DIR . '/system/version.php';
$posts = (int)($argv[3] ?? 60);
$media = (int)($argv[4] ?? 55);
if (!DataFile::write(ROOT_DIR . '/config.php', [
    'site_title' => 'Acceptance fixture', 'site_url' => $argv[2], 'theme' => 'default',
    'language' => 'en', 'timezone' => 'UTC', 'posts_per_page' => 10, 'cache_enabled' => true,
    'current_build' => DEENO_VERSION, 'installed' => true, 'plugins' => ['rss'],
    'sitemap_enabled' => true, 'backup_schedule' => 'off', 'backups_dir' => dirname(ROOT_DIR) . '/archives',
])) exit(1);
foreach (['admin' => 'admin', 'editor1' => 'editor', 'editor2' => 'editor', 'editor3' => 'editor', 'author' => 'author'] as $name => $role) {
    if (!DataFile::write(ROOT_DIR . '/users/' . $name . '.php', [
        'username' => $name, 'display_name' => ucfirst($name), 'email' => $name . '@example.invalid',
        'password' => password_hash('FixtureTestPassword123', PASSWORD_BCRYPT, ['cost' => 8]),
        'role' => $role, 'active' => true,
    ])) exit(1);
}
$categories = new CategoryManager();
for ($i = 0; $i < 20; $i++) $categories->save('section-' . $i, 'Section ' . $i, '', $i);
file_put_contents(ROOT_DIR . '/content/pages/about.md', FrontmatterSerializer::serialize([
    'title' => 'About acceptance', 'status' => 'published', 'slug' => 'about', 'show_in_menu' => true,
], 'About acceptance fixture'));
file_put_contents(ROOT_DIR . '/content/posts/private-fixture.md', FrontmatterSerializer::serialize([
    'title' => 'Private acceptance', 'status' => 'draft', 'slug' => 'private-fixture', 'category' => 'section-0', 'author' => 'admin',
], 'PRIVATE-READINESS-DO-NOT-LEAK'));
for ($i = 0; $i < $posts; $i++) {
    $slug = 'post-' . $i;
    file_put_contents(ROOT_DIR . '/content/posts/' . $slug . '.md', FrontmatterSerializer::serialize([
        'title' => 'Post ' . $i, 'slug' => $slug, 'category' => 'section-' . ($i % 20), 'status' => 'published',
        'author' => 'editor' . (($i % 3) + 1), 'date' => '2026-01-01', 'tags' => ['fixture', 'group-' . ($i % 5)],
    ], 'FIXTURE-CONTENT-' . $i . "\n" . str_repeat('Synthetic performance text. ', 147)));
}
for ($i = 0; $i < $media; $i++) {
    file_put_contents(ROOT_DIR . '/media/image-' . $i . '.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="32" height="32"><rect width="32" height="32" fill="#abc"/></svg>');
}
