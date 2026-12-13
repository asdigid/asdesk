<?php

namespace App\Providers;

use App\Console\WorkerWake;
use App\Models\AccountOperation;
use App\Models\DnsOperation;
use App\Models\DomainOperation;
use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\MailOperation;
use App\Models\SqlOperation;
use Illuminate\Auth\Events\Login;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(Login::class, static function ($event): void {
            if ($event->user->is_admin || ! $event->user->canAccessWorkspace('client')) {
                return;
            }
            try {
                DB::table('client_login_events')->insert([
                    'user_id' => $event->user->id,
                    'ip_address' => request()->ip(),
                    'user_agent' => mb_substr((string) request()->userAgent(), 0, 512),
                    'created_at' => now(),
                ]);
            } catch (\Throwable $exception) {
                report($exception);
            }
        });
        foreach ([HostingAccount::class => 'accounts', HostingDomain::class => 'domains', AccountOperation::class => 'accounts', DomainOperation::class => 'domains', DnsOperation::class => 'dns', SqlOperation::class => 'sql', MailOperation::class => 'mail'] as $model => $queue) {
            $model::saved(static function (Model $operation) use ($queue): void {
                if (($operation->wasRecentlyCreated || $operation->wasChanged('status')) && in_array($operation->status, ['pending', 'queued'], true)) {
                    WorkerWake::afterCommit($queue);
                }
            });
        }
    }
}
