<?php

declare(strict_types=1);

namespace App\Authorization;

use App\Accounts\AccountRecovery;
use App\Accounts\PortalOwnerAccount;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Independent account, association, scope and lifecycle requirements (Master §3.14.2, D1/D2). */
final class AuthorizationBoundary
{
    public const CUSTOMER_KINDS = ['Organization', 'Distributor', 'Shop'];

    /**
     * Bind the eligibility predicate to the actual principal and entity of each outer row.
     * Both arguments are trusted, internal SQL column/alias references, never request input.
     */
    public static function apply(Builder $query, string $entity, string $principal): Builder
    {
        return AssignedScope::apply(self::membership($query, $entity, $principal), $entity, $principal);
    }

    /** Account identity must be unambiguous before any effective or administrative use.
     * The principal is a trusted, qualified SQL column. This is not a grant or state check.
     */
    public static function unambiguousAccount(Builder $query, string $principal): Builder
    {
        return $query->whereNotExists(fn (Builder $collision) => $collision->selectRaw('1')
            ->from('customer_accounts as identity_customer')
            ->join('provider_accounts as identity_provider', 'identity_provider.user_id', '=', 'identity_customer.user_id')
            ->whereColumn('identity_customer.user_id', $principal))
            ->whereNotExists(fn (Builder $collision) => $collision->selectRaw('1')
                ->from('portal_installation as identity_owner')->where('identity_owner.id', 1)
                ->whereColumn('identity_owner.owner_user_id', $principal)
                ->where(fn (Builder $accounts) => $accounts
                    ->whereExists(fn (Builder $customer) => $customer->selectRaw('1')->from('customer_accounts as owner_identity_customer')
                        ->whereColumn('owner_identity_customer.user_id', 'identity_owner.owner_user_id'))
                    ->orWhereExists(fn (Builder $provider) => $provider->selectRaw('1')->from('provider_accounts as owner_identity_provider')
                        ->whereColumn('owner_identity_provider.user_id', 'identity_owner.owner_user_id'))
                    ->orWhereExists(fn (Builder $portalUser) => $portalUser->selectRaw('1')->from('portal_user_accounts as owner_identity_portal_user')
                        ->whereColumn('owner_identity_portal_user.user_id', 'identity_owner.owner_user_id'))))
            ->whereNotExists(fn (Builder $collision) => $collision->selectRaw('1')
                ->from('portal_user_accounts as identity_portal_user')
                ->whereColumn('identity_portal_user.user_id', $principal)
                ->where(fn (Builder $otherAccounts) => $otherAccounts
                    ->whereExists(fn (Builder $other) => $other->selectRaw('1')->from('customer_accounts as identity_customer')
                        ->whereColumn('identity_customer.user_id', $principal))
                    ->orWhereExists(fn (Builder $other) => $other->selectRaw('1')->from('provider_accounts as identity_provider')
                        ->whereColumn('identity_provider.user_id', $principal))));
    }

    public static function hasUnambiguousAccount(string $user): bool
    {
        return self::unambiguousAccount(DB::table('users as identity_principal')->where('identity_principal.id', $user), 'identity_principal.id')->exists();
    }

    /** Account and business availability without assigned scope; only for governed scope selection. */
    public static function membership(Builder $query, string $entity, string $principal): Builder
    {
        return self::unambiguousAccount($query, $principal)
            ->whereNotExists(fn (Builder $owner) => PortalOwnerAccount::suspendedPrincipal($owner, $principal))
            ->where(function (Builder $context) use ($entity, $principal): void {
                $context->where(function (Builder $portalUser) use ($entity, $principal): void {
                    $portalUser->where($entity.'.kind', 'Main Portal')
                        ->whereExists(fn (Builder $account) => $account->selectRaw('1')->from('portal_user_accounts as portal_account')
                            ->whereColumn('portal_account.user_id', $principal)
                            ->whereColumn('portal_account.portal_id', $entity.'.id')
                            ->where('portal_account.state', 'Active'));
                })->orWhere(function (Builder $customer) use ($entity, $principal): void {
                    $customer->whereIn($entity.'.kind', self::CUSTOMER_KINDS)
                        ->whereNotExists(AccountRecovery::pendingProofs(false)->selectRaw('1')->whereColumn('user_id', $principal))
                        ->where($entity.'.operational_state', 'Active')
                        ->whereExists(function (Builder $membership) use ($entity, $principal): void {
                            $membership->selectRaw('1')->from('customer_accounts as boundary_account')
                                ->join('customer_tenants as boundary_tenant', 'boundary_tenant.id', '=', 'boundary_account.tenant_id')
                                ->join('business_identities as boundary_organization', 'boundary_organization.id', '=', 'boundary_tenant.organization_id')
                                ->join('customer_business_associations as boundary_association', 'boundary_association.user_id', '=', 'boundary_account.user_id')
                                ->whereColumn('boundary_account.user_id', $principal)
                                ->whereColumn('boundary_association.business_id', $entity.'.id')
                                ->where('boundary_account.state', 'Active')
                                ->where('boundary_association.active', true)
                                ->where('boundary_organization.kind', 'Organization')
                                ->where('boundary_organization.operational_state', 'Active')
                                ->where(function (Builder $ownership) use ($entity): void {
                                    $ownership->where(fn (Builder $root) => $root->where($entity.'.kind', 'Organization')
                                        ->whereColumn($entity.'.id', 'boundary_tenant.organization_id'))
                                        ->orWhere(fn (Builder $child) => $child->whereIn($entity.'.kind', ['Distributor', 'Shop'])
                                            ->whereColumn($entity.'.parent_id', 'boundary_tenant.organization_id'));
                                });
                        });
                })->orWhere(function (Builder $platform) use ($entity, $principal): void {
                    $platform->whereIn($entity.'.kind', ['Main Portal', 'Sub-Portal'])
                        ->whereNotExists(fn (Builder $account) => $account->selectRaw('1')->from('customer_accounts as boundary_customer')
                            ->whereColumn('boundary_customer.user_id', $principal))
                        ->where(function (Builder $kind) use ($entity, $principal): void {
                            $kind->where(function (Builder $portal) use ($entity, $principal): void {
                                // Main Portal is the installation control plane, not a customer lifecycle target
                                // (BusinessLifecycle::KINDS). Its own operational state does not grant scope.
                                $portal->where($entity.'.kind', 'Main Portal')
                                    ->whereNotExists(fn (Builder $account) => $account->selectRaw('1')->from('provider_accounts as boundary_provider_account')
                                        ->whereColumn('boundary_provider_account.user_id', $principal))
                                    ->whereExists(fn (Builder $installation) => $installation->selectRaw('1')->from('portal_installation as boundary_installation')
                                        ->where('boundary_installation.id', 1)->where('boundary_installation.stage', 'ready')
                                        ->whereColumn('boundary_installation.portal_id', $entity.'.id'));
                            })->orWhere(function (Builder $provider) use ($entity, $principal): void {
                                $provider->where($entity.'.kind', 'Sub-Portal')->where($entity.'.operational_state', 'Active')
                                    ->whereNotExists(AccountRecovery::pendingProofs(true)->selectRaw('1')->whereColumn('user_id', $principal))
                                    ->whereExists(fn (Builder $account) => $account->selectRaw('1')->from('provider_accounts as boundary_provider_account')
                                        ->whereColumn('boundary_provider_account.user_id', $principal)
                                        ->whereColumn('boundary_provider_account.provider_id', $entity.'.id')
                                        ->where('boundary_provider_account.state', 'Active'));
                            });
                        });
                });
            });
    }

    /** Scoped parent administration. Only explicitly requested management actions use this path. */
    public static function structuralAuthority(string $user, string $action, array $additionalParentActions = []): Builder
    {
        $query = DB::table('business_identities as entity')
            ->join('business_identities as parent', 'parent.id', '=', 'entity.parent_id')
            ->crossJoin('users as principal')
            ->crossJoin('permission_definitions as child_management')->where('child_management.code', $action)
            ->joinSub(PermissionCatalogue::registeredApplicability(), 'child_management_context', function ($join): void {
                $join->on('child_management_context.permission_id', '=', 'child_management.id')
                    ->on('child_management_context.entity_kind', '=', 'entity.kind');
            })
            ->where('principal.id', $user)->where('parent.kind', 'Organization')
            ->whereIn('entity.kind', ['Shop', 'Distributor'])->where('child_management.active', true);
        foreach (array_values(array_unique([$action, ...$additionalParentActions])) as $index => $required) {
            $alias = 'parent_grant_'.$index;
            $query->joinSub(EffectiveGrants::for($user, null)->where('grant.action', $required), $alias, $alias.'.business_id', '=', 'parent.id');
        }

        return self::apply($query, 'entity', 'principal.id')
            ->whereNotExists(EffectiveGrants::denyBlocks('principal.id', 'entity.id', 'child_management.code', null))
            ->select('entity.id')->distinct();
    }

    /** Shared transaction lock for authority-changing writers; never use for read-only discovery. */
    public static function lockAuthorityInputs(): void
    {
        abort_unless(DB::transactionLevel() > 0, 409);
        if (DB::getDriverName() === 'pgsql') {
            // Freeze authority inputs across businesses until writer/reviewer validation and commit.
            // All callers acquire this before domain row locks; ordinary reads remain unlocked.
            DB::statement('LOCK TABLE approval_policy_sources, authorization_scope_exclusions, authorization_scope_kinds, authorization_scope_profiles, business_identities, business_owner_accounts, customer_accounts, customer_business_associations, customer_business_scopes, customer_permissions, customer_tenants, entity_authorization_versions, entity_deny_exception_targets, entity_deny_exceptions, entity_permission_denies, entity_role_grant_limits, entity_user_scopes, organization_access_delegations, organization_business_roles, organization_credential_policies, organization_mfa_policies, organization_role_assignments, organization_role_permissions, organization_user_setups, ownership_links, permission_applicability, permission_definitions, portal_grants, portal_installation, portal_user_accounts, portal_user_setups, provider_account_permissions, provider_accounts, provider_credential_defaults, provider_user_setups, role_approval_policies, role_clearance_grants, user_clearance_grants, users IN SHARE ROW EXCLUSIVE MODE');
        }
    }

    /** Serialize parent authority and child mutations using the same deterministic structural row order. */
    public static function lockStructuralBusiness(string $business): void
    {
        self::lockAuthorityInputs();
        $entity = DB::table('business_identities')->where('id', $business)->first(['id', 'kind', 'parent_id']);
        abort_if($entity === null, 404);
        $ids = [$business];
        if (in_array($entity->kind, ['Shop', 'Distributor'], true) && $entity->parent_id !== null) {
            $ids[] = $entity->parent_id;
        }
        // Parent and child authority writers share the structural locks before revalidation.
        DB::table('business_identities')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
        abort_unless(DB::table('business_identities')->where('id', $business)->where('parent_id', $entity->parent_id)->exists(), 409);
    }

    public static function allows(string $user, string $business): bool
    {
        if (! Str::isUuid($user) || ! Str::isUuid($business)) {
            return false;
        }

        return self::apply(DB::table('business_identities as entity')->crossJoin('users as principal')
            ->where('entity.id', $business)->where('principal.id', $user), 'entity', 'principal.id')->exists();
    }
}
