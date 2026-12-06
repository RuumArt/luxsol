<?php
namespace Room\Workshop;

class DeliveryTable extends \Bitrix\Main\Entity\DataManager
{
    public static function getTableName() { return 'b_room_workshop_delivery'; }
    public static function getMap()
    {
        return [
            'ID'=>['data_type'=>'string','primary'=>true],
            'ISSUE_ID'=>['data_type'=>'string','required'=>true],
            'MANAGER_ID'=>['data_type'=>'string','required'=>true],
            'STATE'=>['data_type'=>'string','required'=>true],
            'UPDATED_AT'=>['data_type'=>'datetime','required'=>true]
        ];
    }
}
