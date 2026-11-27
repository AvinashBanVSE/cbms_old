<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Authorization\ClearanceAdministration;
use App\Authorization\ClearanceChanges;
use App\Authorization\DenyExceptions;
use App\Authorization\EffectiveGrants;
use App\Authorization\EntityRoleAccess;
use App\Authorization\EntityRoles;
use App\Authorization\MainPortalAccess;
use App\Authorization\PermissionCatalogue;
use App\Authorization\RestrictionChanges;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class EntityRoleController
{
    public function __construct(private readonly EntityRoles $roles) {}

    public function contexts(Request $request): JsonResponse
    {
        $actor = $this->actor();
        $data = $request->validate(['search' => 'nullable|string|max:100']);
        $access = app(EntityRoleAccess::class);
        $portal = app(MainPortalAccess::class);
        $permissions = ['entity_roles.manage', 'authorization_scope.manage', EntityRoleAccess::SCOPE_REVIEW_PERMISSION, 'data_clearance.manage', ...array_values(EntityRoleAccess::CLEARANCE_REVIEW_PERMISSIONS), ...array_values(EntityRoleAccess::ROLE_REVIEW_PERMISSIONS), ...array_values(EntityRoleAccess::RESTRICTION_REVIEW_PERMISSIONS)];
        $global = $access->portal($actor) || $portal->allows($actor, 'authorization_scope.manage') || $portal->allows($actor, EntityRoleAccess::SCOPE_REVIEW_PERMISSION);
        foreach ([...array_values(EntityRoleAccess::ROLE_REVIEW_PERMISSIONS), ...array_values(EntityRoleAccess::RESTRICTION_REVIEW_PERMISSIONS)] as $permission) {
            $global = $global || $portal->allows($actor, $permission);
        }
        $query = DB::table('business_identities as entity');
        if (! $global) {
            $query->where(fn ($visible) => $visible
                ->whereIn('entity.id', EffectiveGrants::for($actor, null)->whereIn('grant.action', $permissions)->select('grant.business_id'))
                ->orWhereIn('entity.id', $access->parentManagedChildren($actor))
                ->orWhere(function ($children) use ($access, $actor): void {
                    foreach ([...array_values(EntityRoleAccess::ROLE_REVIEW_PERMISSIONS), ...array_values(EntityRoleAccess::RESTRICTION_REVIEW_PERMISSIONS)] as $permission) {
                        $children->orWhereIn('entity.id', $access->parentReviewAuthority($actor, $permission));
                    }
                }));
        }
        if (! empty($data['search'])) {
            $query->whereRaw('LOWER(entity.professional_name) LIKE ?', ['%'.mb_strtolower($data['search']).'%']);
        }

        return response()->json($query->orderBy('entity.professional_name')->orderBy('entity.id')->simplePaginate(30, ['entity.id', 'entity.professional_name', 'entity.kind']))->header('Cache-Control', 'no-store');
    }

    public function catalogue(string $business): JsonResponse
    {
        $actor = $this->actor();
        $entity = $this->roles->requireManager($actor, $business);
        $access = app(EntityRoleAccess::class);
        $actions = PermissionCatalogue::actions($entity->kind, assignable: true);
        $labels = PermissionCatalogue::labelsForKind($entity->kind);

        return response()->json(['data' => array_values(array_filter($actions, fn (string $action): bool => $access->canGrant($actor, $business, [$action]))),
            'removable' => array_values(array_filter(PermissionCatalogue::actions($entity->kind), fn (string $action): bool => $access->canRevokeRole($actor, $business, [$action]))),
            // Deny governs any kind-applicable permission, not only assignable ones: restrictions
            // target retained effective grants too, so creation lists every active action.
            'deniable' => PermissionCatalogue::actions($entity->kind),
            'can_set_grant_limits' => $access->canSetGrantLimits($actor, $business), 'labels' => (object) $labels,
            'inactive' => PermissionCatalogue::inactiveCodes(array_keys($labels))])->header('Cache-Control', 'no-store');
    }

    public function assignments(string $business, string $role): JsonResponse
    {
        $this->roles->requireManager($this->actor(), $business);
        $this->roles->role($business, $role);

        return response()->json(DB::table('organization_role_assignments as assignment')->join('users as user', 'user.id', '=', 'assignment.user_id')->where('assignment.role_id', $role)->orderBy('user.code')->simplePaginate(30, ['user.code']))->header('Cache-Control', 'no-store');
    }

    public function index(string $business): JsonResponse
    {
        $this->roles->requireManager($this->actor(), $business);
        $roles = DB::table('organization_business_roles')->where(['business_id' => $business])->orderBy('name')->orderBy('id')->simplePaginate(30);
        $roles->through(fn (object $role): array => [...(array) $role, ...$this->roles->contents($role->id)]);

        return response()->json($roles)->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, string $business): JsonResponse
    {
        return $this->save($request, $business);
    }

    public function update(Request $request, string $business, string $role): JsonResponse
    {
        $actor = $this->actor();
        $this->roles->requireManager($actor, $business);
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'actions' => 'present|array|list', 'actions.*' => 'required|string|distinct',
            'grant_actions' => 'present|array|list', 'grant_actions.*' => 'required|string|distinct',
            'expected_version' => 'required|integer|min:1',
            'reviewers' => 'missing', 'independent_reviewers' => 'missing',
        ]);
        $result = $this->roles->update($actor, $business, $role, $data);

        // A direct edit of an unassigned role returns the role; an assigned-role edit enters the
        // approval workflow, so it is Accepted rather than Done.
        return response()->json($result, ($result['status'] ?? null) === 'pending' ? 202 : 200);
    }

    private function save(Request $request, string $business, ?string $role = null): JsonResponse
    {
        $actor = $this->actor();
        $this->roles->requireManager($actor, $business);
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'actions' => 'present|array|list', 'actions.*' => 'required|string|distinct',
            'grant_actions' => 'present|array|list', 'grant_actions.*' => 'required|string|distinct',
            'expected_version' => ($role === null ? 'sometimes' : 'required').'|integer|min:1',
        ]);
        try {
            $result = $this->roles->save($actor, $business, $data, $role);
        } catch (UniqueConstraintViolationException) {
            abort(409, 'This role name already exists in this entity.');
        }

        return response()->json($result, $role === null ? 201 : 200);
    }

    public function copy(Request $request, string $business): JsonResponse
    {
        $actor = $this->actor();
        $this->roles->requireManager($actor, $business);
        $data = $request->validate([
            'source_business' => 'required|uuid', 'source_role' => 'required|uuid',
            'name' => 'required|string|max:100', 'expected_version' => 'required|integer|min:1',
        ]);
        try {
            $result = $this->roles->copy($actor, $business, $data['source_business'], $data['source_role'], $data['name'], (int) $data['expected_version']);
        } catch (UniqueConstraintViolationException) {
            abort(409, 'This role name already exists in this entity.');
        }

        return response()->json($result, 201);
    }

    public function assign(Request $request, string $business, string $role): JsonResponse
    {
        $actor = $this->actor();
        $this->roles->requireManager($actor, $business);
        $data = $request->validate([
            'code' => 'required|regex:/^[A-Z]{2}[0-9]{4}$/', 'expected_version' => 'required|integer|min:1',
            'reviewers' => 'missing', 'independent_reviewers' => 'missing',
        ]);
        $user = DB::table('users')->where('code', $data['code'])->value('id');
        abort_if($user === null, 422, 'Choose an eligible user.');
        $result = $this->roles->assign($actor, $business, $role, $user, (int) $data['expected_version']);

        return response()->json($result, isset($result['status']) ? 202 : 200);
    }

    public function revoke(Request $request, string $business, string $role): JsonResponse
    {
        $actor = $this->actor();
        $this->roles->requireManager($actor, $business);
        $data = $request->validate(['code' => 'required|regex:/^[A-Z]{2}[0-9]{4}$/', 'reason' => 'required|string|max:1000', 'emergency' => 'sometimes|boolean', 'reviewers' => 'missing', 'independent_reviewers' => 'missing']);
        $user = DB::table('users')->where('code', $data['code'])->value('id');
        abort_if($user === null, 422);
        $result = $this->roles->revoke($actor, $business, $role, $user, $data['reason'], (bool) ($data['emergency'] ?? false));

        return response()->json($result, ($result['status'] ?? null) === 'pending' ? 202 : 200);
    }

    public function denies(string $business): JsonResponse
    {
        $this->roles->requireManager($this->actor(), $business);

        // user_code is surfaced for administration screens; authorization still binds the
        // restriction by the deny row id, never by a caller-supplied code.
        $denies = DB::table('entity_permission_denies as deny')
            ->join('users as beneficiary', 'beneficiary.id', '=', 'deny.user_id')
            ->where('deny.business_id', $business)
            ->orderBy('deny.id')
            ->get(['deny.*', 'beneficiary.code as user_code']);

        return response()->json(['data' => $denies])->header('Cache-Control', 'no-store');
    }

    public function deny(Request $request, string $business): JsonResponse
    {
        $data = $request->validate([
            'user_id' => 'required|uuid', 'action' => 'required|string', 'reason' => 'required|string|max:1000',
            'expires_at' => 'nullable|date|after:now',
        ]);

        return response()->json($this->roles->deny($this->actor(), $business, $data['user_id'], $data['action'], $data['reason'], $data['expires_at'] ?? null), 201);
    }

    public function removeDeny(Request $request, string $business, string $deny): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:1000', 'reviewers' => 'missing', 'independent_reviewers' => 'missing']);
        $result = $this->roles->removeDeny($this->actor(), $business, $deny, $data['reason']);

        return response()->json($result, ($result['status'] ?? null) === 'pending' ? 202 : 200);
    }

    public function scheduleDenyExpiry(Request $request, string $business, string $deny): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:1000', 'expires_at' => 'required|date|after:now', 'reviewers' => 'missing', 'independent_reviewers' => 'missing']);
        $result = app(RestrictionChanges::class)->request($this->actor(), $business, $deny, 'expiry', ['reason' => $data['reason'], 'expires_at' => $data['expires_at']]);

        return response()->json($result, ($result['status'] ?? null) === 'pending' ? 202 : 200);
    }

    public function denyExceptions(string $business): JsonResponse
    {
        $this->roles->requireManager($this->actor(), $business);

        $page = DB::table('entity_deny_exceptions')->where('business_id', $business)->orderBy('id')->simplePaginate(30);
        $targets = DB::table('entity_deny_exception_targets')->whereIn('exception_id', $page->getCollection()->pluck('id'))
            ->orderBy('target_id')->get()->groupBy('exception_id');
        $page->through(fn (object $row) => [...(array) $row, 'target_ids' => ($targets->get($row->id) ?? collect())->pluck('target_id')->all()]);

        return response()->json($page)->header('Cache-Control', 'no-store');
    }

    public function requestDenyException(Request $request, string $business): JsonResponse
    {
        $data = $request->validate([
            ...DenyExceptions::rules(),
            'user_id' => 'required|uuid',
            'reviewers' => 'missing', 'independent_reviewers' => 'missing',
        ]);
        $user = $data['user_id'];
        unset($data['user_id']);

        $result = app(DenyExceptions::class)->save($this->actor(), $business, $user, $data);

        return response()->json($result, ($result['status'] ?? null) === 'pending' ? 202 : 200);
    }

    public function revokeDenyException(Request $request, string $business, string $exception): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:1000']);
        app(DenyExceptions::class)->remove($this->actor(), $business, $exception, $data['reason']);

        return response()->json(['active' => false]);
    }

    public function clearanceBusinesses(Request $request): JsonResponse
    {
        $data = $request->validate(['source' => 'required|in:user,role', 'search' => 'nullable|string|max:100']);

        return response()->json(app(ClearanceChanges::class)->businesses($this->actor(), $data['source'] === 'role', $data['search'] ?? ''))->header('Cache-Control', 'no-store');
    }

    public function denyCandidates(Request $request, string $business): JsonResponse
    {
        $data = $request->validate(['search' => 'nullable|string|max:100']);

        return response()->json($this->roles->denyCandidates($this->actor(), $business, $data['search'] ?? ''))->header('Cache-Control', 'no-store');
    }

    public function clearanceCandidates(Request $request, string $business): JsonResponse
    {
        $data = $request->validate(['source' => 'required|in:user,role', 'search' => 'nullable|string|max:100']);

        return response()->json(app(ClearanceChanges::class)->candidates($this->actor(), $business, $data['source'] === 'role', $data['search'] ?? ''))->header('Cache-Control', 'no-store');
    }

    public function clearanceGrants(Request $request, string $business): JsonResponse
    {
        $data = $request->validate(['source' => 'required|in:user,role']);

        return response()->json(app(ClearanceAdministration::class)->grants($this->actor(), $business, $data['source'] === 'role'))->header('Cache-Control', 'no-store');
    }

    public function requestClearance(Request $request, string $business): JsonResponse
    {
        $data = $request->validate(['user_id' => 'required|uuid', 'reason' => 'required|string|max:1000', 'reviewers' => 'missing', 'independent_reviewers' => 'missing']);

        $result = app(ClearanceChanges::class)->request($this->actor(), $business, $data['user_id'], $data['reason']);

        return response()->json($result, ($result['status'] ?? null) === 'pending' ? 202 : 200);
    }

    public function requestRoleClearance(Request $request, string $business): JsonResponse
    {
        $data = $request->validate(['role_id' => 'required|uuid', 'reason' => 'required|string|max:1000', 'reviewers' => 'missing', 'independent_reviewers' => 'missing']);

        $result = app(ClearanceChanges::class)->requestRole($this->actor(), $business, $data['role_id'], $data['reason']);

        return response()->json($result, ($result['status'] ?? null) === 'pending' ? 202 : 200);
    }

    public function roleClearanceApprovals(string $business): JsonResponse
    {
        return $this->clearanceInbox($business, true);
    }

    public function roleClearanceDecision(Request $request, string $business, string $change): JsonResponse
    {
        $data = $request->validate(['decision' => 'required|in:approve,reject']);

        return response()->json(app(ClearanceChanges::class)->decide($this->actor(), $business, $change, $data['decision'], true));
    }

    public function clearanceApprovals(string $business): JsonResponse
    {
        return $this->clearanceInbox($business, false);
    }

    private function clearanceInbox(string $business, bool $role): JsonResponse
    {
        $rows = app(ClearanceChanges::class)->pending($this->actor(), $business, $role);
        $fields = array_flip(['id', 'target_label', 'requester_code', 'beneficiary_codes', 'reason', 'stage', 'stage_count', 'expires_at', 'can_decide']);

        return response()->json(['data' => array_map(fn (array $row): array => array_intersect_key($row, $fields), $rows)])->header('Cache-Control', 'no-store');
    }

    public function clearanceDecision(Request $request, string $business, string $change): JsonResponse
    {
        $data = $request->validate(['decision' => 'required|in:approve,reject']);

        return response()->json(app(ClearanceChanges::class)->decide($this->actor(), $business, $change, $data['decision']));
    }

    public function revokeClearance(Request $request, string $business, string $source, string $grant): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:1000']);
        app(ClearanceAdministration::class)->revoke($this->actor(), $business, $source, $grant, $data['reason']);

        return response()->json(['revoked' => true]);
    }

    public function restrictionApprovals(string $business): JsonResponse
    {
        return response()->json(['data' => app(RestrictionChanges::class)->pending($this->actor(), $business)])->header('Cache-Control', 'no-store');
    }

    public function restrictionDecision(Request $request, string $business, string $change): JsonResponse
    {
        $data = $request->validate(['decision' => 'required|in:approve,reject']);

        return response()->json(app(RestrictionChanges::class)->decide($this->actor(), $business, $change, $data['decision']));
    }

    public function approvals(string $business): JsonResponse
    {
        $actor = $this->actor();
        $access = app(EntityRoleAccess::class);
        $manager = $access->manages($actor, $business);
        $reviewOperations = array_values(array_filter(array_keys(EntityRoleAccess::ROLE_REVIEW_PERMISSIONS),
            fn (string $operation): bool => $access->roleReviewAuthority($actor, $business, $operation)));
        abort_unless($manager || $reviewOperations !== [], 403);
        $requests = DB::table('entity_role_changes as change')
            ->join('organization_business_roles as role', 'role.id', '=', 'change.role_id')
            ->join('users as requester', 'requester.id', '=', 'change.requester_id')
            ->leftJoin('users as beneficiary', 'beneficiary.id', '=', 'change.user_id')
            ->where('role.business_id', $business)->where('change.status', 'pending')
            ->where(fn ($live) => $live->whereNull('change.expires_at')->orWhere('change.expires_at', '>', now()))
            ->where(function ($visible) use ($actor, $manager, $reviewOperations): void {
                $visible->whereRaw('1 = 0');
                if ($manager) {
                    $visible->orWhere('change.requester_id', $actor);
                }
                if ($reviewOperations !== []) {
                    $visible->orWhere(fn ($review) => $review->whereIn('change.operation', $reviewOperations)
                        ->whereExists(fn ($query) => $query->selectRaw('1')->from('entity_role_reviewers as reviewer')
                            ->whereColumn('reviewer.change_id', 'change.id')->whereColumn('reviewer.stage', 'change.stage')->where('reviewer.user_id', $actor)));
                }
            });

        $page = $requests->orderBy('change.id')->simplePaginate(30, ['change.*', 'role.name as role_name', 'requester.code as requester_code', 'beneficiary.code as user_code']);
        $kind = DB::table('business_identities')->where('id', $business)->value('kind');
        $labels = is_string($kind) ? PermissionCatalogue::labelsForKind($kind) : [];
        $page->setCollection($page->getCollection()->filter(fn (object $change): bool => ($manager && $change->requester_id === $actor)
            || $this->roles->canDecide($actor, $business, $change))->values());
        $page->through(function (object $change) use ($actor, $business, $labels): array {
            $row = (array) $change;
            $row['stages'] = json_decode($change->stages, true, flags: JSON_THROW_ON_ERROR);
            $row['edit_payload'] = $change->edit_payload === null ? null : json_decode($change->edit_payload, true, flags: JSON_THROW_ON_ERROR);
            $actions = $row['edit_payload'] === null ? [] : [...$row['edit_payload']['actions'], ...$row['edit_payload']['grant_actions']];
            $row['permission_labels'] = (object) array_intersect_key($labels, array_fill_keys($actions, true));
            $row['stage'] = (int) $change->stage;
            $row['role_version'] = (int) $change->role_version;
            $row['can_decide'] = $this->roles->canDecide($actor, $business, $change);

            return $row;
        });

        return response()->json($page)->header('Cache-Control', 'no-store');
    }

    public function decide(Request $request, string $business, string $change): JsonResponse
    {
        $data = $request->validate(['decision' => 'required|in:approve,reject']);

        return response()->json($this->roles->decide($this->actor(), $business, $change, $data['decision']));
    }

    private function actor(): string
    {
        abort_unless(Auth::check(), 401);

        return (string) Auth::id();
    }
}
