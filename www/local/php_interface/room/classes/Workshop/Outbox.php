<?php
namespace Room\Workshop;

use Bitrix\Main\Application;
use Bitrix\Main\Type\DateTime;

/** Durable manager notifications. Reserve before Telegram; ambiguous failures require explicit retry. */
class Outbox
{
    public static function deliver($api): void
    {
        $db=Application::getConnection();if(!$db->lock('luxsol_workshop_outbox',0)){return;}
        try {
            $managers=array_values(array_filter(Settings::managerIds(),[Workspace::class,'manager']));
            if(!$managers){return;}
            $issues=IssueTable::getList(['filter'=>['=STATE'=>'open'],'select'=>['ID']]);
            while($issue=$issues->fetch()){
                foreach($managers as $manager){
                    $id=hash('sha256',$issue['ID'].':'.$manager);
                    if(!DeliveryTable::getRow(['filter'=>['=ID'=>$id]])){
                        Workspace::check(DeliveryTable::add(['ID'=>$id,'ISSUE_ID'=>$issue['ID'],'MANAGER_ID'=>$manager,'STATE'=>'pending','UPDATED_AT'=>new DateTime()]));
                    }
                }
            }
            $rows=DeliveryTable::getList(['filter'=>['=STATE'=>'pending','@MANAGER_ID'=>$managers],'order'=>['UPDATED_AT'=>'ASC'],'limit'=>3]);
            while($row=$rows->fetch()){
                $issue=IssueTable::getRow(['filter'=>['=ID'=>$row['ISSUE_ID']]]);
                if(!$issue||$issue['STATE']!=='open'){
                    Workspace::check(DeliveryTable::update($row['ID'],['STATE'=>'cancelled','UPDATED_AT'=>new DateTime()]));continue;
                }
                if(!Workspace::manager($row['MANAGER_ID'])){continue;}
                $order=\Bitrix\Sale\Internals\OrderTable::getRow(['filter'=>['=ID'=>$issue['ORDER_ID'],'=LID'=>'s1'],'select'=>['ACCOUNT_NUMBER']]);
                $esc=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
                $text='<b>Проблема по заказу №'.$esc($order['ACCOUNT_NUMBER']??$issue['ORDER_ID'])."</b>\n"
                    .$esc(Workspace::TOPICS[$issue['KIND']]??$issue['KIND'])."\nСотрудник: ".$esc(Workspace::label($issue['ACTOR_ID']))
                    ."\n\n".$esc(mb_substr($issue['COMMENT'],0,400));
                if(mb_strlen($issue['COMMENT'])>400){$text.="\n… Полный текст в обращении.";}
                Workspace::check(DeliveryTable::update($row['ID'],['STATE'=>'sending','UPDATED_AT'=>new DateTime()]));
                try {
                    $api->call('sendMessage',['chat_id'=>$row['MANAGER_ID'],'text'=>$text,'parse_mode'=>'HTML','protect_content'=>true,
                        'reply_markup'=>['inline_keyboard'=>[[['text'=>'Открыть обращение','callback_data'=>'w:issue:'.$issue['ID'].':0']]]]]);
                    Workspace::check(DeliveryTable::update($row['ID'],['STATE'=>'sent','UPDATED_AT'=>new DateTime()]));
                }catch(\Throwable $e){
                    Workspace::check(DeliveryTable::update($row['ID'],['STATE'=>'uncertain','UPDATED_AT'=>new DateTime()]));
                    error_log('Luxsol workshop manager notification needs review: '.substr($issue['ID'],0,8));
                }
            }
        }finally{$db->unlock('luxsol_workshop_outbox');}
    }
    public static function retry(string $issue): void
    {
        $db=Application::getConnection();if(!$db->lock('luxsol_workshop_outbox',0)){throw new \RuntimeException('Отправка уже выполняется.');}
        try {
            $rows=DeliveryTable::getList(['filter'=>['=ISSUE_ID'=>$issue,'=STATE'=>['sending','uncertain']]]);
            while($r=$rows->fetch()){Workspace::check(DeliveryTable::update($r['ID'],['STATE'=>'pending','UPDATED_AT'=>new DateTime()]));}
        }finally{$db->unlock('luxsol_workshop_outbox');}
    }
}
