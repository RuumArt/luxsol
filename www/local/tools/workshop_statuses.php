<?php
/** Explicit, backed-up status split. Default: preview; never saves orders or sends notifications. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
$args=getopt('', ['apply','backup:']);
$_SERVER['DOCUMENT_ROOT']=realpath(__DIR__.'/../..');$_SERVER['HTTP_HOST']=$_SERVER['SERVER_NAME']='luxsol.sk';$_SERVER['REQUEST_URI']='/';
define('NO_KEEP_STATISTIC',true);define('NO_AGENT_CHECK',true);define('NOT_CHECK_PERMISSIONS',true);
require $_SERVER['DOCUMENT_ROOT'].'/bitrix/modules/main/include/prolog_before.php';\Bitrix\Main\Loader::includeModule('sale');
use Bitrix\Sale\Internals\{StatusTable,StatusLangTable,StatusGroupTaskTable};
use Bitrix\Main\Config\Option;
use Bitrix\Main\Application;
$db=Application::getConnection();$lock='luxsol_workshop_status_split';$version='luxsol_workshop_statuses_v1';
if (!$db->lock($lock,0)) { throw new RuntimeException('Another status migration is running.'); }
function workshop_require_result($result): void { if (!$result->isSuccess()) { throw new RuntimeException(implode('; ',$result->getErrorMessages())); } }
try {
    if (Option::get('main',$version,'')!=='') { echo "Status split already applied; manual edits preserved.\n"; exit; }
    $before=StatusTable::getRow(['filter'=>['=ID'=>'RE','=TYPE'=>'O']]);
    if (!$before || StatusTable::getRow(['filter'=>['=ID'=>'RD']])) { throw new RuntimeException('Expected RE and an unused RD code.'); }
    $langs=StatusLangTable::getList(['filter'=>['=STATUS_ID'=>'RE']])->fetchAll();
    $rights=StatusGroupTaskTable::getList(['filter'=>['=STATUS_ID'=>'RE']])->fetchAll();
    $messages=[];$q=CEventMessage::GetList('id','asc',['TYPE_ID'=>'SALE_STATUS_CHANGED_RE','SITE_ID'=>'s1']);
    while ($m=$q->Fetch()) { $messages[]=$m; }
    $rd=CEventMessage::GetList('id','asc',['TYPE_ID'=>'SALE_STATUS_CHANGED_RD']);
    if (count($messages)!==1 || $messages[0]['EMAIL_TO']!=='#EMAIL#' || $rd->Fetch()) { throw new RuntimeException('Review existing RE/RD templates manually.'); }
    $sites=[];$q=CEventMessage::GetSite($messages[0]['ID']);while($s=$q->Fetch())$sites[]=$s['LID'];
    if ($sites!==['s1']) { throw new RuntimeException('Review shared-site template.'); }
    echo "RE -> Вызвать DPD, notifications off. New RD -> Готово к отправке, cloned ready notification on. OT untouched.\n";
    if (!isset($args['apply'])) { echo "Preview only. No changes.\n"; exit; }
    $path=$args['backup']??'';
    if ($path==='' || !str_starts_with($path,'/') || str_starts_with($path,$_SERVER['DOCUMENT_ROOT'].'/')) { throw new RuntimeException('Provide an absolute --backup outside the web root.'); }
    $bytes=json_encode(['status'=>$before,'languages'=>$langs,'rights'=>$rights,'template'=>$messages[0],'sites'=>$sites],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
    $h=fopen($path,'x');if(!$h)throw new RuntimeException('Cannot create backup.');chmod($path,0600);$n=fwrite($h,$bytes);fflush($h);fclose($h);if($n!==strlen($bytes))throw new RuntimeException('Incomplete backup.');
    $db->startTransaction();
    try {
        workshop_require_result(StatusTable::add(['ID'=>'RD','TYPE'=>'O','SORT'=>140,'NOTIFY'=>'Y','XML_ID'=>'luxsol_workshop_ready_v1']));
        foreach (array_unique(array_merge(['ru','en'],array_column($langs,'LID'))) as $language) {
            workshop_require_result(StatusLangTable::add(['STATUS_ID'=>'RD','LID'=>$language,'NAME'=>'Готово к отправке','DESCRIPTION'=>'Готовность производства; уведомление клиенту без создания отправления DPD.']));
        }
        foreach ($rights as $right) { unset($right['ID']);$right['STATUS_ID']='RD';workshop_require_result(StatusGroupTaskTable::add($right)); }
        foreach (['ru','en'] as $language) {
            if (!CEventType::GetList(['EVENT_NAME'=>'SALE_STATUS_CHANGED_RD','LID'=>$language])->Fetch()) {
                if (!CEventType::Add(['LID'=>$language,'EVENT_NAME'=>'SALE_STATUS_CHANGED_RD','NAME'=>'Заказ готов к отправке','DESCRIPTION'=>"#EMAIL# — клиент\n#ORDER_ID# — номер заказа"])) { throw new RuntimeException('Cannot create RD event type.'); }
            }
        }
        $copy=array_intersect_key($messages[0],array_flip(['SUBJECT','MESSAGE','EMAIL_FROM','EMAIL_TO','BODY_TYPE','SITE_TEMPLATE_ID','LANGUAGE_ID','REPLY_TO','BCC','CC']));
        $copy=array_replace($copy,['LID'=>['s1'],'EVENT_NAME'=>'SALE_STATUS_CHANGED_RD','ACTIVE'=>'Y']);
        $mail=new CEventMessage();$newId=$mail->Add($copy);if(!$newId)throw new RuntimeException($mail->LAST_ERROR);
        if (!$mail->Update($messages[0]['ID'],['ACTIVE'=>'N'])) { throw new RuntimeException($mail->LAST_ERROR); }
        workshop_require_result(StatusTable::update('RE',['NOTIFY'=>'N']));
        foreach($langs as $language) { workshop_require_result(StatusLangTable::update(['STATUS_ID'=>'RE','LID'=>$language['LID']],['NAME'=>'Вызвать DPD','DESCRIPTION'=>'Создание отправления DPD без письма клиенту.'])); }
        Option::set('main',$version,json_encode(['applied_at'=>date(DATE_ATOM),'ready_template_id'=>$newId,'backup'=>$path],JSON_THROW_ON_ERROR));
        $db->commitTransaction();
    } catch (Throwable $e) { $db->rollbackTransaction();throw $e; }
    echo "Applied status split. Existing orders unchanged; no DPD requests, SMS or emails sent.\n";
} finally { $db->unlock($lock); }
