<?php
/** Preview by default. --apply --backup=/private/path.json fills only unambiguous blank surnames. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
$args = getopt('', ['apply', 'backup:']);
$_SERVER['DOCUMENT_ROOT'] = realpath(__DIR__ . '/../..');
$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'luxsol.sk';
$_SERVER['REQUEST_URI'] = '/';
define('NO_KEEP_STATISTIC', true); define('NO_AGENT_CHECK', true); define('NOT_CHECK_PERMISSIONS', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';
\Bitrix\Main\Loader::includeModule('sale');
use Room\Tools\BuyerSurnameSync;
$db = \Bitrix\Main\Application::getConnection();
$lock = 'luxsol_buyer_surnames';
if (!$db->lock($lock, 0)) { throw new RuntimeException('Another surname migration is running.'); }
try {
    $plan = BuyerSurnameSync::plan();
    $props = [];
    $res = \CSaleOrderProps::GetList(['ID'=>'ASC'], ['CODE'=>'LAST_NAME']);
    while ($row = $res->Fetch()) { $props[] = array_intersect_key($row, array_flip(['ID','CODE','IS_FILTERED'])); }
    echo json_encode(['preview'=>$plan['counts'], 'skipped'=>$plan['skipped'],
        'surname_filters'=>$props], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), PHP_EOL;
    if (!isset($args['apply'])) { echo "Preview only. No changes.\n"; exit; }
    $backupPath = $args['backup'] ?? '';
    if ($backupPath === '' || !str_starts_with($backupPath, '/')
        || str_starts_with($backupPath, $_SERVER['DOCUMENT_ROOT'] . '/')) {
        throw new RuntimeException('Provide an absolute --backup path outside the web root.');
    }
    $backup = json_encode(['created_at'=>date(DATE_ATOM), 'updates'=>$plan['updates'],
        'property_filters'=>$props], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    $handle = fopen($backupPath, 'x');
    if (!$handle) { throw new RuntimeException('Cannot create a new backup file.'); }
    chmod($backupPath, 0600);
    $written = fwrite($handle, $backup); fflush($handle); fclose($handle);
    if ($written !== strlen($backup)) { throw new RuntimeException('Incomplete backup; no profiles changed.'); }
    $results = [];
    foreach ($plan['updates'] as $entry) {
        $reason = BuyerSurnameSync::fill((int)$entry['user_id'], $entry['after']);
        $results[$reason] = ($results[$reason] ?? 0) + 1;
    }
    foreach ($props as $prop) {
        if ($prop['IS_FILTERED'] !== 'Y'
            && !\CSaleOrderProps::Update((int)$prop['ID'], ['IS_FILTERED'=>'Y'])) {
            throw new RuntimeException('Cannot enable surname filter ' . $prop['ID']);
        }
    }
    echo json_encode(['applied'=>$results,'backup'=>$backupPath,'surname_order_filters_enabled'=>true],
        JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), PHP_EOL;
} finally { $db->unlock($lock); }
