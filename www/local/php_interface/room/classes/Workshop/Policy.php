<?php
namespace Room\Workshop;

/** The workshop may finish production, but may never request a DPD shipment. */
class Policy
{
    public const READY = 'RD';
    public const SHIPPED = 'OT';
    public const PICKUP = 'LP';
    public const DPD = 'RE';
    public const WORKING = ['N', 'OZ', self::READY, self::DPD];
    public const LABELS = [self::READY=>'Готово к отправке', self::SHIPPED=>'Отправлен',
        self::PICKUP=>'Готово к самовывозу', self::DPD=>'Вызвать DPD',
        'N'=>'Принят', 'OZ'=>'Отправлена авансовая фактура', 'F'=>'Выполнен'];

    public static function actions(array $order, ?string $actor = null): array
    {
        if ($actor !== null && !empty($order['owner_active']) && ($order['owner_id'] ?? '') !== $actor) { return []; }
        if (empty($order['custom_net']) || !empty($order['cancelled'])
            || empty($order['payment_ready']) || !empty($order['blocked_change']) || !empty($order['delivery_ambiguous'])
            || ($order['site'] ?? '') !== 's1'
            || !in_array($order['status'] ?? '', self::WORKING, true)) { return []; }
        if (!empty($order['pickup'])) { return [self::PICKUP]; }
        return match ($order['status']) {
            self::READY => [self::SHIPPED],
            self::DPD => [self::READY, self::SHIPPED],
            default => [self::READY],
        };
    }

    public static function fingerprint(array $order): string
    {
        $fields = array_intersect_key($order, array_flip(['id','number','site','status','cancelled',
            'payment_ready','pickup','custom_net','modified','delivery_ids','items','work_revision']));
        foreach($fields['items']??[] as $index=>$item){
            $fields['items'][$index]=array_intersect_key($item,array_flip(['name','article','color','sizes','product_id','quantity']));
        }
        return hash('sha256', json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public static function confirmationError(array $action, string $actor, ?array $order, int $now): ?string
    {
        if ((string)$action['USER_ID'] !== $actor) { return 'forbidden'; }
        if ($action['STATE'] !== 'pending') { return 'used'; }
        if ((int)$action['expires_ts'] <= $now) { return 'expired'; }
        if (!$order || !hash_equals($action['SNAPSHOT'], self::fingerprint($order))) { return 'stale'; }
        if (!in_array($action['TARGET_STATUS'], self::actions($order,$actor), true)) { return 'not_allowed'; }
        return null;
    }
}
