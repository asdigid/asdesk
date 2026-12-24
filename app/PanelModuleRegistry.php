<?php

namespace App;

use InvalidArgumentException;

final class PanelModuleRegistry
{
    /** @var array<string, PanelModule> */
    private array $modules = [];

    public function register(PanelModule $module): void
    {
        if (isset($this->modules[$module->key])) {
            throw new InvalidArgumentException("Panel module [{$module->key}] is already registered.");
        }

        $this->modules[$module->key] = $module;
    }

    public function find(string $key): ?PanelModule
    {
        return $this->modules[$key] ?? null;
    }

    /** @return list<PanelModule> */
    public function all(): array
    {
        return array_values($this->modules);
    }

    /** @return list<PanelModule> */
    public function commercial(): array
    {
        return array_values(array_filter(
            $this->modules,
            static fn (PanelModule $module): bool => $module->commercial,
        ));
    }
}
