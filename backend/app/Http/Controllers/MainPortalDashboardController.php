<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Approval\ApprovalPolicyChanges;
use App\Authorization\MainPortalAccess;
use App\Configuration\BusinessTimePresentation;
use App\Configuration\GlobalBusinessSettings;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Main Portal Dashboard (§5).
 *
 * A read-only projection of the installed Main Portal workspace, derived from the authoritative
 * backend data: authorized business-entity counts, pending approval requests relevant to the
 * acting User, and recent audit-trail activity. Each section is independently authorized; a
 * section the User cannot see is omitted rather than reported as zero.
 *
 * This never grants authority. Counts respect Main Portal authorization and business isolation,
 * and the acting User sees only approvals their existing eligibility permits them to view.
 */
final class MainPortalDashboardController
{
    public function __construct(
        private readonly MainPortalAccess $access,
        private readonly ApprovalPolicyChanges $policyChanges,
    ) {}

    public function __invoke(BusinessTimePresentation $presentation): JsonResponse
    {
        $user = Auth::id();
        abort_if($user === null, 401);
        $user = (string) $user;
        $portal = DB::table('portal_installation')->where('id', 1)->where('stage', 'ready')->value('portal_id');
        abort_unless(is_string($portal), 403);

        // Business-entity counts from the authoritative structure query, gated by the existing
        // Main Portal `business_structure.view` authority. The Owner always has this for the
        // installed Main Portal; a User without it receives no fabricated counts.
        $overview = $this->access->allows($user, 'business_structure.view') ? $this->overview() : null;

        // Pending approvals relevant to the acting User. Approval decisions remain governed by the
        // existing operation-specific reviewer eligibility, policy, scope, quorum and revalidation —
        // visibility here never confers decision authority.
        $pendingApprovals = $this->pendingApprovals($user, $portal);

        // Recent authorized activity from the existing Audit Trail mechanisms. Events are projected
        // through the same audited columns; no credentials or unrelated entity data are exposed.
        $recentActivity = $this->access->allows($user, 'audit_trail.view') ? $this->recentActivity() : null;

        return response()->json([
            'context' => ['business_id' => $portal, 'kind' => 'Main Portal'],
            'business_overview' => $overview,
            'pending_approvals' => $pendingApprovals,
            'recent_activity' => $recentActivity,
            'presentation' => [
                'clock' => $presentation->resolve($portal, $portal)['effective']['clock'],
                'date_format' => $presentation->resolve($portal, $portal, 'date_format')['effective']['date_format'],
                'currency' => GlobalBusinessSettings::STABLE_CORE['currency'],
            ],
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * Authorized counts per Business Entity kind for the installed Main Portal.
     *
     * @return array<string, int>
     */
    private function overview(): array
    {
        $kinds = ['Sub-Portal', 'Organization', 'Distributor', 'Shop'];
        $counts = DB::table('business_identities')->whereIn('kind', $kinds)->selectRaw('kind, COUNT(*) as total')->groupBy('kind')->pluck('total', 'kind');

        return [
            'sub_portals' => (int) $counts->get('Sub-Portal', 0),
            'organizations' => (int) $counts->get('Organization', 0),
            'distributors' => (int) $counts->get('Distributor', 0),
            'shops' => (int) $counts->get('Shop', 0),
        ];
    }

    /**
     * Pending Main Portal approval requests. Only typed requests bound to the installed Main Portal
     * that the acting User's existing eligibility exposes are returned.
     *
     * @return list<array<string, mixed>>
     */
    private function pendingApprovals(string $user, string $portal): array
    {
        $rows = DB::table('approval_policy_changes')
            ->where('business_id', $portal)
            ->where('status', 'pending')
            ->orderByDesc('created_at')
            ->limit(8)
            ->get(['id', 'operation', 'business_id', 'requester_id', 'status', 'created_at', 'payload', 'stages', 'votes', 'stage', 'expires_at']);

        return $rows->filter(fn (object $row): bool => $this->canViewApproval($user, $row))->values()->map(fn (object $row): array => [
            'id' => $row->id,
            'operation' => $row->operation,
            'requester_id' => $row->requester_id,
            'can_decide' => $this->policyChanges->inboxCanDecide($row, $user, $this->canViewApproval($user, $row)),
            'created_at' => CarbonImmutable::parse($row->created_at, 'UTC')->utc()->toISOString(),
        ])->all();
    }

    /**
     * Whether the acting User can view this approval request, derived from the existing eligibility
     * predicate so dashboard visibility matches the authoritative approval inbox.
     */
    private function canViewApproval(string $user, object $row): bool
    {
        $eligible = $this->policyChanges->inboxReviewer($row, $user);
        $isRequester = $row->requester_id === $user;

        return $eligible || $isRequester;
    }

    /**
     * Recent audit-trail activity for the installed Main Portal.
     *
     * @return list<array<string, mixed>>
     */
    private function recentActivity(): array
    {
        $events = DB::table('portal_events')->orderByDesc('recorded_at')->orderByDesc('id')->limit(6)
            ->get(['id', 'action', 'actor_id', 'subject_id', 'recorded_at']);

        return $events->map(static fn (object $event): array => [
            'action' => $event->action,
            'subject_id' => $event->subject_id,
            'recorded_at' => CarbonImmutable::parse($event->recorded_at, 'UTC')->utc()->toISOString(),
        ])->all();
    }
}
