<?php
declare(strict_types=1);
defined('FFC_ADMIN') or exit;
$canPurge = ($user['role'] ?? '') === 'admin' && empty($demoMode);
?>
<?php if ($error): ?><div class="alert alert--danger"><?= e(t($error === 'purge' ? 'Не удалось полностью удалить материал.' : 'Не удалось восстановить материал. Проверьте, свободен ли его адрес.')) ?></div><?php elseif ($purged): ?><div class="alert alert--success" data-toast><?= e(t('Материал удалён окончательно.')) ?></div><?php endif; ?>
<div class="card">
  <?php if (!$items): ?><p class="muted" style="padding:1rem"><?= e(t('Корзина пуста.')) ?></p><?php else: ?>
  <table class="table table--striped">
    <thead><tr><th><?= e(t('Заголовок')) ?></th><th><?= e(t('Тип')) ?></th><th><?= e(t('Дата удаления')) ?></th><th><?= e(t('До удаления')) ?></th><th class="table__actions-head"><?= e(t('Действия')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($items as $item): ?>
      <?php
      $remaining = max(0, $item['deleted'] + TrashManager::TTL - time());
      $days = intdiv($remaining, 86400);
      $hours = intdiv($remaining % 86400, 3600);
      $left = $remaining > 0 && $remaining < 3600 ? '< 1 ' . t('ч.')
          : ($days > 0 ? $days . ' ' . t('дн.') . ' ' : '') . $hours . ' ' . t('ч.');
      ?>
      <tr>
        <td><?= e((string)($item['meta']['title'] ?? $item['file'])) ?></td>
        <td><?= e(t($item['type'] === 'page' ? 'Страница' : 'Пост')) ?></td>
        <td class="muted"><?= e(date('Y-m-d H:i', $item['deleted'])) ?></td>
        <td class="muted" data-trash-remaining="<?= $remaining ?>"><?= e($left) ?></td>
        <td class="table__actions">
          <form method="post" action="<?= e($adminBase . $item['type'] . 's/recover/') ?>" class="table__inline-form">
            <?= $security->csrfField() ?><input type="hidden" name="id" value="<?= e($item['id']) ?>">
            <button type="submit" class="btn btn--small btn--secondary" title="<?= e(t('Восстановить')) ?>" aria-label="<?= e(t('Восстановить')) ?>"><?= icon('restore') ?></button>
          </form>
          <?php if ($canPurge): ?>
            <button type="button" class="btn btn--small btn--danger js-delete" title="<?= e(t('Удалить окончательно')) ?>" aria-label="<?= e(t('Удалить окончательно')) ?>" data-file="<?= e($item['id']) ?>" data-title="<?= e((string)($item['meta']['title'] ?? $item['file'])) ?>"><?= icon('trash') ?></button>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>

<?php if ($canPurge): ?>
<div class="modal" id="delete-modal" hidden>
  <div class="modal__box">
    <h3 class="modal__title"><?= e(t('Удалить окончательно?')) ?></h3>
    <p class="modal__text">«<span id="delete-title"></span>» <?= e(t('будет удалён безвозвратно вместе с историей версий.')) ?></p>
    <form method="post" action="<?= e($adminBase) ?>trash/purge/">
      <?= $security->csrfField() ?>
      <input type="hidden" name="id" id="delete-file" value="">
      <div class="modal__actions">
        <button type="button" class="btn btn--secondary btn--icon js-modal-close" title="<?= e(t('Отмена')) ?>" aria-label="<?= e(t('Отмена')) ?>"><?= icon('x') ?></button>
        <button type="submit" class="btn btn--danger btn--icon" title="<?= e(t('Удалить окончательно')) ?>" aria-label="<?= e(t('Удалить окончательно')) ?>"><?= icon('trash') ?></button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>
