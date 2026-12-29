<?php

namespace PhacoShare\Laravel;

use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class PhacoShareServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/phacoshare.php', 'phacoshare');
        $this->app->singleton(Api::class, fn ($app) => new Api($app[\Illuminate\Http\Client\Factory::class], $app['cache.store'], config('phacoshare.cle'), config('phacoshare.api'), (int) config('phacoshare.secours')));
        $this->app->singleton(PhacoShare::class);
    }

    public function boot(Router $router): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'phacoshare');
        $this->publishes([__DIR__.'/../config/phacoshare.php' => config_path('phacoshare.php')], 'phacoshare');

        $router->aliasMiddleware('phacoshare', Http\Ouvrir::class);
        $noyau = $this->app->make(Kernel::class);
        $noyau->appendMiddlewareToGroup('web', Http\RecevoirPasse::class);
        $noyau->addToMiddlewarePriorityAfter(StartSession::class, Http\RecevoirPasse::class);      // avant « auth », sinon le passe se perd sur la page de connexion

        Gate::before(fn (?Authenticatable $user, string $geste, array $arguments = []) => $this->app->make(PhacoShare::class)->porte($user, $geste, $arguments));
        $this->app['events']->listen(Login::class, fn () => $this->app->make(PhacoShare::class)->quitter());      // qui se connecte à son compte n'est plus un invité

        if (class_exists(\Livewire\Livewire::class) && $this->app->bound('livewire')) {
            \Livewire\Livewire::addPersistentMiddleware([Http\Ouvrir::class]);
        }

        if (! $this->app->routesAreCached()) {
            Route::middleware('web')->prefix(config('phacoshare.chemin'))->group(function () {
                Route::post('/', Http\Gardien::class)->name('phacoshare.gardien')->withoutMiddleware([
                    'Illuminate\Foundation\Http\Middleware\PreventRequestForgery', 'Illuminate\Foundation\Http\Middleware\VerifyCsrfToken',
                ]);
                Route::post('quitter', [Http\Quitter::class, '__invoke'])->name('phacoshare.quitter');
            });
        }
    }
}
