<section class="max-w-3xl space-y-4 rounded-lg border border-slate-200 bg-white p-5">
    <h2 class="text-lg font-semibold">ASDesk</h2>
    <dl class="space-y-3">
        <div>
            <dt class="font-medium">Panel release</dt>
            <dd>{{ config('asdig-release.version') ?: 'Release version has not been configured.' }}</dd>
        </div>
        @if ($showRuntime)
            <div>
                <dt class="font-medium">PHP runtime</dt>
                <dd>{{ PHP_VERSION }}</dd>
            </div>
            <div>
                <dt class="font-medium">Laravel framework</dt>
                <dd>{{ app()->version() }}</dd>
            </div>
        @endif
    </dl>
    <a class="underline" href="{{ $showRuntime ? route('admin.documentation.index') : route('client.settings.index', ['view' => 'documentation']) }}">Open Documentation</a>
</section>
