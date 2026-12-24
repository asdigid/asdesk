<div data-dnf-table class="space-y-2">
    <div data-dnf-filters hidden class="flex flex-wrap items-center justify-between gap-2">
        <label>Entries
            <select data-dnf-page-size class="rounded border border-slate-300 px-2 py-1">
                <option>10</option><option selected>25</option><option>50</option>
            </select>
        </label>
        <label>Search
            <input data-dnf-search type="search" placeholder="Package name or version" class="rounded border border-slate-300 px-2 py-1">
        </label>
    </div>
    <div class="overflow-auto rounded border border-slate-200">
        <table class="w-full text-left">
            <thead class="bg-slate-100"><tr>
                @foreach (['Package', 'Architecture', $installedTable ? 'Version' : 'Available version', $installedTable ? 'Release' : 'Repository', 'Action'] as $column)
                    <th scope="col" class="p-2">{{ $column }}</th>
                @endforeach
            </tr></thead>
            <tbody>
                @foreach ($packages as $package)
                    <tr data-dnf-package-row class="border-t border-slate-200">
                        <th scope="row" class="p-2 font-medium">{{ $package['name'] }}</th>
                        <td class="p-2">{{ $package['arch'] }}</td>
                        <td class="p-2">{{ $package['version'] }}</td>
                        <td class="p-2">{{ $installedTable ? $package['release'] : $package['repository'] }}</td>
                        <td class="p-2"><button type="button" hidden data-dnf-package="{{ $package['name'] }}.{{ $package['arch'] }}" class="text-blue-700">Package tools</button></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <div data-dnf-pagination hidden class="flex flex-wrap items-center justify-between gap-2">
        <span data-dnf-count role="status"></span>
        <div class="flex gap-2">
            <button type="button" data-dnf-prev class="{{ $button }}">Previous</button>
            <button type="button" data-dnf-next class="{{ $button }}">Next</button>
        </div>
    </div>
</div>
