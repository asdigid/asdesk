<option value="">Choose an HTTPS-ready website</option>
@foreach($accounts as $account)
    @if($account->status === 'active' && $account->ssl_status === 'issued')
        <option value="{{ $account->primary_domain }}" data-owner="{{ $account->id }}" @selected(old('parent_domain') === $account->primary_domain)>{{ $account->primary_domain }}</option>
    @endif
@endforeach
@foreach($aliasTargets as $target)
    <option value="{{ $target->name }}" data-owner="{{ $target->hosting_account_id }}" @selected(old('parent_domain') === $target->name)>{{ $target->name }}</option>
@endforeach
