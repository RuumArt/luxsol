<?php
namespace Room\Workshop;
interface Gateway
{
    public function isAllowed(string $actor): bool;
    public function listOrders(int $after, string $view = 'work', string $actor = ''): array;
    public function findNumber(string $number): ?array;
    public function getOrder(int $id): ?array;
    public function request(string $actor, array $order, string $target, int $now): string;
    public function confirm(string $token, string $actor, int $now): array;
    public function cancel(string $token, string $actor): bool;
    public function isManager(string $actor): bool;
    public function claim(string $actor, int $order, bool $release = false): array;
    public function history(int $order): array;
    public function beginInput(string $actor, int $order, string $kind, int $now): bool;
    public function pendingInput(string $actor, int $now): ?array;
    public function submitInput(string $actor, string $text, int $update, int $now): array;
    public function cancelInput(string $actor): void;
    public function issue(string $actor, string $id): ?array;
    public function closeIssue(string $actor, string $id): bool;
}
