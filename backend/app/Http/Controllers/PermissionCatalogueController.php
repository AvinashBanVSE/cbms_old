<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Approval\ApprovalPolicyChanges;
use App\Approval\ApprovalPolicySources;
use App\Approval\ApprovalStages;
use App\Authorization\MainPortalAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class PermissionCatalogueController
{
    public function __invoke(MainPortalAccess $access): JsonResponse
    {
        $access->requirePermission(MainPortalAccess::ADMINISTRATION_PERMISSION);
        $permissions = DB::table('permission_definitions')->orderBy('code')->get();
        $contexts = DB::table('permission_applicability')->orderBy('entity_kind')->get()->groupBy('permission_id');
        $permissions->transform(static function (object $permission) use ($contexts): object {
            $permission->contexts = $contexts->get($permission->id, collect())
                ->map(fn (object $context): array => ['entity_kind' => $context->entity_kind, 'workspace' => $context->workspace])->all();

            return $permission;
        });

        return response()->json(['data' => $permissions])->header('Cache-Control', 'no-store');
    }

    /** Presentation and availability are writable; approval is configured in operation policies. */
    public function update(Request $request, string $code, MainPortalAccess $access, ApprovalPolicyChanges $changes): JsonResponse
    {
        $access->requirePermission(MainPortalAccess::ADMINISTRATION_PERMISSION);
        $result = $changes->changeCatalogue((string) Auth::id(), $code, $request->all());

        return response()->json($result, ($result['status'] ?? null) === 'pending' ? 202 : 200)->header('Cache-Control', 'no-store');
    }

    public function reviewerCandidates(Request $request, ApprovalPolicyChanges $changes): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        $data = $request->validate(['code' => ['sometimes', 'required', 'string', 'max:255', 'regex:/^[a-z_]+(?:\.[a-z_]+)+$/'],
            'search' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Z0-9]{0,6}$/'], 'page' => ['sometimes', 'integer', 'min:1']]);

        return response()->json($changes->catalogueReviewerCandidates((string) Auth::id(), $data['code'] ?? null, $data['search'] ?? ''))->header('Cache-Control', 'no-store');
    }

    public function policy(MainPortalAccess $access): JsonResponse
    {
        $access->requirePermission(ApprovalPolicyChanges::MANAGE);

        return $this->businessPolicy($this->installedPortal(), ApprovalPolicySources::CATALOGUE_EXPANSION);
    }

    private function businessPolicy(string $business, string $operation): JsonResponse
    {
        $row = DB::table('role_approval_policies')->where(['business_id' => $business, 'operation' => $operation])->first();

        return response()->json(['version' => (int) ($row->version ?? 0), 'stages' => $row === null ? [] : ApprovalStages::decodePolicy($row->stages),
            'expiry_minutes' => $row?->expiry_minutes === null ? null : (int) $row->expiry_minutes])->header('Cache-Control', 'no-store');
    }

    public function updatePolicy(Request $request, MainPortalAccess $access, ApprovalPolicyChanges $changes): JsonResponse
    {
        $access->requirePermission(ApprovalPolicyChanges::MANAGE);
        $data = $this->policyInput($request);
        $result = $changes->submitCataloguePolicy((string) Auth::id(), $data['stages'], $data);

        return response()->json($result, ($result['status'] ?? null) === 'pending' ? 202 : 200)->header('Cache-Control', 'no-store');
    }

    private function policyInput(Request $request, bool $source = false, bool $roleCancellation = false): array
    {
        $data = $request->validate([
            'expected_version' => 'required|integer|min:0',
            'reason' => 'required|string|max:1000',
            'expiry_minutes' => 'present|nullable|integer|between:1,525600',
            'risk_confirmed' => 'sometimes|boolean', 'independent_reviewers' => 'missing', 'reviewers' => 'missing',
            'stages' => 'present|array|list|max:10',
            'stages.*' => 'required|array:reviewers,reviewer_roles,required',
            'stages.*.required' => 'required|integer|min:1|max:10',
            'stages.*.reviewers' => 'present|array|list|max:10',
            'stages.*.reviewers.*' => 'required|uuid',
            'stages.*.reviewer_roles' => 'sometimes|array|list|max:10',
            'stages.*.reviewer_roles.*' => 'required|uuid',
            'operation' => 'missing', 'source' => $source ? 'required|in:'.implode(',', ApprovalPolicySources::SOURCE_KINDS) : 'missing',
            'source_id' => $source ? 'sometimes|required|uuid' : 'missing',
            'business_id' => 'missing', 'tenant_id' => 'missing', 'governing_business_id' => 'missing',
            'user_id' => $source ? 'required_if:source,user|prohibited_unless:source,user|uuid' : 'missing',
            'role_id' => $source ? 'required_if:source,role|prohibited_unless:source,role|uuid' : 'missing', 'permits_user_exemption' => 'missing', 'explicit_no_approval' => 'missing', 'cancel_pending' => $roleCancellation ? 'sometimes|boolean' : 'missing',
        ]);
        $data['stages'] = array_map(fn (array $stage): array => [...$stage, 'required' => (int) $stage['required']], $data['stages']);

        return $data;
    }

    public function accessTargets(Request $request, string $operation, ApprovalPolicyChanges $changes): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        $data = $request->validate(['search' => 'sometimes|nullable|string|max:100', 'page' => 'sometimes|integer|min:1']);

        return response()->json($changes->accessPolicyTargets((string) Auth::id(), $operation, $data['search'] ?? ''))->header('Cache-Control', 'no-store');
    }

    public function actionTargets(Request $request, string $operation, ApprovalPolicyChanges $changes): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        $data = $request->validate(['search' => 'sometimes|nullable|string|max:100', 'page' => 'sometimes|integer|min:1']);

        return response()->json($changes->accessActionTargets((string) Auth::id(), $operation, $data['search'] ?? ''))->header('Cache-Control', 'no-store');
    }

    public function actionUsers(Request $request, string $operation, string $business, ApprovalPolicyChanges $changes): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        $data = $request->validate(['search' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Z0-9]{0,6}$/'], 'page' => 'sometimes|integer|min:1']);

        return response()->json($changes->accessActionUsers((string) Auth::id(), $business, $operation, $data['search'] ?? ''))->header('Cache-Control', 'no-store');
    }

    public function actionPermissions(string $operation, string $business, ApprovalPolicyChanges $changes): JsonResponse
    {
        abort_unless(Auth::check(), 401);

        return response()->json($changes->accessActionPermissions((string) Auth::id(), $business, $operation))->header('Cache-Control', 'no-store');
    }

    public function actionReviewers(Request $request, string $operation, string $business, ApprovalPolicyChanges $changes): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        $data = $request->validate(['code' => ['sometimes', 'required', 'regex:/^[A-Z]{2}[0-9]{4}$/'],
            'search' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Z0-9]{0,6}$/'], 'page' => 'sometimes|integer|min:1']);

        return response()->json($changes->accessActionReviewers((string) Auth::id(), $business, $operation, $data['code'] ?? null, $data['search'] ?? ''))->header('Cache-Control', 'no-store');
    }

    public function accessPolicy(string $business, string $operation, MainPortalAccess $access, ApprovalPolicyChanges $changes): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        abort_unless($changes->canManageAccessPolicy((string) Auth::id(), $business, $operation), 403);
        $changes->accessPolicyContext($business, $operation);

        $response = $this->businessPolicy($business, $operation);
        $response->setData([...$response->getData(true), 'governing_editable' => $changes->canManageGoverningSources((string) Auth::id(), $business),
            'cancel_pending_editable' => in_array($operation, ApprovalPolicySources::ROLE_OPERATIONS, true)]);

        return $response;
    }

    public function updateAccessPolicy(Request $request, string $business, string $operation, MainPortalAccess $access, ApprovalPolicyChanges $changes): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        abort_unless($changes->canManageAccessPolicy((string) Auth::id(), $business, $operation), 403);
        $data = $this->policyInput($request, roleCancellation: in_array($operation, ApprovalPolicySources::ROLE_OPERATIONS, true));
        $result = $changes->submitAccessPolicy((string) Auth::id(), $business, $operation, $data['stages'], $data);

        return response()->json($result, ($result['status'] ?? null) === 'pending' ? 202 : 200)->header('Cache-Control', 'no-store');
    }

    public function accessSources(string $business, string $operation, MainPortalAccess $access, ApprovalPolicyChanges $changes): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        abort_unless($changes->canManageAccessPolicy((string) Auth::id(), $business, $operation), 403);
        $changes->accessPolicyContext($business, $operation);
        $governor = $changes->governingSourceOwner((string) Auth::id(), $business);
        $rows = DB::table('approval_policy_sources')->where(['business_id' => $business, 'operation' => $operation])
            ->where(function ($query) use ($governor, $business): void {
                $query->where(fn ($subject) => $subject->where('governing_business_id', $business)->whereIn('source', ['user', 'role']));
                if ($governor !== null) {
                    $query->orWhere(fn ($governing) => $governing->where('governing_business_id', $governor)->where('source', 'inherited')->whereNull('user_id')->whereNull('role_id'));
                }
            })->orderBy('id')->get();

        return response()->json($rows->map(fn (object $row): array => [...(array) $row, 'version' => (int) $row->version,
            'explicit_no_approval' => (bool) $row->explicit_no_approval, 'stages' => ApprovalStages::decodePolicy($row->stages)]))->header('Cache-Control', 'no-store');
    }

    public function accessSubjects(Request $request, string $business, string $operation, ApprovalPolicyChanges $changes): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        $data = $request->validate(['source' => 'required|in:user,role', 'search' => 'sometimes|nullable|string|max:100', 'page' => 'sometimes|integer|min:1']);

        return response()->json($changes->accessPolicySubjects((string) Auth::id(), $business, $operation, $data['source'], $data['search'] ?? ''))->header('Cache-Control', 'no-store');
    }

    public function accessReviewers(Request $request, string $business, string $operation, ApprovalPolicyChanges $changes): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        $data = $request->validate(['search' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Z0-9]{0,6}$/'], 'page' => ['sometimes', 'integer', 'min:1']]);

        return response()->json($changes->accessPolicyReviewerCandidates((string) Auth::id(), $business, $operation, $data['search'] ?? ''))->header('Cache-Control', 'no-store');
    }

    public function accessReviewerRoles(Request $request, string $business, string $operation, ApprovalPolicyChanges $changes): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        abort_unless(in_array($operation, ApprovalPolicySources::OPERATION_EDITOR_OPERATIONS, true), 404);
        $data = $request->validate(['search' => 'sometimes|nullable|string|max:100', 'page' => 'sometimes|integer|min:1']);

        return response()->json($changes->policyReviewerRoles((string) Auth::id(), $business, $operation, $data['search'] ?? ''))->header('Cache-Control', 'no-store');
    }

    public function catalogueReviewerRoles(Request $request, MainPortalAccess $access, ApprovalPolicyChanges $changes): JsonResponse
    {
        $access->requirePermission(ApprovalPolicyChanges::MANAGE);

        $data = $request->validate(['search' => 'sometimes|nullable|string|max:100', 'page' => 'sometimes|integer|min:1']);

        return response()->json($changes->policyReviewerRoles((string) Auth::id(), $this->installedPortal(), ApprovalPolicySources::CATALOGUE_EXPANSION, $data['search'] ?? ''))->header('Cache-Control', 'no-store');
    }

    public function updateAccessSource(Request $request, string $business, string $operation, MainPortalAccess $access, ApprovalPolicyChanges $changes): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        abort_unless($changes->canManageAccessPolicy((string) Auth::id(), $business, $operation), 403);
        $data = $this->policyInput($request, source: true);
        $result = $changes->submitAccessSource((string) Auth::id(), $business, $operation, $data['stages'], $data);

        return response()->json($result, ($result['status'] ?? null) === 'pending' ? 202 : 200)->header('Cache-Control', 'no-store');
    }

    public function accessPolicyApprovals(string $business, string $operation, MainPortalAccess $access, ApprovalPolicyChanges $changes): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        $actor = (string) Auth::id();
        $changes->accessPolicyContext($business, $operation);
        $canReview = $changes->canReviewPolicyChanges($actor, $business);
        abort_unless($changes->canManageAccessPolicy($actor, $business, $operation) || $canReview, 403);

        return $this->inbox(ApprovalPolicyChanges::accessPolicyRequestType($operation), $business, $canReview, $operation);
    }

    public function decideAccessPolicy(Request $request, string $business, string $operation, string $change, MainPortalAccess $access, ApprovalPolicyChanges $changes): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        abort_unless($changes->canReviewPolicyChanges((string) Auth::id(), $business), 403);
        $decision = $request->validate(['decision' => 'required|in:approve,reject'])['decision'];

        return response()->json($changes->decideAccessPolicy((string) Auth::id(), $business, $operation, $change, $decision))->header('Cache-Control', 'no-store');
    }

    public function configurationTargets(Request $request, string $operation, ApprovalPolicyChanges $changes): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        $input = $request->validate(['search' => 'sometimes|nullable|string|max:100', 'page' => 'sometimes|integer|min:1']);

        return response()->json($changes->configurationTargets((string) Auth::id(), $operation, $input['search'] ?? ''))->header('Cache-Control', 'no-store');
    }

    public function configurationRequests(string $business, string $operation, ApprovalPolicyChanges $changes): JsonResponse
    {
        abort_unless(Auth::check(), 401);

        return response()->json($changes->configurationInbox((string) Auth::id(), $business, $operation))->header('Cache-Control', 'no-store');
    }

    public function configurationDecision(Request $request, string $business, string $operation, string $change, ApprovalPolicyChanges $changes): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        $decision = $request->validate(['decision' => 'required|in:approve,reject'])['decision'];
        $result = $changes->decideConfiguration((string) Auth::id(), $business, $operation, $change, $decision);

        return response()->json($result, $result['status'] === 'pending' ? 202 : 200)->header('Cache-Control', 'no-store');
    }

    private function installedPortal(): string
    {
        $portal = DB::table('portal_installation')->where('id', 1)->where('stage', 'ready')->value('portal_id');
        abort_unless(is_string($portal), 403);

        return $portal;
    }

    public function approvals(MainPortalAccess $access): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        $actor = (string) Auth::id();
        $canReview = app(ApprovalPolicyChanges::class)->canReviewCatalogue($actor);
        abort_unless($access->allows($actor, MainPortalAccess::ADMINISTRATION_PERMISSION) || $canReview, 403);

        return $this->inbox(ApprovalPolicySources::CATALOGUE_EXPANSION, $this->installedPortal(), $canReview);
    }

    public function policyApprovals(MainPortalAccess $access): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        $actor = (string) Auth::id();
        $portal = $this->installedPortal();
        $canReview = app(ApprovalPolicyChanges::class)->canReviewPolicyChanges($actor, $portal);
        abort_unless($access->allows($actor, ApprovalPolicyChanges::MANAGE) || $canReview, 403);

        return $this->inbox(ApprovalPolicyChanges::CATALOGUE_POLICY_CHANGE, $portal, $canReview, policyOperation: ApprovalPolicySources::CATALOGUE_EXPANSION);
    }

    private function inbox(string $operation, string $business, bool $canReview, ?string $policyOperation = null): JsonResponse
    {
        $actor = (string) Auth::id();
        $rows = DB::table('approval_policy_changes')->where(['business_id' => $business, 'operation' => $operation, 'status' => 'pending'])->orderBy('id')->get();
        $result = [];
        $changes = app(ApprovalPolicyChanges::class);
        foreach ($rows as $row) {
            $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            $eligible = $changes->inboxReviewer($row, $actor, $canReview && ($policyOperation === null
                || $changes->canReviewPolicyChanges($actor, $row->business_id)), policyReview: $policyOperation !== null);
            if ($row->requester_id !== $actor && ! $eligible) {
                continue;
            }
            $result[] = ['id' => $row->id, 'requester_id' => $row->requester_id, 'status' => $row->status,
                'stage' => (int) $row->stage, 'expires_at' => $row->expires_at, 'can_decide' => $changes->inboxCanDecide($row, $actor, $eligible),
                'payload' => array_diff_key($payload, ['beneficiaries' => true])];
        }

        return response()->json($result)->header('Cache-Control', 'no-store');
    }

    public function decidePolicy(Request $request, string $change, ApprovalPolicyChanges $changes): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        abort_unless($changes->canReviewPolicyChanges((string) Auth::id(), $this->installedPortal()), 403);
        $decision = $request->validate(['decision' => 'required|in:approve,reject'])['decision'];

        return response()->json($changes->decideCataloguePolicy((string) Auth::id(), $change, $decision))->header('Cache-Control', 'no-store');
    }

    public function decide(Request $request, string $change, ApprovalPolicyChanges $changes): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        abort_unless($changes->canReviewCatalogue((string) Auth::id()), 403);
        $decision = $request->validate(['decision' => 'required|in:approve,reject'])['decision'];

        return response()->json($changes->decideCatalogue((string) Auth::id(), $change, $decision))->header('Cache-Control', 'no-store');
    }
}
