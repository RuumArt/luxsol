<?php
namespace Room\Workshop;

class ContextTable extends \Bitrix\Main\Entity\DataManager
{
    public static function getTableName() { return 'b_room_workshop_context'; }
    public static function getMap()
    {
        return [
            'USER_ID'=>['data_type'=>'string','primary'=>true],
            'ORDER_ID'=>['data_type'=>'integer','required'=>true],
            'KIND'=>['data_type'=>'string','required'=>true],
            'REVISION'=>['data_type'=>'string','required'=>true],
            'EXPIRES_AT'=>['data_type'=>'datetime','required'=>true]
        ];
    }
}
