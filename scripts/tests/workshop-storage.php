<?php
/** Local DB integration: access revocation and rejected confirmations only; never save an order. */
if (PHP_SAPI!=='cli' || getenv('WORKSHOP_TEST_STORAGE')!=='Y') { exit("Explicit local test opt-in required.\n"); }
$_SERVER['DOCUMENT_ROOT']=realpath(__DIR__.'/../../www');$_SERVER['HTTP_HOST']=$_SERVER['SERVER_NAME']='luxsol.local';$_SERVER['REQUEST_URI']='/';
define('NO_KEEP_STATISTIC',true);define('NO_AGENT_CHECK',true);define('NOT_CHECK_PERMISSIONS',true);
require $_SERVER['DOCUMENT_ROOT'].'/bitrix/modules/main/include/prolog_before.php';\Bitrix\Main\Loader::includeModule('sale');
use Room\Workshop\{Access,AccessTable,ActionTable,Installation,BitrixGateway,Policy};
use Bitrix\Main\Application;
$db=Application::getConnection();$host=(string)($db->getConfiguration()['host']??'');
if (!in_array($host,['localhost','127.0.0.1','bitrix-common-db','db','mysql'],true)) { exit("Refusing non-local database host.\n"); }
Installation::installTables();
$actors=['900000000000001','900000000000002'];$tokens=[];$count=0;
foreach($actors as $actor)if(AccessTable::getRow(['filter'=>['=USER_ID'=>$actor]]))throw new RuntimeException('Test actor already exists; no overwrite.');
function workshop_storage_check($label,$ok){global $count;if(!$ok)throw new RuntimeException($label);$count++;echo "PASS: $label\n";}
// Even if a regression reaches save(), stop it before any native save/notification work.
$guard=\Bitrix\Main\EventManager::getInstance()->addEventHandler('sale','OnSaleOrderBeforeSaved',static function(){throw new RuntimeException('Real order saves are forbidden in workshop storage tests.');});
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
    $page=$gateway->listOrders(0);
    if ($page['orders']) {
        $order=$page['orders'][0];$target=Policy::actions($order)[0];
        $token=$gateway->request($actors[0],$order,$target,time());$tokens[]=$token;
        Access::set($actors[0],true,'Workshop integration test renewed grant');
        workshop_storage_check('renewed access invalidates a confirmation created under old grant',$gateway->confirm($token,$actors[0],time())['result']==='forbidden');
    }
    echo "$count local database checks passed; no order saves or external requests.\n";
} finally {
    foreach($tokens as $token)ActionTable::delete(hash('sha256',$token));
    foreach($actors as $actor)AccessTable::delete($actor);
    \Bitrix\Main\EventManager::getInstance()->removeEventHandler('sale','OnSaleOrderBeforeSaved',$guard);
}
