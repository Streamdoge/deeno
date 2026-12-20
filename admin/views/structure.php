<?php
declare(strict_types=1);
defined('FFC_ADMIN') or exit;

/**
 * @var array $tree  разделы: ['slug','title','posts' => Post[]]
 * @var bool $manualPosts  @var bool $manualSections
 * @var string $adminBase  @var Security $security
 */
$statuses = statusLabels();
?>

<?php if (!$manualPosts || !$manualSections): ?>
  <div class="alert alert--info">
    <?php if (!$manualPosts && !$manualSections): ?>
      <?= e(t('Порядок разделов и статей сейчас считается автоматически (Настройки → «Сайт»). Перетаскивание запомнит только перенос статьи в другой раздел.')) ?>
    <?php elseif (!$manualPosts): ?>
      <?= e(t('Порядок статей внутри раздела считается автоматически (Настройки → «Сайт»). Перенос статьи в другой раздел работает и сейчас.')) ?>
    <?php else: ?>
      <?= e(t('Порядок разделов считается автоматически (Настройки → «Сайт»). Порядок статей и переносы сохраняются.')) ?>
    <?php endif; ?>
  </div>
<?php endif; ?>

<?php if (empty($tree)): ?>
  <div class="card"><p class="muted" style="margin:0"><?= e(t('Материалов пока нет.')) ?></p></div>
<?php else: ?>
  <div class="structure" id="structure"
       data-url="<?= e($adminBase) ?>reorder/"
       data-csrf="<?= e($security->csrfToken()) ?>"
       data-version="<?= e($structureVersion) ?>"
       data-manual-posts="<?= $manualPosts ? '1' : '0' ?>"
       data-manual-sections="<?= $manualSections ? '1' : '0' ?>">
    <?php foreach ($tree as $section): ?>
      <div class="card structure__section"<?= !empty($section['depth']) ? ' style="margin-inline-start:min(25%,' . ((int)$section['depth'] * 24) . 'px)"' : '' ?> data-category="<?= e($section['slug']) ?>">
        <div class="structure__head">
          <?= icon('tag') ?>
          <h2 class="card__title structure__title"><?= e($section['title']) ?></h2>
          <span class="structure__count"><?= count($section['posts']) ?></span>
        </div>
        <div class="structure__items">
          <?php foreach ($section['posts'] as $post): ?>
            <div class="structure__item" draggable="true" data-file="<?= e(basename($post->filePath)) ?>" data-position="<?= (int)$post->position ?>">
              <span class="structure__grip" aria-hidden="true"><?= icon('menu') ?></span>
              <a class="structure__name" href="<?= e($adminBase) ?>posts/edit/?file=<?= e(urlencode(basename($post->filePath))) ?>">
                <?= e($post->title !== '' ? $post->title : $post->slug) ?>
              </a>
              <?php if ($post->status !== 'published'): ?>
                <span class="badge badge--<?= e($post->status) ?>"><?= e($statuses[$post->status] ?? $post->status) ?></span>
              <?php endif; ?>
              <span class="structure__date muted"><?= e($post->date()) ?></span>
            </div>
          <?php endforeach; ?>
          <p class="structure__empty muted"<?= empty($section['posts']) ? '' : ' hidden' ?>><?= e(t('Пусто — перетащите статью сюда.')) ?></p>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
