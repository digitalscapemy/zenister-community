<?php

namespace App\Providers;

use App\Connectors\Runtime\ConnectorRegistry;
use App\Entitlements\Entitlements;
use App\Enums\TeamPermission;
use App\Models\Team;
use App\Models\User;
use App\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Scoped: plan and usage answers are cached per request or job.
        $this->app->scoped(Entitlements::class);

        // Scoped: it holds the scoped ConnectorApps and Entitlements.
        $this->app->scoped(ConnectorRegistry::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureWorkspaceGate();
        $this->configureWorkspaceScope();
        $this->configureSsr();
        $this->configureRootUrl();
    }

    /**
     * In production every generated URL (canonical links, the MCP address,
     * reset-password links) starts with APP_URL, never with the request's
     * Host header, so a forged Host cannot end up in a page or a cache.
     * Health checks on 127.0.0.1 keep working: no host is rejected.
     *
     * Not while Wayfinder writes the route files: the Docker build runs
     * `wayfinder:generate` with no APP_URL, and a forced root made every
     * route in the JavaScript `http://localhost/...`, so no link worked.
     */
    protected function configureRootUrl(): void
    {
        $root = rtrim((string) config('app.url'), '/');

        if (! $this->app->isProduction() || $root === '') {
            return;
        }

        if ($this->app->runningConsoleCommand('wayfinder:generate')) {
            return;
        }

        URL::forceRootUrl($root);

        if (str_starts_with($root, 'https://')) {
            URL::forceScheme('https');
        }
    }

    /**
     * Server rendering is for the public site only: its pages must carry
     * their text and links in the first response for crawlers that do not
     * run JavaScript. The product screens stay rendered in the browser.
     */
    protected function configureSsr(): void
    {
        // The closure replaces config('inertia.ssr.enabled'), so it checks that first.
        Inertia::disableSsr(fn (): bool => ! config('inertia.ssr.enabled') || ! str_starts_with(
            (string) request()->route()?->getControllerClass(),
            'Zenister\\Cloud\\Http\\Controllers\\',
        ));
    }

    /**
     * Queued jobs are never confined to the workspace of the request that
     * happened to dispatch them (App\Tenancy\CurrentWorkspace): they run
     * the same way on the sync queue as in a worker.
     */
    protected function configureWorkspaceScope(): void
    {
        Event::listen(JobProcessing::class, fn () => CurrentWorkspace::enterJob());
        Event::listen([JobProcessed::class, JobExceptionOccurred::class], fn () => CurrentWorkspace::leaveJob());
    }

    /**
     * Register the `workspace` gate: "may this user do X in this workspace?".
     *
     * Gate::authorize('workspace', TeamPermission::PublishPosts);          // current workspace
     * Gate::authorize('workspace', [TeamPermission::PublishPosts, $team]); // a given workspace
     */
    protected function configureWorkspaceGate(): void
    {
        Gate::define('workspace', function (User $user, TeamPermission $permission, ?Team $team = null): bool {
            $team ??= $user->currentTeam;

            return $team !== null && $user->hasTeamPermission($team, $permission);
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
