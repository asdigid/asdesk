@extends('admin-layout')
@section('title', 'Package')
@section('content')
<div class="mb-6 flex flex-wrap items-start justify-between gap-4">
    <div>
    <h1 class="text-2xl font-semibold">Package</h1>
    <p class="mt-2 text-sm text-slate-600">Save reusable reseller limits. Changes apply the next time a package is selected or applied.</p>
    </div>
    <a data-reseller-modal href="{{ route('admin.resellers.packages.index', ['create' => 1]) }}" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Add reseller package</a>
</div>
@if (session('status'))<p role="status" class="mb-4 text-sm text-green-800">{{ session('status') }}</p>@endif
@if ($errors->any())<p role="alert" class="mb-4 text-sm text-red-800">{{ $errors->first() }}</p>@endif
@if ($editing || request()->boolean('create') || $errors->any())
<form data-reseller-modal-content method="POST" action="{{ $editing ? route('admin.resellers.packages.update', $editing) : route('admin.resellers.packages.store') }}" class="mb-6 space-y-4 rounded-xl border border-slate-200 bg-white p-5">
    @csrf
    @if ($editing) @method('PATCH') @endif
    <h2 class="font-semibold">{{ $editing ? 'Edit reseller package' : 'Add reseller package' }}</h2>
    <p class="text-sm text-slate-600">Use 0 for unlimited. The account limit is enforced. Disk and bandwidth allowances are saved for reference.</p>
    <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
        <label class="text-sm">Package name
            <input name="name" required maxlength="120" value="{{ old('name', $editing?->name) }}" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
        </label>
        @foreach (\App\Models\ResellerPackage::LIMITS as $field => [$label, $maximum])
            <label class="text-sm">{{ $label }}
                <input name="{{ $field }}" type="number" min="0" max="{{ $maximum }}" required value="{{ old($field, $editing?->settings[$field] ?? 0) }}" class="mt-2 block w-full rounded-lg border border-slate-300 px-3 py-2">
            </label>
        @endforeach
    </div>
    <div class="flex items-center gap-4">
        <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">{{ $editing ? 'Save package' : 'Create package' }}</button>
        @if ($editing)<a href="{{ route('admin.resellers.packages.index') }}" class="text-sm text-blue-700 underline">Cancel edit</a>@endif
    </div>
</form>
@endif
<form data-reseller-package-filter method="GET" action="{{ route('admin.resellers.packages.index', absolute: false) }}" class="mb-4 flex flex-wrap items-end gap-3">
    <label class="text-sm">Search packages
        <input type="search" name="q" value="{{ $q }}" maxlength="120" placeholder="Package name" class="mt-2 block rounded-lg border border-slate-300 px-3 py-2">
    </label>
    <input type="hidden" name="sort" value="{{ $sort }}">
    <input type="hidden" name="direction" value="{{ $direction }}">
    <noscript><button class="rounded-lg border border-slate-300 px-4 py-2 text-sm">Filter</button></noscript>
</form>
<section data-reseller-package-list class="rounded-xl border border-slate-200 bg-white p-5">
    <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
            <thead class="bg-slate-50"><tr>
                @foreach ($columns as $field => $label)
                    @php($sorted = $sort === $field)
                    <th scope="col" class="p-3" @if($sorted) aria-sort="{{ $direction === 'asc' ? 'ascending' : 'descending' }}" @endif>
                        <a href="{{ route('admin.resellers.packages.index', ['q' => $q, 'edit' => $editing?->id, 'sort' => $field, 'direction' => $sorted && $direction === 'asc' ? 'desc' : 'asc']) }}" class="text-blue-700 hover:underline">{{ $label }}@if($sorted)<span aria-hidden="true"> {{ $direction === 'asc' ? '↑' : '↓' }}</span>@endif</a>
                    </th>
                @endforeach
                <th scope="col" class="p-3">Actions</th>
            </tr></thead>
            <tbody class="divide-y divide-slate-100">
                @forelse ($packages as $package)
                    <tr data-reseller-modal-row class="cursor-pointer hover:bg-slate-50"><td class="p-3 font-medium"><a data-reseller-modal href="{{ route('admin.resellers.packages.index', ['edit' => $package->id]) }}" class="text-blue-700 hover:underline">{{ $package->name }}</a></td>
                        @foreach (\App\Models\ResellerPackage::LIMITS as $field => $_)
                            <td class="p-3">{{ empty($package->settings[$field]) ? 'Unlimited' : number_format($package->settings[$field]) }}</td>
                        @endforeach
                        <td class="p-3"><a data-reseller-modal href="{{ route('admin.resellers.packages.index', ['edit' => $package->id]) }}" class="text-blue-700 underline">Edit</a>
                            <a href="{{ route('admin.resellers.packages.assignment', $package) }}" class="ml-3 text-blue-700 underline">Apply package</a></td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="p-3 text-slate-600">No reseller packages yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $packages->links() }}</div>
</section>
@endsection
