<?php

namespace App\Providers;

use App\Models\Order;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\Product;
use App\Models\IsoCatalogModule;
use App\Services\IsoCatalog\ValidationEngine;
use App\Observers\BookingObserver;
use App\Observers\OrderObserver;
use App\Observers\ProductObserver;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\ServiceProvider;

use App\Models\BookingCategory;
use Illuminate\Support\Facades\View;


class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        $this->app->singleton(ValidationEngine::class, function () {
            return new ValidationEngine(function (string $fieldKey, ?string $moduleKey, mixed $value, ?int $recordId, array $scope): bool {
                if (!preg_match('/^[A-Za-z0-9_.-]+$/D', $fieldKey)) return true;

                $query = DB::table('iso_records');
                if (in_array('module', $scope, true)) {
                    $moduleId = $moduleKey !== null
                        ? IsoCatalogModule::where('technical_key', $moduleKey)->value('id')
                        : null;
                    if ($moduleId === null) return false;
                    $query->where('module_id', $moduleId);
                }
                if (in_array('organisation', $scope, true) && Schema::hasColumn('iso_records', 'organisation_id')) {
                    $user = Auth::user();
                    $organisationId = $user?->organisation_id ?? $user?->organization_id ?? null;
                    if ($organisationId !== null) $query->where('organisation_id', $organisationId);
                }
                if ($recordId !== null) $query->where('id', '<>', $recordId);

                $jsonPath = '$."' . $fieldKey . '"';
                return $query->whereRaw('JSON_UNQUOTE(JSON_EXTRACT(record_data, ?)) = ?', [$jsonPath, (string) $value])->exists();
            });
        });
        $this->app->singleton(\App\Services\IsoCatalog\CatalogCache::class);
        $this->app->bind(\App\Repositories\FlinkISO\Contracts\LookupRepositoryInterface::class, \App\Repositories\FlinkISO\LookupRepository::class);
        $this->app->bind(\App\Repositories\FlinkISO\Contracts\RecordValueRepositoryInterface::class, \App\Repositories\FlinkISO\RecordValueRepository::class);
        $this->app->bind(\App\Repositories\FlinkISO\Contracts\FieldRepositoryInterface::class, \App\Repositories\FlinkISO\FieldRepository::class);
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        // Safeguard: block destructive DB rebuild commands against production. Updated 2026-09-18: checks the resolved database connection instead of the app environment label, after discovering phpunit.xml can set APP_ENV=testing while DB_CONNECTION/DB_DATABASE still resolve to the real production database.
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Console\Events\CommandStarting::class, function ($event) {
            $destructive = ['migrate:fresh', 'migrate:refresh', 'db:wipe', 'migrate:reset'];
            if (!in_array($event->command, $destructive, true)) {
                return;
            }
            if (env('ALLOW_DESTRUCTIVE_DB') === 'true') {
                return;
            }
            $connectionName = config('database.default');
            $driver = config("database.connections.{$connectionName}.driver");
            $dbName = config("database.connections.{$connectionName}.database");
            if ($driver !== 'sqlite' && $dbName === 'LmS-YrR-biZ1') {
                $event->output->writeln("<error>Blocked: '{$event->command}' would run against the production database ({$dbName}).</error>");
                exit(1);
            }
        });

        // ✅ Middleware alias register karo
        $this->app['router']->aliasMiddleware('erp.key', \App\Http\Middleware\VerifyErpApiKey::class);

        // ✅ ERP routes — 'api' middleware group ko bypass karte hue directly register
        Route::group(['prefix' => '_ERP/api/v1', 'middleware' => ['erp.key:import_export']], function () {
            Route::get('/clients', [\App\Http\Controllers\Api\Erp\ClientsController::class, 'index']);
            Route::post('/clients', [\App\Http\Controllers\Api\Erp\ClientsController::class, 'store']);
        });

        Validator::extend('check_price', function ($attribute, $value, $parameters, $validator) {
            return preg_match('/^\d*\.?\d*$/', $value);
        });


        Paginator::defaultView('pagination::default');

        View::composer('partials._search_bar', function ($view) {
            // Agar already controller ne pass kiya hai to override na karo
            if (!$view->offsetExists('bookingCategories')) {
                $view->with('bookingCategories',
                    BookingCategory::query()
                        ->whereNull('parent_id')
                        ->where('status', true)
                        ->orderBy('order')
                        ->with(['children' => fn($q) => $q->where('status', true)->orderBy('order')])
                        ->get()
                );
            }
        });
    }
}
