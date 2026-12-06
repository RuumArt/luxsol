<?php
namespace Room\Workshop;

use Bitrix\Main\Application;
use Bitrix\Main\Type\DateTime;

class Access
{
    public static function validId(string $id): bool { return (bool)preg_match('/^[1-9]\d{0,18}$/D', $id); }
    public static function allowed(string $id): bool
    {
        if (!self::validId($id)) { return false; }
        // A fresh database read on every update and confirmation; no process-local allowlist cache.
        return (AccessTable::getRow(['filter'=>['=USER_ID'=>$id], 'select'=>['ACTIVE']])['ACTIVE'] ?? '') === 'Y';
    }
    public static function set(string $id, bool $enabled, string $label, int $operator = 0): void
    {
        if (!self::validId($id)) { throw new \InvalidArgumentException('Укажите числовой Telegram ID.'); }
        $label = trim(preg_replace('/[\x00-\x1f]/u', '', $label));
        if ($enabled && ($label === '' || mb_strlen($label) > 80)) { throw new \InvalidArgumentException('Укажите имя сотрудника до 80 символов.'); }
        $db = Application::getConnection(); $helper = $db->getSqlHelper();
        $db->startTransaction();
        try {
            $db->query("SELECT USER_ID FROM b_room_workshop_access WHERE USER_ID='" . $helper->forSql($id) . "' FOR UPDATE");
            $before = AccessTable::getRow(['filter'=>['=USER_ID'=>$id]]);
            if (!$before && !$enabled) { $db->commitTransaction(); return; }
            $fields = ['ACTIVE'=>$enabled?'Y':'N','REVISION'=>bin2hex(random_bytes(16)),'UPDATED_AT'=>new DateTime()];
            if ($enabled) { $fields['LABEL'] = $label; }
            $result = $before ? AccessTable::update($id, $fields) : AccessTable::add(['USER_ID'=>$id] + $fields);
            if (!$result->isSuccess()) { throw new \RuntimeException('Не удалось сохранить доступ.'); }
            if (!$enabled) {
                $pending = ActionTable::getList(['filter'=>['=USER_ID'=>$id,'=STATE'=>'pending'], 'select'=>['TOKEN_HASH']]);
                while ($row = $pending->fetch()) {
                    $saved = ActionTable::update($row['TOKEN_HASH'], ['STATE'=>'cancelled','UPDATED_AT'=>new DateTime()]);
                    if (!$saved->isSuccess()) { throw new \RuntimeException('Не удалось отменить старые подтверждения.'); }
                }
            }
            $db->commitTransaction();
        } catch (\Throwable $e) { $db->rollbackTransaction(); throw $e; }
        \CEventLog::Add(['SEVERITY'=>'INFO','AUDIT_TYPE_ID'=>'LUXSOL_WORKSHOP_ACCESS','MODULE_ID'=>'sale',
            'ITEM_ID'=>$id,'USER_ID'=>$operator,'DESCRIPTION'=>($enabled?'Enabled':'Disabled') . ' workshop Telegram access']);
    }
}
