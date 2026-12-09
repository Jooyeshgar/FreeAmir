<?php

namespace App\Http\Middleware;

use App\Models\Config;
use App\Models\Scopes\FiscalYearScope;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ConfigLoader
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $globals = Config::withoutGlobalScope(FiscalYearScope::class)->whereNull('fiscal_year_id')->get();

            foreach ($globals->merge(Config::all()) as $config) {
                if ($config->value !== null) {
                    $this->apply($config);
                }
            }
        } catch (\Exception $exception) {
            //
        }

        $locale = $request->session()->get('locale');

        if (in_array($locale, ['fa', 'en'], true)) {
            app()->setLocale($locale);
        }

        return $next($request);
    }

    private function apply(Config $config): void
    {
        if ($config->key === 'ai_api_token') {
            return;
        }

        config(['amir.'.$config->key => $config->value]);

        if ($config->key === 'app_activity_logger_enabled') {
            config(['activitylog.enabled' => str($config->value)->toBoolean()]);
        }

        if (str_starts_with($config->key, 'app_')) {
            $value = in_array($config->key, ['app_debug', 'app_registration', 'app_email_verification'], true) ? str($config->value)->toBoolean() : $config->value;
            config([str_replace('app_', 'app.', $config->key) => $value]);

            if ($config->key === 'app_locale') {
                app()->setLocale($config->value);
            }
        }

        if (! config('app.registration')) {
            config(['app.email_verification' => false]);
        }
    }
}
