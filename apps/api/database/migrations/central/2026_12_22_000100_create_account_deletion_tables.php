<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| CENTRAL — leaving the platform (docs/12 §15, HW-E30-F03-T03).
|
| A citizen asks to delete their account once. Carrying it out touches every
| municipality that holds one of their reports, and those are separate
| databases that can each be unreachable at the moment the request arrives.
| So the request is recorded, answered immediately, and completed in the
| background — and the record of what is still outstanding has to survive a
| crash, because a deletion that silently stops half way leaves a reporter's
| identity attached to reports in the municipalities it never reached.
|
| account_deletion_tenants is the outbox in the direction the existing one
| does not run. outbox_events carries a municipality's changes OUT to central;
| this carries one central instruction IN to every municipality, with a row
| per (account, municipality) and completed_at as the ledger. The
| municipality-side work is written to be idempotent, so a row applied twice
| after a crash costs nothing and a row never applied blocks the hard delete.
|
| users.deletion_requested_at is what starts the seven-day clock. It carries a
| CHECK against status: an account in deleted_pending with no timestamp would
| never come due, which is an account stuck between existing and not, and the
| kind of fault nobody notices because it looks like nothing happening.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestampTz('deletion_requested_at')->nullable()->after('status');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE users
                ADD CONSTRAINT users_deleted_pending_has_a_clock
                    CHECK (status <> 'deleted_pending' OR deletion_requested_at IS NOT NULL)
            SQL);

        Schema::create('account_deletion_tenants', function (Blueprint $table): void {
            /*
             * No FK to users: the whole point of these rows is to finish the
             * work after the account row is gone. A cascade would delete the
             * ledger at the exact moment it becomes the only evidence that
             * anything was left undone.
             */
            $table->uuid('user_id')->comment('central ref: users.id, deliberately unconstrained');

            // A municipality that is removed from the platform takes its own
            // copy of the data with it, so there is nothing left to purge.
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();

            $table->timestampTz('completed_at')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestampsTz();

            $table->primary(['user_id', 'tenant_id']);

            // The drain's only query: what is still outstanding, oldest first.
            $table->index(['completed_at', 'created_at']);
        });

        $this->grantRuntimeRoles();
    }

    public function down(): void
    {
        Schema::dropIfExists('account_deletion_tenants');

        DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_deleted_pending_has_a_clock');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('deletion_requested_at');
        });
    }

    /** As the other central migrations: granting again is free and idempotent. */
    private function grantRuntimeRoles(): void
    {
        foreach (['tenancy.roles.app' => 'ALL', 'tenancy.roles.backup' => 'SELECT'] as $key => $privilege) {
            $role = trim((string) config($key, ''));

            if ($role === '') {
                continue;
            }

            if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $role) !== 1) {
                throw new InvalidArgumentException("config({$key}) is not a valid PostgreSQL role name: {$role}");
            }

            $grant = $privilege === 'ALL' ? 'SELECT, INSERT, UPDATE, DELETE' : 'SELECT';

            DB::unprepared(<<<SQL
                DO \$\$
                BEGIN
                    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = '{$role}') THEN
                        EXECUTE format('GRANT {$grant} ON TABLE account_deletion_tenants TO %I', '{$role}');
                    END IF;
                END
                \$\$;
                SQL);
        }
    }
};
