<?php

declare(strict_types=1);

namespace App\Commercial;

use App\Configuration\GlobalBusinessSettings;
use Illuminate\Support\Facades\DB;

final class EffectiveEntitlements
{
    public function forBusiness(string $business): array
    {
        $identity = DB::table('business_identities')->where('id', $business)
            ->whereIn('kind', ['Organization', 'Distributor', 'Shop'])->first(['id', 'kind', 'parent_id']);
        abort_if($identity === null, 404);
        $organization = $identity->kind === 'Organization' ? $identity->id : $identity->parent_id;
        $today = now(GlobalBusinessSettings::BUSINESS_TIME_ZONE)->toDateString();
        $eligibleTerms = DB::table('commercial_subscription_coverage as coverage')
            ->join('commercial_subscriptions as subscription', 'subscription.id', '=', 'coverage.subscription_id')
            ->join('commercial_accounts as account', 'account.id', '=', 'subscription.account_id')
            ->join('customer_tenants as tenant', 'tenant.id', '=', 'account.tenant_id')
            ->where('tenant.organization_id', $organization)->where('coverage.business_id', $business)
            ->where(function ($query) use ($today): void {
                $query->whereIn('subscription.state', ['Active', 'Trial'])->orWhere(function ($grace) use ($today): void {
                    $grace->where('subscription.state', 'Grace Period')
                        ->where('subscription.renewal_grace_policy', 'retain_features')->where('subscription.grace_ends_before', '>', $today);
                });
            })->where('subscription.starts_on', '<=', $today)
            ->where('subscription.ends_before', '>', $today);
        $plans = DB::table('commercial_plan_versions as version')
            ->joinSub($eligibleTerms->clone()->select('subscription.plan_version_id', 'subscription.state'), 'term', 'term.plan_version_id', '=', 'version.id')
            ->select('version.entitlements', 'term.state');
        $addOns = DB::table('commercial_subscription_add_ons as assignment')
            ->join('commercial_add_on_versions as version', 'version.id', '=', 'assignment.add_on_version_id')
            ->joinSub($eligibleTerms->select('subscription.id', 'subscription.state'), 'term', 'term.id', '=', 'assignment.subscription_id')
            ->where('assignment.business_id', $business)->select('version.entitlements', 'term.state');

        $features = [];
        $capacities = [];
        foreach ($plans->unionAll($addOns)->cursor() as $source) {
            foreach (json_decode($source->entitlements, true, flags: JSON_THROW_ON_ERROR) as $entitlement) {
                if ($entitlement['type'] === 'feature' && $entitlement['composition'] === 'any') {
                    $features[$entitlement['code']] = true;
                }
                if ($entitlement['type'] === 'capacity' && $source->state !== 'Grace Period') {
                    $code = $entitlement['code'];
                    $current = $capacities[$code] ?? 0;
                    $capacities[$code] = match ($entitlement['composition']) {
                        'additive' => $current + $entitlement['quantity'],
                        'maximum' => max($current, $entitlement['quantity']),
                    };
                }
            }
        }
        $features = ModuleAvailability::apply($business, $identity->kind, $features);
        ksort($features, SORT_STRING);

        ksort($capacities, SORT_STRING);

        return ['business_id' => $business, 'feature_codes' => array_keys($features),
            ...($capacities === [] ? [] : ['capacities' => $capacities])];
    }

    /** Implemented module handlers must call this in addition to their independent authorization. */
    public function requireModule(string $business, string $module): void
    {
        $feature = DB::table('business_module_definitions')->where('code', $module)->value('feature_code');
        abort_unless(is_string($feature) && in_array($feature, $this->forBusiness($business)['feature_codes'], true), 403);
    }
}
