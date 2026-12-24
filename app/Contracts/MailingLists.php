<?php

namespace App\Contracts;

interface MailingLists
{
    public function domain(): ?string;

    public function configured(): bool;

    /** @return array{entries: array, more: bool} */
    public function collection(string $path, int $page, int $count = 20): array;

    /** @return array{entries: array, more: bool} */
    public function lists(int $page): array;

    public function privateList(string $name): string;

    public function create(string $name): void;

    public function invite(string $name, string $email): void;

    public function remove(string $name, int $member): void;

    public function moderate(string $name, int $post, string $action): void;
}
