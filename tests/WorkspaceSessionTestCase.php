<?php

namespace Tests;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

abstract class WorkspaceSessionTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'session.driver' => 'database',
            'session.connection' => 'sqlite',
            'queue.asdig_wake_directory' => sys_get_temp_dir().'/asdesk-test-queue-'.Str::random(24),
        ]);
        $this->withCredentials();
    }

    protected function actingInWorkspace(Authenticatable $user, string $guard = 'web'): static
    {
        $cookie = config('session.cookie').($guard === 'customer' ? '_customer' : '');
        $this->app['session']->forgetDrivers();
        $session = $this->app['session']->driver();
        $session->setId(Str::random(40));
        $session->replace([
            $this->app['auth']->guard($guard)->getName() => $user->getAuthIdentifier(),
        ]);
        $session->save();

        return $this->withCookie($cookie, $session->getId());
    }

    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null): TestResponse
    {
        $response = parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);

        // Use the session attached by the real middleware for Laravel's response assertions.
        if ($response->baseRequest->hasSession()) {
            $this->app->instance('session.store', $response->baseRequest->session());
        }

        foreach ([config('session.cookie'), config('session.cookie').'_customer'] as $name) {
            if ($cookie = $response->getCookie($name)) {
                $this->withCookie($name, $cookie->getValue());
            }
        }

        return $response;
    }
}
