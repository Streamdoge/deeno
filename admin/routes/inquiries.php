<?php
declare(strict_types=1);
defined('FFC_ADMIN') or exit;

if (!defined('DEENO_CONTACT_FORM')) return;
requireRole(['admin', 'editor'], $user);

if ($sub === 'delete' && $isPost) {
    requireRole(['admin'], $user);
    if (isDemoMode()) demoDenied($adminBase . 'inquiries/');
    if (!$security->verifyCsrf($_POST['csrf'] ?? null)) csrfFail();
    $ok = InquiryManager::delete((string)($_POST['id'] ?? ''));
    adminRedirect($adminBase . 'inquiries/?' . ($ok ? 'deleted=1' : 'error=1'));
}
if ($sub !== '' || $isPost) return;

$number = max(1, min(intdiv(PHP_INT_MAX, InquiryManager::PER_PAGE), (int)($_GET['page'] ?? 1)));
$id = (string)($_GET['id'] ?? '');
$selected = $id !== '' && !isDemoMode() ? InquiryManager::find($id) : null;
if ($id !== '' && $selected === null) {
    adminErrorPage(404, t('Заявка не найдена'), '');
}
$list = isDemoMode() ? ['items' => [], 'total' => 0] : InquiryManager::page($number);
adminRender('inquiries', $common + [
    'title' => t('Заявки'),
    'items' => $list['items'],
    'total' => $list['total'],
    'page' => $number,
    'selected' => $selected,
    'deleted' => isset($_GET['deleted']),
    'error' => isset($_GET['error']),
]);
exit;
