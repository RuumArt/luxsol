<?php
namespace Room\Workshop;

class IssueTable extends \Bitrix\Main\Entity\DataManager
{
    public static function getTableName() { return 'b_room_workshop_issue'; }
    public static function getMap()
    {
        return [
            'ID'=>['data_type'=>'string','primary'=>true],
            'ORDER_ID'=>['data_type'=>'integer','required'=>true],
            'ACTOR_ID'=>['data_type'=>'string','required'=>true],
            'KIND'=>['data_type'=>'string','required'=>true],
            'COMMENT'=>['data_type'=>'text','required'=>true],
            'STATE'=>['data_type'=>'string','required'=>true],
            'CREATED_AT'=>['data_type'=>'datetime','required'=>true],
            'UPDATED_AT'=>['data_type'=>'datetime','required'=>true]
        ];
    }
}
