<?php

namespace App\Http\Controllers;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ServiceHealthMaintenanceController extends Controller
{
    public const CHECKS = [
        'http' => 'HTTP', 'https' => 'HTTPS', 'database' => 'MariaDB',
        'dns' => 'DNS', 'smtp' => 'SMTP', 'imap' => 'IMAP',
    ];

    private const FILE = '/var/lib/asdesk-health/maintenance/windows.json';

    public static function windows(): array
    {
        if (! is_file(self::FILE)) {
            return [];
        }

        $contents = file_get_contents(self::FILE, length: 65536);
        $windows = json_decode($contents === false ? '' : $contents, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($windows) || ! array_is_list($windows)) {
            throw new \RuntimeException('Invalid maintenance schedule.');
        }

        return $windows;
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'checks' => ['required', 'array', 'min:1', 'max:6'],
            'checks.*' => ['required', 'distinct', Rule::in(array_keys(self::CHECKS))],
            'starts_at' => ['required', 'date_format:Y-m-d\TH:i'],
            'ends_at' => ['required', 'date_format:Y-m-d\TH:i'],
            'reason' => ['required', 'string', 'max:160'],
        ]);

        $zone = new DateTimeZone('Asia/Jakarta');
        $starts = new DateTimeImmutable($data['starts_at'], $zone);
        $ends = new DateTimeImmutable($data['ends_at'], $zone);
        if ($ends <= $starts || $ends->getTimestamp() <= time()) {
            throw ValidationException::withMessages(['ends_at' => 'End time must be in the future and after start time.']);
        }

        $this->write(function (array $windows) use ($data, $starts, $ends): array {
            if (count($windows) >= 50) {
                throw ValidationException::withMessages(['checks' => 'End a window before scheduling another.']);
            }
            $windows[] = [
                'id' => bin2hex(random_bytes(16)),
                'checks' => array_values($data['checks']),
                'starts' => $starts->getTimestamp(),
                'ends' => $ends->getTimestamp(),
                'reason' => $data['reason'],
            ];

            return $windows;
        });

        return to_route('admin.dashboard')->with('service_health_status', 'Maintenance scheduled.');
    }

    public function destroy(string $window): RedirectResponse
    {
        $this->write(fn (array $windows): array => array_values(array_filter(
            $windows,
            fn (array $item): bool => $item['id'] !== $window,
        )));

        return to_route('admin.dashboard')->with('service_health_status', 'Maintenance ended.');
    }

    private function write(callable $change): void
    {
        $directory = dirname(self::FILE);
        $lock = fopen($directory.'/windows.lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException('Unable to open the maintenance schedule lock.');
        }
        try {
            if (! flock($lock, LOCK_EX)) {
                throw new \RuntimeException('Unable to lock the maintenance schedule.');
            }
            $windows = array_values(array_filter(self::windows(), fn (array $item): bool => $item['ends'] > time()));
            $updated = $change($windows);
            $temporary = tempnam($directory, '.windows-');
            if ($temporary === false) {
                throw new \RuntimeException('Unable to stage the maintenance schedule.');
            }
            try {
                $encoded = json_encode($updated, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                if (file_put_contents($temporary, $encoded) !== strlen($encoded) || ! rename($temporary, self::FILE)) {
                    throw new \RuntimeException('Unable to save the maintenance schedule.');
                }
            } finally {
                if (is_file($temporary)) {
                    unlink($temporary);
                }
            }
        } finally {
            fclose($lock);
        }
    }
}
