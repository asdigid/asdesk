<?php

namespace App\Contracts;

interface DatabaseEngineProvider
{
    public function key(): string;

    public function label(): string;

    public function managementView(): string;

    /** @return list<array{name: string, open_label: string, description: string, scope: string, access: string, url: string, manager: string, manager_label: string}> */
    public function adminToolCards(): array;

    public function serverSettingsView(): string;

    /** @return list<string> */
    public function serverOperations(): array;

    /** @return array<string, array<int, mixed>> */
    public function serverValidationRules(string $operation): array;

    public function serverOperationType(string $operation): ?string;

    public function serverConfirmationKeyword(string $operation): ?string;

    public function clientWorkspaceView(): string;

    public function clientContentView(): string;

    public function restoreUploadAccept(): string;

    public function restoreFormatDescription(): string;

    public function requiresSourceDatabase(): bool;

    public function requiresClientAccessInventory(): bool;

    /** @return list<string> */
    public function safeClientWorkerMessages(): array;

    /** @return list<string> */
    public function exportHeaders(bool $users): array;

    /** @param array<string, mixed> $item @return list<string|int> */
    public function exportRow(bool $users, array $item, ?string $owner): array;
}
