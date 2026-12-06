<?php
namespace Room\Workshop;
class ActionTable extends \Bitrix\Main\Entity\DataManager
{
    public static function getTableName() { return 'b_room_workshop_action'; }
    public static function getMap()
    {
        return ['TOKEN_HASH'=>['data_type'=>'string','primary'=>true],
            'USER_ID'=>['data_type'=>'string','required'=>true],
            'ACCESS_REVISION'=>['data_type'=>'string','required'=>true],
            'ORDER_ID'=>['data_type'=>'integer','required'=>true],
            'SOURCE_STATUS'=>['data_type'=>'string','required'=>true],
            'TARGET_STATUS'=>['data_type'=>'string','required'=>true],
            'SNAPSHOT'=>['data_type'=>'string','required'=>true],
            'STATE'=>['data_type'=>'string','required'=>true],
            'CREATED_AT'=>['data_type'=>'datetime','required'=>true],
            'EXPIRES_AT'=>['data_type'=>'datetime','required'=>true],
            'UPDATED_AT'=>['data_type'=>'datetime','required'=>true]];
    }
}
