<?php

namespace App\Http\Controllers;

use App\Models\DomainOperation;
use App\Models\HostingDomain;
use App\Models\Reseller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DomainActionProgressController extends Controller
{
    public function show(DomainOperation $domainOperation): JsonResponse
    {
        return $this->operationProgress($domainOperation);
    }

    public function resellerShow(Request $request, DomainOperation $domainOperation): JsonResponse
    {
        $reseller = Reseller::forLogin($request->user());
        abort_unless($domainOperation->requested_by === $request->user()->id, 404);
        $account = $reseller->accounts()->findOrFail(data_get($domainOperation->payload, 'before.hosting_account_id'));
        if ($domainOperation->hosting_domain_id !== null) {
            HostingDomain::query()->where('hosting_account_id', $account->id)->findOrFail($domainOperation->hosting_domain_id);
        }

        return $this->operationProgress($domainOperation, reseller: true);
    }

    private function operationProgress(DomainOperation $domainOperation, bool $reseller = false): JsonResponse
    {
        $action = $domainOperation->action;
        $alias = data_get($domainOperation->payload, 'before.kind') === 'alias';
        $steps = ['queued' => 'Queued', 'validating' => 'Validate ownership', 'backup' => 'Save configuration backup'];
        $steps = match ($action) {
            'delete' => $steps + ['website' => $alias ? 'Remove alias configuration' : 'Retire and verify HTTP 410', 'complete' => 'Complete'],
            'edit_root' => $steps + ['website' => 'Update document root', 'verification' => 'Verify PHP identity', 'complete' => 'Complete'],
            'ssl' => $steps + ['ssl' => 'Check DNS and SSL', 'complete' => 'Complete'],
            default => $steps + ['complete' => 'Complete'],
        };
        $status = $domainOperation->status;
        $completed = $status === 'succeeded';
        $failed = $status === 'failed';
        $busy = in_array($status, ['queued', 'running'], true);
        $attention = false;
        $missingDomain = false;
        if (! $completed && ! $failed && ! $busy) {
            $failed = true;
        }
        $stage = $domainOperation->stage;
        if ($completed && $action === 'ssl') {
            $domain = $domainOperation->hosting_domain_id ? HostingDomain::query()->find($domainOperation->hosting_domain_id) : null;
            $missingDomain = $domain === null;
            if (! $domain || $domain->ssl_status !== 'issued') {
                $attention = true;
                $completed = false;
                $status = 'ssl_pending';
                $stage = 'ssl';
            }
        }
        $index = $completed ? count($steps) - 1 : (array_key_exists($stage, $steps) ? array_search($stage, array_keys($steps), true) : null);
        $rows = [];
        foreach ($steps as $key => $label) {
            $position = count($rows);
            $state = $completed || ($index !== null && $position < $index) ? 'done' : ($position === $index ? ($failed ? 'failed' : ($attention ? 'attention' : 'running')) : 'waiting');
            $rows[] = ['key' => $key, 'label' => $label, 'state' => $state, 'seconds' => null, 'started' => null];
        }
        $heading = $failed ? 'Domain operation stopped' : ($attention ? ($missingDomain ? 'SSL readiness needs review' : 'Website ready — SSL pending') : match ($action) {
            'delete' => $completed ? ($alias ? 'Domain alias removed' : 'Domain deleted successfully') : ($alias ? 'Removing domain alias' : 'Deleting your domain'),
            'edit_root' => $completed ? 'Document root updated successfully' : 'Updating document root',
            'ssl' => $completed ? 'SSL certificate verified' : 'Checking SSL certificate',
            default => $completed ? 'Domain operation completed' : 'Processing domain operation',
        });

        return response()->json([
            'kind' => 'domain-operation', 'id' => $domainOperation->id, 'name' => $domainOperation->domain_name,
            'status' => $completed ? 'completed' : $status, 'stage' => $stage, 'index' => $index, 'steps' => $rows,
            'busy' => $busy, 'completed' => $completed, 'attention' => $attention, 'failed' => $failed, 'heading' => $heading,
            'message' => $missingDomain ? 'The domain record is unavailable. SSL readiness cannot be verified.' : ($domainOperation->message ?? 'Waiting for the root worker.'),
            'created' => $domainOperation->created_at?->getTimestamp(),
            'finished' => $domainOperation->status === 'succeeded' ? $domainOperation->updated_at?->getTimestamp() : null,
            'server_now' => now()->getTimestamp(), 'detail_url' => $reseller ? route('reseller.workspace.show', 'domains', absolute: false) : route('admin.domain-operations.show', $domainOperation, absolute: false),
        ])->header('Cache-Control', 'no-store, private');
    }
}
