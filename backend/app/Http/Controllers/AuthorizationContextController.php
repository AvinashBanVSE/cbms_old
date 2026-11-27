<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Authorization\AuthorizationBoundary;
use App\Authorization\AuthorizationContextProjection;
use App\Authorization\AuthorizationEvaluator;
use App\Authorization\EffectiveClearance;
use App\Authorization\PermissionCatalogue;
use App\Authorization\ProviderAccess;
use App\Commercial\EffectiveEntitlements;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Consolidated post-login context (plan §6 / Stream 1).
 *
 * One answer to "who am I, what may I do, and where" — complementing the existing three-key
 * `workspace-access` payload with identity, account state, denies and, per
 * business, an evaluator decision carrying a reason and the catalogue version. Read-only and
 * additive; protected operations must still authorize independently.
 */
final class AuthorizationContextController
{
    public function __invoke(
        AuthorizationEvaluator $evaluator,
        ProviderAccess $providers,
    ): JsonResponse {
        $user = Auth::id();
        abort_if($user === null, 401);
        $id = (string) $user;

        $account = ProviderAccess::sessionAccount($id);
        $identity = DB::table('users')->where('id', $id)->first(AuthorizationContextProjection::identityColumns());
        abort_if($identity === null, 401);
        abort_if($account !== null && $account->state !== 'Active', 401);

        $businesses = AuthorizationBoundary::apply(
            DB::table('business_identities as entity')->crossJoin('users as principal')->where('principal.id', $id),
            'entity', 'principal.id',
        )->orderBy('entity.id')->pluck('entity.id')->all();

        $decisions = [];
        $entitlements = [];
        foreach ($businesses as $businessId) {
            $decision = $evaluator->decide($id, $businessId);
            $clearance = EffectiveClearance::resolve($id, $businessId);
            $projection = AuthorizationContextProjection::decision($decision, $clearance);
            if ($projection === null) {
                continue;
            }
            $decisions[] = $projection;
            if (in_array($decision->kind, AuthorizationBoundary::CUSTOMER_KINDS, true)) {
                $entitlements[] = AuthorizationContextProjection::entitlements(
                    app(EffectiveEntitlements::class)->forBusiness($businessId),
                    $clearance,
                );
            }
        }

        $provider = $providers->directoryFor($id);

        return response()->json([
            'identity' => AuthorizationContextProjection::identity((array) $identity),
            'account_state' => $account?->state,
            // Browser session middleware owns session-version and authenticator validation.
            // The installed Owner has an installation-bound account epoch; other platform users may have no account row.
            'session_valid' => $account === null || $account->state === 'Active',
            'decisions' => $decisions,
            'entitlements' => $entitlements,
            'provider_directory' => $provider === null ? null : AuthorizationContextProjection::provider(
                (array) $provider, EffectiveClearance::resolve($id, (string) $provider->id),
            ),
            'catalogue_version' => PermissionCatalogue::revision(),
        ])->header('Cache-Control', 'no-store');
    }
}
