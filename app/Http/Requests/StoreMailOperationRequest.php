<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StoreMailOperationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && Gate::allows('accessAdmin', User::class);
    }

    protected function prepareForValidation(): void
    {
        $destinations = $this->input('forward_destinations');
        if ($this->input('action') === 'mailbox_auto_forward' && is_string($destinations)) {
            $this->merge(['forward_destinations' => preg_split('/\s*[,\r\n]+\s*/', strtolower(trim($destinations)), 21, PREG_SPLIT_NO_EMPTY)]);
        }
    }

    public function rules(): array
    {
        $destinationRules = ['email:rfc', 'max:254', 'regex:/\A[a-z0-9](?:[a-z0-9._+\-]{0,62}[a-z0-9])?@(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/', 'not_regex:/\.\./'];

        return [
            'action' => ['required', Rule::in(['check', 'managed_mail_setup', 'rdns_check', 'configuration_update', 'sender_ip_update', 'mailbox_explore', 'webmail_install', 'domain_create', 'domain_route', 'domain_delete', 'dkim_prepare', 'dns_check', 'mailbox_create', 'mailbox_password', 'mailbox_quota', 'mailbox_suspend', 'mailbox_resume', 'mailbox_delete', 'mailbox_delegate_update', 'mailbox_delegate_revoke', 'alias_create', 'alias_update', 'alias_delete', 'spam_update', 'sending_limit_default', 'mailbox_sending_limit', 'mailbox_sending_limit_bulk', 'mailbox_autoresponder', 'mailbox_auto_forward', 'queue_retry', 'queue_hold', 'queue_release', 'queue_delete'])],
            'configuration_revision' => ['required_if:action,configuration_update,sender_ip_update', 'nullable', 'regex:/\A[a-f0-9]{64}\z/'],
            'message_size_mb' => ['required_if:action,configuration_update', 'nullable', 'integer', 'min:1', 'max:100'],
            'imap_connection_limit' => ['required_if:action,configuration_update', 'nullable', 'integer', 'min:1', 'max:1000'],
            'forward_recipient_limit' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'smtp_ipv4' => ['nullable', 'ipv4'],
            'smtp_ipv6' => ['nullable', 'ipv6'],
            'search_folder' => ['required_if:action,mailbox_explore', 'nullable', Rule::in(['INBOX', 'Sent'])],
            'search_sender' => ['nullable', 'string', 'max:120', 'not_regex:/[\x00-\x1f\x7f]/'],
            'search_recipient' => ['nullable', 'string', 'max:120', 'not_regex:/[\x00-\x1f\x7f]/'],
            'search_subject' => ['nullable', 'string', 'max:120', 'not_regex:/[\x00-\x1f\x7f]/'],
            'search_days' => ['required_if:action,mailbox_explore', 'nullable', 'integer', 'min:1', 'max:30'],
            'webmail_provider' => ['required_if:action,webmail_install', 'nullable', Rule::in(['sogo', 'lite'])],
            'webmail_hostname' => ['required_if:action,webmail_install', 'nullable', 'string', 'max:253', 'regex:/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/'],
            'certificate_email' => ['required_if:action,webmail_install,managed_mail_setup', 'nullable', 'email:rfc', 'max:254', 'regex:/\A[A-Za-z0-9._+%\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,63}\z/'],
            'hosting_account_id' => ['nullable', 'integer', 'min:1'],
            'resource_id' => ['nullable', 'integer', 'min:1'],
            'delegate_id' => ['required_if:action,mailbox_delegate_update,mailbox_delegate_revoke', 'nullable', 'integer', 'min:1'],
            'delegation_revision' => ['required_if:action,mailbox_delegate_update,mailbox_delegate_revoke', 'nullable', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'folders' => ['nullable', 'array', 'max:4'],
            'folders.*' => ['string', 'distinct', Rule::in(['INBOX', 'Sent', 'Drafts', 'Templates'])],
            'access' => ['required_if:action,mailbox_delegate_update', 'nullable', Rule::in(['read', 'write'])],
            'send_as' => ['nullable', 'boolean'],
            'domain' => ['nullable', 'string', 'max:253', 'regex:/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/'],
            'local_part' => ['nullable', 'string', 'max:64', 'regex:/\A[a-z0-9](?:[a-z0-9._+\-]{0,62}[a-z0-9])?\z/', 'not_regex:/\.\./'],
            'routing' => ['nullable', Rule::in(['local', 'external'])],
            'destination' => ['nullable', ...$destinationRules],
            'forward_destinations' => ['sometimes', 'array', 'list', 'max:20'],
            'forward_destinations.*' => ['required', 'distinct:ignore_case', ...$destinationRules],
            'forward_enabled' => ['required_if:action,mailbox_auto_forward', 'boolean'],
            'forward_keep_copy' => ['sometimes', 'boolean'],
            'vacation_enabled' => ['required_if:action,mailbox_autoresponder', 'boolean'],
            'vacation_subject' => ['required_if:vacation_enabled,1', 'nullable', 'string', 'max:180', 'not_regex:/[\x00-\x1f\x7f]/'],
            'vacation_message' => ['required_if:vacation_enabled,1', 'nullable', 'string', 'max:4000'],
            'vacation_start' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'vacation_end' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'resource_ids' => ['required_if:action,mailbox_sending_limit_bulk', 'array', 'list', 'min:1', 'max:20'],
            'resource_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'limit_mode' => ['required_if:action,mailbox_sending_limit,mailbox_sending_limit_bulk', 'nullable', Rule::in(['inherit', 'custom', 'unlimited'])],
            'recipient_limit' => ['required_if:action,sending_limit_default', 'required_if:limit_mode,custom', 'nullable', 'integer', 'min:0', 'max:100000'],
            'quota_mb' => ['nullable', 'integer', 'min:1', 'max:1048576'],
            'password' => [Rule::requiredIf(fn () => in_array($this->input('action'), ['mailbox_create', 'mailbox_password'], true)), 'nullable', 'string', 'min:12', 'max:128', 'confirmed', 'not_regex:/[\x00-\x1f\x7f]/'],
            'reject_score' => ['nullable', 'integer', 'min:5', 'max:50'],
            'header_score' => ['nullable', 'integer', 'min:1', 'max:40'],
            'allowlist' => ['nullable', 'string', 'max:12000'],
            'blocklist' => ['nullable', 'string', 'max:12000'],
            'confirmation' => ['nullable', 'string', 'max:16'],
        ];
    }
}
