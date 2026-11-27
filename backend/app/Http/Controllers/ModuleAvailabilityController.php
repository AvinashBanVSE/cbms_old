<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Authorization\MainPortalAccess;
use App\Commercial\ModuleAvailability;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class ModuleAvailabilityController
{
    public function __construct(private readonly MainPortalAccess $portal, private readonly ModuleAvailability $modules) {}

    public function index(): JsonResponse
    {
        $this->portal->requirePermission('commercial.manage');

        return response()->json(['data' => $this->modules->catalogue((string) Auth::id())])->header('Cache-Control', 'no-store');
    }

    public function businesses(Request $request): JsonResponse
    {
        $this->portal->requirePermission('commercial.manage');
        $search = $request->validate(['search' => 'sometimes|nullable|string|max:100'])['search'] ?? '';

        return response()->json(DB::table('business_identities')->whereIn('kind', ['Organization', 'Distributor', 'Shop'])
            ->when($search !== '', fn ($query) => $query->whereRaw('LOWER(professional_name) LIKE ?', ['%'.mb_strtolower($search).'%']))
            ->orderBy('professional_name')->orderBy('id')->simplePaginate(25, ['id', 'professional_name', 'kind']))->header('Cache-Control', 'no-store');
    }

    public function overrides(string $business): JsonResponse
    {
        $this->portal->requirePermission('commercial.manage');

        return response()->json(['data' => $this->modules->overrides((string) Auth::id(), $business)])->header('Cache-Control', 'no-store');
    }

    public function availability(Request $request, string $module, string $kind): JsonResponse
    {
        $this->portal->requirePermission('commercial.manage');
        $input = $request->validate(['available' => 'required|boolean', 'expected_version' => 'required|integer|min:1', 'reason' => 'required|string|max:1000']);
        $result = $this->modules->setAvailability((string) Auth::id(), $module, $kind, (bool) $input['available'], (int) $input['expected_version'], $input['reason']);

        return response()->json($result, ($result['status'] ?? null) === 'pending' ? 202 : 200)->header('Cache-Control', 'no-store');
    }

    public function override(Request $request, string $business, string $module): JsonResponse
    {
        $this->portal->requirePermission('commercial.manage');
        $input = $request->validate(['decision' => 'required|in:inherit,grant,restrict', 'expected_version' => 'required|integer|min:0', 'reason' => 'required|string|max:1000']);
        $result = $this->modules->setOverride((string) Auth::id(), $business, $module, $input['decision'], (int) $input['expected_version'], $input['reason']);

        return response()->json($result, ($result['status'] ?? null) === 'pending' ? 202 : 200)->header('Cache-Control', 'no-store');
    }
}
