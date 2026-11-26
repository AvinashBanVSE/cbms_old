<?php

declare(strict_types=1);

namespace App\Accounts;

use App\Approval\ApprovalPolicyChanges;
use App\Authorization\AuthorizationAudit;
use App\Authorization\AuthorizationBoundary;
use App\Authorization\AuthorizationVersion;
use Illuminate\Support\Facades\DB;

/** Explicit account designation for a live legal ownership link; never an authorization grant. */
final class BusinessOwnerAccounts
{
    public static function isOwner(string $business, string $user): bool
    {
        return DB::table('business_owner_accounts as binding')
            ->join('ownership_links as ownership', 'ownership.id', '=', 'binding.ownership_link_id')
            ->where('ownership.business_id', $business)->where('binding.user_id', $user)->exists();
    }

    /** Existing-account binding only; called by the interactive maintenance command. */
    public function bind(string $business, string $ownership, string $code, ?string $previousCode): void
    {
        abort_unless(app()->runningInConsole(), 403);
        DB::transaction(function () use ($business, $ownership, $code, $previousCode): void {
            app(ApprovalPolicyChanges::class)->lockCatalogue();
            $entity = DB::table('business_identities')->where('id', $business)->lockForUpdate()->first();
            abort_unless($entity !== null && in_array($entity->kind, ['Organization', 'Sub-Portal'], true) && $entity->operational_state !== 'Closed', 404);
            abort_unless(DB::table('ownership_links')->where(['id' => $ownership, 'business_id' => $business])->lockForUpdate()->first() !== null, 404);
            $user = DB::table('users')->where('code', $code)->value('id');
            abort_unless(is_string($user) && ! PortalOwnerAccount::binding()->where('owner_user_id', $user)->exists(), 404);
            abort_unless(AuthorizationBoundary::hasUnambiguousAccount($user), 422, 'Ambiguous account context.');
            if ($entity->kind === 'Organization') {
                $tenant = DB::table('customer_tenants')->where('organization_id', $business)->lockForUpdate()->first();
                abort_if($tenant === null, 404);
                $account = DB::table('customer_accounts')->where(['tenant_id' => $tenant->id, 'user_id' => $user])->lockForUpdate()->first();
                abort_unless(DB::table('customer_business_associations')->where(['user_id' => $user, 'business_id' => $business, 'active' => true])->exists(), 422);
            } else {
                $account = DB::table('provider_accounts')->where(['provider_id' => $business, 'user_id' => $user])->lockForUpdate()->first();
            }
            abort_unless($account !== null && in_array($account->state, AccountRecovery::RECOVERABLE_STATES, true), 422);
            $before = DB::table('business_owner_accounts')->where('ownership_link_id', $ownership)->lockForUpdate()->first();
            abort_unless($previousCode === null ? $before === null : ($before !== null && DB::table('users')->where(['id' => $before->user_id, 'code' => $previousCode])->exists()), 409);
            abort_if($before?->user_id === $user, 409, 'Select a different established account for replacement.');
            abort_if(DB::table('business_owner_accounts')->where('user_id', $user)->where('ownership_link_id', '!=', $ownership)->exists(), 409);
            DB::table('business_owner_accounts')->updateOrInsert(['ownership_link_id' => $ownership], ['user_id' => $user]);
            AuthorizationVersion::bump($business);
            app(AuthorizationAudit::class)->audit('account.owner_binding_changed', $user, null, [
                'business_id' => $business, 'ownership_link_id' => $ownership, 'previous_user_id' => $before?->user_id, 'source' => 'console',
            ]);
        }, attempts: 3);
    }
}
