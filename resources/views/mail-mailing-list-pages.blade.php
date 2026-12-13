@php($page = (int) request()->query($pageKey, 1))
@if($page > 1 || $more)
    <nav aria-label="Mailing list pagination" class="mt-3 flex gap-4 text-sm text-blue-700">
        @if($page > 1)
            <a data-mail-link href="{{ request()->fullUrlWithQuery([$pageKey => $page - 1]) }}">Previous</a>
        @endif
        @if($more)
            <a data-mail-link href="{{ request()->fullUrlWithQuery([$pageKey => $page + 1]) }}">Next</a>
        @endif
    </nav>
@endif
