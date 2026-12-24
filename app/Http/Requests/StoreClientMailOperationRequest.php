<?php

namespace App\Http\Requests;

use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

class StoreClientMailOperationRequest extends StoreMailOperationRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && ! $this->user()->is_admin && $this->user()->canAccessWorkspace('client');
    }

    public function rules(): array
    {
        return [
            'action' => ['required', Rule::in(['domain_create', 'domain_route', 'domain_delete', 'dkim_prepare', 'dns_check', 'mailbox_create', 'mailbox_password', 'mailbox_quota', 'mailbox_suspend', 'mailbox_resume', 'mailbox_delete', 'mailbox_delegate_update', 'mailbox_delegate_revoke', 'alias_create', 'alias_update', 'alias_delete', 'mailbox_auto_forward', 'mailbox_autoresponder', 'mailbox_explore', 'mailbox_sending_limit'])],
            'configuration_revision' => ['required_if:action,configuration_update,sender_ip_update', 'nullable', 'regex:/\A[a-f0-9]{64}\z/'],
            'message_size_mb' => ['required_if:action,configuration_update', 'nullable', 'integer', 'min:1', 'max:100'],
            'imap_connection_limit' => ['required_if:action,configuration_update', 'nullable', 'integer', 'min:1', 'max:1000'],
            'smtp_ipv4' => ['nullable', 'ipv4'],
            'smtp_ipv6' => ['nullable', 'ipv6'],
            'search_folder' => ['required_if:action,mailbox_explore', 'nullable', Rule::in(['INBOX', 'Sent'])],
            'search_sender' => ['nullable', 'string', 'max:120', 'not_regex:/[\x00-\x1f\x7f]/'],
            'search_recipient' => ['nullable', 'string', 'max:120', 'not_regex:/[\x00-\x1f\x7f]/'],
            'search_subject' => ['nullable', 'string', 'max:120', 'not_regex:/[\x00-\x1f\x7f]/'],
            'search_days' => ['required_if:action,mailbox_explore', 'nullable', 'integer', 'min:1', 'max:30'],
            'webmail_provider' => ['required_if:action,webmail_install', 'nullable', Rule::in(['sogo', 'lite'])],
            'webmail_hostname' => ['required_if:action,webmail_install', 'nullable', 'string', 'max:253', 'regex:/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/'],
            'certificate_email' => ['required_if:action,webmail_install', 'nullable', 'email:rfc', 'max:254', 'regex:/\A[A-Za-z0-9._+%\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,63}\z/'],
            'hosting_account_id' => ['required', 'integer', 'min:1'],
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
            'destination' => ['nullable', 'email:rfc', 'max:254', 'regex:/\A[a-z0-9](?:[a-z0-9._+\-]{0,62}[a-z0-9])?@(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/', 'not_regex:/\.\./'],
            ...Arr::only(parent::rules(), ['forward_destinations', 'forward_destinations.*', 'forward_enabled', 'forward_keep_copy']),
            'vacation_enabled' => ['required_if:action,mailbox_autoresponder', 'boolean'],
            'vacation_subject' => ['required_if:vacation_enabled,1', 'nullable', 'string', 'max:180', 'not_regex:/[\x00-\x1f\x7f]/'],
            'vacation_message' => ['required_if:vacation_enabled,1', 'nullable', 'string', 'max:4000'],
            'vacation_start' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'vacation_end' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'resource_ids' => ['required_if:action,mailbox_sending_limit_bulk', 'array', 'list', 'min:1', 'max:20'],
            'resource_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'limit_mode' => ['exclude_unless:action,mailbox_sending_limit', 'required_if:action,mailbox_sending_limit', 'nullable', Rule::in(['inherit', 'custom'])],
            'recipient_limit' => ['exclude_unless:action,mailbox_sending_limit', 'exclude_unless:limit_mode,custom', 'required_if:limit_mode,custom', 'integer', 'min:1', 'max:100000'],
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
