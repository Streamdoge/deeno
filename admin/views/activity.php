<?php
declare(strict_types=1);
defined('FFC_ADMIN') or exit;

/**
 * @var array $rows  @var int $total  @var int $page  @var int $perPage
 * @var bool $logEnabled  @var string[] $logActors
 * @var string $fUser  @var string $fGroup  @var string $fSearch  @var bool $cleared
 * @var string $adminBase  @var Security $security
 */
$labels = ActivityLog::eventLabels();
$groups = ActivityLog::groups();

?>

<?php if (!empty($error)): ?>
  <div class="alert alert--danger"><?= e(t('Не удалось очистить журнал.')) ?></div>
<?php elseif ($cleared): ?>
  <div class="alert alert--success" data-toast><?= e(t('Журнал очищен.')) ?></div>
<?php endif; ?>

<?php if (!$logEnabled): ?>
  <div class="alert alert--info"><?= e(t('Запись журнала выключена в настройках — новые действия не фиксируются.')) ?></div>
<?php endif; ?>

<div class="filters">
  <form method="get" action="<?= e($adminBase) ?>activity/" class="filters__form js-autofilter">
  <select name="group">
    <option value=""><?= e(t('Все действия')) ?></option>
    <?php foreach ($groups as $key => $label): ?>
      <option value="<?= e($key) ?>" <?= $fGroup === $key ? 'selected' : '' ?>><?= e(t($label)) ?></option>
    <?php endforeach; ?>
  </select>
  <select name="user">
    <option value=""><?= e(t('Все пользователи')) ?></option>
    <?php foreach ($logActors as $u): ?>
      <option value="<?= e($u) ?>" <?= $fUser === $u ? 'selected' : '' ?>><?= e($u) ?></option>
    <?php endforeach; ?>
  </select>
  <input type="search" name="q" placeholder="<?= e(t('Поиск по объекту…')) ?>" value="<?= e($fSearch) ?>">
  </form>
  <?php if (!empty($rows)): ?>
    <button type="button" class="btn btn--icon btn--danger activity-clear" id="activity-clear-btn"
            title="<?= e(t('Очистить журнал')) ?>" aria-label="<?= e(t('Очистить журнал')) ?>"><?= icon('trash') ?></button>
  <?php endif; ?>
</div>

<div class="card">
<?php if (empty($rows)): ?>
  <p class="muted" style="padding:1rem"><?= e(t('Записей пока нет.')) ?></p>
<?php else: ?>
  <table class="table table--striped">
    <thead>
      <tr>
        <th><?= e(t('Когда')) ?></th>
        <th><?= e(t('Кто')) ?></th>
        <th><?= e(t('Действие')) ?></th>
        <th><?= e(t('Объект')) ?></th>
        <th><?= e(t('Адрес')) ?></th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($rows as $row): ?>
        <?php
          $event = (string)($row['event'] ?? '');
          $meta  = is_array($row['meta'] ?? null) ? $row['meta'] : [];
          // Мелочи показываем одной строкой под действием: статус, с каким
          // слагом сохранили, была ли смена пароля
          $notes = [];
          if (($meta['new'] ?? '') !== '')      $notes[] = t('создан');
          if (($meta['self'] ?? '') !== '')     $notes[] = t('свой профиль');
          if (($meta['remember'] ?? '') !== '') $notes[] = t('по сохранённому входу');
          if (($meta['auto'] ?? '') !== '')     $notes[] = t('по расписанию');
          if (($meta['password'] ?? '') !== '') $notes[] = t('смена пароля');
          if (($meta['status'] ?? '') !== '')   $notes[] = (string)$meta['status'];
          if (($meta['slug'] ?? '') !== '')     $notes[] = '→ ' . (string)$meta['slug'];
          // Роль показываем как есть — в списке пользователей она такая же
          if (($meta['role'] ?? '') !== '')     $notes[] = (string)$meta['role'];
        ?>
        <tr>
          <td class="muted" style="white-space:nowrap"><?= e(date('d.m.Y H:i', (int)($row['ts'] ?? 0))) ?></td>
          <td class="table__title"><?= ($row['user'] ?? '') !== '' ? e((string)$row['user']) : '—' ?></td>
          <td>
            <?= e(isset($labels[$event]) ? t($labels[$event]) : $event) ?>
            <?php if ($notes !== []): ?>
              <span class="muted" style="font-size:12px">· <?= e(implode(', ', $notes)) ?></span>
            <?php endif; ?>
          </td>
          <td class="muted" style="overflow-wrap:anywhere"><?= e((string)($row['target'] ?? '')) ?></td>
          <td class="muted" style="white-space:nowrap"><?= e((string)($row['ip'] ?? '')) ?></td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
</div>

<?php if ($total > $perPage): ?>
  <?php $totalPages = (int)ceil($total / $perPage); ?>
  <nav class="pagination">
    <?php for ($i = 1; $i <= $totalPages; $i++): ?>
      <?php $qs = http_build_query(array_filter([
          'group' => $fGroup, 'user' => $fUser, 'q' => $fSearch, 'page' => $i > 1 ? $i : null,
      ])); ?>
      <?php if ($i === $page): ?>
        <span class="current"><?= $i ?></span>
      <?php else: ?>
        <a href="<?= e($adminBase . 'activity/' . ($qs !== '' ? '?' . $qs : '')) ?>"><?= $i ?></a>
      <?php endif; ?>
    <?php endfor; ?>
  </nav>
<?php endif; ?>

<?php if (!empty($rows)): ?>
  <div class="modal" id="activity-clear-modal" hidden>
    <div class="modal__box">
      <h3 class="modal__title"><?= e(t('Очистить журнал?')) ?></h3>
      <p class="modal__text"><?= e(t('Все записи будут удалены безвозвратно. Само действие останется первой строкой нового журнала.')) ?></p>
      <form method="post" action="<?= e($adminBase) ?>activity/clear/">
        <?= $security->csrfField() ?>
        <div class="modal__actions">
          <button type="button" class="btn btn--secondary js-modal-close"><?= e(t('Отмена')) ?></button>
          <button type="submit" class="btn btn--danger"><?= e(t('Очистить')) ?></button>
        </div>
      </form>
    </div>
  </div>
<?php endif; ?>
