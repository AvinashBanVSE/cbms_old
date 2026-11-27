<?php

declare(strict_types=1);

namespace App\Authorization;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class OrganizationAccessDelegation
{
    public function summariesFor(string $recipient): array
    {
        return $this->activeAssignments($recipient)
            ->orderBy('grant.ends_at')->orderBy('grant.id')->get(['grant.id', 'grant.tenant_id', 'grant.business_id', 'grant.ends_at', 'business.professional_name'])
            ->map(static function (object $grant): object {
                $grant->ends_at = CarbonImmutable::parse($grant->ends_at, 'UTC')->utc()->toISOString();

                return $grant;
            })->all();
    }

    /** Management view includes dormant grants that could become exercisable again. */
    public function revocableFor(string $tenant, string $business): Paginator
    {
        app(MainPortalAccess::class)->requirePermission(MainPortalAccess::ADMINISTRATION_PERMISSION);
        OrganizationBusinessRoles::businessKind($tenant, $business);

        return DB::table('organization_access_delegations as grant')
            ->join('users as recipient', 'recipient.id', '=', 'grant.recipient_id')
            ->where('grant.tenant_id', $tenant)->where('grant.business_id', $business)
            ->whereNull('grant.revoked_at')->where('grant.ends_at', '>', now())
            ->orderBy('grant.ends_at')->orderBy('grant.id')
            ->simplePaginate(25, ['grant.id', 'recipient.code', 'grant.allowed_actions', 'grant.starts_at', 'grant.ends_at'])
            ->through(static function (object $grant): object {
                $grant->allowed_actions = json_decode($grant->allowed_actions, true, flags: JSON_THROW_ON_ERROR);
                $grant->inactive_actions = PermissionCatalogue::inactiveCodes($grant->allowed_actions);
                $grant->starts_at = CarbonImmutable::parse($grant->starts_at, 'UTC')->utc()->toISOString();
                $grant->ends_at = CarbonImmutable::parse($grant->ends_at, 'UTC')->utc()->toISOString();

                return $grant;
            });
    }

    public function activeAssignments(string $recipient, array $needed = []): Builder
    {
        $query = DB::table('organization_access_delegations as grant')
            ->join('customer_accounts as recipient', 'recipient.user_id', '=', 'grant.recipient_id')
            ->join('customer_tenants as tenant', 'tenant.id', '=', 'grant.tenant_id')
            ->join('business_identities as business', 'business.id', '=', 'grant.business_id')
            ->join('portal_installation as installation', 'installation.stage', '=', DB::raw("'ready'"))
            // The issuer is current only while the central effective-authority query grants
            // organization_users.manage on the installed Main Portal, irrespective of grant source.
            ->whereExists(function (Builder $authority): void {
                $authority->selectRaw('1')->fromSub(EffectiveGrants::forPrincipals(null)->where('entity.kind', 'Main Portal'), 'issuer_authority')
                    ->whereColumn('issuer_authority.user_id', 'grant.granted_by')
                    ->whereColumn('issuer_authority.business_id', 'installation.portal_id')
                    ->where('issuer_authority.action', 'organization_users.manage');
            })
            ->join('customer_business_associations as association', function ($join): void {
                $join->on('association.user_id', '=', 'grant.recipient_id')->on('association.business_id', '=', 'grant.business_id')
                    ->where('association.active', true);
            })
            ->where('installation.id', 1)->where('recipient.state', 'Active')
            ->where('grant.recipient_id', $recipient)
            ->whereColumn('recipient.tenant_id', 'tenant.id')->whereColumn('business.parent_id', 'tenant.organization_id')
            ->whereNull('grant.revoked_at')->where('grant.starts_at', '<=', now())->where('grant.ends_at', '>', now());

        AuthorizationBoundary::apply($query, 'business', 'grant.recipient_id');
        // One retained delegation must cover every needed action. A globally inactive or
        // explicitly denied action does not authorize administration, even on an empty target.
        // Enumerate development-registered active mapping codes rather than interpreting raw JSON
        // as authority; this uses the existing JSON containment grammar on SQLite and PostgreSQL.
        $mapping = PermissionCatalogue::mapping();
        $query->where(function (Builder $eligible) use ($mapping, $needed): void {
            $eligible->whereRaw('1 = 0');
            foreach ($mapping as $kind => $actions) {
                if ($actions === [] || array_diff($needed, $actions) !== []) {
                    continue;
                }
                $eligible->orWhere(function (Builder $context) use ($kind, $actions, $needed): void {
                    $context->where('business.kind', $kind);
                    if ($needed !== []) {
                        foreach (array_unique($needed) as $action) {
                            $this->requireUsableAction($context, $kind, $action);
                        }
                    } else {
                        $context->where(function (Builder $any) use ($kind, $actions): void {
                            $any->whereRaw('1 = 0');
                            foreach ($actions as $action) {
                                $any->orWhere(function (Builder $candidate) use ($kind, $action): void {
                                    $this->requireUsableAction($candidate, $kind, $action);
                                });
                            }
                        });
                    }
                });
            }
        });

        return $query;
    }

    /** Delegated administration is not a new positive use-permission source. Reuse D1's predicate. */
    private function requireUsableAction(Builder $query, string $kind, string $action): void
    {
        $query->whereJsonContains('grant.allowed_actions', $action)
            ->whereExists(PermissionCatalogue::applicable($kind)->where('definition.domain', 'mapping')
                ->where('definition.code', $action)
                ->whereNotExists(EffectiveGrants::denyBlocks('grant.recipient_id', 'grant.business_id', 'definition.code', null))
                ->selectRaw('1'));
    }

    public function requireFor(string $tenant, string $business, array $needed = [], bool $lock = false): ?string
    {
        $user = Auth::id();
        abort_if($user === null, 401);

        return $this->requireForActor((string) $user, $tenant, $business, $needed, $lock);
    }

    /** The same delegation boundary for live requests and a frozen requester's revalidation. */
    public function requireForActor(string $user, string $tenant, string $business, array $needed = [], bool $lock = false): ?string
    {
        if ($lock) {
            AuthorizationBoundary::lockAuthorityInputs();
        }
        if (! DB::table('customer_accounts')->where('user_id', $user)->exists()) {
            abort_unless(app(MainPortalAccess::class)->allows($user, MainPortalAccess::ADMINISTRATION_PERMISSION), 403);

            return null;
        }

        $query = $this->activeAssignments($user, $needed)->where('grant.tenant_id', $tenant)->where('grant.business_id', $business)
            ->orderBy('grant.id');
        $grant = $query->first(['grant.id']);
        abort_if($grant === null, 403);
        if ($lock) {
            DB::table('organization_access_delegations')->where('id', $grant->id)->lockForUpdate()->first(['id']);
        }

        return $grant->id;
    }
}
