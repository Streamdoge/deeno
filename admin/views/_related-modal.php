<?php declare(strict_types=1); defined('FFC_ADMIN') or exit; ?>
<?php /* Выбор материалов для блока «См. также». Оформлена и ведёт себя как
        джамп-бар (⌘K): строка поиска, список, стрелки и Enter — чтобы в панели
        не появилось второго вида «окна со списком». Клик по строке добавляет
        слаг в поле #post-related (повторный — убирает) и закрывает окно.
        Требует $relatedOptions: ['slug', 'title', 'category']. */ ?>
<div class="modal jump" id="related-modal" hidden>
  <div class="modal__box jump__box">
    <div class="jump__field">
      <?= icon('search') ?>
      <input type="text" id="related-search" autocomplete="off"
             placeholder="<?= e(t('Найти пост для блока «Читайте также»…')) ?>">
      <kbd>Esc</kbd>
    </div>
    <div class="jump__list" id="related-list" role="listbox">
      <?php if (empty($relatedOptions)): ?>
        <p class="jump__empty"><?= e(t('Других опубликованных постов пока нет.')) ?></p>
      <?php else: ?>
        <?php foreach ($relatedOptions as $opt): ?>
          <button type="button" class="jump__item" role="option" aria-selected="false"
                  data-slug="<?= e($opt['slug']) ?>"
                  data-search="<?= e(mb_strtolower($opt['title'] . ' ' . $opt['slug'], 'UTF-8')) ?>">
            <span><?= e($opt['title'] !== '' ? $opt['title'] : $opt['slug']) ?></span>
            <span class="jump__meta"><?= e($opt['category']) ?></span>
          </button>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
  </div>
</div>
