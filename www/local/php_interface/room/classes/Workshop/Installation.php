<?php
namespace Room\Workshop;

use Bitrix\Main\Application;
use Bitrix\Sale\Internals\StatusTable;

class Installation
{
    private const TABLES = [AccessTable::class,ActionTable::class,TaskTable::class,JournalTable::class,ContextTable::class,IssueTable::class,DeliveryTable::class];
    public static function installTables(): void
    {
        foreach (self::TABLES as $table) {
            if (!Application::getConnection()->isTableExists($table::getTableName())) { $table::getEntity()->createDbTable(); }
        }
    }
    public static function requireTables(): void
    {
        foreach (self::TABLES as $table) {
            if (!Application::getConnection()->isTableExists($table::getTableName())) {
                throw new \RuntimeException('Run workshop_bot.php --install first.');
            }
        }
    }
    public static function requireStatusSeparation(): void
    {
        $ready = StatusTable::getRow(['filter'=>['=ID'=>Policy::READY,'=TYPE'=>'O']]);
        $dpd = StatusTable::getRow(['filter'=>['=ID'=>Policy::DPD,'=TYPE'=>'O']]);
        if (($ready['NOTIFY'] ?? '') !== 'Y' || ($dpd['NOTIFY'] ?? '') !== 'N') {
            throw new \RuntimeException('Separate ready-to-ship and DPD statuses with workshop_statuses.php before enabling changes.');
        }
        $messages = \CEventMessage::GetList('id','asc',['TYPE_ID'=>'SALE_STATUS_CHANGED_RD','SITE_ID'=>'s1','ACTIVE'=>'Y']);
        $count = 0;
        while ($message = $messages->Fetch()) { if ($message['EMAIL_TO'] === '#EMAIL#') { $count++; } }
        if ($count !== 1) { throw new \RuntimeException('Expected one active customer RD notification.'); }
        $messages = \CEventMessage::GetList('id','asc',['TYPE_ID'=>'SALE_STATUS_CHANGED_RE','SITE_ID'=>'s1','ACTIVE'=>'Y']);
        if ($messages->Fetch()) { throw new \RuntimeException('DPD-call status must not have active mail templates.'); }
    }
}
