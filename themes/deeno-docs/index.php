<?php declare(strict_types=1);
$e = fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$categoryManager = new CategoryManager();
$secList  = $sections ?? [];
$byCat = [];
foreach ($posts as $p) {
    $slug = $p->category !== '' ? $p->category : Post::DEFAULT_CATEGORY;
    $byCat[$slug][] = $p;
}
$secList = array_values(array_filter($secList, fn($slug) => !empty($byCat[$slug])));
?>

<?php if (isset($searchQuery)): ?>
  <article class="doc">
    <p class="doc__eyebrow"><?= $e($tr('Поиск')) ?></p>
    <h1 class="doc__title">«<?= $e($searchQuery) ?>»</h1>
    <p class="doc__lead"><?= $e($tr('Найдено:')) ?> <?= $total ?? count($posts) ?></p>
    <?php if (empty($posts)): ?>
      <p class="doc__lead"><?= $e($tr('Ничего не найдено. Попробуйте другой запрос.')) ?></p>
    <?php else: ?>
      <ul class="doc-list">
        <?php foreach ($posts as $p): ?>
          <li><a href="<?= $e($p->url()) ?>"><?= $e($p->title) ?></a></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </article>

<?php elseif (isset($category) || isset($tag) || isset($author) || isset($archive)): ?>
  <article class="doc">
    <h1 class="doc__title"><?= $e($categoryTitle ?? (isset($tag) ? '#' . $tag : ($author['name'] ?? $archive['title'] ?? ''))) ?></h1>
    <?php if (!empty($categoryDescription)): ?>
      <p class="doc__lead"><?= $e($categoryDescription) ?></p>
    <?php endif; ?>
    <?php if (!empty($category) && !empty($sectionChildren[$category])): ?>
      <ul class="doc-list">
        <?php foreach ($sectionChildren[$category] as $child): ?>
          <li><a href="<?= $e($site->categoryUrl($child)) ?>"><?= $e($categoryManager->get($child)['title']) ?></a></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <ul class="doc-list">
      <?php foreach ($posts as $p): ?>
        <li><a href="<?= $e($p->url()) ?>"><?= $e($p->title) ?></a></li>
      <?php endforeach; ?>
    </ul>
  </article>

<?php else: ?>
  <article class="doc">
    <h1 class="doc__title"><?= $e($site->title) ?></h1>
    <?php $lead = $site->tagline !== '' ? $site->tagline : $site->description; ?>
    <?php if ($lead !== ''): ?><p class="doc__lead"><?= $e($lead) ?></p><?php endif; ?>

    <?php if (empty($secList)): ?>
      <p class="doc__lead"><?= $e($tr('Постов пока нет.')) ?></p>
    <?php else: ?>
      <div class="doc-index">
        <?php foreach ($secList as $s): ?>
          <section class="doc-index__sec">
            <h2><a href="<?= $e($site->categoryUrl($s)) ?>"><?= $e($categoryManager->get($s)['title']) ?></a></h2>
            <ul class="doc-list">
              <?php foreach ($byCat[$s] as $p): ?>
                <li><a href="<?= $e($p->url()) ?>"><?= $e($p->title) ?></a></li>
              <?php endforeach; ?>
            </ul>
          </section>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </article>
<?php endif; ?>

<?php if (isset($total, $perPage) && $total > $perPage): ?>
  <?php $currentPage = $page ?? 1; $totalPages = (int)ceil($total / $perPage); ?>
  <nav class="doc-list" aria-label="<?= $e($tr('Страницы')) ?>">
    <?php if ($currentPage > 1): ?><a href="<?= $e($paginationUrl($currentPage - 1)) ?>">←</a><?php endif; ?>
    <span><?= $currentPage ?> / <?= $totalPages ?></span>
    <?php if ($currentPage < $totalPages): ?><a href="<?= $e($paginationUrl($currentPage + 1)) ?>">→</a><?php endif; ?>
  </nav>
<?php endif; ?>
