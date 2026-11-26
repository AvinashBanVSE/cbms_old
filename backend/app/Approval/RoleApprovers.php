<?php

declare(strict_types=1);

namespace App\Approval;

use App\Authorization\AuthorizationBoundary;
use App\Authorization\OrganizationBusinessRoles;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Resolve explicitly selected roles into candidate users, never into action authority. */
final class RoleApprovers
{
    /** @return list<string> */
    public static function roleIds(array $stages): array
    {
        $ids = [];
        foreach ($stages as $stage) {
            array_push($ids, ...($stage['reviewer_roles'] ?? []));
        }
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_STRING);

        return $ids;
    }

    /** Role selectors are candidates only; live operation-specific review authority is checked separately. */
    private static function allowedBusinesses(string $business, string $operation): array
    {
        $allowed = [$business];
        $kind = DB::table('business_identities')->where('id', $business)->value('kind');
        if (in_array($operation, ApprovalPolicySources::OPERATION_EDITOR_OPERATIONS, true) && in_array($kind, ['Shop', 'Distributor'], true)) {
            $parent = DB::table('business_identities as child')->join('business_identities as parent', 'parent.id', '=', 'child.parent_id')
                ->where('child.id', $business)->where('parent.kind', 'Organization')->value('parent.id');
            if ($parent !== null) {
                $allowed[] = $parent;
            }
        }
        if (is_string($kind) && ApprovalPolicySources::supportsKind($operation, $kind)
            && in_array($operation, ApprovalPolicySources::OPERATION_EDITOR_OPERATIONS, true)) {
            $portal = DB::table('portal_installation')->where('id', 1)->where('stage', 'ready')->value('portal_id');
            if ($portal !== null && DB::table('business_identities')->where(['id' => $portal, 'kind' => 'Main Portal'])->exists()) {
                $allowed[] = $portal;
            }
        }

        return $allowed;
    }

    /** One role ownership/applicability query for expansion and authoring discovery. */
    private static function selectableRoles(string $business, string $operation): Builder
    {
        return DB::table('organization_business_roles')->whereIn('business_id', self::allowedBusinesses($business, $operation))
            ->where('archived', false);
    }

    /** Discover selectable roles with at least one live independently eligible candidate. */
    public static function candidates(string $business, string $operation, string $search, callable $eligible): Paginator
    {
        $page = self::selectableRoles($business, $operation)
            ->when($search !== '', fn (Builder $query) => $query->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($search).'%']))
            ->orderBy('name')->orderBy('id')->simplePaginate(25, ['id', 'business_id', 'name as label']);
        $page->setCollection($page->getCollection()->filter(fn (object $role): bool => array_filter(self::members($role->id, $role->business_id), $eligible) !== [])->values());

        return $page;
    }

    private static function members(string $role, string $business): array
    {
        return AuthorizationBoundary::apply(OrganizationBusinessRoles::assignedRoles(null)->where('role.id', $role)->where('role.business_id', $business), 'role_entity', 'assignment.user_id')
            ->orderBy('assignment.user_id')->pluck('assignment.user_id')->unique()->values()->all();
    }

    /** Frozen request stages contain only distinct candidate user IDs. Callers must check action-specific eligibility. */
    public static function expand(string $business, string $operation, array $stages): array
    {
        $ids = self::roleIds($stages);
        if ($ids === []) {
            return array_map(fn (array $stage): array => ['reviewers' => $stage['reviewers'], 'required' => $stage['required']], $stages);
        }
        $members = [];
        foreach ($ids as $id) {
            $role = self::selectableRoles($business, $operation)->where('id', $id)->first();
            if ($role === null) {
                self::invalid();
            }
            $members[$id] = self::members($id, $role->business_id);
        }
        $resolved = [];
        foreach ($stages as $stage) {
            $reviewers = $stage['reviewers'];
            foreach ($stage['reviewer_roles'] ?? [] as $id) {
                array_push($reviewers, ...$members[$id]);
            }
            $reviewers = array_values(array_unique($reviewers));
            if (count($reviewers) < $stage['required']) {
                self::invalid();
            }
            $resolved[] = ['reviewers' => $reviewers, 'required' => $stage['required']];
        }

        return $resolved;
    }

    /** Include missing, archived and ineligible state without resolving a quorum: stale requests can be invalidated. */
    public static function fingerprint(array $stages): ?string
    {
        $ids = self::roleIds($stages);
        if ($ids === []) {
            return null;
        }
        $state = [];
        foreach ($ids as $id) {
            $role = DB::table('organization_business_roles')->where('id', $id)->first(['id', 'business_id', 'version', 'archived']);
            $members = DB::table('organization_role_assignments')->where('role_id', $id)->orderBy('user_id')->pluck('user_id')->all();
            $eligible = $role === null ? [] : self::members($id, $role->business_id);
            $entityVersion = $role === null ? null : DB::table('entity_authorization_versions')->where('business_id', $role->business_id)->value('version');
            $state[] = [$id, $role, $members, $eligible, $entityVersion];
        }

        return hash('sha256', json_encode($state, JSON_THROW_ON_ERROR));
    }

    private static function invalid(): never
    {
        throw ValidationException::withMessages(['approval' => 'The approver role is outside the permitted jurisdiction, unavailable, or has insufficient eligible reviewers.']);
    }
}
