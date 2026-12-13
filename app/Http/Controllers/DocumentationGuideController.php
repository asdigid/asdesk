<?php

namespace App\Http\Controllers;

use App\AccountAnnouncements;
use App\Support\DocumentationGuides;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class DocumentationGuideController extends Controller
{
    public function index(Request $request)
    {
        $canEditGuides = $request->routeIs('admin.documentation.manage');
        $audience = $canEditGuides
            ? ($request->validate(['audience' => 'sometimes|in:admin,client'])['audience'] ?? 'admin')
            : 'admin';

        if ($request->filled('attachment')) {
            $attachment = $request->query('attachment');
            abort_unless(is_string($attachment), 404);

            return DocumentationGuides::download($audience, $attachment);
        }

        return view('admin-documentation', [
            'audience' => $audience,
            'canEditGuides' => $canEditGuides,
            'guides' => DocumentationGuides::forAudience($audience),
        ]);
    }

    public function update(Request $request, string $audience, ?string $guide = null)
    {
        $input = $request->validate([
            'section' => ['nullable', Rule::in(['admin', 'client'])],
            'attachments' => ['sometimes', 'array', 'max:3'],
            'attachments.*' => ['required', 'file', 'mimes:pdf,png,jpg,jpeg,txt', 'max:2048'],
            'title' => 'required|string|max:120',
            'summary' => 'required|string|max:350',
            'body' => 'required|string|max:30000',
        ]);
        $section = $input['section'] ?? $audience;
        $destination = $request->validate([
            'destination' => ['nullable', Rule::in(array_keys(DocumentationGuides::destinations($section)))],
        ])['destination'] ?? null;
        $body = AccountAnnouncements::formattedMessage($input['body'], 'visual');
        if (AccountAnnouncements::plainMessage($body) === '') {
            throw ValidationException::withMessages(['body' => 'Enter the guide instructions.']);
        }

        $values = [
            'title' => $input['title'],
            'summary' => $input['summary'],
            'body' => $body,
            'destination' => $destination,
            'audience' => $section,
        ];
        $key = $guide ?? bin2hex(random_bytes(32));
        $files = $input['attachments'] ?? [];
        DB::transaction(function () use ($guide, $key, $values, $audience, $section, $files): void {
            if ($guide !== null) {
                $current = DB::table('documentation_guide_edits')->where('guide_key', $key)->lockForUpdate()->first();
                $currentAudience = $current->audience ?? null;
                abort_unless($currentAudience === $audience
                    || ($currentAudience === null && isset(DocumentationGuides::defaults($audience)[$key])), 404);
            }

            DB::table('documentation_guide_edits')->upsert([$values + ['guide_key' => $key]],
                ['guide_key'], array_keys($values));
            if ($section !== $audience && $guide !== null) {
                DB::table('documentation_guide_files')->where('guide_key', $key)
                    ->where('audience', $audience)->update(['audience' => $section]);
            }

            // The guide write holds the row lock while we count and append attachments.
            $existing = DB::table('documentation_guide_files')->where('guide_key', $key)
                ->where('audience', $section)->lockForUpdate()->get(['id'])->count();
            if ($existing + count($files) > 3) {
                throw ValidationException::withMessages(['attachments' => 'A guide can have up to three attachments.']);
            }

            foreach ($files as $file) {
                $name = preg_replace('/[\x00-\x1f\x7f\/\\\\]/u', '_', $file->getClientOriginalName());
                DB::table('documentation_guide_files')->insert([
                    'guide_key' => $key,
                    'audience' => $section,
                    'name' => \Illuminate\Support\Str::limit($name ?: 'attachment', 180, ''),
                    'content' => base64_encode($file->get()),
                ]);
            }
        });

        return response()->json(['url' => route('admin.documentation.manage', ['audience' => $section], false)]);
    }
}
