<?php

declare(strict_types=1);

namespace App\Modules\Staff\Http\Controllers;

use App\Modules\Staff\Models\StaffMembership;
use App\Modules\Staff\Models\StaffUser;
use App\Modules\Tenancy\Enums\TenantStatus;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * GET /api/v1/staff/me — who is signed in on the admin host, and where they
 * may act. Reached only past AuthenticateForHost, so only with confirmed
 * two-factor and inside the session limits.
 */
final class StaffMeController
{
    /**
     * Statuses a staff screen may be pointed at.
     *
     * The same set `ResolveStaffTenant` lets through: a municipality that is
     * still being provisioned or is in maintenance is workable, an archived or
     * suspended one is not. Listing one the middleware would refuse would put
     * a dead entry in the municipality switcher.
     *
     * @var list<TenantStatus>
     */
    private const WORKABLE = [
        TenantStatus::Provisioning,
        TenantStatus::Active,
        TenantStatus::Maintenance,
    ];

    public function __invoke(Request $request): JsonResponse
    {
        /** @var StaffUser $staff */
        $staff = $request->user();

        $memberships = $staff->memberships()->live()->with('tenant.adminUnit')->get();

        return response()->json(['data' => [
            'id' => $staff->id,
            'name' => $staff->name,
            'email' => $staff->email,
            'operator_admin' => $staff->isOperatorAdmin(),
            'memberships' => $memberships
                ->map(fn (StaffMembership $membership): array => [
                    'tenant_key' => $membership->tenant->tenant_key,
                    'role' => $membership->role->value,
                ])->values()->all(),
            'tenants' => $this->workableTenants($staff, $memberships),
        ]])->header('Cache-Control', 'private, no-store');
    }

    /**
     * The municipality switcher's contents (09 §6): every place this account
     * may act, by name, with the role it holds there.
     *
     * Separate from `memberships` rather than folded into it, because the two
     * answer different questions. `memberships` is the account's own record —
     * what has been granted to this person, which for an operator admin is
     * usually nothing. `tenants` is what the screens may address, which for an
     * operator admin is every municipality (D-032). A screen that read
     * `memberships` alone would show an operator admin an empty switcher and
     * no way to reach the queue they are entitled to work.
     *
     * `role` is null for an operator admin with no explicit membership: they
     * act by global role, and claiming a tenant role they do not hold would
     * misrepresent the grant the audit trail records.
     *
     * @param  Collection<int, StaffMembership>  $memberships
     * @return list<array<string, mixed>>
     */
    private function workableTenants(StaffUser $staff, Collection $memberships): array
    {
        $tenants = $staff->isOperatorAdmin()
            ? Tenant::query()->with('adminUnit')->whereIn('status', array_map(fn (TenantStatus $status): string => $status->value, self::WORKABLE))->get()
            : $memberships->map(fn (StaffMembership $membership): Tenant => $membership->tenant)
                ->filter(fn (Tenant $tenant): bool => in_array($tenant->status, self::WORKABLE, true));

        /** @var array<string, string> $roles */
        $roles = $memberships->mapWithKeys(
            fn (StaffMembership $membership): array => [$membership->tenant->tenant_key => $membership->role->value],
        )->all();

        return $tenants
            ->map(fn (Tenant $tenant): array => [
                'tenant_key' => $tenant->tenant_key,
                'role' => $roles[$tenant->tenant_key] ?? null,
                'status' => $tenant->status->value,
                'name' => [
                    'ne' => $tenant->adminUnit?->name_ne,
                    'en' => $tenant->adminUnit?->name_en,
                ],
            ])
            ->sortBy(fn (array $row): string => (string) ($row['name']['en'] ?? $row['tenant_key']))
            ->values()
            ->all();
    }
}
