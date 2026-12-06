<?php
namespace Room\Workshop;

class JournalTable extends \Bitrix\Main\Entity\DataManager
{
    public static function getTableName() { return 'b_room_workshop_journal'; }
    public static function getMap()
    {
        return [
            'ID'=>['data_type'=>'integer','primary'=>true,'autocomplete'=>true],
            'ORDER_ID'=>['data_type'=>'integer','required'=>true],
            'ACTOR_ID'=>['data_type'=>'string','required'=>true],
            'ACTOR_LABEL'=>['data_type'=>'string','required'=>true],
            'KIND'=>['data_type'=>'string','required'=>true],
            'DETAIL'=>['data_type'=>'text','default_value'=>''],
            'CREATED_AT'=>['data_type'=>'datetime','required'=>true]
        ];
    }
}
