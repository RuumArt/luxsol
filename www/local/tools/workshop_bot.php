<?php
/** CLI only. Default is a local status report; no Telegram requests or order changes. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
$args = getopt('', ['install','preview','run','once','onboarding','allow-user:','revoke-user:','label:','manager-ids:']);
$_SERVER['DOCUMENT_ROOT'] = realpath(__DIR__ . '/../..');
$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'luxsol.sk'; $_SERVER['REQUEST_URI'] = '/';
define('NO_KEEP_STATISTIC',true); define('NO_AGENT_CHECK',true); define('NOT_CHECK_PERMISSIONS',true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';
\Bitrix\Main\Loader::includeModule('sale');
use Room\Workshop\{Settings,Access,AccessTable,Installation,BitrixGateway,TelegramClient,Bot};
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
$db = Application::getConnection(); $locked = false;
try {
    if (isset($args['install'])) { Installation::installTables(); echo "Workshop tables installed. Enable setting unchanged. No orders or notifications changed.\n"; exit; }
    if (isset($args['manager-ids'])) { Installation::requireTables(); Settings::setManagers((string)$args['manager-ids']); echo "Workshop manager recipients saved.\n"; exit; }
    if (isset($args['allow-user']) || isset($args['revoke-user'])) {
        Installation::requireTables(); $enabled = isset($args['allow-user']);
        Access::set((string)($args['allow-user'] ?? $args['revoke-user']), $enabled, (string)($args['label'] ?? ''));
        echo $enabled ? "Access enabled.\n" : "Access revoked; old pending confirmations cancelled.\n"; exit;
    }
    if (isset($args['preview'])) {
        $page = (new BitrixGateway(Settings::pickupIds()))->listOrders(0);
        echo json_encode($page, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE),PHP_EOL; exit;
    }
    if (!isset($args['run'])) {
        echo json_encode(['enabled'=>Settings::enabled(),'token_configured'=>Settings::token()!=='',
            'access_installed'=>$db->isTableExists(AccessTable::getTableName()),
            'access_management'=>'/local/admin/workshop_bot_access.php'],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE),PHP_EOL; exit;
    }
    $onboarding = isset($args['onboarding']);
    if (!Settings::enabled() && !$onboarding) { throw new RuntimeException('Workshop bot is disabled.'); }
    Installation::requireTables(); Settings::validateToken();
    if (!$onboarding) { Installation::requireStatusSeparation(); }
    $locked = $db->lock('luxsol_workshop_polling',0);
    if (!$locked) { echo "Another workshop worker is running.\n"; exit; }
    $api = new TelegramClient(Settings::token());
    if (!empty($api->call('getWebhookInfo')['result']['url'])) { throw new RuntimeException('This bot has a webhook. Review it manually; no webhook was removed.'); }
    $me = $api->call('getMe')['result'] ?? [];
    if (!Access::validId((string)($me['id'] ?? ''))) { throw new RuntimeException('Cannot identify workshop bot.'); }
    $cursorKey = 'luxsol_workshop_offset_' . $me['id'];
    $bot = new Bot(new BitrixGateway(Settings::pickupIds()), $api, $onboarding);
    do {
        if (!$onboarding) { \Room\Workshop\Outbox::deliver($api); }
        $offset = (int)Option::get('main',$cursorKey,'0');
        $updates = $api->call('getUpdates',['offset'=>$offset,'limit'=>100,
            'timeout'=>isset($args['once'])?0:20,'allowed_updates'=>['message','callback_query']])['result'] ?? [];
        foreach ($updates as $update) {
            if (!isset($update['update_id']) || (int)$update['update_id'] < $offset) { continue; }
            $bot->handle($update);
            $offset = (int)$update['update_id'] + 1;
            Option::set('main',$cursorKey,(string)$offset);
            if (!$onboarding) { \Room\Workshop\Outbox::deliver($api); }
        }
    } while (!isset($args['once']));
} catch (Throwable $e) {
    // Error messages are written by our code and never include request URLs, tokens or update bodies.
    fwrite(STDERR, "Workshop worker failed: " . get_class($e) . ". Check configuration and action journal.\n");
    exit(1);
} finally { if ($locked) { $db->unlock('luxsol_workshop_polling'); } }
