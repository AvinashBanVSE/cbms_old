<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Communication\BusinessNotifications;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class BusinessNotificationController
{
    private function actor(): string
    {
        abort_unless(Auth::check(), 401);

        return (string) Auth::id();
    }

    public function businesses(Request $request): JsonResponse
    {
        $actor = $this->actor();
        $search = $request->validate(['search' => 'sometimes|nullable|string|max:100'])['search'] ?? '';

        return response()->json(BusinessNotifications::manageable($actor)
            ->when($search !== '', fn ($query) => $query->whereRaw('LOWER(professional_name) LIKE ?', ['%'.mb_strtolower($search).'%']))
            ->orderBy('professional_name')->orderBy('id')->simplePaginate(25, ['id', 'professional_name', 'kind']))->header('Cache-Control', 'no-store');
    }

    public function show(string $business): JsonResponse
    {
        BusinessNotifications::requireManagement($this->actor(), $business);

        return response()->json(['events' => collect(BusinessNotifications::eventsFor($business))->map(fn ($label, $event) => ['label' => $label, ...BusinessNotifications::policy($business, $event)])->values(), 'channels' => ['email']])->header('Cache-Control', 'no-store');
    }

    public function candidates(Request $request, string $business): JsonResponse
    {
        BusinessNotifications::requireManagement($this->actor(), $business);
        $input = $request->validate(['type' => 'required|in:user,role', 'search' => 'sometimes|nullable|string|max:100']);
        $search = $input['search'] ?? '';
        $role = $input['type'] === 'role';
        $query = $role ? BusinessNotifications::roles($business) : BusinessNotifications::recipients($business);
        $column = $role ? 'name' : 'code';

        return response()->json($query->when($search !== '', fn ($query) => $query->whereRaw('LOWER('.$column.') LIKE ?', ['%'.mb_strtolower($search).'%']))
            ->orderBy($column)->orderBy('id')->simplePaginate(25, ['id', $column.' as label']))->header('Cache-Control', 'no-store');
    }

    public function update(Request $request, string $business, string $event): JsonResponse
    {
        $actor = $this->actor();
        BusinessNotifications::requireManagement($actor, $business);
        $result = BusinessNotifications::save($actor, $business, $event, $request->all());

        return response()->json($result, ($result['status'] ?? null) === 'pending' ? 202 : 200)->header('Cache-Control', 'no-store');
    }

    public function deliveries(string $business): JsonResponse
    {
        BusinessNotifications::requireManagement($this->actor(), $business);

        return response()->json(DB::table('business_notification_deliveries')->where('business_id', $business)
            ->orderByDesc('created_at')->orderBy('id')->simplePaginate(25, ['id', 'event', 'status', 'created_at', 'completed_at'])
            ->through(fn ($row) => [...(array) $row, 'created_at' => CarbonImmutable::parse($row->created_at, 'UTC')->utc()->toISOString(),
                'completed_at' => $row->completed_at === null ? null : CarbonImmutable::parse($row->completed_at, 'UTC')->utc()->toISOString()]))->header('Cache-Control', 'no-store');
    }
}
