<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Accounts\AccountLifecycle;
use App\Approval\ApprovalPolicyChanges;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class AccountLifecycleController
{
    public function __construct(private readonly AccountLifecycle $lifecycle) {}

    public function show(string $tenant, string $code, bool $provider = false): JsonResponse
    {
        abort_unless(Auth::check(), 401);

        return response()->json($this->lifecycle->show((string) Auth::id(), $tenant, $code, $provider))->header('Cache-Control', 'no-store');
    }

    public function transition(Request $request, string $tenant, string $code, ApprovalPolicyChanges $changes, bool $provider = false): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        $input = $request->validate([
            'state' => 'required|in:Active,Suspended,Deactivated,Terminated',
            'expected_state' => 'required|string|max:40',
            'reason' => 'required|string|max:500',
            'reviewers' => 'missing', 'independent_reviewers' => 'missing',
        ]);
        $actor = (string) Auth::id();
        abort_unless($this->lifecycle->canManage($actor, $provider), 403);
        if ($input['state'] === 'Active') {
            $result = $changes->submitAccountRestoration($actor, $tenant, $code, $input, $provider);

            return response()->json($result, ($result['status'] ?? null) === 'pending' ? 202 : 200)->header('Cache-Control', 'no-store');
        }

        return response()->json(DB::transaction(fn (): array => $this->lifecycle->restrict($actor, $tenant, $code, $input, $provider), attempts: 3));
    }

    public function approvals(string $tenant, string $code, ApprovalPolicyChanges $changes, bool $provider = false): JsonResponse
    {
        abort_unless(Auth::check(), 401);

        return response()->json($changes->accountRestorationInbox((string) Auth::id(), $tenant, $code, $provider))->header('Cache-Control', 'no-store');
    }

    public function decide(Request $request, string $tenant, string $code, string $change, ApprovalPolicyChanges $changes, bool $provider = false): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        $decision = $request->validate(['decision' => 'required|in:approve,reject'])['decision'];
        $result = $changes->decideAccountRestoration((string) Auth::id(), $tenant, $code, $change, $decision, $provider);

        return response()->json($result, $result['status'] === 'pending' ? 202 : 200)->header('Cache-Control', 'no-store');
    }

    public function showPortal(string $portal, string $code): JsonResponse
    {
        abort_unless(Auth::check(), 401);

        return response()->json($this->lifecycle->showPortal((string) Auth::id(), $portal, $code))->header('Cache-Control', 'no-store');
    }

    public function transitionPortal(Request $request, string $portal, string $code): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        $input = $request->validate(['state' => 'required|in:Suspended,Deactivated,Terminated', 'expected_state' => 'required|string|max:40', 'reason' => 'required|string|max:500']);
        abort_unless($input['state'] !== 'Active', 422);

        return response()->json(DB::transaction(fn (): array => $this->lifecycle->restrictPortal((string) Auth::id(), $portal, $code, $input), attempts: 3));
    }

    public function showProvider(string $provider, string $code): JsonResponse
    {
        return $this->show($provider, $code, true);
    }

    public function transitionProvider(Request $request, string $provider, string $code, ApprovalPolicyChanges $changes): JsonResponse
    {
        return $this->transition($request, $provider, $code, $changes, true);
    }

    public function providerApprovals(string $provider, string $code, ApprovalPolicyChanges $changes): JsonResponse
    {
        return $this->approvals($provider, $code, $changes, true);
    }

    public function decideProvider(Request $request, string $provider, string $code, string $change, ApprovalPolicyChanges $changes): JsonResponse
    {
        return $this->decide($request, $provider, $code, $change, $changes, true);
    }
}
