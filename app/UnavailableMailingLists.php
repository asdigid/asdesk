<?php

namespace App;

use App\Contracts\MailingLists;
use DomainException;

final class UnavailableMailingLists implements MailingLists
{
    public function domain(): ?string
    {
        return null;
    }

    public function configured(): bool
    {
        return false;
    }

    public function collection(string $path, int $page, int $count = 20): array
    {
        return ['entries' => [], 'more' => false];
    }

    public function lists(int $page): array
    {
        return ['entries' => [], 'more' => false];
    }

    public function privateList(string $name): string
    {
        throw new DomainException('The Mailman module is not installed.');
    }

    public function create(string $name): void
    {
        $this->unavailable();
    }

    public function invite(string $name, string $email): void
    {
        $this->unavailable();
    }

    public function remove(string $name, int $member): void
    {
        $this->unavailable();
    }

    public function moderate(string $name, int $post, string $action): void
    {
        $this->unavailable();
    }

    private function unavailable(): never
    {
        throw new DomainException('The Mailman module is not installed.');
    }
}
