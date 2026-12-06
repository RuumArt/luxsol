<?php
namespace Room\Tools;

use Bitrix\Main\Application;
use Bitrix\Main\UserTable;

/** Fill missing customer surnames without replacing an existing profile identity. */
class BuyerSurnameSync
{
    private static function clean(string $value): string
    {
        return trim((string)preg_replace('/[\s\x{00a0}]+/u', ' ', $value));
    }

    private static function key(string $value): string
    {
        return mb_strtolower(self::clean($value));
    }

    public static function decide(array $user, array $payers): array
    {
        if (!empty($user['IS_ADMIN']) || !empty($user['EXTERNAL_AUTH_ID'])) {
            return ['reason'=>'protected_profile'];
        }
        if (self::clean((string)($user['LAST_NAME'] ?? '')) !== '') {
            return ['reason'=>'already_filled'];
        }
        $surnames = [];
        $names = [];
        $orderIds = [];
        foreach ($payers as $payer) {
            // Only billing/payer properties; never use another delivery recipient.
            $surname = self::clean((string)($payer['PAYER_LAST_NAME'] ?? ''));
            if ($surname === '') { continue; }
            if (mb_strlen($surname) > 50 || !preg_match('/\p{L}/u', $surname)) {
                return ['reason'=>'invalid_surname'];
            }
            $surnames[self::key($surname)] = $surname;
            $names[self::key((string)($payer['PAYER_NAME'] ?? ''))] = true;
            $orderIds[] = (int)$payer['ORDER_ID'];
        }
        if (!$surnames) { return ['reason'=>'missing_order_surname']; }
        if (count($surnames) !== 1) { return ['reason'=>'conflicting_surnames']; }
        $name = self::key((string)($user['NAME'] ?? ''));
        if ($name === '' || count($names) !== 1 || !isset($names[$name])) {
            return ['reason'=>'first_name_mismatch'];
        }
        return ['reason'=>'ready', 'surname'=>array_values($surnames)[0],
            'order_ids'=>array_values(array_unique($orderIds))];
    }

    public static function payers(?int $userId = null): array
    {
        $where = $userId === null ? '' : ' AND o.USER_ID=' . $userId;
        $query = Application::getConnection()->query("SELECT o.ID AS ORDER_ID,o.USER_ID,
            MAX(CASE WHEN p.CODE='FIO' THEN p.VALUE END) AS PAYER_NAME,
            MAX(CASE WHEN p.CODE='LAST_NAME' THEN p.VALUE END) AS PAYER_LAST_NAME
            FROM b_sale_order o LEFT JOIN b_sale_order_props_value p
            ON p.ORDER_ID=o.ID AND p.CODE IN ('FIO','LAST_NAME')
            WHERE o.LID='s1'" . $where . ' GROUP BY o.ID,o.USER_ID ORDER BY o.ID');
        $result = [];
        while ($row = $query->fetch()) { $result[(int)$row['USER_ID']][] = $row; }
        return $result;
    }

    private static function user(int $id): ?array
    {
        $user = UserTable::getRow(['filter'=>['=ID'=>$id],
            'select'=>['ID','NAME','LAST_NAME','EXTERNAL_AUTH_ID']]);
        if (!$user) { return null; }
        $user['IS_ADMIN'] = in_array(1, array_map('intval', \CUser::GetUserGroup($id)), true);
        return $user;
    }

    public static function plan(): array
    {
        $result = ['counts'=>[], 'updates'=>[], 'skipped'=>[]];
        foreach (self::payers() as $id=>$payers) {
            $user = self::user($id);
            if (!$user) { continue; }
            $decision = self::decide($user, $payers);
            $reason = $decision['reason'];
            $result['counts'][$reason] = ($result['counts'][$reason] ?? 0) + 1;
            if ($reason === 'ready') {
                $result['updates'][] = ['user_id'=>$id, 'before'=>['NAME'=>$user['NAME'],
                    'LAST_NAME'=>$user['LAST_NAME']], 'after'=>$decision['surname'],
                    'order_ids'=>$decision['order_ids']];
            } elseif ($reason !== 'already_filled') {
                $result['skipped'][] = ['user_id'=>$id,'reason'=>$reason];
            }
        }
        return $result;
    }

    public static function fill(int $userId, ?string $expectedSurname = null): string
    {
        if ($userId <= 0) { return 'missing_user'; }
        $db = Application::getConnection();
        $db->startTransaction();
        try {
            // Serialise competing checkout/profile updates and recheck all source data.
            $db->query('SELECT ID FROM b_user WHERE ID=' . $userId . ' FOR UPDATE');
            $user = self::user($userId);
            $decision = $user ? self::decide($user, self::payers($userId)[$userId] ?? [])
                : ['reason'=>'missing_user'];
            $reason = $decision['reason'];
            if ($reason === 'ready') {
                if ($expectedSurname !== null && $decision['surname'] !== $expectedSurname) {
                    $reason = 'changed_since_backup';
                } else {
                    $api = new \CUser();
                    // This updates the native search index too; no order is saved.
                    if (!$api->Update($userId, ['LAST_NAME'=>$decision['surname']])) {
                        throw new \RuntimeException('Cannot update buyer ' . $userId . ': ' . $api->LAST_ERROR);
                    }
                    $reason = 'updated';
                }
            }
            $db->commitTransaction();
            return $reason;
        } catch (\Throwable $e) { $db->rollbackTransaction(); throw $e; }
    }

    public static function onOrderSaved(\Bitrix\Main\Event $event): void
    {
        if (!$event->getParameter('IS_NEW')) { return; }
        $order = $event->getParameter('ENTITY');
        if (!$order instanceof \Bitrix\Sale\Order || $order->getSiteId() !== 's1') { return; }
        try { self::fill((int)$order->getUserId()); }
        catch (\Throwable $e) {
            // Profile enrichment must not interrupt checkout or its notifications.
            error_log('Luxsol buyer surname sync failed for order ' . $order->getId() . ': ' . $e->getMessage());
        }
    }
}
