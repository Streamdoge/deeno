<?php declare(strict_types=1); defined('FFC_ADMIN') or exit; ?>
<div class="modal jump" id="related-modal" aria-label="<?= e(t('Читайте также')) ?>" data-except="<?= e($filename ?? '') ?>" hidden>
  <div class="modal__box jump__box">
    <div class="jump__field">
      <?= icon('search') ?>
      <input type="text" id="related-search" aria-label="<?= e(t('Поиск')) ?>" autocomplete="off"
             placeholder="<?= e(t('Найти пост для блока «Читайте также»…')) ?>">
      <kbd>Esc</kbd>
    </div>
    <div class="jump__list" id="related-list" role="listbox">
    </div>
    <?php include __DIR__ . '/_lookup-pages.php'; ?>
  </div>
</div>
