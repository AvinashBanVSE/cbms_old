<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Approval\ApprovalPolicyChanges;
use App\Approval\ApprovalPolicySources;
use App\Authorization\AuthorizationAudit;
use App\Authorization\AuthorizationBoundary;
use App\Authorization\AuthorizationVersion;
use App\Authorization\MainPortalAccess;
use App\Authorization\MappingPermissions;
use App\Authorization\OrganizationAccessDelegation;
use App\Authorization\PermissionCatalogue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class OrganizationDelegationController
{
    public function __construct(
        private readonly MainPortalAccess $access,
        private readonly OrganizationAccessDelegation $delegation,
    ) {}

    public function active(): JsonResponse
    {
        $user = Auth::id();
        abort_if($user === null, 401);

        return response()->json($this->delegation->summariesFor((string) $user))
            ->header('Cache-Control', 'no-store');
    }

    public function revocable(string $tenant, string $business): JsonResponse
    {
        return response()->json($this->delegation->revocableFor($tenant, $business))->header('Cache-Control', 'no-store');
    }

    public function grant(Request $request, string $tenant, string $business, ApprovalPolicyChanges $changes): JsonResponse
    {
        $this->access->requirePermission(MainPortalAccess::ADMINISTRATION_PERMISSION);
        $data = $request->validate([
            'code' => 'required|regex:/^[A-Z]{2}[0-9]{4}$/', 'minutes' => 'required|integer|min:1|max:43200',
            'actions' => 'required|array|list|max:'.MappingPermissions::maxActions(), 'actions.*' => 'required|string|distinct',
            'reason' => 'sometimes|required|string|max:500', 'independent_reviewers' => 'missing', 'reviewers' => 'missing',
        ]);
        $result = $changes->submitMappingAccess((string) Auth::id(), ApprovalPolicySources::DELEGATE_ACCESS, $tenant, $business, $data['code'], $data);

        return response()->json($result, ($result['status'] ?? null) === 'pending' ? 202 : 201)->header('Cache-Control', 'no-store');
    }

    public function approvals(string $tenant, string $business, ApprovalPolicyChanges $changes): JsonResponse
    {
        abort_unless(Auth::check(), 401);

        return response()->json($changes->mappingAccessInbox((string) Auth::id(), ApprovalPolicySources::DELEGATE_ACCESS, $tenant, $business, null))->header('Cache-Control', 'no-store');
    }

    public function decide(Request $request, string $tenant, string $business, string $change, ApprovalPolicyChanges $changes): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        $decision = $request->validate(['decision' => 'required|in:approve,reject'])['decision'];
        $result = $changes->decideMappingAccess((string) Auth::id(), ApprovalPolicySources::DELEGATE_ACCESS, $tenant, $business, null, $change, $decision);

        return response()->json($result, $result['status'] === 'pending' ? 202 : 200)->header('Cache-Control', 'no-store');
    }

    public function revoke(Request $request, string $grant): JsonResponse
    {
        $this->access->requirePermission(MainPortalAccess::ADMINISTRATION_PERMISSION);
        $reason = $request->validate(['reason' => 'required|string|max:500'])['reason'];
        abort_if(trim($reason) === '', 422, 'A delegation revocation requires a reason.');
        DB::transaction(function () use ($grant, $reason): void {
            $business = DB::table('organization_access_delegations')->where('id', $grant)->value('business_id');
            abort_if($business === null, 404);
            AuthorizationBoundary::lockStructuralBusiness($business);
            $this->access->requirePermission(MainPortalAccess::ADMINISTRATION_PERMISSION);
            $binding = ['id' => $grant, 'business_id' => $business];
            $current = DB::table('organization_access_delegations')->where($binding)->whereNull('revoked_at')->lockForUpdate()->first();
            abort_if($current === null, 404);
            PermissionCatalogue::requireActiveGrantMutation(json_decode($current->allowed_actions, true, flags: JSON_THROW_ON_ERROR));
            $updated = DB::table('organization_access_delegations')->where($binding)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            abort_unless($updated === 1, 404);
            AuthorizationVersion::bump($business);
            app(AuthorizationAudit::class)->audit('organization_access.delegation_revoked', $grant, (string) Auth::id(), ['business_id' => $business, 'reason' => $reason]);
        }, attempts: 3);

        return response()->json(['status' => 'revoked']);
    }
}
