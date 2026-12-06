<?php
namespace Room\Workshop;
interface Gateway
{
    public function isAllowed(string $actor): bool;
    public function listOrders(int $after): array;
    public function findNumber(string $number): ?array;
    public function getOrder(int $id): ?array;
    public function request(string $actor, array $order, string $target, int $now): string;
    public function confirm(string $token, string $actor, int $now): array;
    public function cancel(string $token, string $actor): bool;
}
