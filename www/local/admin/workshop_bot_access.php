<?php

use Bitrix\Main\Loader;
use Room\Workshop\Access;
use Room\Workshop\AccessTable;
use Room\Workshop\ActionTable;
use Room\Workshop\BitrixGateway;
use Room\Workshop\DeliveryTable;
use Room\Workshop\Installation;
use Room\Workshop\IssueTable;
use Room\Workshop\Outbox;
use Room\Workshop\Policy;
use Room\Workshop\Settings;
use Room\Workshop\Workspace;

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_before.php';
/** @var CUser $USER */
/** @var CMain $APPLICATION */
if (!$USER->IsAdmin()) {
    $APPLICATION->AuthForm('Доступ разрешён только администратору.');
    return;
}

Loader::includeModule('sale');
$APPLICATION->SetTitle('Telegram-бот мастерской');
// Keep native menu selection when the panel is opened from an older bookmark.
$pagePath = '/bitrix/admin/luxsol_workshop_bot.php';
$APPLICATION->SetCurPage($pagePath);

$tabs = new CAdminTabControl('workshopAccessTabs', [
    ['DIV' => 'workshop_employees', 'TAB' => 'Сотрудники', 'TITLE' => 'Доступ сотрудников к боту'],
    ['DIV' => 'workshop_notes', 'TAB' => 'Заметки', 'TITLE' => 'Заметка для производства'],
    ['DIV' => 'workshop_issues', 'TAB' => 'Обращения', 'TITLE' => 'Обращения сотрудников и получатели'],
    ['DIV' => 'workshop_log', 'TAB' => 'История', 'TITLE' => 'Последние изменения статусов'],
], true, true);

$pageUrl = $pagePath . '?lang=' . rawurlencode(LANGUAGE_ID);
$tabUrl = static fn(string $id): string => htmlspecialcharsbx($pageUrl . '&workshopAccessTabs_active_tab=' . $id);
$post = static fn(string $name): string => is_string($_POST[$name] ?? null) ? $_POST[$name] : '';

$success = '';
$errors = [];
$users = $issues = $actions = $issueDeliveries = [];
$managers = '';
$ready = false;

try {
    Installation::requireTables();
    $ready = true;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!check_bitrix_sessid()) {
            throw new RuntimeException('Сессия истекла. Обновите страницу.');
        }

        $action = $post('action');
        switch ($action) {
            case 'managers':
                Settings::setManagers($post('managers'));
                $success = 'Получатели обращений сохранены.';
                break;
            case 'note':
                $order = (new BitrixGateway())->findNumber(trim($post('order_number')));
                if (!$order) {
                    throw new RuntimeException('Заказ с индивидуальными размерами не найден.');
                }
                $result = Workspace::setNote('admin:' . $USER->GetID(), $order['id'], $post('note'), true);
                if ($result['result'] !== 'saved') {
                    throw new RuntimeException('Не удалось сохранить заметку. Проверьте состояние заказа и повторите попытку.');
                }
                $success = 'Производственная заметка сохранена.';
                break;
            case 'retry_issue':
                Outbox::retry($post('issue_id'));
                $success = 'Повторная отправка обращения поставлена в очередь.';
                break;
            case 'enable':
            case 'disable':
                Access::set($post('telegram_id'), $action === 'enable', $post('label'), (int)$USER->GetID());
                $success = $action === 'enable'
                    ? 'Доступ сотрудника включён.'
                    : 'Доступ отключён. Старые подтверждения отменены.';
                break;
            default:
                throw new RuntimeException('Неизвестное действие.');
        }
    }
} catch (Throwable $e) {
    $errors[] = $e->getMessage();
}

if ($ready) {
    try {
        $users = AccessTable::getList(['order' => ['UPDATED_AT' => 'DESC']])->fetchAll();
        $actions = ActionTable::getList(['order' => ['UPDATED_AT' => 'DESC'], 'limit' => 50])->fetchAll();
        $issues = IssueTable::getList(['order' => ['CREATED_AT' => 'DESC'], 'limit' => 50])->fetchAll();
        $managers = implode(', ', Settings::managerIds());
        if ($issues) {
            $deliveries = DeliveryTable::getList(['filter' => ['@ISSUE_ID' => array_column($issues, 'ID')]]);
            while ($delivery = $deliveries->fetch()) {
                $issueDeliveries[$delivery['ISSUE_ID']][] = $delivery;
            }
        }
    } catch (Throwable $e) {
        $errors[] = $e->getMessage();
    }
}

$makeList = static function (string $id, array $columns): CAdminList {
    $list = new CAdminList($id);
    $headers = [];
    foreach ($columns as $column => $label) {
        $headers[] = ['id' => $column, 'content' => $label, 'default' => true];
    }
    $list->AddHeaders($headers);
    return $list;
};

$employeeList = $makeList('luxsol_workshop_employees', [
    'LABEL' => 'Сотрудник', 'USER_ID' => 'Telegram ID', 'ACTIVE' => 'Доступ', 'ACTION' => 'Действие',
]);
foreach ($users as $index => $employee) {
    $active = $employee['ACTIVE'] === 'Y';
    $row = $employeeList->AddRow($index + 1, [
        'LABEL' => $employee['LABEL'],
        'USER_ID' => $employee['USER_ID'],
        'ACTIVE' => $active ? 'Включён' : 'Отключён',
    ]);
    $row->AddViewField('ACTION', '<input type="submit" form="workshop_employee_' . $index
        . '" value="' . ($active ? 'Отключить' : 'Включить') . '">');
}

$deliveryLabels = [
    'pending' => 'В очереди', 'sending' => 'Отправляется', 'sent' => 'Отправлено',
    'uncertain' => 'Требуется проверка', 'cancelled' => 'Отменено',
];
$issueList = $makeList('luxsol_workshop_issues', [
    'ORDER_ID' => 'Заказ', 'KIND' => 'Тема', 'COMMENT' => 'Комментарий',
    'STATE' => 'Статус', 'DELIVERY' => 'Доставка менеджеру', 'ACTION' => 'Действие',
]);
$retryForms = [];
foreach ($issues as $index => $issue) {
    $messages = [];
    foreach ($issueDeliveries[$issue['ID']] ?? [] as $delivery) {
        $messages[] = htmlspecialcharsbx($delivery['MANAGER_ID'] . ' — ' . ($deliveryLabels[$delivery['STATE']] ?? $delivery['STATE']));
        if (in_array($delivery['STATE'], ['sending', 'uncertain'], true)) {
            $retryForms[$index] = $issue['ID'];
        }
    }
    $row = $issueList->AddRow($index + 1, [
        'ORDER_ID' => $issue['ORDER_ID'],
        'KIND' => Workspace::TOPICS[$issue['KIND']] ?? $issue['KIND'],
        'STATE' => $issue['STATE'] === 'closed' ? 'Закрыто' : 'Открыто',
    ]);
    $row->AddViewField('COMMENT', nl2br(htmlspecialcharsbx($issue['COMMENT'])));
    $row->AddViewField('DELIVERY', $messages ? implode('<br>', $messages) : 'Ожидает отправки');
    if (isset($retryForms[$index])) {
        $row->AddViewField('ACTION', '<input type="submit" form="workshop_retry_' . $index . '" value="Повторить после сбоя">');
    }
}

$actionLabels = [
    'pending' => 'Ожидает подтверждения', 'applying' => 'Применяется', 'applied' => 'Применено',
    'stale' => 'Подтверждение устарело', 'cancelled' => 'Отменено', 'uncertain' => 'Требуется проверка',
];
$actionList = $makeList('luxsol_workshop_actions', [
    'UPDATED_AT' => 'Дата', 'USER_ID' => 'Telegram ID', 'ORDER_ID' => 'Заказ',
    'STATUS' => 'Переход статуса', 'STATE' => 'Результат',
]);
foreach ($actions as $index => $entry) {
    $from = Policy::LABELS[$entry['SOURCE_STATUS']] ?? $entry['SOURCE_STATUS'];
    $to = Policy::LABELS[$entry['TARGET_STATUS']] ?? $entry['TARGET_STATUS'];
    $actionList->AddRow($index + 1, [
        'UPDATED_AT' => (string)$entry['UPDATED_AT'],
        'USER_ID' => $entry['USER_ID'],
        'ORDER_ID' => $entry['ORDER_ID'],
        'STATUS' => $from . ' → ' . $to,
        'STATE' => $actionLabels[$entry['STATE']] ?? $entry['STATE'],
    ]);
}

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';
foreach ($errors as $error) {
    CAdminMessage::ShowMessage(['TYPE' => 'ERROR', 'MESSAGE' => htmlspecialcharsbx($error)]);
}
if ($success !== '') {
    CAdminMessage::ShowMessage(['TYPE' => 'OK', 'MESSAGE' => htmlspecialcharsbx($success)]);
}

if ($ready):
    $tabs->Begin();
    $tabs->BeginNextTab();
?>
<tr><td colspan="2">
    <form method="post" action="<?=$tabUrl('workshop_employees')?>">
        <?=bitrix_sessid_post()?>
        <input type="hidden" name="action" value="enable">
        <table class="adm-detail-content-table edit-table">
            <tr><td class="adm-detail-content-cell-l" width="35%"><label for="workshop_telegram_id">Telegram ID</label></td>
                <td class="adm-detail-content-cell-r"><input id="workshop_telegram_id" name="telegram_id" type="text" inputmode="numeric" pattern="[1-9][0-9]{0,18}" maxlength="19" required></td></tr>
            <tr><td class="adm-detail-content-cell-l"><label for="workshop_employee_label">Имя сотрудника</label></td>
                <td class="adm-detail-content-cell-r"><input id="workshop_employee_label" name="label" type="text" maxlength="80" required></td></tr>
            <tr><td></td><td class="adm-detail-content-cell-r">
                <input type="submit" class="adm-btn-save" value="Включить доступ">
                <p>Сотрудник может узнать свой Telegram ID командой /start в боте.</p>
            </td></tr>
        </table>
    </form>
</td></tr>
<tr><td colspan="2">
    <?php $employeeList->DisplayList(['FIX_HEADER' => false, 'FIX_FOOTER' => false]); ?>
    <?php foreach ($users as $index => $employee): ?>
        <form id="workshop_employee_<?=$index?>" method="post" action="<?=$tabUrl('workshop_employees')?>">
            <?=bitrix_sessid_post()?>
            <input type="hidden" name="action" value="<?=$employee['ACTIVE'] === 'Y' ? 'disable' : 'enable'?>">
            <input type="hidden" name="telegram_id" value="<?=htmlspecialcharsbx($employee['USER_ID'])?>">
            <input type="hidden" name="label" value="<?=htmlspecialcharsbx($employee['LABEL'])?>">
        </form>
    <?php endforeach; ?>
</td></tr>
<?php $tabs->BeginNextTab(); ?>
<tr><td colspan="2">
    <form method="post" action="<?=$tabUrl('workshop_notes')?>">
        <?=bitrix_sessid_post()?>
        <input type="hidden" name="action" value="note">
        <table class="adm-detail-content-table edit-table">
            <tr><td class="adm-detail-content-cell-l" width="35%"><label for="workshop_order_number">Номер заказа</label></td>
                <td class="adm-detail-content-cell-r"><input id="workshop_order_number" name="order_number" type="text" inputmode="numeric" pattern="[1-9][0-9]{0,11}" maxlength="12" required></td></tr>
            <tr><td class="adm-detail-content-cell-l"><label for="workshop_note">Производственная заметка</label></td>
                <td class="adm-detail-content-cell-r"><textarea id="workshop_note" name="note" rows="4" cols="50" maxlength="2000"></textarea>
                    <p>Заметка видна сотрудникам бота. Указывайте только инструкции по изготовлению. Пустое поле очищает заметку.</p></td></tr>
            <tr><td></td><td class="adm-detail-content-cell-r"><input type="submit" class="adm-btn-save" value="Сохранить заметку"></td></tr>
        </table>
    </form>
</td></tr>
<?php $tabs->BeginNextTab(); ?>
<tr><td colspan="2">
    <form method="post" action="<?=$tabUrl('workshop_issues')?>">
        <?=bitrix_sessid_post()?>
        <input type="hidden" name="action" value="managers">
        <table class="adm-detail-content-table edit-table">
            <tr><td class="adm-detail-content-cell-l" width="35%"><label for="workshop_managers">Telegram ID получателей</label></td>
                <td class="adm-detail-content-cell-r"><input id="workshop_managers" name="managers" type="text" size="40" value="<?=htmlspecialcharsbx($managers)?>">
                    <p>Если получателей несколько, укажите их ID через запятую.</p></td></tr>
            <tr><td></td><td class="adm-detail-content-cell-r"><input type="submit" class="adm-btn-save" value="Сохранить получателей"></td></tr>
        </table>
    </form>
</td></tr>
<tr><td colspan="2">
    <?php $issueList->DisplayList(['FIX_HEADER' => false, 'FIX_FOOTER' => false]); ?>
    <?php foreach ($retryForms as $index => $issueId): ?>
        <form id="workshop_retry_<?=$index?>" method="post" action="<?=$tabUrl('workshop_issues')?>"
            onsubmit="return confirm('Повторить отправку? После сетевого сбоя первое сообщение могло уже прийти.');">
            <?=bitrix_sessid_post()?>
            <input type="hidden" name="action" value="retry_issue">
            <input type="hidden" name="issue_id" value="<?=htmlspecialcharsbx($issueId)?>">
        </form>
    <?php endforeach; ?>
</td></tr>
<?php $tabs->BeginNextTab(); ?>
<tr><td colspan="2">
    <?php $actionList->DisplayList(['FIX_HEADER' => false, 'FIX_FOOTER' => false]); ?>
</td></tr>
<?php
    $tabs->End();
endif;
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
