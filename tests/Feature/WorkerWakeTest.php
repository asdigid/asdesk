<?php

namespace Tests\Feature;

use App\Console\WorkerWake;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WorkerWakeTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/asdig-wake-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        config(['queue.asdig_wake_directory' => $this->directory]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') as $path) {
            unlink($path);
        }
        rmdir($this->directory);
        parent::tearDown();
    }

    public function test_wake_happens_after_commit_and_not_after_rollback(): void
    {
        $path = $this->directory.'/server-settings';
        file_put_contents($path, 'original');

        DB::beginTransaction();
        WorkerWake::afterCommit('server-settings');
        $this->assertSame('original', file_get_contents($path));
        DB::rollBack();
        $this->assertSame('original', file_get_contents($path));

        DB::beginTransaction();
        WorkerWake::afterCommit('server-settings');
        DB::commit();
        $this->assertNotSame('original', file_get_contents($path));
    }

    public function test_signals_are_changed_even_for_successive_notifications(): void
    {
        $path = $this->directory.'/dns';
        file_put_contents($path, 'original');

        $this->assertTrue(WorkerWake::notify('dns'));
        $first = file_get_contents($path);
        $this->assertTrue(WorkerWake::notify('dns'));
        $this->assertNotSame($first, file_get_contents($path));
    }

    public function test_unknown_missing_and_symlink_signals_are_not_written(): void
    {
        $this->assertFalse(WorkerWake::notify('../outside'));
        $this->assertFalse(WorkerWake::notify('sql'));
        file_put_contents($this->directory.'/target', 'untouched');
        symlink($this->directory.'/target', $this->directory.'/mail');
        $this->assertFalse(WorkerWake::notify('mail'));
        $this->assertSame('untouched', file_get_contents($this->directory.'/target'));
    }
}
