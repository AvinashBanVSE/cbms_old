<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Approval\ApprovalPolicyChanges;
use App\Approval\ApprovalPolicySources;
use App\Authorization\MappingAccessChanges;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

final class OrganizationAccessController
{
    public function __construct(private readonly MappingAccessChanges $writer, private readonly ApprovalPolicyChanges $changes) {}

    public function show(string $tenant, string $code, string $business): JsonResponse
    {
        abort_unless(Auth::check(), 401);

        return response()->json($this->writer->show((string) Auth::id(), $tenant, $code, $business))->header('Cache-Control', 'no-store');
    }

    public function update(Request $request, string $tenant, string $code, string $business): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        $input = $request->validate([
            'associated' => 'required|boolean', 'in_scope' => 'required|boolean',
            'actions' => 'present|array|list|max:'.MappingAccessChanges::maxDirectActions(), 'actions.*' => 'required|string|distinct',
            'reason' => 'sometimes|required|string|max:500', 'independent_reviewers' => 'missing', 'reviewers' => 'missing',
        ]);
        $result = $this->changes->submitMappingAccess((string) Auth::id(), ApprovalPolicySources::DIRECT_ACCESS, $tenant, $business, $code, $input);

        return response()->json($result, ($result['status'] ?? null) === 'pending' ? 202 : 200)->header('Cache-Control', 'no-store');
    }

    public function approvals(string $tenant, string $code, string $business): JsonResponse
    {
        abort_unless(Auth::check(), 401);

        return response()->json($this->changes->mappingAccessInbox((string) Auth::id(), ApprovalPolicySources::DIRECT_ACCESS, $tenant, $business, $code))->header('Cache-Control', 'no-store');
    }

    public function decide(Request $request, string $tenant, string $code, string $business, string $change): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        $decision = $request->validate(['decision' => 'required|in:approve,reject'])['decision'];
        $result = $this->changes->decideMappingAccess((string) Auth::id(), ApprovalPolicySources::DIRECT_ACCESS, $tenant, $business, $code, $change, $decision);

        return response()->json($result, $result['status'] === 'pending' ? 202 : 200)->header('Cache-Control', 'no-store');
    }
}
