<?php

namespace App\Support;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Illuminate\Support\Facades\Route;

final class DocumentationGuides
{
    public static function defaults(string $audience): array
    {
        $guides = [];
        foreach (config('documentation-guides.'.$audience, []) as [$title, $summary, $label, $route, $parameters, $steps]) {
            $key = hash('sha256', serialize([$audience, $route, $parameters]));
            $guides[$key] = compact('title', 'summary', 'label', 'route', 'parameters') + [
                'key' => $key,
                'body' => '<ol>'.implode('', array_map(fn ($step) => '<li>'.e($step).'</li>', $steps)).'</ol>',
            ];
        }

        return $guides;
    }

    public static function destinations(string $audience): array
    {
        $destinations = [];
        foreach (self::defaults($audience) as $guide) {
            self::addDestination($destinations, $audience, 'Guide shortcuts', $guide);
        }

        if ($audience === 'admin') {
            $navigation = config('admin-navigation', []);
            foreach ($navigation as $section) {
                $parent = $navigation[$section['sidebar_parent'] ?? ''] ?? $section;
                $category = $parent['sidebar_label'] ?? $parent['label'];
                foreach ([$section, ...($section['items'] ?? [])] as $index => $item) {
                    if (!empty($section['planned']) || !empty($item['planned'])) {
                        continue;
                    }
                    $child = $section['label'] === $category ? '' : $section['label'];
                    $tabGroup = $item['tab_group'] ?? '';
                    $branch = $index > 0 ? trim($child.' / '.$tabGroup, ' /') : $child;
                    self::addDestination($destinations, $audience, $category, $item, $branch, $index > 0);
                }
            }
        } else {
            foreach (config('documentation-client-links', []) as $category => $links) {
                foreach ($links as $link) {
                    [$label, $route, $parameters] = $link;
                    $branch = $link[3] ?? '';
                    self::addDestination($destinations, $audience, $category, compact('label', 'route', 'parameters'), $branch, $branch !== '');
                }
            }
        }

        $emailGroups = config('email-navigation.groups', []);
        if ($audience === 'client') {
            $emailGroups = array_intersect_key($emailGroups, array_flip(['accounts', 'protection', 'activity']));
        }
        $route = $audience.'.email.index';
        foreach ($emailGroups as $group => $definition) {
            foreach ($definition['tabs'] as $tab => $label) {
                $parameters = $audience === 'client' ? ['group' => $group, 'tab' => $tab] : ['tab' => $tab];
                self::addDestination($destinations, $audience, 'Email', compact('label', 'route', 'parameters'), $definition['label'], true);
            }
        }

        return $destinations;
    }

    private static function addDestination(array &$destinations, string $audience, string $category, array $item, string $branch = '', bool $isTab = false): void
    {
        $name = $item['route'] ?? '';
        $route = Route::getRoutes()->getByName($name);
        if (!$route || !in_array('GET', $route->methods(), true) || (!str_starts_with($route->uri(), $audience.'/') && $route->uri() !== $audience)) {
            return;
        }

        $parameters = $item['parameters'] ?? [];
        preg_match_all('/\{([^}?]+)\}/', $route->uri(), $required);
        if (array_diff($required[1], array_keys($parameters))) {
            return;
        }

        $key = hash('sha256', serialize([$audience, $name, $parameters]));
        $destinations[$key] ??= [
            'key' => $key,
            'category' => $category,
            'branch' => $branch,
            'is_tab' => $isTab,
            'label' => $item['label'],
            'route' => $name,
            'parameters' => $parameters,
        ];
        if ($destinations[$key]['category'] === 'Guide shortcuts' && $category !== 'Guide shortcuts') {
            $destinations[$key]['category'] = $category;
            $destinations[$key]['branch'] = $branch;
            $destinations[$key]['is_tab'] = $isTab;
        }
    }

    public static function download(string $audience, string $id): Response
    {
        abort_unless(preg_match('/\A[1-9][0-9]{0,17}\z/', $id), 404);
        $file = DB::table('documentation_guide_files')->where('audience', $audience)->where('id', $id)->first();
        abort_unless($file, 404);

        return response(base64_decode($file->content), 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => HeaderUtils::makeDisposition('attachment', $file->name, 'guide-attachment'),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public static function forAudience(string $audience): array
    {
        $defaults = self::defaults($audience);
        $destinations = self::destinations($audience);
        $overrides = DB::table('documentation_guide_edits')->whereIn('guide_key', array_keys($defaults))->get()->keyBy('guide_key');
        foreach ($overrides as $key => $edit) {
            if ($edit->audience !== null && $edit->audience !== $audience) {
                unset($defaults[$key]);
            }
        }
        $custom = DB::table('documentation_guide_edits')->where('audience', $audience)->orderBy('title')->get();
        foreach ($custom as $guide) {
            $defaults[$guide->guide_key] = ['key' => $guide->guide_key];
            $overrides->put($guide->guide_key, $guide);
        }
        $files = DB::table('documentation_guide_files')->where('audience', $audience)
            ->whereIn('guide_key', array_keys($defaults))->orderBy('id')->get(['id', 'guide_key', 'name'])->groupBy('guide_key');
        foreach ($defaults as $key => &$guide) {
            $guide['files'] = $files->get($key, collect());
            $edit = $overrides->get($key);
            $destination = $destinations[$edit ? $edit->destination : $key] ?? null;
            $guide['destination'] = $destination['key'] ?? '';
            $guide['href'] = $destination ? route($destination['route'], $destination['parameters'], false) : null;
            $guide['label'] = $destination['label'] ?? '';
            if ($edit) {
                $guide['title'] = $edit->title;
                $guide['summary'] = $edit->summary;
                $guide['body'] = $edit->body;
            }
        }
        unset($guide);

        return $defaults;
    }
}
