<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Authorization\ScopeAdministration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class ScopeAdministrationController
{
    public function __construct(private readonly ScopeAdministration $scopes) {}

    private function actor(): string
    {
        abort_unless(Auth::check(), 401);

        return (string) Auth::id();
    }

    private function user(string $code): string
    {
        $id = DB::table('users')->where('code', $code)->value('id');
        abort_if($id === null, 404, 'User not found.');

        return (string) $id;
    }

    public function anchors(Request $request): JsonResponse
    {
        $data = $request->validate(['search' => 'nullable|string|max:100']);

        return response()->json($this->scopes->anchors($this->actor(), $data['search'] ?? ''))->header('Cache-Control', 'no-store');
    }

    public function show(string $code): JsonResponse
    {
        $actor = $this->actor();

        return response()->json($this->scopes->show($actor, $this->user($code)))->header('Cache-Control', 'no-store');
    }

    public function request(Request $request, string $code): JsonResponse
    {
        $actor = $this->actor();
        $data = $request->validate([
            'selector' => 'required|in:self,selected,snapshot,future',
            'targets' => 'present|array|list', 'targets.*' => 'required|uuid|distinct',
            'exclusions' => 'present|array|list', 'exclusions.*' => 'required|uuid|distinct',
            'kinds' => 'present|array|list', 'kinds.*' => 'required|string|distinct|in:Organization,Distributor,Shop',
            'expected_version' => 'required|integer|min:0', 'reason' => 'required|string|max:1000',
            'reviewers' => 'missing', 'independent_reviewers' => 'missing',
        ]);
        $result = $this->scopes->request($actor, $this->user($code), $data);

        return response()->json($result, ($result['status'] ?? null) === 'pending' ? 202 : 200);
    }

    public function pending(string $anchor): JsonResponse
    {
        return response()->json($this->scopes->pending($this->actor(), $anchor))->header('Cache-Control', 'no-store');
    }

    public function decide(Request $request, string $anchor, string $change): JsonResponse
    {
        $actor = $this->actor();
        $data = $request->validate(['decision' => 'required|in:approve,reject']);

        return response()->json($this->scopes->decide($actor, $anchor, $change, $data['decision']));
    }

    public function exclude(Request $request, string $code): JsonResponse
    {
        $actor = $this->actor();
        $data = $request->validate(['business_id' => 'required|uuid', 'expected_version' => 'required|integer|min:0', 'reason' => 'required|string|max:1000']);

        return response()->json($this->scopes->exclude($actor, $this->user($code), $data['business_id'], (int) $data['expected_version'], $data['reason']));
    }
}
