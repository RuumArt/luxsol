<?php
namespace Room\Workshop;

class Views
{
    public const LABELS=['work'=>'В работе','ready'=>'Готовы к отправке','pickup'=>'Самовывоз','mine'=>'Мои заказы','archive'=>'Старые незакрытые'];
    public const STATUSES=['N','OZ','RD','RE','LP'];
    public static function matches(array $order,string $view,string $actor,int $now,int $days): bool
    {
        if(!isset(self::LABELS[$view])||empty($order['custom_net'])||!empty($order['cancelled'])
            ||empty($order['payment_ready'])||($order['site']??'')!=='s1'||!in_array($order['status'],self::STATUSES,true)){return false;}
        $old=($order['created_ts']??$now)<$now-$days*86400;
        if($view==='archive'){return $old;}
        if($old){return false;}
        return match($view){
            'ready'=>in_array($order['status'],['RD','RE'],true),
            'pickup'=>$order['status']==='LP',
            'mine'=>($order['owner_id']??'')===$actor,
            default=>in_array($order['status'],['N','OZ'],true),
        };
    }
}
