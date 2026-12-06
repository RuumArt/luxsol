<?php
/** CLI mail-queue worker. Default: read-only report. --run processes one native batch. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
$args = getopt('', ['run']);
$_SERVER['DOCUMENT_ROOT'] = realpath(__DIR__ . '/../..');
$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'luxsol.sk';
$_SERVER['REQUEST_URI'] = '/';
define('NO_KEEP_STATISTIC', true);
define('NO_AGENT_CHECK', true);
define('NOT_CHECK_PERMISSIONS', true);
// Only the explicit executeEvents() below may drain mail in this process.
define('DisableEventsCheck', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Main\Config\Option;
use Bitrix\Main\Mail\EventManager;
use Bitrix\Main\Mail\Internal\EventTable;

try {
    $start = microtime(true);
    $bulk = max(1, (int)Option::get('main', 'mail_event_bulk', '5'));
    if ((int)Option::get('main', 'mail_event_bulk', '5') <= 0) { $bulk = 5; }
    $before = EventTable::getCount(['=SUCCESS_EXEC'=>'N']);
    $result = ['run'=>isset($args['run']), 'pending_before'=>$before, 'batch_limit'=>$bulk];
    $errors = [];
    if (isset($args['run'])) {
        $ids = array_column(EventTable::getList(['filter'=>['=SUCCESS_EXEC'=>'N'],
            'select'=>['ID'], 'order'=>['ID'=>'ASC'], 'limit'=>$bulk])->fetchAll(), 'ID');
        // Native processing shares the "event" DB lock with web requests, updates delivery
        // results and attachments, and runs existing template/recipient guards.
        EventManager::executeEvents();
        $states = [];
        if ($ids) {
            $rows = EventTable::getList(['filter'=>['@ID'=>$ids], 'select'=>['ID','SUCCESS_EXEC']]);
            while ($row = $rows->fetch()) {
                $code = (string)$row['SUCCESS_EXEC'];
                $states[$code] = ($states[$code] ?? 0) + 1;
                if (in_array($code, ['F','P','E'], true)) { $errors[] = ['id'=>(int)$row['ID'], 'code'=>$code]; }
            }
        }
        $result['batch_states'] = $states;
    }
    $result['pending_after'] = EventTable::getCount(['=SUCCESS_EXEC'=>'N']);
    $result['errors'] = $errors;
    $result['elapsed_ms'] = (int)round((microtime(true) - $start) * 1000);
    // Queue counts and result codes only: no recipients, message bodies or credentials.
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
    if ($errors) { exit(1); }
} catch (Throwable $e) {
    fwrite(STDERR, 'Mail queue worker failed (' . get_class($e) . "). Check the Bitrix and SMTP logs.\n");
    exit(1);
}
