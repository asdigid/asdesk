<?php

namespace App\Console;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class WorkerWake
{
    private const QUEUES = ['accounts', 'domains', 'dns', 'sql', 'mail', 'server-settings'];

    public static function afterCommit(string $queue): void
    {
        DB::afterCommit(static function () use ($queue): void {
            self::notify($queue);
        });
    }

    public static function notify(string $queue): bool
    {
        if (! in_array($queue, self::QUEUES, true)) {
            return false;
        }
        $path = rtrim(config('queue.asdig_wake_directory', '/run/asdesk-queue'), '/').'/'.$queue;
        if (! is_file($path) || is_link($path) || ! is_writable($path)) {
            Log::warning('Worker wake signal unavailable; recovery polling will pick up queued work.', ['queue' => $queue]);

            return false;
        }
        $stream = @fopen($path, 'r+');
        if ($stream === false) {
            return false;
        }
        try {
            if (! flock($stream, LOCK_EX | LOCK_NB)) {
                return false;
            }
            $signal = bin2hex(random_bytes(8))."\n";
            if (! ftruncate($stream, 0) || fwrite($stream, $signal) !== strlen($signal)) {
                return false;
            }

            return fflush($stream);
        } catch (\Throwable) {
            Log::warning('Worker wake signal failed; the committed request remains queued.', ['queue' => $queue]);

            return false;
        } finally {
            flock($stream, LOCK_UN);
            fclose($stream);
        }
    }
}
