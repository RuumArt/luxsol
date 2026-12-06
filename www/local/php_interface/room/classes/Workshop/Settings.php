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
