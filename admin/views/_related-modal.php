<?php declare(strict_types=1); defined('FFC_ADMIN') or exit; ?>
<?php /* Выбор материалов для блока «См. также». Требует $relatedOptions —
        список ['slug' => …, 'title' => …, 'category' => …] опубликованных
        постов без текущего. Значения складываются в поле #post-related
        через запятую: формат тот же, что у тегов, поэтому руками его тоже
        можно править. */ ?>
<div class="modal" id="related-modal" hidden>
  <div class="modal__box modal__box--wide media-lib">
    <div class="media-lib__head">
      <h3 class="modal__title"><?= e(t('См. также')) ?></h3>
      <button type="button" class="media-lib__close js-modal-close" title="<?= e(t('Закрыть')) ?>" aria-label="<?= e(t('Закрыть')) ?>"><?= icon('x') ?></button>
    </div>
    <div class="media-lib__body">
      <?php if (empty($relatedOptions)): ?>
        <p class="muted media-lib__empty"><?= e(t('Других опубликованных постов пока нет.')) ?></p>
      <?php else: ?>
        <input type="search" class="related-pick__search" id="related-search" placeholder="<?= e(t('Поиск по заголовку…')) ?>">
        <div class="related-pick" id="related-pick">
          <?php foreach ($relatedOptions as $opt): ?>
            <label class="related-pick__item" data-title="<?= e(mb_strtolower($opt['title'] . ' ' . $opt['slug'], 'UTF-8')) ?>">
              <input type="checkbox" value="<?= e($opt['slug']) ?>">
              <span class="related-pick__text">
                <span class="related-pick__title"><?= e($opt['title'] !== '' ? $opt['title'] : $opt['slug']) ?></span>
                <span class="related-pick__meta muted"><?= e($opt['category']) ?> · <?= e($opt['slug']) ?></span>
              </span>
            </label>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
    <div class="modal__actions">
      <button type="button" class="btn btn--secondary js-modal-close"><?= e(t('Отмена')) ?></button>
      <button type="button" class="btn btn--primary" id="related-apply"><?= e(t('Готово')) ?></button>
    </div>
  </div>
</div>
