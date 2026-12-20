<?php
declare(strict_types=1);
defined('FFC_ADMIN') or exit;
$canDelete = ($user['role'] ?? '') === 'admin' && empty($demoMode);
?>
<?php if ($error): ?>
  <div class="alert alert--danger"><?= e(t('Не удалось удалить заявку.')) ?></div>
<?php elseif ($deleted): ?>
  <div class="alert alert--success" data-toast><?= e(t('Заявка удалена.')) ?></div>
<?php endif; ?>

<?php if ($selected !== null): ?>
  <div class="filters">
    <a class="btn btn--secondary" href="<?= e($adminBase) ?>inquiries/"><?= e(t('Заявки')) ?></a>
    <a class="btn btn--primary" href="mailto:<?= e((string)$selected['email']) ?>"><?= icon('mail') ?><?= e(t('Ответить')) ?></a>
  </div>
  <div class="card">
    <h2 class="card__title"><?= e((string)$selected['name']) ?></h2>
    <p class="muted"><?= e((string)$selected['email']) ?> · <?= e(date('Y-m-d H:i', (int)$selected['time'])) ?></p>
    <p style="white-space:pre-wrap;overflow-wrap:anywhere;"><?= e((string)$selected['message']) ?></p>
  </div>
<?php else: ?>
  <div class="card">
    <?php if ($items === []): ?>
      <p class="muted" style="padding:1rem"><?= e(t('Заявок пока нет.')) ?></p>
    <?php else: ?>
      <table class="table table--striped">
        <thead><tr>
          <th><?= e(t('Дата')) ?></th><th><?= e(t('Имя')) ?></th><th>Email</th><th><?= e(t('Сообщение')) ?></th>
          <?php if ($canDelete): ?><th class="table__actions-head"><?= e(t('Действия')) ?></th><?php endif; ?>
        </tr></thead>
        <tbody>
        <?php foreach ($items as $itemId => $item): ?>
          <tr>
            <td class="muted"><?= e(date('Y-m-d H:i', (int)$item['time'])) ?></td>
            <td class="table__title"><a href="<?= e($adminBase) ?>inquiries/?id=<?= e($itemId) ?>"><?= e((string)$item['name']) ?></a></td>
            <td class="muted"><?= e((string)$item['email']) ?></td>
            <td><?= e(mb_strimwidth((string)$item['message'], 0, 100, '…')) ?></td>
            <?php if ($canDelete): ?><td class="table__actions">
              <button type="button" class="btn btn--small btn--danger js-delete" aria-label="<?= e(t('Удалить')) ?>" title="<?= e(t('Удалить')) ?>" data-file="<?= e($itemId) ?>" data-title="<?= e((string)$item['name']) ?>"><?= icon('trash') ?></button>
            </td><?php endif; ?>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>
  <?php if ($total > InquiryManager::PER_PAGE): ?>
    <nav class="pagination">
      <?php if ($page > 1): ?><a href="?page=<?= $page - 1 ?>">←</a><?php endif; ?>
      <span><?= $page ?> / <?= (int)ceil($total / InquiryManager::PER_PAGE) ?></span>
      <?php if ($page * InquiryManager::PER_PAGE < $total): ?><a href="?page=<?= $page + 1 ?>">→</a><?php endif; ?>
    </nav>
  <?php endif; ?>
<?php endif; ?>

<?php if ($canDelete): ?>
  <div class="modal" id="delete-modal" hidden>
    <div class="modal__box">
      <h3 class="modal__title"><?= e(t('Удалить заявку?')) ?></h3>
      <p class="modal__text" id="delete-title"></p>
      <form method="post" action="<?= e($adminBase) ?>inquiries/delete/">
        <?= $security->csrfField() ?>
        <input type="hidden" name="id" id="delete-file">
        <div class="modal__actions">
          <button type="button" class="btn btn--secondary btn--icon js-modal-close" title="<?= e(t('Отмена')) ?>" aria-label="<?= e(t('Отмена')) ?>"><?= icon('x') ?></button>
          <button type="submit" class="btn btn--danger btn--icon" title="<?= e(t('Удалить')) ?>" aria-label="<?= e(t('Удалить')) ?>"><?= icon('trash') ?></button>
        </div>
      </form>
    </div>
  </div>
<?php endif; ?>
