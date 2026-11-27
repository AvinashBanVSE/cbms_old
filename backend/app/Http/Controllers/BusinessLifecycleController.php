<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Approval\ApprovalPolicyChanges;
use App\Approval\BusinessClosureApproval;
use App\Authorization\MainPortalAccess;
use App\Domain\BusinessLifecycle;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class BusinessLifecycleController
{
    public function __construct(private readonly MainPortalAccess $access, private readonly BusinessClosureApproval $closure) {}

    /** Discover lifecycle targets using effective action authority or a visible pending review. */
    public function targets(Request $request): JsonResponse
    {
        $input = $request->validate(['search' => 'nullable|string|max:100']);
        $actor = (string) Auth::id();
        $canExecute = $this->access->allows($actor, BusinessClosureApproval::EXECUTE);
        $canManage = $this->access->allows($actor, BusinessClosureApproval::MANAGE);
        $canReview = $this->access->allows($actor, BusinessClosureApproval::REVIEW);
        $policies = app(ApprovalPolicyChanges::class);
        $query = DB::table('business_identities')->whereIn('kind', BusinessLifecycle::KINDS)
            ->when(! empty($input['search']), fn ($query) => $query->whereRaw('LOWER(professional_name) LIKE ?', ['%'.mb_strtolower($input['search']).'%']));
        $transitionTargets = DB::table('business_closure_approvals')->where('status', 'pending')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->select('business_id');
        if (! $canExecute && ! $canManage) {
            $query->where(function ($visible) use ($transitionTargets, $canReview): void {
                $visible->whereIn('id', DB::table('approval_policy_changes')->where(['operation' => ApprovalPolicyChanges::LIFECYCLE_POLICY_CHANGE, 'status' => 'pending'])->select('business_id'));
                if ($canReview) {
                    $visible->orWhereIn('id', $transitionTargets);
                }
            });
        }
        $page = Paginator::resolveCurrentPage();
        $rows = [];
        $seen = 0;
        foreach ($query->select('id', 'professional_name', 'kind')->lazyById(100) as $entity) {
            if (! $canExecute && ! $canManage
                && ! ($canReview && $this->visibleTransitions($entity->id, $actor, true, false)->valid())
                && $policies->lifecyclePolicyInbox($actor, $entity->id, 1) === []) {
                continue;
            }
            if ($seen++ < ($page - 1) * 30) {
                continue;
            }
            $rows[] = [...(array) $entity, 'can_execute' => $canExecute, 'can_configure_closure' => $canManage,
                'policy_states' => $canManage ? BusinessClosureApproval::TARGET_STATES : []];
            if (count($rows) === 31) {
                break;
            }
        }

        return response()->json(new Paginator($rows, 30, $page, ['path' => Paginator::resolveCurrentPath()]))->header('Cache-Control', 'no-store');
    }

    public function show(string $business): JsonResponse
    {
        $this->access->requirePermission(BusinessClosureApproval::EXECUTE);
        $entity = DB::table('business_identities')->where('id', $business)->whereIn('kind', BusinessLifecycle::KINDS)->first();
        abort_if($entity === null, 404);

        return response()->json([
            'state' => $entity->operational_state, 'version' => $entity->lifecycle_version,
            'allowed_transitions' => BusinessLifecycle::TRANSITIONS[$entity->operational_state] ?? [],
            'can_configure_closure' => $this->access->allows((string) Auth::id(), BusinessClosureApproval::MANAGE),
        ])->header('Cache-Control', 'no-store');
    }

    public function transition(Request $request, string $business): JsonResponse
    {
        $this->access->requirePermission(BusinessClosureApproval::EXECUTE);
        $input = $request->validate([
            'operation_id' => 'required|uuid',
            'expected_version' => 'required|integer|min:0',
            'state' => 'required|string|max:32',
            'verification_confirmed' => 'sometimes|boolean',
            'reviewers' => 'missing', 'independent_reviewers' => 'missing',
            'reason' => 'required|string|max:500',
        ]);

        $input['expected_version'] = (int) $input['expected_version'];
        $result = $this->closure->request($business, (string) Auth::id(), $input);

        return response()->json($result, ($result['status'] ?? null) === 'pending' ? 202 : 200);
    }

    public function showClosurePolicy(Request $request, string $business): JsonResponse
    {
        $input = $request->validate(['target_state' => ['sometimes', 'required', Rule::in(BusinessClosureApproval::TARGET_STATES)]]);

        return response()->json($this->closure->configuration($business, (string) Auth::id(), $input['target_state'] ?? 'Closed'))->header('Cache-Control', 'no-store');
    }

    public function reviewerRoles(Request $request, string $business): JsonResponse
    {
        $input = $request->validate(['search' => 'nullable|string|max:100']);

        return response()->json($this->closure->reviewerRoles($business, (string) Auth::id(), $input['search'] ?? ''))
            ->header('Cache-Control', 'no-store');
    }

    public function closurePolicy(Request $request, string $business): JsonResponse
    {
        $this->access->requirePermission(BusinessClosureApproval::MANAGE);
        $result = $this->closure->configure($business, (string) Auth::id(), $request->all());

        return response()->json($result, ($result['status'] ?? null) === 'pending' ? 202 : 200);
    }

    public function pendingClosures(string $business): JsonResponse
    {
        $actor = (string) Auth::id();
        $canReview = $this->access->allows($actor, BusinessClosureApproval::REVIEW);
        $canExecute = $this->access->allows($actor, BusinessClosureApproval::EXECUTE);
        $canManage = $this->access->allows($actor, BusinessClosureApproval::MANAGE);
        $policies = app(ApprovalPolicyChanges::class);
        abort_unless($canReview || $canExecute || $canManage || $policies->canReviewPolicyChanges($actor, $business), 403);
        $entity = DB::table('business_identities')->where('id', $business)->whereIn('kind', BusinessLifecycle::KINDS)->first(['lifecycle_version']);
        abort_if($entity === null, 404);
        $page = Paginator::resolveCurrentPage();
        $limit = $page * 30 + 1;
        $transitions = collect();
        foreach ($this->visibleTransitions($business, $actor, $canReview, $canExecute) as $row) {
            $command = json_decode($row->command, true, flags: JSON_THROW_ON_ERROR);
            $transitions->push(['id' => $row->id, 'reason' => $command['reason'], 'target_state' => $command['state'],
                'stage' => (int) $row->stage,
                'can_decide' => $this->closure->inboxCanDecide($row, $actor, $canReview, (int) $entity->lifecycle_version),
                'can_withdraw' => $canExecute && $row->requester_id === $actor, 'request_kind' => BusinessClosureApproval::TRANSITION_REQUEST, 'expires_at' => $row->expires_at]);
            if ($transitions->count() >= $limit) {
                break;
            }
        }
        $rows = $transitions->concat($policies->lifecyclePolicyInbox($actor, $business, $limit))->sortBy('id')->values();
        $approvals = new Paginator($rows->slice(($page - 1) * 30, 31)->values(), 30, $page, ['path' => Paginator::resolveCurrentPath()]);
        $approvals->through(function (array $row): array {
            $row['expires_at'] = $row['expires_at'] === null ? null : CarbonImmutable::parse($row['expires_at'])->toISOString();

            return $row;
        });

        return response()->json($approvals)->header('Cache-Control', 'no-store');
    }

    private function visibleTransitions(string $business, string $actor, bool $canReview, bool $canExecute): \Generator
    {
        foreach (DB::table('business_closure_approvals')->where(['business_id' => $business, 'status' => 'pending'])
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))->lazyById(100) as $row) {
            if ($this->closure->visibleTransition($row, $actor, $canReview, $canExecute)) {
                yield $row;
            }
        }
    }

    public function decideClosure(Request $request, string $business, string $approval): JsonResponse
    {
        $input = $request->validate(['decision' => 'required|in:approve,reject,withdraw']);
        $result = $this->closure->decide($business, $approval, (string) Auth::id(), $input['decision']);

        if (in_array($result['status'], ['expired', 'stale', 'invalidated'], true)) {
            return response()->json([...$result, 'message' => 'This lifecycle request is no longer valid.'], 409);
        }

        return response()->json($result);
    }
}
