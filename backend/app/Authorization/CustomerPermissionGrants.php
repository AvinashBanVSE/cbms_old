<?php

declare(strict_types=1);

namespace App\Authorization;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class CustomerPermissionGrants
{
    /** Customer-only projection of the same mandatory-boundary and deny-aware effective grants. */
    public static function forUser(string $user): Builder
    {
        $customer = EffectiveGrants::forPrincipals($user)->whereIn('entity.kind', AuthorizationBoundary::CUSTOMER_KINDS);

        return DB::query()->fromSub($customer, 'grant')->select('grant.user_id', 'grant.business_id', 'grant.action');
    }
}
