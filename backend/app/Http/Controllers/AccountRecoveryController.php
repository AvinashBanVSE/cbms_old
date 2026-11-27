<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Approval\ApprovalPolicyChanges;
use App\Approval\ApprovalPolicySources;
use App\Authorization\AccountRecoveryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class AccountRecoveryController
{
    public function organization(Request $request, string $tenant, AccountRecoveryAccess $access, ApprovalPolicyChanges $changes): JsonResponse
    {
        return $this->submit($request, $tenant, false, $access, $changes);
    }

    public function provider(Request $request, string $provider, AccountRecoveryAccess $access, ApprovalPolicyChanges $changes): JsonResponse
    {
        return $this->submit($request, $provider, true, $access, $changes);
    }

    private function submit(Request $request, string $scope, bool $provider, AccountRecoveryAccess $access, ApprovalPolicyChanges $changes): JsonResponse
    {
        $actor = (string) Auth::id();
        $code = $request->input('code');
        $code = is_string($code) && preg_match('/^[A-Z]{2}[0-9]{4}$/D', $code) === 1 ? $code : null;
        $business = null;
        $attempt = (string) Str::uuid7();
        try {
            $provider ? $access->providerAuthority($actor) : $access->organizationAuthority($actor, $scope);
            $business = $provider ? $scope : DB::table('customer_tenants')->where('id', $scope)->value('organization_id');
            abort_unless(is_string($business), 404);
            $input = $request->validate(['code' => 'required|regex:/^[A-Z]{2}[0-9]{4}$/D', 'reason' => 'required|string|max:500', 'replace_authenticator' => 'sometimes|boolean', 'reviewers' => 'missing', 'independent_reviewers' => 'missing']);
            $result = $changes->submitConfiguration($actor, $business, ApprovalPolicySources::RECOVER_ACCOUNT, $input);

            return response()->json($result, ($result['status'] ?? null) === 'pending' ? 202 : 200)->header('Cache-Control', 'no-store');
        } catch (Throwable $exception) {
            DB::table('portal_events')->insert([
                'id' => (string) Str::uuid7(), 'actor_id' => $actor, 'subject_id' => null,
                'action' => 'account.recovery_failed', 'recorded_at' => now(),
                'details' => json_encode([$provider ? 'provider_id' : 'tenant_id' => $scope, 'business_id' => $business, 'target_code' => $code,
                    'attempt_id' => $attempt, 'source' => 'api', 'result' => 'failure', 'phase' => 'submission_or_execution',
                    'replace_authenticator' => $request->input('replace_authenticator') === true], JSON_THROW_ON_ERROR),
            ]);
            throw $exception;
        }
    }
}
