<?php declare(strict_types=1); defined('FFC_ADMIN') or exit; ?>
<div class="modal" id="media-pick-modal" hidden>
  <div class="modal__box modal__box--wide media-lib">
    <div class="media-lib__head">
      <h3 class="modal__title"><?= e(t('Медиатека')) ?></h3>
      <div class="segmented segmented--push" role="group" aria-label="<?= e(t('Вид')) ?>">
        <button type="button" class="segmented__btn js-media-pick-view" data-view="grid" aria-pressed="true" title="<?= e(t('Сетка')) ?>"><?= icon('grid') ?></button>
        <button type="button" class="segmented__btn js-media-pick-view" data-view="list" aria-pressed="false" title="<?= e(t('Список')) ?>"><?= icon('list') ?></button>
      </div>
      <button type="button" class="media-lib__close js-modal-close" title="<?= e(t('Закрыть')) ?>" aria-label="<?= e(t('Закрыть')) ?>"><?= icon('x') ?></button>
    </div>
    <div class="media-lib__body" id="media-pick-dropzone">
      <input type="search" id="media-pick-search" placeholder="<?= e(t('Поиск')) ?>" aria-label="<?= e(t('Поиск')) ?>">
      <p class="muted media-lib__empty" id="media-pick-empty" hidden><?= e(t('Ничего не найдено.')) ?></p>
      <div class="media-pick-grid" id="media-pick-grid"></div>
      <template id="media-pick-copy-icon"><?= icon('link') ?></template>
      <?php include __DIR__ . '/_lookup-pages.php'; ?>
    </div>
    <div class="media-lib__foot">
      <label class="btn btn--primary">
        <?= e(t('Загрузить файл')) ?>
        <input type="file" id="media-pick-input" aria-label="<?= e(t('Загрузить файл')) ?>" accept=".jpg,.jpeg,.png,.gif,.webp,.svg,.ico" hidden>
      </label>
      <span class="muted"><?= e(t('или перетащите файл в окно')) ?></span>
      <span class="muted" id="media-pick-status"></span>
    </div>
  </div>
</div>
