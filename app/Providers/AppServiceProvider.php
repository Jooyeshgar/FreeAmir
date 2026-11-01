<?php

namespace App\Providers;

use App\Faker\PersianProductProvider;
use App\Faker\PersianServiceProvider;
use App\Health\AiProviderCheck;
use App\Health\SmtpCheck;
use App\Services\ActivityLogService;
use Faker\Generator;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Spatie\Health\Checks\Checks\DatabaseCheck;
use Spatie\Health\Checks\Checks\DebugModeCheck;
use Spatie\Health\Checks\Checks\EnvironmentCheck;
use Spatie\Health\Checks\Checks\UsedDiskSpaceCheck;
use Spatie\Health\Facades\Health;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(ActivityLogService::class);

        // Register the veto before Spatie's permission callback, including for legacy grants.
        $this->callAfterResolving(GateContract::class, function (GateContract $gate): void {
            $gate->before(fn ($user, $ability) => $ability === 'access-super-admin-panel' ? false : null);
        });

        $this->app->afterResolving(Generator::class, function (Generator $faker) {
            $registered = [];
            foreach ($faker->getProviders() as $provider) {
                $registered[get_class($provider)] = true;
            }

            if (! isset($registered[PersianProductProvider::class])) {
                $faker->addProvider(new PersianProductProvider($faker));
            }

            if (! isset($registered[PersianServiceProvider::class])) {
                $faker->addProvider(new PersianServiceProvider($faker));
            }
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Paginator::defaultView('vendor.pagination.daisyui');
        Paginator::defaultSimpleView('vendor.pagination.daisyui-simple');

        App::setLocale(config('app.locale', 'fa'));

        Gate::before(function ($user, $ability) {
            if ($user->hasRole('Super-Admin')) {
                return true;
            }
        });

        $this->registerHealthChecks();

        foreach (['created', 'updated', 'deleted'] as $modelEvent) {
            Event::listen("eloquent.{$modelEvent}: *", function (string $eventName, array $payload) use ($modelEvent): void {
                if (isset($payload[0]) && $payload[0] instanceof Model) {
                    app(ActivityLogService::class)->recordModelEvent($modelEvent, $payload[0]);
                }
            });
        }
    }

    public function registerHealthChecks(): void
    {
        $expectedEnvironment = strtolower(trim((string) config('health.expected_environment')));

        Health::checks([
            DatabaseCheck::new(),
            UsedDiskSpaceCheck::new()->warnWhenUsedSpaceIsAbovePercentage(70)->failWhenUsedSpaceIsAbovePercentage(90),
            // Only enforced where HEALTH_EXPECTED_ENVIRONMENT is set (production), so local/dev stay green.
            EnvironmentCheck::new()->expectEnvironment($expectedEnvironment)->if($expectedEnvironment !== ''),
            DebugModeCheck::new()->if($expectedEnvironment === 'production'),
            SmtpCheck::new(),
            ...(config('health.ai_provider_probe_enabled') ? [AiProviderCheck::new()] : []),
        ]);
    }
}
