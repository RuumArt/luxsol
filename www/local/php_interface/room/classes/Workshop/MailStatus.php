<?php
namespace Room\Workshop;

use Bitrix\Main\Application;

class MailStatus
{
    public const LABELS=['N'=>'В очереди','Y'=>'Отправлено: принято почтовым сервером',
        'F'=>'Ошибка отправки','E'=>'Ошибка обработки','P'=>'Отправлено частично — нужна проверка','0'=>'Шаблон не найден'];
    public static function forOrder(int $order): array
    {
        $db=Application::getConnection();$helper=$db->getSqlHelper();$id=(string)$order;
        $string=$helper->forSql('%"ORDER_REAL_ID";'.serialize($id).'%');
        $integer=$helper->forSql('%"ORDER_REAL_ID";'.serialize($order).'%');
        $rows=$db->query("SELECT ID,EVENT_NAME,C_FIELDS,SUCCESS_EXEC,DATE_INSERT,DATE_EXEC FROM b_event WHERE EVENT_NAME IN ('SALE_STATUS_CHANGED_RD','SALE_STATUS_CHANGED_OT','SALE_STATUS_CHANGED_LP') AND (C_FIELDS LIKE '".$string."' OR C_FIELDS LIKE '".$integer."') ORDER BY ID DESC LIMIT 20");
        $result=[];
        while($r=$rows->fetch()){
            $fields=@unserialize($r['C_FIELDS'],['allowed_classes'=>false]);
            if(!is_array($fields)||(string)($fields['ORDER_REAL_ID']??'')!==$id){continue;}
            $status=substr($r['EVENT_NAME'],-2);if(isset($result[$status])){continue;}
            $result[$status]=['status'=>$status,'state'=>$r['SUCCESS_EXEC'],
                'label'=>self::LABELS[$r['SUCCESS_EXEC']]??'Нужна проверка','event_id'=>(int)$r['ID']];
        }
        return array_values($result);
    }
}
