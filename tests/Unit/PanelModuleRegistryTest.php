<?php

namespace Tests\Unit;

use App\PanelModule;
use App\PanelModuleRegistry;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class PanelModuleRegistryTest extends TestCase
{
    public function test_it_lists_registered_modules_and_paid_modules(): void
    {
        $registry = new PanelModuleRegistry;
        $core = new PanelModule('core', 'ASDesk Core', false, ['dns.manage']);
        $commercial = new PanelModule('reports', 'Reports', true, ['reports.manage']);
        $registry->register($core);
        $registry->register($commercial);

        self::assertSame([$core, $commercial], $registry->all());
        self::assertSame([$commercial], $registry->commercial());
        self::assertSame($commercial, $registry->find('reports'));
        self::assertNull($registry->find('missing'));
    }

    public function test_it_rejects_duplicate_module_keys(): void
    {
        $registry = new PanelModuleRegistry;
        $registry->register(new PanelModule('reports', 'Reports', true));

        $this->expectException(InvalidArgumentException::class);
        $registry->register(new PanelModule('reports', 'Duplicate Reports', true));
    }

    public function test_it_rejects_invalid_module_keys(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PanelModule('Reports', 'Reports', true, ['reports.manage']);
    }

    public function test_it_rejects_invalid_feature_keys(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PanelModule('reports', 'Reports', true, ['Reports']);
    }
}
