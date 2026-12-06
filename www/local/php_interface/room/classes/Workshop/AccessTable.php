<?php
namespace Room\Workshop;
class AccessTable extends \Bitrix\Main\Entity\DataManager
{
    public static function getTableName() { return 'b_room_workshop_access'; }
    public static function getMap()
    {
        return ['USER_ID'=>['data_type'=>'string','primary'=>true],
            'LABEL'=>['data_type'=>'string','required'=>true],
            'ACTIVE'=>['data_type'=>'string','required'=>true],
            'REVISION'=>['data_type'=>'string','required'=>true],
            'UPDATED_AT'=>['data_type'=>'datetime','required'=>true]];
    }
}
