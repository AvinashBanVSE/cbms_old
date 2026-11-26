<?php

declare(strict_types=1);

namespace App\Authorization;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class CustomerBusinessAccess
{
    /**
     * Delegates the action-level decision to the central evaluator, so this Shop/Distributor check
     * is a presentation of one authoritative policy rather than an independent one. The evaluator
     * resolves every grant source for the entity and fails closed on eligibility (active account,
     * live association and scope, parent Organization boundary) and prohibitions.
     */
    public function requirePermission(string $business, string $kind, string $action, ?string $target = null): string
    {
        $user = Auth::id();
        abort_if($user === null, 401);

        $entity = DB::table('business_identities')->where('id', $business)->first(['kind']);
        abort_if($entity === null || $entity->kind !== $kind, 404);
        $decision = app(AuthorizationEvaluator::class)->decide((string) $user, $business);
        // Broad grants retain the domain controller's existing validation/error contract.
        // A denied action can only proceed for a resolved, explicitly waived record.
        abort_unless($decision->allows($action) || ($target !== null && $decision->allows($action, $target)), 403);

        return (string) $user;
    }

    /**
     * Query-level discovery of the businesses this user may map: the same resolver as the action-level
     * decision, restricted to the mapping actions applicable to each business kind and bounded to this
     * user's own tenant. This is list isolation for mapping, not a second policy.
     */
    public function mappingContexts(): array
    {
        $user = Auth::id();
        abort_if($user === null, 401);

        return $this->mappingScope((string) $user)
            ->select('entity.id', 'entity.kind', 'entity.professional_name', 'grant.action')
            ->orderBy('entity.id')->orderBy('grant.action')->get()->all();
    }

    private function mappingScope(string $user): Builder
    {
        // The shared effective grant query already enforces the account, tenant, association,
        // scope and lifecycle boundaries. This list only selects mapping-specific actions.
        return DB::table('business_identities as entity')
            ->joinSub(EffectiveGrants::for($user, null), 'grant', 'grant.business_id', '=', 'entity.id')
            ->where(function (Builder $eligible): void {
                foreach (PermissionCatalogue::mapping() as $kind => $actions) {
                    $eligible->orWhere(fn (Builder $business) => $business->where('entity.kind', $kind)->whereIn('grant.action', $actions));
                }
            });
    }
}
