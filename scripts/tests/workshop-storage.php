<?php
/** Local DB integration: metadata and a rolled-back synthetic order only; no customer order changes. */
if (PHP_SAPI!=='cli' || getenv('WORKSHOP_TEST_STORAGE')!=='Y') { exit("Explicit local test opt-in required.\n"); }
$_SERVER['DOCUMENT_ROOT']=realpath(__DIR__.'/../../www');$_SERVER['HTTP_HOST']=$_SERVER['SERVER_NAME']='luxsol.local';$_SERVER['REQUEST_URI']='/';
define('NO_KEEP_STATISTIC',true);define('NO_AGENT_CHECK',true);define('NOT_CHECK_PERMISSIONS',true);
require $_SERVER['DOCUMENT_ROOT'].'/bitrix/modules/main/include/prolog_before.php';\Bitrix\Main\Loader::includeModule('sale');
set_exception_handler(static function(Throwable $e){fwrite(STDERR,get_class($e).': '.$e->getMessage()."\n");exit(1);});
use Room\Workshop\{Access,AccessTable,ActionTable,Installation,BitrixGateway,Policy,Settings,Workspace,TaskTable,JournalTable,ContextTable,IssueTable,DeliveryTable,Outbox,MailStatus};
use Bitrix\Main\Application;
$db=Application::getConnection();$host=(string)($db->getConfiguration()['host']??'');
if (!in_array($host,['localhost','127.0.0.1','bitrix-common-db','db','mysql'],true)) { exit("Refusing non-local database host.\n"); }
Installation::installTables();
$actors=['900000000000001','900000000000002'];$tokens=[];$count=0;
$fixture=\Bitrix\Sale\Internals\OrderTable::getRow(['filter'=>['=XML_ID'=>'LUXSOL_WORKSHOP_TEST_239751113_20261206_COURIER'],'select'=>['ID','STATUS_ID','DATE_UPDATE']]);
$taskBefore=$fixture?TaskTable::getRow(['filter'=>['=ORDER_ID'=>$fixture['ID']]]):null;
$managerBefore=\Bitrix\Main\Config\Option::get('main','luxsol_workshop_managers','');$issueKeys=[];
foreach($actors as $actor)if(AccessTable::getRow(['filter'=>['=USER_ID'=>$actor]]))throw new RuntimeException('Test actor already exists; no overwrite.');
function workshop_storage_check($label,$ok){global $count;if(!$ok)throw new RuntimeException($label);$count++;echo "PASS: $label\n";}
// Every save is rejected except the explicit, rolled-back synthetic-fixture check below.
$allowFixtureSave=false;
$guard=\Bitrix\Main\EventManager::getInstance()->addEventHandler('sale','OnSaleOrderBeforeSaved',static function(\Bitrix\Main\Event $e)use(&$allowFixtureSave,$fixture){
    $o=$e->getParameter('ENTITY');
    if($allowFixtureSave&&$fixture&&$o->getId()===(int)$fixture['ID']&&$o->getField('XML_ID')==='LUXSOL_WORKSHOP_TEST_239751113_20261206_COURIER'
        &&$o->getPropertyCollection()->getUserEmail()->getValue()==='rumart19@gmail.com'&&$o->getDeliveryIdList()===[22]&&$o->getField('STATUS_ID')==='RD'){return;}
    throw new RuntimeException('Customer order saves are forbidden in workshop storage tests.');
});
try {
    foreach($actors as $i=>$actor)Access::set($actor,true,'Workshop integration test '.($i+1));
    workshop_storage_check('two independent employee grants',Access::allowed($actors[0])&&Access::allowed($actors[1]));
    $gateway=new BitrixGateway([20]);
    $fake=['id'=>2147483000,'number'=>'2147483000','site'=>'s1','status'=>'N','cancelled'=>false,'payment_ready'=>true,
        'custom_net'=>true,'pickup'=>false,'blocked_change'=>false,'modified'=>'test','delivery_ids'=>[18],'items'=>[]];
    $token=$gateway->request($actors[0],$fake,'RD',time());$tokens[]=$token;
    $row=ActionTable::getRow(['filter'=>['=TOKEN_HASH'=>hash('sha256',$token)]]);
    workshop_storage_check('confirmation binds actor and access revision',$row['USER_ID']===$actors[0]&&$row['ACCESS_REVISION']===AccessTable::getRow(['filter'=>['=USER_ID'=>$actors[0]]])['REVISION']);
    workshop_storage_check('other enabled employee cannot confirm',$gateway->confirm($token,$actors[1],time())['result']==='forbidden');
    Access::set($actors[0],false,'');
    workshop_storage_check('revocation is visible without restarting worker',!$gateway->isAllowed($actors[0])&&$gateway->isAllowed($actors[1]));
    workshop_storage_check('revoked confirmation is cancelled',ActionTable::getRow(['filter'=>['=TOKEN_HASH'=>hash('sha256',$token)]])['STATE']==='cancelled');
    workshop_storage_check('old confirmation blocked immediately',$gateway->confirm($token,$actors[0],time())['result']==='forbidden');
    Access::set($actors[0],true,'Workshop integration test 1');
    workshop_storage_check('reenabling does not revive old confirmation',$gateway->confirm($token,$actors[0],time())['result']==='used');
    $token=$gateway->request($actors[0],$fake,'RD',time()-301);$tokens[]=$token;
    workshop_storage_check('expiry uses persistent timestamps',$gateway->confirm($token,$actors[0],time())['result']==='expired');
    $token=$gateway->request($actors[0],$fake,'RD',time());$tokens[]=$token;
    workshop_storage_check('missing order rejects action before native save',$gateway->confirm($token,$actors[0],time())['result']==='stale');
    ActionTable::update(hash('sha256',$token),['STATE'=>'applied']);
    workshop_storage_check('persistent processed state cannot be replayed',$gateway->confirm($token,$actors[0],time())['result']==='used');
    $db->startTransaction();
    try{
        $event=\Bitrix\Main\Mail\Internal\EventTable::add(['EVENT_NAME'=>'SALE_STATUS_CHANGED_RD','LID'=>'s1','SUCCESS_EXEC'=>'Y','DUPLICATE'=>'N',
            'C_FIELDS'=>['ORDER_REAL_ID'=>2147483000,'ORDER_ID'=>'TEST-STORAGE','EMAIL'=>'nobody@example.invalid']]);
        if(!$event->isSuccess()){throw new RuntimeException('Cannot create isolated mail-state fixture.');}
        $states=[];foreach(['N','Y','F','P','0'] as $state){\Bitrix\Main\Mail\Internal\EventTable::update($event->getId(),['SUCCESS_EXEC'=>$state]);$states[]=MailStatus::forOrder(2147483000)[0]['state'];}
        workshop_storage_check('mail state lookup decodes native fields and preserves delivery result',$states===['N','Y','F','P','0']);
    }finally{$db->rollbackTransaction();}
    $db->startTransaction();
    try{
        $historyOrder=2147482999;$baseTime=time()-500;
        foreach([['N','RD',0],['RD','OT',120]] as [$from,$to,$offset]){
            Workspace::check(ActionTable::add(['TOKEN_HASH'=>hash('sha256',random_bytes(16)),'USER_ID'=>$actors[0],
                'ACCESS_REVISION'=>'test','ORDER_ID'=>$historyOrder,'SOURCE_STATUS'=>$from,'TARGET_STATUS'=>$to,'SNAPSHOT'=>'test','STATE'=>'applied',
                'CREATED_AT'=>\Bitrix\Main\Type\DateTime::createFromTimestamp($baseTime+$offset),
                'UPDATED_AT'=>\Bitrix\Main\Type\DateTime::createFromTimestamp($baseTime+$offset+10),'EXPIRES_AT'=>new \Bitrix\Main\Type\DateTime()]));
            Workspace::check(\Bitrix\Sale\Internals\OrderChangeTable::add(['ORDER_ID'=>$historyOrder,'TYPE'=>'ORDER_STATUS_CHANGED',
                'DATA'=>serialize(['OLD_STATUS_ID'=>$from,'STATUS_ID'=>$to]),'USER_ID'=>0,'DATE_CREATE'=>\Bitrix\Main\Type\DateTime::createFromTimestamp($baseTime+10)]));
        }
        workshop_storage_check('legacy frozen native timestamps do not duplicate bot transitions',count(Workspace::history($historyOrder))===2);
        Workspace::check(\Bitrix\Sale\Internals\OrderChangeTable::add(['ORDER_ID'=>$historyOrder,'TYPE'=>'ORDER_STATUS_CHANGED',
            'DATA'=>serialize(['OLD_STATUS_ID'=>'N','STATUS_ID'=>'RD']),'USER_ID'=>1,'DATE_CREATE'=>\Bitrix\Main\Type\DateTime::createFromTimestamp($baseTime+10)]));
        workshop_storage_check('native admin transitions remain visible in merged history',count(Workspace::history($historyOrder))===3);
    }finally{$db->rollbackTransaction();}
    $page=$gateway->listOrders(0);
    if ($page['orders']) {
        $order=$page['orders'][0];$target=Policy::actions($order)[0];
        $token=$gateway->request($actors[0],$order,$target,time());$tokens[]=$token;
        Access::set($actors[0],true,'Workshop integration test renewed grant');
        workshop_storage_check('renewed access invalidates a confirmation created under old grant',$gateway->confirm($token,$actors[0],time())['result']==='forbidden');
    }
    if($fixture&&$fixture['STATUS_ID']==='N'){
        $id=(int)$fixture['ID'];$nativeBefore=\Bitrix\Sale\Order::load($id)->getFieldValues();
        $mailBefore=\Bitrix\Main\Mail\Internal\EventTable::getCount();
        Settings::setManagers($actors[0]);
        workshop_storage_check('one active employee is configured as manager',Workspace::manager($actors[0])&&!Workspace::manager($actors[1]));
        workshop_storage_check('native storage claim succeeds',Workspace::claim($actors[1],$id)['result']==='claimed');
        workshop_storage_check('another employee cannot overwrite owner',Workspace::claim($actors[0],$id)['result']==='taken');
        workshop_storage_check('owner blocks another employee status actions',Policy::actions($gateway->getOrder($id),$actors[0])===[]);
        workshop_storage_check('manager can release another employee',Workspace::claim($actors[0],$id,true)['result']==='released');
        Workspace::claim($actors[0],$id);
        $o=$gateway->getOrder($id);$token=$gateway->request($actors[0],$o,'RD',time());$tokens[]=$token;
        Workspace::setNote($actors[0],$id,'Двойной край <TEST>');
        workshop_storage_check('changed production note invalidates pending confirmation',$gateway->confirm($token,$actors[0],time())['result']==='stale');
        workshop_storage_check('production note is stored outside order comments',$gateway->getOrder($id)['production_note']==='Двойной край <TEST>');
        Workspace::beginInput($actors[1],$id,'material',time());
        $issue=Workspace::submitInput($actors[1],'Integration test: missing material',9000001,time());$issueKeys[]=$issue['id'];
        workshop_storage_check('durable issue contains author and topic',Workspace::issue($actors[0],$issue['id'])['ACTOR_ID']===$actors[1]);
        $repeat=Workspace::submitInput($actors[1],'Integration test: missing material',9000001,time());
        workshop_storage_check('same Telegram update creates one durable issue',$repeat['id']===$issue['id']&&IssueTable::getCount(['=ID'=>$issue['id']])===1);
        $api=new class {public array $calls=[];public bool $fail=false;public function call($method,$params){$this->calls[]=[$method,$params];if($this->fail)throw new RuntimeException('Simulated network failure');return ['ok'=>true];}};
        Outbox::deliver($api);Outbox::deliver($api);
        workshop_storage_check('outbox sends once to active manager with safe callback',count($api->calls)===1&&$api->calls[0][1]['chat_id']===$actors[0]&&strlen($api->calls[0][1]['reply_markup']['inline_keyboard'][0][0]['callback_data'])<=64);
        workshop_storage_check('manager delivery is persisted as sent',Workspace::issue($actors[0],$issue['id'])['deliveries']===['sent']);
        Workspace::beginInput($actors[1],$id,'error',time());$issue2=Workspace::submitInput($actors[1],'Integration test: transport error',9000002,time());$issueKeys[]=$issue2['id'];
        $api->fail=true;Outbox::deliver($api);$attempts=count($api->calls);Outbox::deliver($api);
        workshop_storage_check('ambiguous delivery never retries automatically',count($api->calls)===$attempts&&Workspace::issue($actors[0],$issue2['id'])['deliveries']===['uncertain']);
        $api->fail=false;Outbox::retry($issue2['id']);Outbox::deliver($api);
        workshop_storage_check('explicit retry can recover a manager notification',count($api->calls)===$attempts+1&&Workspace::issue($actors[0],$issue2['id'])['deliveries']===['sent']);
        workshop_storage_check('employee cannot close an issue',!Workspace::closeIssue($actors[1],$issue['id']));
        workshop_storage_check('manager closes issue and keeps its history',Workspace::closeIssue($actors[0],$issue['id'])&&Workspace::issue($actors[0],$issue['id'])['STATE']==='closed');
        Workspace::beginInput($actors[1],$id,'clarify',time());Access::set($actors[1],false,'');Access::set($actors[1],true,'Workshop integration test 2');
        workshop_storage_check('revoked/reissued access invalidates stored input',Workspace::pendingInput($actors[1],time())===null);
        Workspace::claim($actors[0],$id,true);Workspace::claim($actors[1],$id);Access::set($actors[1],false,'');
        workshop_storage_check('order of dismissed employee can be reclaimed',Workspace::claim($actors[0],$id)['result']==='claimed');
        workshop_storage_check('workshop history includes claims, notes and issues',count(Workspace::history($id))>=5);
        $nativeAfter=\Bitrix\Sale\Order::load($id)->getFieldValues();
        workshop_storage_check('metadata never saves order or creates customer mail',$nativeBefore['STATUS_ID']===$nativeAfter['STATUS_ID']&&(string)$nativeBefore['DATE_UPDATE']===(string)$nativeAfter['DATE_UPDATE']&&$mailBefore===\Bitrix\Main\Mail\Internal\EventTable::getCount());
        Workspace::claim($actors[0],$id,true);
        $disabled=\Bitrix\Sale\Notify::isNotifyDisabled();\Bitrix\Sale\Notify::setNotifyDisable(true);$db->startTransaction();
        try{
            \Bitrix\Sale\Internals\OrderChangeTable::getEntity()->getField('DATE_CREATE')->configureDefaultValue(\Bitrix\Main\Type\DateTime::createFromTimestamp(time()-3600));
            $saveStarted=time();$allowFixtureSave=true;$o=$gateway->getOrder($id);$nonce=$gateway->request($actors[0],$o,'RD',time());
            $result=$gateway->confirm($nonce,$actors[0],time());
            workshop_storage_check('native save and auto-assignment complete atomically for isolated fixture',$result['result']==='applied'&&$gateway->getOrder($id)['status']==='RD'&&Workspace::details($id)['owner_id']===$actors[0]);
            $nativeHistory=\Bitrix\Sale\Internals\OrderChangeTable::getRow(['filter'=>['=ORDER_ID'=>$id,'=TYPE'=>'ORDER_STATUS_CHANGED'],'order'=>['ID'=>'DESC'],'select'=>['DATE_CREATE']]);
            workshop_storage_check('persistent-worker native history timestamps are refreshed per save',$nativeHistory['DATE_CREATE']->getTimestamp()>=$saveStarted);
        }finally{$allowFixtureSave=false;$db->rollbackTransaction();\Bitrix\Sale\Notify::setNotifyDisable($disabled);}
        workshop_storage_check('synthetic status test rolls back and sends no mail',$gateway->getOrder($id)['status']==='N'&&$mailBefore===\Bitrix\Main\Mail\Internal\EventTable::getCount());
    }else{echo "SKIP: marked local workshop fixture not found; no customer order used for metadata tests.\n";}
    echo "$count local database checks passed; no customer order changes or external requests.\n";
} finally {
    \Bitrix\Main\Config\Option::set('main','luxsol_workshop_managers',$managerBefore);
    foreach($issueKeys as $key){foreach(DeliveryTable::getList(['filter'=>['=ISSUE_ID'=>$key]])->fetchAll() as $r){DeliveryTable::delete($r['ID']);}IssueTable::delete($key);}
    foreach(JournalTable::getList(['filter'=>['@ACTOR_ID'=>$actors]])->fetchAll() as $r){JournalTable::delete($r['ID']);}
    if($fixture){if($taskBefore){$restore=$taskBefore;unset($restore['ORDER_ID']);TaskTable::update((int)$fixture['ID'],$restore);}else{TaskTable::delete((int)$fixture['ID']);}}
    foreach($actors as $actor){ContextTable::delete($actor);}
    foreach($tokens as $token)ActionTable::delete(hash('sha256',$token));
    foreach($actors as $actor)AccessTable::delete($actor);
    \Bitrix\Main\EventManager::getInstance()->removeEventHandler('sale','OnSaleOrderBeforeSaved',$guard);
}
