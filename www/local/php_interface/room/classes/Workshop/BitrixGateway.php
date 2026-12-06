<?php
namespace Room\Workshop;

use Bitrix\Main\Application;
use Bitrix\Main\Type\DateTime;
use Bitrix\Sale\Order;
use Bitrix\Sale\Internals\OrderTable;
use Room\Tools\Format;

class BitrixGateway implements Gateway
{
    private array $codIds;
    public function __construct(private array $pickupIds = [20])
    {
        $this->codIds = array_map('intval', array_column(\Bitrix\Sale\PaySystem\Manager::getList([
            'filter'=>['=ACTION_FILE'=>['cashondelivery','cash']], 'select'=>['ID']])->fetchAll(), 'ID'));
    }
    public function isAllowed(string $actor): bool { return Access::allowed($actor); }
    public function getOrder(int $id): ?array { return $this->snapshot($id); }
    private function snapshot(int $id, ?string $ignoreAction = null, ?Order &$native = null, bool $full = true): ?array
    {
        $native = Order::load($id);
        if (!$native || $native->getSiteId() !== 's1') { return null; }
        $items = []; $custom = false;
        foreach ($native->getBasket() as $item) {
            $props = [];
            foreach ($item->getPropertyCollection() as $prop) { $props[$prop->getField('CODE')] = (string)$prop->getField('VALUE'); }
            foreach (Format::parseSizes($props['SIZES_STR'] ?? '') as $cut) {
                if ($cut['height'] > 0 && $cut['width'] > 0 && $cut['count'] > 0) { $custom = true; }
            }
            $model=false;$photo=$full?Pictures::forProduct((int)$item->getProductId(),$model):'';
            $items[] = ['name'=>(string)$item->getField('NAME'),'article'=>$props['ARTICUL'] ?? '',
                'color'=>$props['COLOR'] ?? '', 'sizes'=>Format::sizes($props['SIZES_STR'] ?? ''),
                'size_lines'=>Format::sizeLines($props['SIZES_STR']??''),
                'photo_url'=>$photo,'photo_is_model'=>$model,
                'product_id'=>(int)$item->getProductId(),'quantity'=>(float)$item->getQuantity()];
        }
        if (!$custom) { return null; }
        $ready = $native->isPaid() && $native->getSumPaid() + 0.001 >= $native->getPrice();
        if (!$ready) {
            $hasUnpaid = false; $codOnly = true;
            foreach ($native->getPaymentCollection() as $payment) {
                if (!$payment->isPaid() && $payment->getSum() > 0) {
                    $hasUnpaid = true;
                    if (!in_array((int)$payment->getPaymentSystemId(), $this->codIds, true)
                        || $payment->getField('IS_RETURN') === 'Y') { $codOnly = false; }
                }
            }
            $ready = $hasUnpaid && $codOnly;
        }
        $deliveries = array_values(array_filter(array_map('intval', $native->getDeliveryIdList())));
        sort($deliveries);
        $pickup = $deliveries && !array_diff($deliveries, $this->pickupIds);
        $filter = ['=ORDER_ID'=>$id,'=STATE'=>['applying','uncertain']];
        if ($ignoreAction !== null) { $filter['!=TOKEN_HASH'] = $ignoreAction; }
        $blocked = Application::getConnection()->isTableExists(ActionTable::getTableName())
            && (bool)ActionTable::getRow(['filter'=>$filter,'select'=>['TOKEN_HASH']]);
        return ['id'=>$id,'number'=>(string)$native->getField('ACCOUNT_NUMBER'),'site'=>'s1',
            'date'=>$native->getDateInsert()->format('d.m.Y'),'status'=>(string)$native->getField('STATUS_ID'),
            'cancelled'=>$native->isCanceled(),'payment_ready'=>$ready,'pickup'=>(bool)$pickup,
            'delivery_ambiguous'=>!$deliveries || in_array(1,$deliveries,true)
                || ((bool)array_intersect($deliveries,$this->pickupIds) && !$pickup),
            'custom_net'=>$custom,'blocked_change'=>$blocked,'delivery_ids'=>$deliveries,
            'created_ts'=>$native->getDateInsert()->getTimestamp(),
            'mail'=>$full?MailStatus::forOrder($id):[],
            'modified'=>(string)$native->getField('DATE_UPDATE'),'items'=>$items]+Workspace::details($id);
    }
    public function findNumber(string $number): ?array
    {
        if (!preg_match('/^[1-9]\d{0,11}$/D', $number)) { return null; }
        $row = OrderTable::getRow(['filter'=>['=LID'=>'s1','=ACCOUNT_NUMBER'=>$number], 'select'=>['ID']]);
        return $row ? $this->getOrder((int)$row['ID']) : null;
    }
    public function listOrders(int $after, string $view = 'work', string $actor = ''): array
    {
        if(!isset(Views::LABELS[$view])){$view='work';}
        $orders = []; $cursor = max(0, $after);
        do {
            $filter=['=LID'=>'s1','=CANCELED'=>'N','=STATUS_ID'=>Views::STATUSES];
            if($cursor>0){$filter['<ID']=$cursor;}
            $cutoff=DateTime::createFromTimestamp(time()-Settings::recentDays()*86400);
            $filter[$view==='archive'?'<DATE_INSERT':'>=DATE_INSERT']=$cutoff;
            $batch = OrderTable::getList(['filter'=>$filter,'order'=>['ID'=>'DESC'],'select'=>['ID'],'limit'=>25])->fetchAll();
            foreach ($batch as $row) {
                $cursor = (int)$row['ID']; $native=null;$order = $this->snapshot($cursor,null,$native,false);
                if ($order && Views::matches($order,$view,$actor,time(),Settings::recentDays())) {
                    if (count($orders) === 8) { return ['orders'=>$orders,'next'=>$orders[7]['id']]; }
                    $orders[] = $order;
                }
            }
        } while (count($batch) === 25);
        return ['orders'=>$orders,'next'=>null];
    }
    private function saveAction(string $hash, array $fields): void
    {
        $result = ActionTable::update($hash, $fields + ['UPDATED_AT'=>new DateTime()]);
        if (!$result->isSuccess()) { throw new \RuntimeException('Cannot persist workshop action.'); }
    }
    public function request(string $actor, array $order, string $target, int $now): string
    {
        if (!$this->isAllowed($actor) || !in_array($target, Policy::actions($order,$actor), true)) {
            throw new \RuntimeException('Workshop action is not allowed.');
        }
        $token = bin2hex(random_bytes(16));
        $grant = AccessTable::getRow(['filter'=>['=USER_ID'=>$actor,'=ACTIVE'=>'Y']]);
        if (!$grant) { throw new \RuntimeException('Workshop access was revoked.'); }
        $result = ActionTable::add(['TOKEN_HASH'=>hash('sha256',$token),'USER_ID'=>$actor,'ORDER_ID'=>$order['id'],
            'ACCESS_REVISION'=>$grant['REVISION'],
            'SOURCE_STATUS'=>$order['status'],'TARGET_STATUS'=>$target,'SNAPSHOT'=>Policy::fingerprint($order),
            'STATE'=>'pending','CREATED_AT'=>DateTime::createFromTimestamp($now),
            'UPDATED_AT'=>DateTime::createFromTimestamp($now),'EXPIRES_AT'=>DateTime::createFromTimestamp($now+300)]);
        if (!$result->isSuccess()) { throw new \RuntimeException('Cannot create confirmation.'); }
        return $token;
    }
    public function cancel(string $token, string $actor): bool
    {
        $hash = hash('sha256',$token);
        $candidate = ActionTable::getRow(['filter'=>['=TOKEN_HASH'=>$hash,'=USER_ID'=>$actor]]);
        if (!$candidate) { return false; }
        $db=Application::getConnection();$lock='luxsol_workshop_order_' . (int)$candidate['ORDER_ID'];
        if (!$db->lock($lock,0)) { return false; }
        try {
            $row = ActionTable::getRow(['filter'=>['=TOKEN_HASH'=>$hash,'=USER_ID'=>$actor,'=STATE'=>'pending']]);
            if (!$row || !$this->isAllowed($actor)) { return false; }
            $this->saveAction($hash,['STATE'=>'cancelled']); return true;
        } finally { $db->unlock($lock); }
    }
    public function confirm(string $token, string $actor, int $now): array
    {
        if (!$this->isAllowed($actor)) { return ['result'=>'forbidden']; }
        $hash = hash('sha256',$token);
        $action = ActionTable::getRow(['filter'=>['=TOKEN_HASH'=>$hash]]);
        if (!$action || (string)$action['USER_ID'] !== $actor) { return ['result'=>'forbidden']; }
        $db = Application::getConnection(); $lock = 'luxsol_workshop_order_' . (int)$action['ORDER_ID'];
        if (!$db->lock($lock, 0)) { return ['result'=>'not_allowed']; }
        try {
            $action = ActionTable::getRow(['filter'=>['=TOKEN_HASH'=>$hash]]);
            $action['expires_ts'] = $action['EXPIRES_AT']->getTimestamp();
            $order = $this->getOrder((int)$action['ORDER_ID']);
            $error = Policy::confirmationError($action, $actor, $order, $now);
            if ($error !== null) { return ['result'=>$error]; }
            // Reserve durably before any native save can send external notifications.
            $this->saveAction($hash,['STATE'=>'applying']);
            $db->startTransaction();
            try {
                // Revocation and status changes share the actor lock: no stale allowlist can authorise a save.
                $db->query("SELECT USER_ID FROM b_room_workshop_access WHERE USER_ID='" . $db->getSqlHelper()->forSql($actor) . "' FOR UPDATE");
                $grant = AccessTable::getRow(['filter'=>['=USER_ID'=>$actor,'=ACTIVE'=>'Y']]);
                if (!$grant || !hash_equals($action['ACCESS_REVISION'],$grant['REVISION'])) {
                    $this->saveAction($hash,['STATE'=>'cancelled']); $db->commitTransaction(); return ['result'=>'forbidden'];
                }
                $db->query('SELECT ID FROM b_sale_order WHERE ID=' . (int)$action['ORDER_ID'] . ' FOR UPDATE');
                $native = null; $fresh = $this->snapshot((int)$action['ORDER_ID'], $hash, $native);
                $action['STATE'] = 'pending';
                $error = Policy::confirmationError($action, $actor, $fresh, max($now, time()));
                if ($error !== null) {
                    $this->saveAction($hash,['STATE'=>'stale']); $db->commitTransaction(); return ['result'=>$error];
                }
                // Never set RE from this integration. Native save owns emails/SMS and order history.
                Workspace::assignDuringSave($actor,(int)$action['ORDER_ID']);
                $set = $native->setField('STATUS_ID', $action['TARGET_STATUS']);
                if (!$set->isSuccess()) { throw new \RuntimeException('Status validation failed.'); }
                // Core ORM metadata defaults contain DateTime objects created when the entity is
                // first loaded. A persistent worker needs a fresh timestamp for each history row.
                foreach(['DATE_CREATE','DATE_MODIFY'] as $field){
                    \Bitrix\Sale\Internals\OrderChangeTable::getEntity()->getField($field)->configureDefaultValue(static fn()=>new DateTime());
                }
                $saved = $native->save();
                if (!$saved->isSuccess()) { throw new \RuntimeException('Native order save failed.'); }
                $db->commitTransaction();
            } catch (\Throwable $e) {
                $db->rollbackTransaction();
                $this->saveAction($hash,['STATE'=>'uncertain']);
                error_log('Luxsol workshop order ' . (int)$action['ORDER_ID'] . ' needs review.');
                return ['result'=>'uncertain'];
            }
            $this->saveAction($hash,['STATE'=>'applied']);
            \CEventLog::Add(['SEVERITY'=>'INFO','AUDIT_TYPE_ID'=>'LUXSOL_WORKSHOP_STATUS','MODULE_ID'=>'sale',
                'ITEM_ID'=>(string)$order['id'],'DESCRIPTION'=>'Telegram ' . $actor . ': '
                    . $order['status'] . ' -> ' . $action['TARGET_STATUS']]);
            return ['result'=>'applied','number'=>$order['number'],'status'=>$action['TARGET_STATUS'],'order_id'=>$order['id']];
        } finally { $db->unlock($lock); }
    }
    public function isManager(string $actor): bool { return Workspace::manager($actor); }
    public function claim(string $actor,int $order,bool $release=false): array { return Workspace::claim($actor,$order,$release); }
    public function history(int $order): array { return Workspace::history($order); }
    public function beginInput(string $actor,int $order,string $kind,int $now): bool { return Workspace::beginInput($actor,$order,$kind,$now); }
    public function pendingInput(string $actor,int $now): ?array { return Workspace::pendingInput($actor,$now); }
    public function submitInput(string $actor,string $text,int $update,int $now): array { return Workspace::submitInput($actor,$text,$update,$now); }
    public function cancelInput(string $actor): void { Workspace::cancelInput($actor); }
    public function issue(string $actor,string $id): ?array { return Workspace::issue($actor,$id); }
    public function closeIssue(string $actor,string $id): bool { return Workspace::closeIssue($actor,$id); }
}
