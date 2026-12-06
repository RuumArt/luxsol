<?php

AddEventHandler('main', 'OnBuildGlobalMenu', static function (array &$globalMenu, array &$moduleMenu): void {
    global $USER;

    if (!$USER instanceof \CUser || !$USER->IsAdmin()) {
        return;
    }

    $moduleMenu[] = [
        'parent_menu' => 'global_menu_store',
        'sort' => 110,
        'text' => 'Telegram-бот',
        'title' => 'Управление Telegram-ботом мастерской',
        'url' => '/bitrix/admin/luxsol_workshop_bot.php?lang=' . rawurlencode(LANGUAGE_ID),
        'more_url' => ['/bitrix/admin/luxsol_workshop_bot.php'],
        'icon' => 'default_menu_icon',
        'page_icon' => 'default_page_icon',
        'items_id' => 'luxsol_workshop_bot',
    ];
});
