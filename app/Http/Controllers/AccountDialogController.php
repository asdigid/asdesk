<?php

namespace App\Http\Controllers;

use App\Contracts\AccountDialogExtension;
use App\Models\AccountOperation;
use App\Models\HostingAccount;
use App\Models\HostingPackage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class AccountDialogController extends Controller
{
    public function show(HostingAccount $hostingAccount): Response
    {
        $extensions = app()->tagged(AccountDialogExtension::class);
        $relations = [];
        $summaryFields = [];
        $editFields = [];
        $extensionData = [];
        foreach ($extensions as $extension) {
            $relations = array_merge($relations, $extension->relations());
            $summaryFields = array_replace($summaryFields, $extension->summaryFields($hostingAccount));
            $editFields = array_merge($editFields, $extension->editFields());
            $extensionData = array_replace($extensionData, $extension->dialogData($hostingAccount));
        }

        return response()->view('account-dialog', array_replace([
            'account' => $relations === [] ? $hostingAccount : $hostingAccount->load(array_unique($relations)),
            'packages' => HostingPackage::query()->where('is_active', true)->orWhere('id', $hostingAccount->hosting_package_id)->orderBy('name')->get(),
            'summaryFields' => $summaryFields,
            'editFields' => $editFields,
            'busy' => AccountOperation::query()->where('hosting_account_id', $hostingAccount->id)->whereIn('status', ['queued', 'running'])->exists(),
        ], $extensionData))->header('Cache-Control', 'no-store, private');
    }

    public function operation(AccountOperation $accountOperation): JsonResponse
    {
        return response()->json([
            'id' => $accountOperation->id,
            'account_id' => $accountOperation->hosting_account_id,
            'status' => $accountOperation->status,
            'stage' => $accountOperation->stage,
            'message' => $accountOperation->message,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function setupProgress(AccountOperation $accountOperation): JsonResponse
    {
        return $this->operationProgress($accountOperation);
    }

    public function operationProgress(AccountOperation $accountOperation): JsonResponse
    {
        $steps = ['queued' => 'Queued', 'validating' => 'Validate account', 'backup' => 'Save recovery backup', 'php' => 'Apply PHP settings', 'website' => 'Update website', 'verification' => 'Verify changes', 'ssl' => 'Check SSL', 'retiring' => 'Retire account', 'cleanup' => 'Clean up resources', 'complete' => 'Complete'];
        if ($accountOperation->action !== 'delete') {
            unset($steps['retiring'], $steps['cleanup']);
        }
        if (in_array($accountOperation->action, ['backup', 'restore_review'], true)) {
            $steps = ['queued' => 'Queued', 'validating' => 'Validate account', 'backup' => 'Capture account data', 'verification' => 'Verify archive checksums', 'complete' => 'Complete'];
        }
        if ($accountOperation->action === 'restore_review') {
            $steps = ['queued' => 'Queued', 'validating' => 'Validate target account', 'verification' => 'Review backup integrity and paths', 'complete' => 'Review complete'];
        }
        if ($accountOperation->action === 'restore_files') {
            $steps = ['queued' => 'Queued', 'validating' => 'Validate account and restore request', 'verification' => 'Recheck source backup', 'suspending' => 'Suspend website writes', 'website' => 'Prepare restored website', 'backup' => 'Save current website and switch', 'reactivating' => 'Reactivate previously active account', 'complete' => 'Complete'];
        }
        if ($accountOperation->action === 'restore_database') {
            $steps = ['queued' => 'Queued', 'validating' => 'Validate account and request',
                'verification' => 'Verify backup', 'database' => 'Create new database',
                'importing' => 'Import tables and data', 'database_check' => 'Verify database', 'complete' => 'Complete'];
        }
        if ($accountOperation->action === 'restore_components') {
            $steps = ['queued' => 'Queued', 'validating' => 'Validate selected components',
                'verification' => 'Verify backup and destinations', 'resource_preflight' => 'Review ownership and credential conflicts', 'database' => 'Create destination database',
                'importing' => 'Import database', 'database_check' => 'Verify database',
                'sql_access' => 'Restore SQL users and grants', 'mail_resources' => 'Recover mail accounts and aliases',
                'mail_import' => 'Recover mailbox messages', 'suspending' => 'Pause website writes',
                'website' => 'Prepare restored website', 'backup' => 'Preserve previous website',
                'reactivating' => 'Verify website and previous account state', 'final_verification' => 'Verify restored resources', 'complete' => 'Complete'];
        }
        if ($accountOperation->action === 'restore_mailbox') {
            $steps = ['queued' => 'Queued', 'validating' => 'Validate destination mailbox',
                'verification' => 'Verify backup', 'mail_import' => 'Recover messages into a separate folder', 'complete' => 'Complete'];
        }
        $completed = $accountOperation->status === 'succeeded';
        $busy = in_array($accountOperation->status, ['queued', 'running'], true);
        $index = $completed ? count($steps) - 1 : (array_key_exists($accountOperation->stage, $steps) ? array_search($accountOperation->stage, array_keys($steps), true) : null);
        $rows = [];
        foreach ($steps as $key => $label) {
            $position = count($rows);
            $rows[] = ['key' => $key, 'label' => $label, 'state' => $completed || ($index !== null && $position < $index) ? 'done' : ($position === $index ? ($busy ? 'running' : 'failed') : 'waiting'), 'seconds' => null, 'started' => null];
        }

        $restoreReviewId = $accountOperation->action === 'restore_review' ? $accountOperation->id
            : ($accountOperation->action === 'restore_components' ? data_get($accountOperation->payload, 'changes.review_id') : null);
        $cancelled = $accountOperation->action === 'restore_files' && $accountOperation->status === 'failed' && str_starts_with((string) $accountOperation->message, 'Restore cancelled before file replacement.');
        $restoreReviewSummary = null;
        if ($accountOperation->action === 'restore_review' && $completed) {
            $report = data_get($accountOperation->payload, 'restore_review', []);
            $components = collect($report['components'] ?? []);
            $sourceBackup = AccountOperation::query()
                ->where('action', 'backup')
                ->where('hosting_account_id', $accountOperation->hosting_account_id)
                ->find($report['source_backup_id'] ?? null);
            $restoreReviewSummary = [
                'backup_id' => (int) ($report['source_backup_id'] ?? 0),
                'source_created_at' => $sourceBackup?->created_at?->format('Y-m-d H:i:s'),
                'target_username' => (string) ($report['target_username'] ?? ''),
                'target_domain' => (string) ($report['target_domain'] ?? ''),
                'target_document_root' => (string) ($report['target_document_root'] ?? ''),
                'component_count' => $components->count(),
                'database_count' => $components->filter(fn (array $component): bool => str_ends_with($component['name'] ?? '', '.sql'))->count(),
                'website_archive_count' => $components->where('name', 'home.tar.gz')->count(),
                'mailbox_archive_count' => $components->filter(fn (array $component): bool => str_starts_with($component['name'] ?? '', 'mail-') && str_ends_with($component['name'] ?? '', '.tar.gz'))->count(),
                'archive_bytes' => $components->sum(fn (array $component): int => (int) ($component['bytes'] ?? 0)),
                'checksums_verified' => $components->isNotEmpty() && $components->every(fn (array $component): bool => ($component['checksum'] ?? null) === 'verified'),
                'consistency' => (string) ($report['consistency'] ?? 'Unknown snapshot consistency'),
                'components' => $components->map(fn (array $component): array => [
                    'name' => (string) ($component['name'] ?? 'Unknown component'),
                    'bytes' => (int) ($component['bytes'] ?? 0),
                    'files' => $component['files'] ?? null,
                    'links' => $component['links'] ?? null,
                    'checksum' => (string) ($component['checksum'] ?? 'unknown'),
                ])->values()->all(),
            ];
        }

        return response()->json([
            'kind' => 'account-operation', 'action' => $accountOperation->action, 'id' => $accountOperation->id, 'name' => $accountOperation->account_username,
            'status' => $completed ? 'completed' : ($busy ? $accountOperation->status : 'failed'),
            'stage' => $accountOperation->stage, 'index' => $index, 'steps' => $rows,
            'busy' => $busy, 'completed' => $completed, 'attention' => false, 'failed' => ! $busy && ! $completed,
            'restore_cancelled' => $cancelled,
            'restore_review_id' => $restoreReviewId === null ? null : (int) $restoreReviewId,
            'restore_review_summary' => $restoreReviewSummary,
            'heading' => $cancelled ? 'Restore cancelled — account reactivated' : ($completed && $accountOperation->action === 'restore_review' ? 'Backup check complete — files not restored' : ($completed && $accountOperation->action === 'restore_files' ? 'Restoration complete' : $accountOperation->actionLabel().($completed ? ' — completed' : ($busy ? ' — in progress' : ' — stopped')))),
            'message' => $accountOperation->message ?? 'Waiting for the root worker.',
            'created' => $accountOperation->created_at?->getTimestamp(), 'finished' => $accountOperation->finished_at?->getTimestamp(),
            'server_now' => now()->getTimestamp(),
            'detail_url' => $restoreReviewId ? route('admin.backup-restore.index', ['review' => $restoreReviewId], absolute: false) : ($accountOperation->account !== null ? route('admin.hosting-accounts.show', $accountOperation->account, absolute: false) : route('admin.hosting-accounts.index', absolute: false)),
            'detail_label' => $restoreReviewId ? 'View Restore Review' : ($accountOperation->account !== null ? 'Back to Account Details' : 'Back to User Accounts'),
        ])->header('Cache-Control', 'no-store, private');
    }
}
