@extends('admin-layout')
@section('title', 'Apply Reseller Package')
@section('content')
<div class="space-y-4 text-sm">
    <a href="{{ route('admin.resellers.packages.index') }}" class="text-blue-700 underline">Back to Package</a>
    <h1 class="text-2xl font-semibold">Apply {{ $package->name }}</h1>
    @if ($errors->any())<p role="alert" class="text-red-800">{{ $errors->first() }}</p>@endif
    @if ($review === null)
        <form method="post" action="{{ route('admin.resellers.packages.assignment.preview', $package) }}" class="space-y-3 rounded-xl border bg-white p-5">
            @csrf
            <p class="text-sm">Choose up to 20 resellers to review. Applying a package replaces their three allowance values.</p>
            @forelse ($resellers as $reseller)
                <label class="block"><input type="checkbox" name="ids[]" value="{{ $reseller->id }}"> {{ $reseller->name }}</label>
            @empty
                <p>No available resellers.</p>
            @endforelse
            @if ($resellers->isNotEmpty())<button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Preview limits</button>@endif
        </form>
    @else
        <section class="space-y-3 rounded-xl border bg-white p-5">
            @php($limits = $package->limits())
            @php($blocked = $limits['account_limit'] && $review->contains(fn ($entry) => $entry['used'] > $limits['account_limit']))
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-50 text-xs text-slate-600"><tr><th>Reseller</th><th>Assigned or queued</th>@foreach (\App\Models\ResellerPackage::LIMITS as [$label])<th>{{ $label }}</th>@endforeach</tr></thead>
                <tbody>
                    @foreach ($review as $entry)
                        <tr><td class="py-2">{{ $entry['reseller']->name }}</td><td>{{ $entry['used'] }}</td>
                            @foreach ($limits as $field => $limit)<td>{{ $entry['reseller']->$field ?: 'Unlimited' }} → {{ $limit ?: 'Unlimited' }}</td>@endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @if ($blocked)
                <p role="alert" class="text-red-800">The account limit is below current usage for at least one reseller.</p>
            @else
                <form method="post" action="{{ route('admin.resellers.packages.assignment.apply', $package) }}" class="space-y-2">
                    @csrf<input type="hidden" name="token" value="{{ $token }}">
                    <label class="block"><input type="checkbox" name="confirm" value="1" required> Apply these limits to the selected resellers</label>
                    <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Apply package</button>
                </form>
            @endif
            <a href="{{ route('admin.resellers.packages.assignment', $package) }}" class="text-blue-700 underline">Change selection</a>
        </section>
    @endif
</div>
@endsection
