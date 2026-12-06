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
        if ($action==='managers') {
            \Room\Workshop\Settings::setManagers((string)($_POST['managers']??''));$success='Получатели обращений сохранены.';
        } elseif ($action==='note') {
            $order=(new \Room\Workshop\BitrixGateway())->findNumber(trim((string)($_POST['order_number']??'')));
            if(!$order){throw new RuntimeException('Заказ с индивидуальными размерами не найден.');}
            $r=\Room\Workshop\Workspace::setNote('admin:'.$USER->GetID(),$order['id'],(string)($_POST['note']??''),true);
            if($r['result']!=='saved'){throw new RuntimeException('Заказ занят. Повторите сохранение.');}$success='Производственная заметка сохранена.';
        } elseif ($action==='retry_issue') {
            \Room\Workshop\Outbox::retry((string)($_POST['issue_id']??''));$success='Повторная отправка обращения поставлена в очередь.';
        } else {
        if (!in_array($action,['enable','disable'],true)) { throw new RuntimeException('Неизвестное действие.'); }
        \Room\Workshop\Access::set((string)($_POST['telegram_id'] ?? ''), $action==='enable',
            (string)($_POST['label'] ?? ''), (int)$USER->GetID());
        $success = $action==='enable' ? 'Доступ сотрудника включён.' : 'Доступ отключён. Старые подтверждения отменены.';
        }
    }
    $users = \Room\Workshop\AccessTable::getList(['order'=>['UPDATED_AT'=>'DESC']])->fetchAll();
    $actions = \Room\Workshop\ActionTable::getList(['order'=>['UPDATED_AT'=>'DESC'],'limit'=>50])->fetchAll();
    $issues = \Room\Workshop\IssueTable::getList(['order'=>['CREATED_AT'=>'DESC'],'limit'=>50])->fetchAll();
} catch (Throwable $e) { $error = $e->getMessage(); $users = []; $actions = []; $issues=[]; }
require $_SERVER['DOCUMENT_ROOT'].'/bitrix/modules/main/include/prolog_admin_after.php';
if ($error !== '') { CAdminMessage::ShowMessage(htmlspecialcharsbx($error)); }
if ($success !== '') { echo '<p>',htmlspecialcharsbx($success),'</p>'; }
?>
<p>Сотрудник узнает свой Telegram ID командой «Старт» в боте. Доступ предоставляется каждому отдельно.</p>
<h2>Получатели обращений</h2>
<form method="post"><?=bitrix_sessid_post()?>
<label>Telegram ID менеджеров через запятую <input name="managers" size="50" value="<?=htmlspecialcharsbx(implode(',',\Room\Workshop\Settings::managerIds()))?>"></label>
<button name="action" value="managers">Сохранить получателей</button></form>
<h2>Заметка для производства</h2>
<p>Заметка видна сотрудникам бота. Сохраняйте здесь инструкции по изготовлению без контактов клиента и цен. Пустое поле очищает заметку.</p>
<form method="post"><?=bitrix_sessid_post()?>
<label>Номер заказа <input name="order_number" pattern="[1-9][0-9]{0,11}" required></label><br>
<textarea name="note" rows="4" cols="80" maxlength="2000"></textarea><br>
<button name="action" value="note">Сохранить заметку</button></form>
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
<h2>Обращения сотрудников</h2>
<table class="adm-list-table"><thead><tr class="adm-list-table-header"><th>Заказ</th><th>Тема</th><th>Комментарий</th><th>Статус</th><th>Доставка менеджеру</th></tr></thead><tbody>
<?php foreach($issues as $issue): ?>
<tr><td><?=htmlspecialcharsbx((string)$issue['ORDER_ID'])?></td><td><?=htmlspecialcharsbx(\Room\Workshop\Workspace::TOPICS[$issue['KIND']]??$issue['KIND'])?></td>
<td><?=nl2br(htmlspecialcharsbx($issue['COMMENT']))?></td><td><?=htmlspecialcharsbx($issue['STATE'])?></td><td>
<?php $deliveries=\Room\Workshop\DeliveryTable::getList(['filter'=>['=ISSUE_ID'=>$issue['ID']]])->fetchAll();
foreach($deliveries as $delivery){echo htmlspecialcharsbx($delivery['MANAGER_ID'].': '.$delivery['STATE']),'<br>';}
if(!$deliveries){echo 'Ожидает настройки получателя или обработки';} ?>
<?php if(array_filter($deliveries,static fn($r)=>in_array($r['STATE'],['sending','uncertain'],true))): ?>
<form method="post"><?=bitrix_sessid_post()?>
<input type="hidden" name="issue_id" value="<?=htmlspecialcharsbx($issue['ID'])?>">
<button name="action" value="retry_issue" onclick="return confirm('Повторить отправку? После сетевого сбоя первое сообщение могло уже прийти.');">Повторить после сбоя</button></form>
<?php endif; ?>
</td></tr>
<?php endforeach; ?></tbody></table>
<h2>Последние действия</h2>
<table class="adm-list-table"><thead><tr class="adm-list-table-header"><th>Дата</th><th>Telegram ID</th><th>Заказ</th><th>Статус</th><th>Результат</th></tr></thead><tbody>
<?php foreach ($actions as $entry): ?>
<tr><td><?=htmlspecialcharsbx((string)$entry['UPDATED_AT'])?></td><td><?=htmlspecialcharsbx($entry['USER_ID'])?></td>
<td><?=htmlspecialcharsbx((string)$entry['ORDER_ID'])?></td><td><?=htmlspecialcharsbx($entry['SOURCE_STATUS'].' → '.$entry['TARGET_STATUS'])?></td>
<td><?=htmlspecialcharsbx($entry['STATE'])?></td></tr>
<?php endforeach; ?>
</tbody></table>
<?php require $_SERVER['DOCUMENT_ROOT'].'/bitrix/modules/main/include/epilog_admin.php'; ?>
