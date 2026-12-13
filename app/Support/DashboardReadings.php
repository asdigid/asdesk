<?php

namespace App\Support;

use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\Exception\RuntimeException;

class DashboardReadings
{
    public function disk(array $inventory): ?array
    {
        $mounts = [];
        foreach (explode("\n", @file_get_contents('/proc/self/mountinfo') ?: '') as $line) {
            if (preg_match('/^\S+ \S+ \S+ \S+ (\S+) .* - (?:ext[234]|xfs|btrfs|zfs|overlay|tmpfs) /', $line, $match)) {
                $mounts[stripcslashes($match[1])] = true;
            }
        }
        $paths = array_column($inventory, 'mount_point') ?: ['/'];
        $paths = array_values(array_intersect($paths, array_keys($mounts)));
        if ($paths === []) {
            return null;
        }

        $output = $this->read(['/usr/bin/stat', '-f', '--format=%S %b %f %a', '--', ...$paths]);
        if ($output === null || count($lines = explode("\n", trim($output))) !== count($paths)) {
            return null;
        }

        $filesystems = [];
        foreach ($lines as $index => $line) {
            if (! preg_match('/^\d+ \d+ \d+ \d+$/', $line)) {
                return null;
            }
            [$blockSize, $blocks, $freeBlocks, $availableBlocks] = array_map('intval', explode(' ', $line));
            $used = max(0, ($blocks - $freeBlocks) * $blockSize);
            $available = $availableBlocks * $blockSize;
            $filesystems[] = [
                'mount_point' => $paths[$index],
                'used_bytes' => $used,
                'available_bytes' => $available,
                'used_percent' => $used + $available > 0 ? 100 * $used / ($used + $available) : null,
            ];
        }

        return ['filesystems' => $filesystems, 'checked_at' => now()->toIso8601String()];
    }

    public function serviceStates(array $services): ?array
    {
        $units = array_values(array_filter(array_column($services, 'id'), static fn (mixed $unit): bool => is_string($unit)
            && preg_match('/\A[\w@.-]+\.service\z/', $unit) === 1));
        if ($units === [] || count($units) > 100) {
            return null;
        }
        $output = $this->read(['/usr/bin/systemctl', '--no-pager', 'show', '--property=Id,Names,ActiveState,SubState,UnitFileState,MainPID,ActiveEnterTimestamp', '--', ...$units]);
        if ($output === null) {
            return null;
        }

        $states = [];
        foreach (preg_split('/\n\n+/', trim($output)) as $block) {
            $properties = [];
            foreach (explode("\n", $block) as $line) {
                if (str_contains($line, '=')) {
                    [$key, $value] = explode('=', $line, 2);
                    $properties[$key] = $value;
                }
            }
            if (! empty($properties['ActiveState'])) {
                $names = explode(' ', $properties['Names'] ?? $properties['Id'] ?? '');
                foreach (array_intersect($names, $units) as $unit) {
                    $states[$unit] = $properties;
                }
            }
        }

        return count($states) === count($units) ? $states : null;
    }

    private function read(array $arguments): ?string
    {
        try {
            $result = Process::timeout(2)->env(['LC_ALL' => 'C'])->run($arguments);

            return $result->successful() ? $result->output() : null;
        } catch (ProcessTimedOutException|RuntimeException) {
            return null;
        }
    }
}
