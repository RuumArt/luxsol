<?php
namespace Room\Workshop;

class Settings
{
    public static function value(string $name, string $default = ''): string
    {
        return defined($name) ? (string)constant($name) : (getenv($name) ?: $default);
    }
    public static function token(): string { return self::value('WORKSHOP_TELEGRAM_BOT_TOKEN'); }
    public static function enabled(): bool { return self::value('WORKSHOP_TELEGRAM_ENABLED', 'N') === 'Y'; }
    public static function managerIds(): array
    {
        // The polling process is long-lived; manager edits in the admin UI must not be cached for its lifetime.
        $row=\Bitrix\Main\Application::getConnection()->query("SELECT VALUE FROM b_option WHERE MODULE_ID='main' AND NAME='luxsol_workshop_managers' AND (SITE_ID IS NULL OR SITE_ID='') LIMIT 1")->fetch();
        $raw = self::value('WORKSHOP_TELEGRAM_MANAGER_IDS', (string)($row['VALUE']??''));
        return array_values(array_unique(array_filter(array_map('trim',explode(',',$raw)),[Access::class,'validId'])));
    }
    public static function setManagers(string $raw): void
    {
        $ids=array_values(array_unique(array_filter(array_map('trim',explode(',',$raw)))));
        foreach($ids as $id){if(!Access::validId($id)||!Access::allowed($id)){throw new \InvalidArgumentException('Менеджер должен иметь активный доступ к боту.');}}
        \Bitrix\Main\Config\Option::set('main','luxsol_workshop_managers',implode(',',$ids));
    }
    public static function recentDays(): int { return max(1,min(3650,(int)self::value('WORKSHOP_RECENT_DAYS','90'))); }
    public static function pickupIds(): array
    {
        return array_values(array_filter(array_map('intval', explode(',', self::value('WORKSHOP_PICKUP_DELIVERY_IDS', '20')))));
    }
    public static function validateToken(): void
    {
        if (!preg_match('/^\d+:[A-Za-z0-9_-]+$/D', self::token())) {
            throw new \RuntimeException('Set WORKSHOP_TELEGRAM_BOT_TOKEN in private server settings.');
        }
        if (defined('TELEGRAM_BOT_TOKEN') && hash_equals((string)constant('TELEGRAM_BOT_TOKEN'), self::token())) {
            throw new \RuntimeException('Use a separate workshop bot; the notification bot must remain independent.');
        }
    }
}
