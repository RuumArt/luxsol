<?php
require $_SERVER['DOCUMENT_ROOT'].'/bitrix/modules/main/include/prolog_admin_before.php';
/** @var CUser $USER */
/** @var CMain $APPLICATION */
if (!$USER->IsAdmin()) { $APPLICATION->AuthForm('Доступ разрешён только администратору.'); }
\Bitrix\Main\Loader::includeModule('sale');
$APPLICATION->SetTitle('Telegram швейной мастерской — доступ сотрудников');
$error = ''; $success = '';
try {
    \Room\Workshop\Installation::requireTables();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!check_bitrix_sessid()) { throw new RuntimeException('Сессия истекла. Обновите страницу.'); }
        $action = (string)($_POST['action'] ?? '');
        if (!in_array($action,['enable','disable'],true)) { throw new RuntimeException('Неизвестное действие.'); }
        \Room\Workshop\Access::set((string)($_POST['telegram_id'] ?? ''), $action==='enable',
            (string)($_POST['label'] ?? ''), (int)$USER->GetID());
        $success = $action==='enable' ? 'Доступ сотрудника включён.' : 'Доступ отключён. Старые подтверждения отменены.';
    }
    $users = \Room\Workshop\AccessTable::getList(['order'=>['UPDATED_AT'=>'DESC']])->fetchAll();
    $actions = \Room\Workshop\ActionTable::getList(['order'=>['UPDATED_AT'=>'DESC'],'limit'=>50])->fetchAll();
} catch (Throwable $e) { $error = $e->getMessage(); $users = []; $actions = []; }
require $_SERVER['DOCUMENT_ROOT'].'/bitrix/modules/main/include/prolog_admin_after.php';
if ($error !== '') { CAdminMessage::ShowMessage(htmlspecialcharsbx($error)); }
if ($success !== '') { echo '<p>',htmlspecialcharsbx($success),'</p>'; }
?>
<p>Сотрудник узнает свой Telegram ID командой «Старт» в боте. Доступ предоставляется каждому отдельно.</p>
<form method="post">
    <?=bitrix_sessid_post()?>
    <p><label>Telegram ID <input name="telegram_id" inputmode="numeric" pattern="[1-9][0-9]{0,18}" maxlength="19" required></label></p>
    <p><label>Имя сотрудника <input name="label" maxlength="80" required></label></p>
    <button name="action" value="enable">Включить доступ</button>
</form>
<h2>Сотрудники</h2>
<table class="adm-list-table"><thead><tr class="adm-list-table-header"><th>Сотрудник</th><th>Telegram ID</th><th>Доступ</th><th>Действие</th></tr></thead><tbody>
<?php foreach ($users as $employee): ?>
<tr><td><?=htmlspecialcharsbx($employee['LABEL'])?></td><td><?=htmlspecialcharsbx($employee['USER_ID'])?></td>
<td><?=$employee['ACTIVE']==='Y'?'Включён':'Отключён'?></td><td>
<form method="post"><?=bitrix_sessid_post()?>
<input type="hidden" name="telegram_id" value="<?=htmlspecialcharsbx($employee['USER_ID'])?>">
<input type="hidden" name="label" value="<?=htmlspecialcharsbx($employee['LABEL'])?>">
<button name="action" value="<?=$employee['ACTIVE']==='Y'?'disable':'enable'?>"><?=$employee['ACTIVE']==='Y'?'Отключить':'Включить'?></button>
</form></td></tr>
<?php endforeach; ?>
</tbody></table>
<h2>Последние действия</h2>
<table class="adm-list-table"><thead><tr class="adm-list-table-header"><th>Дата</th><th>Telegram ID</th><th>Заказ</th><th>Статус</th><th>Результат</th></tr></thead><tbody>
<?php foreach ($actions as $entry): ?>
<tr><td><?=htmlspecialcharsbx((string)$entry['UPDATED_AT'])?></td><td><?=htmlspecialcharsbx($entry['USER_ID'])?></td>
<td><?=htmlspecialcharsbx((string)$entry['ORDER_ID'])?></td><td><?=htmlspecialcharsbx($entry['SOURCE_STATUS'].' → '.$entry['TARGET_STATUS'])?></td>
<td><?=htmlspecialcharsbx($entry['STATE'])?></td></tr>
<?php endforeach; ?>
</tbody></table>
<?php require $_SERVER['DOCUMENT_ROOT'].'/bitrix/modules/main/include/epilog_admin.php'; ?>
