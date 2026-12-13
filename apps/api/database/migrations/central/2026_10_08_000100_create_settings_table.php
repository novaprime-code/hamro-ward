<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| CENTRAL — platform defaults for the settings a municipality may override
| (docs/12 §12.4, HW-E11-F01-T04).
|
| The same shape as the tenant `settings` table on purpose: one key, one JSON
| value, the reason it was changed and who changed it. A setting is read as a
| pair — the platform default here, the override there — and two tables that
| disagreed about how to store a value would make that pair hard to reason
| about for no gain.
|
| `reason` is NOT nullable here, unlike in the tenant table. Every row in this
| table is a deliberate change to how the whole platform behaves, made by an
| operator admin through PUT /api/v1/staff/settings/{key}, and the dialog that
| makes it requires a note (§12.4). The tenant table predates that rule and
| keeps its nullable column.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settings', function (Blueprint $table): void {
            $table->string('key', 120)->primary();
            $table->jsonb('value');
            $table->text('reason');
            $table->uuid('updated_by')->nullable()->comment('staff_users.id');
            $table->timestampTz('updated_at')->useCurrent();

            $table->foreign('updated_by')->references('id')->on('staff_users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settings');
    }
};
