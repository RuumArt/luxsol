<?php
namespace Room\Workshop;

/** Separate POST transport: tokens, message bodies and customer data never enter logs. */
class TelegramClient
{
    public function __construct(private string $token) {}
    public function call(string $method, array $params = []): array
    {
        if (!in_array($method, ['getMe','getWebhookInfo','getUpdates','sendMessage',
            'answerCallbackQuery','editMessageReplyMarkup','editMessageText','sendPhoto'], true)) { throw new \InvalidArgumentException('Unsupported Telegram method.'); }
        $ch = curl_init('https://api.telegram.org/bot' . $this->token . '/' . $method);
        curl_setopt_array($ch, [CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>json_encode($params, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER=>['Content-Type: application/json'], CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>35, CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2]);
        $body = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        $result = is_string($body) ? json_decode($body, true) : null;
        if ($code !== 200 || !is_array($result) || ($result['ok'] ?? false) !== true) {
            throw new \RuntimeException('Telegram ' . $method . ' failed (HTTP ' . $code . ').');
        }
        return $result;
    }
}
