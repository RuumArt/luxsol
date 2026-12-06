<?php
namespace Room\Workshop;

class Bot
{
    public function __construct(private Gateway $gateway, private $api, private bool $onboarding = false) {}
    private static function esc(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
    private function send(string $chat, string $text, array $buttons = []): void
    {
        $text = str_replace('\\n', "\n", $text);
        $this->api->call('sendMessage', ['chat_id'=>$chat,'text'=>$text,'parse_mode'=>'HTML',
            'protect_content'=>true,'reply_markup'=>['inline_keyboard'=>$buttons]]);
    }
    private static function button(string $text, string $data): array { return ['text'=>$text,'callback_data'=>$data]; }
    private function card(string $actor, array $order): void
    {
        $text = '<b>Заказ №' . self::esc($order['number']) . "</b>\n" . self::esc($order['date'])
            . '\nСтатус: ' . self::esc(Policy::LABELS[$order['status']] ?? $order['status']);
        $text = str_replace('\\n', "\n", $text);
        $shown = 0;
        foreach (array_slice($order['items'], 0, 12) as $item) {
            $itemText = "\n\n" . self::esc(mb_substr($item['name'], 0, 100));
            foreach (['article'=>'Артикул','color'=>'Цвет','sizes'=>'Размеры'] as $key=>$label) {
                if (!empty($item[$key])) { $itemText .= "\n" . $label . ': ' . self::esc(mb_substr($item[$key], 0, 160)); }
            }
            if (empty($item['sizes']) && isset($item['quantity'])) {
                $itemText .= "\nКоличество: " . self::esc((string)$item['quantity']);
            }
            if (mb_strlen($text . $itemText) > 3500) { break; }
            $text .= $itemText;
            $shown++;
        }
        if ($shown < count($order['items'])) { $text .= "\n\nПоказана часть состава заказа. Полный состав уточните у менеджера."; }
        $buttons = [];
        foreach (Policy::actions($order) as $status) {
            $buttons[] = [self::button(Policy::LABELS[$status], 'w:ask:' . $order['id'] . ':' . $status)];
        }
        if (!$buttons) { $text .= "\n\nИзменение статуса недоступно: заказ завершён, ожидает оплаты или требует проверки."; }
        $buttons[] = [self::button('Заказы в работе', 'w:list:0')];
        $this->send($actor, $text, $buttons);
    }
    private function listing(string $actor, int $after): void
    {
        $page = $this->gateway->listOrders($after); $buttons = [];
        foreach ($page['orders'] as $order) {
            $buttons[] = [self::button('№' . $order['number'] . ' — ' . $order['date'], 'w:order:' . $order['id'])];
        }
        if ($page['next'] !== null) { $buttons[] = [self::button('Следующие', 'w:list:' . $page['next'])]; }
        if ($after > 0) { $buttons[] = [self::button('В начало списка', 'w:list:0')]; }
        $buttons[] = [self::button('Поиск по номеру', 'w:find')];
        $this->send($actor, $page['orders'] ? '<b>Заказы в работе</b>\nВыберите заказ.' : 'Заказов в работе на этой странице нет.', $buttons);
    }
    public function handle(array $update, ?int $now = null): void
    {
        $now ??= time(); $callback = $update['callback_query'] ?? null;
        $message = $callback['message'] ?? $update['message'] ?? null;
        $from = $callback['from'] ?? $message['from'] ?? null;
        if (!is_array($message) || !is_array($from) || !empty($from['is_bot'])
            || ($message['chat']['type'] ?? '') !== 'private') { return; }
        $actor = (string)($from['id'] ?? ''); $chat = (string)($message['chat']['id'] ?? '');
        if (!preg_match('/^[1-9]\d{0,18}$/D', $actor) || $chat !== $actor) { return; }
        $text = trim((string)($message['text'] ?? ''));
        if ($callback) {
            // Stop the Telegram spinner without coupling acknowledgement to an order save.
            try { $this->api->call('answerCallbackQuery', ['callback_query_id'=>(string)$callback['id']]); }
            catch (\Throwable $e) { /* An expired acknowledgement never authorises an action. */ }
        }
        if ($this->onboarding || !$this->gateway->isAllowed($actor)) {
            $this->send($actor, 'Доступ к заказам не предоставлен. Ваш Telegram ID: <code>' . $actor
                . '</code>. Передайте этот номер администратору.');
            return;
        }
        $data = (string)($callback['data'] ?? '');
        if ($callback && preg_match('/^w:(confirm|cancel):([a-f0-9]{32})$/D', $data, $m)) {
            if ($m[1] === 'cancel') {
                $cancelled = $this->gateway->cancel($m[2], $actor);
                $this->send($actor, $cancelled ? 'Подтверждение отменено. Статус заказа не изменён.'
                    : 'Подтверждение уже недоступно. Откройте заказ и проверьте его текущий статус.');
                return;
            }
            $result = $this->gateway->confirm($m[2], $actor, $now);
            $this->send($actor, match ($result['result']) {
                'applied' => 'Статус заказа №' . self::esc($result['number']) . ' изменён: ' . self::esc(Policy::LABELS[$result['status']]) . '.',
                'used' => 'Это подтверждение уже обработано. Повторного изменения не было.',
                'expired' => 'Время подтверждения истекло. Откройте заказ заново.',
                'stale' => 'Заказ изменился. Откройте его заново и проверьте актуальные данные.',
                'forbidden' => 'Доступ к изменению закрыт.',
                'uncertain' => 'Результат изменения требует проверки в Битриксе. Автоматического повтора не будет.',
                default => 'Изменение недоступно. Откройте заказ заново.',
            });
            return;
        }
        if ($callback && preg_match('/^w:ask:([1-9]\d{0,9}):(RD|OT|LP)$/D', $data, $m)) {
            $order = $this->gateway->getOrder((int)$m[1]);
            if (!$order || !in_array($m[2], Policy::actions($order), true)) {
                $this->send($actor, 'Это действие сейчас недоступно. Откройте заказ заново.'); return;
            }
            $token = $this->gateway->request($actor, $order, $m[2], $now);
            $this->send($actor, '<b>Подтвердите изменение</b>\nЗаказ №' . self::esc($order['number'])
                . '\n' . self::esc(Policy::LABELS[$order['status']] ?? $order['status']) . ' → ' . self::esc(Policy::LABELS[$m[2]])
                . '\nПосле сохранения Битрикс обработает уведомления этого статуса.',
                [[self::button('Подтвердить', 'w:confirm:' . $token),self::button('Отмена', 'w:cancel:' . $token)]]);
            return;
        }
        if ($data === 'w:find' || in_array($text, ['/find','Поиск по номеру'], true)) {
            $this->send($actor, 'Отправьте номер заказа, например 2876.'); return;
        }
        if (!$callback && $text === '/id') {
            $this->send($actor, 'Ваш Telegram ID: <code>' . $actor . '</code>.'); return;
        }
        if (preg_match('/^w:order:([1-9]\d{0,9})$/D', $data, $m)) {
            $order = $this->gateway->getOrder((int)$m[1]);
            if ($order) { $this->card($actor, $order); } else { $this->send($actor, 'Заказ для работы швеи не найден.'); }
            return;
        }
        if (preg_match('/^#?([1-9]\d{0,11})$/D', $text, $m)) {
            $order = $this->gateway->findNumber($m[1]);
            if ($order) { $this->card($actor, $order); } else { $this->send($actor, 'Заказ для работы швеи не найден.'); }
            return;
        }
        if (preg_match('/^w:list:(\d{1,10})$/D', $data, $m)) { $this->listing($actor, (int)$m[1]); return; }
        if (!$callback && in_array($text, ['/start','/orders','/help','Заказы в работе'], true)) { $this->listing($actor, 0); return; }
        $this->send($actor, 'Отправьте номер заказа или выберите действие.',
            [[self::button('Заказы в работе','w:list:0'),self::button('Поиск по номеру','w:find')]]);
    }
}
