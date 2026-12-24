<?php

namespace App\Http\Controllers;

use App\AccountAnnouncements;
use App\Models\HostingAccount;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AccountToolsController extends Controller
{
    public function permissions(Request $request): View|JsonResponse
    {
        $input = $request->validate([
            'account' => ['nullable', 'integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:120'],
        ]);
        $eligible = HostingAccount::query()->whereIn('status', ['active', 'ssl_pending', 'suspended'])->orderBy('username');

        if ($request->expectsJson()) {
            $query = trim($input['q'] ?? '');
            if ($query !== '') {
                $pattern = '%'.strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                $eligible->where(function ($accounts) use ($pattern): void {
                    $accounts->whereRaw("username LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("primary_domain LIKE ? ESCAPE '!'", [$pattern]);
                });
            }

            return response()->json($eligible->get(['id', 'username', 'primary_domain']))
                ->header('Cache-Control', 'no-store, private');
        }

        $accounts = $eligible->get(['id', 'username', 'primary_domain', 'document_root']);

        return view('account-fix-permissions', [
            'accounts' => $accounts,
            'selected' => isset($input['account']) ? $accounts->firstWhere('id', (int) $input['account']) : null,
        ]);
    }

    public function announcements(Request $request): View
    {
        $recent = DB::table('account_announcements')->orderByDesc('id')->limit(10)->get();
        $counts = DB::table('account_announcement_recipients')->whereIn('account_announcement_id', $recent->pluck('id'))
            ->selectRaw('account_announcement_id, status, COUNT(*) as total')->groupBy('account_announcement_id', 'status')
            ->get()->groupBy('account_announcement_id');

        $preview = $request->session()->get('account_announcement_preview');

        return view('account-announcements', [
            'recent' => $recent,
            'counts' => $counts,
            'mailer' => AccountAnnouncements::mailer(),
            'audiences' => AccountAnnouncements::audiences(),
            'preview' => $preview,
            'formattedPreview' => ($preview['format'] ?? 'plain') !== 'plain'
                ? AccountAnnouncements::formattedMessage($preview['message'], $preview['format']) : null,
            'editorTags' => AccountAnnouncements::EDITOR_TAGS,
            'discardedTags' => AccountAnnouncements::DISCARDED_TAGS,
        ]);
    }

    public function previewAnnouncement(Request $request): RedirectResponse
    {
        $request->session()->forget('account_announcement_preview');
        $data = $request->validate([
            'audience' => ['sometimes', 'required', 'in:'.implode(',', array_keys(AccountAnnouncements::audiences()))],
            'format' => ['sometimes', 'required', 'in:plain,rich,visual'],
            'subject' => ['required', 'string', 'max:180', 'not_regex:/[\x00-\x1F\x7F]/'],
            'message' => ['required', 'string', 'max:10000'],
            'attachments' => ['sometimes', 'array', 'max:3'],
            'attachments.*' => ['required', 'file', 'max:2048', 'mimetypes:application/pdf,image/png,image/jpeg,text/plain'],
        ]);
        $data['audience'] ??= 'users';
        $data['format'] ??= 'plain';
        if ($data['format'] === 'visual') {
            $data['message'] = AccountAnnouncements::formattedMessage($data['message'], 'visual');
            $text = AccountAnnouncements::plainMessage($data['message']);
            if (! preg_match('/[^\s\x{00A0}\x{200B}]/u', $text)) {
                throw ValidationException::withMessages(['message' => 'Enter a message.']);
            }
        }
        $recipients = AccountAnnouncements::recipients($data['audience']);
        if (! $recipients) {
            throw ValidationException::withMessages(['audience' => 'There are no eligible contact addresses for this audience.']);
        }
        $token = bin2hex(random_bytes(24));
        $expires = now()->addMinutes(15);
        $files = $data['attachments'] ?? [];
        unset($data['attachments']);
        $attachments = DB::transaction(function () use ($files, $request, $token, $expires): array {
            $names = [];
            foreach ($files as $file) {
                $mime = $file->getMimeType();
                $extension = match ($mime) {
                    'application/pdf' => 'pdf',
                    'image/png' => 'png',
                    'image/jpeg' => 'jpg',
                    'text/plain' => 'txt',
                };
                $stem = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
                $stem = trim(preg_replace('/[\x00-\x1F\x7F]/', '', $stem));
                $name = (mb_substr($stem, 0, 170) ?: 'attachment').'.'.$extension;
                DB::table('account_announcement_attachments')->insert([
                    'actor_id' => $request->user()->id, 'preview_token' => $token, 'expires_at' => $expires,
                    'name' => $name, 'mime' => $mime, 'content' => base64_encode($file->get()),
                ]);
                $names[] = $name;
            }

            return $names;
        });
        $request->session()->put('account_announcement_preview', $data + [
            'token' => $token,
            'attachments' => $attachments,
            'count' => count($recipients),
            'hash' => hash('sha256', implode("\n", $recipients)),
            'expires' => $expires->timestamp,
        ]);

        return to_route('admin.account-tools.announcements');
    }

    public function queueAnnouncement(Request $request): RedirectResponse
    {
        $input = $request->validate(['token' => ['required', 'string', 'size:48'], 'confirm' => ['accepted']]);
        $preview = $request->session()->get('account_announcement_preview');
        if (! $preview || ! hash_equals($preview['token'], $input['token']) || $preview['expires'] < now()->timestamp) {
            throw ValidationException::withMessages(['confirm' => 'Preview the announcement again.']);
        }
        if (! AccountAnnouncements::mailer()) {
            throw ValidationException::withMessages(['confirm' => 'Configure an SMTP or sendmail transport and valid sender before queuing email.']);
        }
        $recipients = AccountAnnouncements::recipients($preview['audience'] ?? 'users');
        if (! hash_equals($preview['hash'], hash('sha256', implode("\n", $recipients)))) {
            throw ValidationException::withMessages(['confirm' => 'The contact list changed. Preview the announcement again.']);
        }

        DB::transaction(function () use ($request, $preview, $recipients): void {
            DB::table('users')->where('id', $request->user()->id)->lockForUpdate()->first();
            // The unique preview key makes confirmation safe to repeat after a lost response.
            $id = DB::table('account_announcements')->where('preview_token', $preview['token'])->value('id');
            if ($id !== null) {
                return;
            }
            $id = DB::table('account_announcements')->insertGetId([
                'actor_id' => $request->user()->id, 'preview_token' => $preview['token'],
                'subject' => $preview['subject'], 'message' => $preview['message'], 'created_at' => now(),
                'format' => $preview['format'] ?? 'plain',
            ]);
            if (! empty($preview['attachments'])) {
                $updated = DB::table('account_announcement_attachments')
                    ->where('actor_id', $request->user()->id)->where('preview_token', $preview['token'])
                    ->whereNull('account_announcement_id')->where('expires_at', '>=', now())
                    ->update(['account_announcement_id' => $id, 'preview_token' => null, 'expires_at' => null]);
                if ($updated !== count($preview['attachments'])) {
                    throw ValidationException::withMessages(['confirm' => 'Attachments expired. Select the files and preview the announcement again.']);
                }
            }
            foreach (array_chunk($recipients, 250) as $chunk) {
                DB::table('account_announcement_recipients')->insert(array_map(fn ($email) => [
                    'account_announcement_id' => $id, 'email' => $email, 'status' => 'queued', 'updated_at' => now(),
                ], $chunk));
            }
        }, 3);
        $request->session()->forget('account_announcement_preview');

        return to_route('admin.account-tools.announcements')->with('status', count($recipients).' announcement emails queued.');
    }
}
