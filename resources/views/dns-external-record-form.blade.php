<form method="post" action="{{ route('admin.dns.zones.external.publish', absolute: false) }}" class="mt-4 flex flex-wrap items-end gap-3 text-sm">
    @csrf
    <input type="hidden" name="operation" value="{{ $record ? 'update' : 'create' }}">
    @if($record)<input type="hidden" name="record_id" value="{{ $record['id'] }}">@endif
    <label>Type<select name="type" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2">
        @foreach($record ? [$record['type']] : $types as $type)<option>{{ $type }}</option>@endforeach
    </select></label>
    <label>Full record name<input name="name" required maxlength="253" value="{{ $record['name'] ?? '' }}" placeholder="{{ $zone }}" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2"></label>
    <label>Content<input name="content" required maxlength="4096" value="{{ $record['content'] ?? '' }}" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2"></label>
    <label>TTL (1 for automatic)<input name="ttl" type="number" required min="1" max="86400" value="{{ $record['ttl'] ?? 300 }}" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2"></label>
    <label>MX priority<input name="priority" type="number" min="0" max="65535" value="{{ $record['priority'] ?? '' }}" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2"></label>
    <label>Type PUBLISH<input name="confirmation" required pattern="PUBLISH" autocomplete="off" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2"></label>
    <button type="submit" class="rounded-lg border border-blue-200 px-3 py-2 font-semibold text-blue-700">{{ $record ? 'Update Record' : 'Publish Record' }}</button>
</form>
