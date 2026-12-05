<?php

namespace App\Providers;

use App\Support\Audit\AuditLogger;
use App\Support\Auth\AuthEventLogger;
use App\Support\Auth\AuthService;
use App\Support\Auth\TwoFactorService;
use App\Support\Rbac\NavigationBuilder;
use App\Support\Rbac\PermissionResolver;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantResolver;
use App\Support\Tenancy\TenantSession;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One tenant context per request/worker. `scoped` rather than `singleton`
        // so a long-lived worker (queue, Octane) gets a fresh instance per unit of
        // work instead of inheriting the previous tenant — the difference between
        // a correct isolation story and a leak that only shows up in production.
        $this->app->scoped(TenantContext::class);

        // TenantSession owns the GUC writes and reads TenantContext, so it must
        // follow the same per-unit-of-work lifetime.
        $this->app->scoped(TenantSession::class);

        $this->app->singleton(PermissionResolver::class);
        $this->app->singleton(NavigationBuilder::class);

        // Scoped, not singleton: it now holds `TenantSession`, which must be fresh
        // per unit of work. A singleton would pin the first request's tenant
        // session for the life of a warm worker — the exact leak the scoped
        // bindings above exist to prevent.
        $this->app->scoped(AuditLogger::class);

        // These are stateless services; a singleton is correct and cheap.
        $this->app->singleton(AuthEventLogger::class);
        $this->app->singleton(AuthService::class);
        $this->app->singleton(TwoFactorService::class);

        $this->app->bind(TenantResolver::class, fn ($app) => new TenantResolver(
            $app->make(PermissionResolver::class),
            $app->make(TenantSession::class),
        ));
    }

    public function boot(): void
    {
        $this->registerConnectionResetHooks();
    }

    /**
     * Clears the tenant GUCs when a new database connection is resolved.
     *
     * The middleware clears them in a `finally`, but that covers only request
     * paths that go through it. A queued job, a console command, or a worker that
     * borrowed a pooled connection could otherwise inherit a tenant id. Resetting
     * on resolve means every connection starts with no tenant, which the RLS
     * policy treats as "see nothing".
     *
     * `ConnectionEstablished` fires when a connection object is created and the
     * driver connects, which is exactly the lifetime that matters: the same object
     * is reused for every query until it is disconnected.
     */
    private function registerConnectionResetHooks(): void
    {
        Event::listen(ConnectionEstablished::class, static function (ConnectionEstablished $event): void {
            $connection = $event->connection;

            // Only the default Postgres connection carries these settings; a
            // sqlite/array connection in a test would fail on the syntax.
            if ($connection->getDriverName() !== 'pgsql') {
                return;
            }

            $connection->select("SELECT set_config('elena.tenant_id', '', false)");
            $connection->select("SELECT set_config('elena.user_id', '', false)");
            $connection->select("SELECT set_config('elena.platform_bypass', '', false)");
        });
    }
}
