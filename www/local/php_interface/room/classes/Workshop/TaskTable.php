<?php
namespace Room\Workshop;

class TaskTable extends \Bitrix\Main\Entity\DataManager
{
    public static function getTableName() { return 'b_room_workshop_task'; }
    public static function getMap()
    {
        return [
            'ORDER_ID'=>['data_type'=>'integer','primary'=>true],
            'OWNER_ID'=>['data_type'=>'string','default_value'=>''],
            'NOTE'=>['data_type'=>'text','default_value'=>''],
            'REVISION'=>['data_type'=>'string','required'=>true],
            'UPDATED_AT'=>['data_type'=>'datetime','required'=>true]
        ];
    }
}
