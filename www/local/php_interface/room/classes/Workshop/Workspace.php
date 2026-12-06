<?php
namespace Room\Workshop;

use Bitrix\Main\Application;
use Bitrix\Main\Type\DateTime;

/** Workshop-only metadata. These writes never save a Bitrix order or send customer notifications. */
class Workspace
{
    public const TOPICS=['material'=>'Нет материала','clarify'=>'Нужно уточнение','error'=>'Обнаружена ошибка'];
    public static function check($result): void
    {
        if (!$result->isSuccess()) { throw new \RuntimeException('Cannot persist workshop metadata.'); }
    }
    public static function label(string $actor): string
    {
        return (string)(AccessTable::getRow(['filter'=>['=USER_ID'=>$actor],'select'=>['LABEL']])['LABEL'] ?? $actor);
    }
    public static function manager(string $actor): bool { return in_array($actor,Settings::managerIds(),true)&&Access::allowed($actor); }
    public static function details(int $order): array
    {
        $row=TaskTable::getRow(['filter'=>['=ORDER_ID'=>$order]])??[];
        $owner=(string)($row['OWNER_ID']??'');
        return ['owner_id'=>$owner,'owner_label'=>$owner!==''?self::label($owner):'',
            'owner_active'=>$owner!==''&&Access::allowed($owner),'production_note'=>(string)($row['NOTE']??''),
            'work_revision'=>(string)($row['REVISION']??'')];
    }
    private static function write(int $order,array $fields): void
    {
        $before=TaskTable::getRow(['filter'=>['=ORDER_ID'=>$order]]);
        $fields+=['REVISION'=>bin2hex(random_bytes(16)),'UPDATED_AT'=>new DateTime()];
        self::check($before?TaskTable::update($order,$fields):TaskTable::add(['ORDER_ID'=>$order]+$fields));
    }
    private static function record(int $order,string $actor,string $kind,string $detail): void
    {
        self::check(JournalTable::add(['ORDER_ID'=>$order,'ACTOR_ID'=>$actor,
            'ACTOR_LABEL'=>str_starts_with($actor,'admin:')?'Администратор '.substr($actor,6):self::label($actor),
            'KIND'=>$kind,'DETAIL'=>$detail,'CREATED_AT'=>new DateTime()]));
    }
    private static function mutate(string $actor,int $order,callable $fn,bool $admin=false)
    {
        $db=Application::getConnection();$lock='luxsol_workshop_order_'.$order;
        if(!$db->lock($lock,0)){return ['result'=>'busy'];}
        try {
            $db->startTransaction();
            try {
                if(!$admin){
                    $db->query("SELECT USER_ID FROM b_room_workshop_access WHERE USER_ID='".$db->getSqlHelper()->forSql($actor)."' FOR UPDATE");
                    if(!Access::allowed($actor)){$db->commitTransaction();return ['result'=>'forbidden'];}
                }
                $db->query('SELECT ID FROM b_sale_order WHERE ID='.$order.' FOR UPDATE');
                $snapshot=(new BitrixGateway(Settings::pickupIds()))->getOrder($order);
                if(!$snapshot||$snapshot['cancelled']){$db->commitTransaction();return ['result'=>'unavailable'];}
                $result=$fn($snapshot);$db->commitTransaction();return $result;
            }catch(\Throwable $e){$db->rollbackTransaction();throw $e;}
        }finally{$db->unlock($lock);}
    }
    public static function claim(string $actor,int $order,bool $release=false): array
    {
        return self::mutate($actor,$order,static function($snapshot)use($actor,$order,$release){
            $state=self::details($order);
            if($release){
                if($state['owner_id']===''){return ['result'=>'released'];}
                if($state['owner_id']!==$actor&&!self::manager($actor)){return ['result'=>'forbidden'];}
                self::write($order,['OWNER_ID'=>'']);self::record($order,$actor,'release','Снято закрепление: '.$state['owner_label']);
                return ['result'=>'released'];
            }
            if(!in_array($snapshot['status'],Policy::WORKING,true)||!$snapshot['payment_ready']){return ['result'=>'not_allowed'];}
            if($state['owner_active']&&$state['owner_id']!==$actor){return ['result'=>'taken'];}
            if($state['owner_id']===$actor&&$state['owner_active']){return ['result'=>'claimed'];}
            self::write($order,['OWNER_ID'=>$actor]);self::record($order,$actor,'claim','Взял заказ в работу');
            return ['result'=>'claimed'];
        });
    }
    /** Called under the same order and actor locks as a confirmed native status save. */
    public static function assignDuringSave(string $actor,int $order): void
    {
        $state=self::details($order);
        if($state['owner_active']&&$state['owner_id']!==$actor){throw new \RuntimeException('Order belongs to another employee.');}
        if($state['owner_id']!==$actor){self::write($order,['OWNER_ID'=>$actor]);self::record($order,$actor,'claim','Закреплён при смене статуса');}
    }
    public static function setNote(string $actor,int $order,string $text,bool $admin=false): array
    {
        if(!$admin&&!self::manager($actor)){return ['result'=>'forbidden'];}
        $text=trim($text);if(mb_strlen($text)>2000){throw new \InvalidArgumentException('Заметка: максимум 2000 символов.');}
        return self::mutate($actor,$order,static function()use($actor,$order,$text){
            self::write($order,['NOTE'=>$text]);self::record($order,$actor,'note','Обновлена производственная заметка');return ['result'=>'saved'];
        },$admin);
    }
    public static function beginInput(string $actor,int $order,string $kind,int $now): bool
    {
        if($kind!=='note'&&!isset(self::TOPICS[$kind])){return false;}
        if($kind==='note'&&!self::manager($actor)){return false;}
        $result=self::mutate($actor,$order,static function()use($actor,$order,$kind,$now){
            $grant=AccessTable::getRow(['filter'=>['=USER_ID'=>$actor,'=ACTIVE'=>'Y']]);
            $fields=['ORDER_ID'=>$order,'KIND'=>$kind,'REVISION'=>$grant['REVISION'],'EXPIRES_AT'=>DateTime::createFromTimestamp($now+600)];
            self::check(ContextTable::getRow(['filter'=>['=USER_ID'=>$actor]])?ContextTable::update($actor,$fields):ContextTable::add(['USER_ID'=>$actor]+$fields));
            return ['result'=>'started'];
        });
        return $result['result']==='started';
    }
    public static function pendingInput(string $actor,int $now): ?array
    {
        $row=ContextTable::getRow(['filter'=>['=USER_ID'=>$actor]]);
        if(!$row){return null;}
        $grant=AccessTable::getRow(['filter'=>['=USER_ID'=>$actor,'=ACTIVE'=>'Y']]);
        if(!$grant||!hash_equals($row['REVISION'],$grant['REVISION'])||$row['EXPIRES_AT']->getTimestamp()<=$now){self::cancelInput($actor);return null;}
        return $row;
    }
    public static function cancelInput(string $actor): void { self::check(ContextTable::delete($actor)); }
    public static function submitInput(string $actor,string $text,int $update,int $now): array
    {
        if($update<0||!Access::allowed($actor)){return ['result'=>'forbidden'];}
        $key=substr(hash('sha256',$actor.':'.$update),0,32);
        if($prior=IssueTable::getRow(['filter'=>['=ID'=>$key,'=ACTOR_ID'=>$actor]])){return ['result'=>'issue','id'=>$key,'order_id'=>(int)$prior['ORDER_ID']];}
        $context=self::pendingInput($actor,$now);if(!$context){return ['result'=>'expired'];}
        $text=trim($text);$limit=$context['KIND']==='note'?2000:1000;
        if($text===''||mb_strlen($text)>$limit){return ['result'=>'length','limit'=>$limit];}
        return self::mutate($actor,(int)$context['ORDER_ID'],static function()use($actor,$context,$text,$key,$now){
            $fresh=self::pendingInput($actor,max($now,time()));
            if(!$fresh||$fresh['REVISION']!==$context['REVISION']||$fresh['KIND']!==$context['KIND']||$fresh['ORDER_ID']!==$context['ORDER_ID']){return ['result'=>'expired'];}
            $id=(int)$context['ORDER_ID'];
            if($context['KIND']==='note'){
                if(!self::manager($actor)){return ['result'=>'forbidden'];}
                self::write($id,['NOTE'=>$text==='-'?'':$text]);self::record($id,$actor,'note','Обновлена производственная заметка');$result=['result'=>'note','order_id'=>$id];
            }else{
                self::check(IssueTable::add(['ID'=>$key,'ORDER_ID'=>$id,'ACTOR_ID'=>$actor,'KIND'=>$context['KIND'],
                    'COMMENT'=>$text,'STATE'=>'open','CREATED_AT'=>new DateTime(),'UPDATED_AT'=>new DateTime()]));
                self::record($id,$actor,'issue',self::TOPICS[$context['KIND']].' — обращение '.substr($key,0,8));
                $result=['result'=>'issue','id'=>$key,'order_id'=>$id];
            }
            self::cancelInput($actor);return $result;
        });
    }
    public static function issue(string $actor,string $id): ?array
    {
        $row=IssueTable::getRow(['filter'=>['=ID'=>$id]]);
        if(!$row||($row['ACTOR_ID']!==$actor&&!self::manager($actor))){return null;}
        $row['actor_label']=self::label($row['ACTOR_ID']);$row['created']=$row['CREATED_AT']->format('d.m.Y H:i');
        $order=\Bitrix\Sale\Internals\OrderTable::getRow(['filter'=>['=ID'=>$row['ORDER_ID']],'select'=>['ACCOUNT_NUMBER']]);
        $row['order_number']=$order['ACCOUNT_NUMBER']??(string)$row['ORDER_ID'];
        $row['deliveries']=array_column(DeliveryTable::getList(['filter'=>['=ISSUE_ID'=>$id],'select'=>['STATE']])->fetchAll(),'STATE');
        return $row;
    }
    public static function closeIssue(string $actor,string $id): bool
    {
        if(!self::manager($actor)||!($issue=self::issue($actor,$id))){return false;}
        $result=self::mutate($actor,(int)$issue['ORDER_ID'],static function()use($actor,$id,$issue){
            if(IssueTable::getRow(['filter'=>['=ID'=>$id]])['STATE']!=='closed'){
                self::check(IssueTable::update($id,['STATE'=>'closed','UPDATED_AT'=>new DateTime()]));
                self::record((int)$issue['ORDER_ID'],$actor,'resolved','Закрыто обращение '.substr($id,0,8));
            }
            return ['result'=>'closed'];
        });return $result['result']==='closed';
    }
    public static function history(int $order): array
    {
        $history=[];
        $rows=JournalTable::getList(['filter'=>['=ORDER_ID'=>$order],'order'=>['ID'=>'DESC'],'limit'=>30]);
        while($r=$rows->fetch()){$history[]=['time'=>$r['CREATED_AT']->getTimestamp(),'actor'=>$r['ACTOR_LABEL'],'text'=>$r['DETAIL']];}
        $rows=ActionTable::getList(['filter'=>['=ORDER_ID'=>$order,'=STATE'=>'applied'],'order'=>['UPDATED_AT'=>'DESC'],'limit'=>30]);
        while($r=$rows->fetch()){$history[]=['time'=>$r['UPDATED_AT']->getTimestamp(),'actor'=>self::label($r['USER_ID']),
            'from'=>$r['SOURCE_STATUS'],'to'=>$r['TARGET_STATUS'],'started'=>$r['CREATED_AT']->getTimestamp(),
            'text'=>(Policy::LABELS[$r['SOURCE_STATUS']]??$r['SOURCE_STATUS']).' → '.(Policy::LABELS[$r['TARGET_STATUS']]??$r['TARGET_STATUS'])];}
        $rows=\Bitrix\Sale\Internals\OrderChangeTable::getList(['filter'=>['=ORDER_ID'=>$order,'=TYPE'=>'ORDER_STATUS_CHANGED'],
            'select'=>['DATA','USER_ID','DATE_CREATE'],'order'=>['ID'=>'DESC'],'limit'=>40]);
        $starts=array_column($history,'started');$firstBot=$starts?min($starts):PHP_INT_MAX;$paired=[];
        while($r=$rows->fetch()){
            $data=is_array($r['DATA'])?$r['DATA']:@unserialize($r['DATA'],['allowed_classes'=>false]);
            if(!is_array($data)||!isset($data['STATUS_ID'],$data['OLD_STATUS_ID'])){continue;}
            $when=$r['DATE_CREATE']->getTimestamp();$duplicate=false;
            foreach($history as $index=>$item){
                // Pair one native CLI row to one bot action, including older rows whose core
                // timestamp was frozen at the persistent worker's first save. Admin rows remain.
                if((int)$r['USER_ID']===0&&!isset($paired[$index])&&($item['from']??null)===$data['OLD_STATUS_ID']
                    &&($item['to']??null)===$data['STATUS_ID']&&$when>=$firstBot-2&&$when<=$item['time']+2){
                    $paired[$index]=true;$duplicate=true;break;
                }
            }
            if($duplicate){continue;}
            $user=(int)$r['USER_ID']>0?\Bitrix\Main\UserTable::getRow(['filter'=>['=ID'=>$r['USER_ID']],'select'=>['NAME','LAST_NAME']]):null;
            $label=$user?trim($user['NAME'].' '.$user['LAST_NAME']):'Битрикс';
            $history[]=['time'=>$when,'actor'=>$label!==''?$label:'Пользователь #'.$r['USER_ID'],
                'text'=>(Policy::LABELS[$data['OLD_STATUS_ID']]??$data['OLD_STATUS_ID']).' → '.(Policy::LABELS[$data['STATUS_ID']]??$data['STATUS_ID'])];
        }
        usort($history,static fn($a,$b)=>$b['time']<=>$a['time']);return array_slice($history,0,40);
    }
}
