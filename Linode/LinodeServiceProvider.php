<?php

namespace Modules\Servers\Linode;

use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\View;

class LinodeServiceProvider extends ServiceProvider
{
    /** Per-minute limit for the core live-usage route (PNLCS registers it unthrottled). */
    private const USAGE_ROUTE_THROTTLE = 'throttle:30,1';

    /** Field names under which this module creates the checkout root-password question. */
    private const ROOT_PASSWORD_FIELDS = ['Root password', 'linode_root_password'];

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/database/migrations');
        $this->loadRoutesFrom(__DIR__.'/routes.php');

        // The core custom-fields partial evaluates old("custom_fields.{id}")
        // while the configure page's content section is captured - before the
        // layout's ClientAreaHeadOutput hook runs, so stripping the session
        // there is too late for the response being built. A creator runs
        // before the partial's Blade does, so a validation redirect never
        // bakes the root password into the rendered input value.
        View::creator('client.partials.custom-fields', function ($view): void {
            $this->stripRootPasswordOldInput($view);
        });

        // The core client.services.usage route calls this module's snapshot()
        // three times per request and has no throttle of its own. Add ours
        // once the routes are loaded; also listen for RouteMatched so a cached
        // route collection gets the same limit.
        $this->ensureUsageRouteIsThrottled();
        $this->app->booted(fn () => $this->ensureUsageRouteIsThrottled());

        // Listen only for this route being matched, not for every route in the
        // application: the listener adds the limit before gatherMiddleware()
        // computes (and caches) the route's middleware. The forced middleware
        // cache reset also covers a route whose gatherMiddleware() already ran.
        if ($this->app->bound('events')) {
            $this->app['events']->listen(RouteMatched::class, function (RouteMatched $event): void {
                $route = $event->route;
                if (! $route instanceof \Illuminate\Routing\Route || $route->getName() !== 'client.services.usage') {
                    return;
                }
                $this->ensureUsageRouteIsThrottled($route);
                $route->computedMiddleware = null;
            });
        }
    }

    /**
     * Drop this module's root-password answers from the flash of a failed
     * checkout before the partial reads them. Only the module's own fields
     * are touched, and only when a failed-validation flash exists.
     */
    private function stripRootPasswordOldInput($view): void
    {
        $fields = $view->getData()['fields'] ?? null;
        if (! is_iterable($fields) || ! app()->bound('session') || ! session()->has('_old_input')) {
            return;
        }

        $old = session()->get('_old_input');
        if (! is_array($old) || ! is_array($old['custom_fields'] ?? null)) {
            return;
        }

        foreach ($fields as $field) {
            if (in_array($field->field_name ?? '', self::ROOT_PASSWORD_FIELDS, true)) {
                unset($old['custom_fields'][$field->id], $old['custom_fields'][(string) $field->id]);
            }
        }

        session()->put('_old_input', $old);
    }

    private function ensureUsageRouteIsThrottled(?object $route = null): void
    {
        if (! $this->app->bound('router')) {
            return;
        }

        try {
            $routes = $this->app['router']->getRoutes();
            $route ??= $routes->getByName('client.services.usage');
            if (! is_object($route)) {
                // Before the router refreshes its name lookup, find the route by
                // its own name so the boot-time pass still applies the limit.
                foreach ($routes->getRoutes() as $candidate) {
                    if (is_object($candidate) && method_exists($candidate, 'getName')
                        && $candidate->getName() === 'client.services.usage') {
                        $route = $candidate;
                        break;
                    }
                }
            }
        } catch (\Throwable) {
            return;
        }
        if (! is_object($route) || (method_exists($route, 'getName') && $route->getName() !== 'client.services.usage')) {
            return;
        }

        foreach ((array) $route->middleware() as $middleware) {
            if (is_string($middleware) && (str_starts_with($middleware, 'throttle:') || str_contains($middleware, 'ThrottleRequests'))) {
                return;
            }
        }

        $route->middleware(self::USAGE_ROUTE_THROTTLE);
    }
}
