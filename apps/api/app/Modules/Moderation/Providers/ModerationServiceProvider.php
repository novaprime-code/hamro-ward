<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Providers;

use App\Modules\Moderation\Console\DetectReportVelocityCommand;
use Illuminate\Support\ServiceProvider;

/**
 * The moderation module's own provider.
 *
 * It exists for one reason: `hw:moderation:velocity` has to be registered
 * somewhere, and each module registers its own commands (see
 * AccountsServiceProvider). Everything else the queue needs is resolved from
 * the container as it stands.
 */
final class ModerationServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                DetectReportVelocityCommand::class,
            ]);
        }
    }
}
