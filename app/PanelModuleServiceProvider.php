<?php

namespace App;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

abstract class PanelModuleServiceProvider extends ServiceProvider
{
    abstract protected function module(): PanelModule;

    abstract protected function modulePath(): string;

    abstract protected function viewNamespace(): string;

    public function boot(): void
    {
        $module = $this->module();
        $path = $this->modulePath();

        $this->app->make(PanelModuleRegistry::class)->register($module);

        if (is_file($path.'/routes/web.php') && ! $this->app->routesAreCached()) {
            Route::middleware('web')->group($path.'/routes/web.php');
        }

        if (is_dir($path.'/public') && ! $this->app->routesAreCached()) {
            Route::get('/asdesk-module-assets/'.$module->key.'/{asset}', static function (string $asset) use ($path) {
                $assetPath = $path.'/public/'.$asset;
                abort_unless(is_file($assetPath) && basename($assetPath) === $asset, 404);

                return response()->file($assetPath);
            })->where('asset', '[A-Za-z0-9][A-Za-z0-9._-]*')->name('asdesk-'.$module->key.'.asset');
        }

        if (is_dir($path.'/resources/views')) {
            $this->loadViewsFrom($path.'/resources/views', $this->viewNamespace());
        }

        if (is_dir($path.'/database/migrations')) {
            $this->loadMigrationsFrom($path.'/database/migrations');
        }

        $navigationPath = $path.'/config/admin-navigation.php';
        if (is_file($navigationPath)) {
            config()->set('admin-navigation', array_replace(
                config('admin-navigation', []),
                require $navigationPath,
            ));
        }
    }
}
