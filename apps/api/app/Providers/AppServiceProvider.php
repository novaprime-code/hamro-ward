<?php

declare(strict_types=1);

namespace App\Providers;

use App\Modules\Audit\Support\RequestId;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        /*
         * One per request, not one per injection: AssignRequestId sets the id
         * on it and RecordAuditEvent reads it back several layers down
         * (docs/06 §19.2). Bound as a singleton, that is the same object;
         * bound any other way it is two, and every audit event would record
         * null while the middleware looked like it was working.
         */
        $this->app->singleton(RequestId::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
