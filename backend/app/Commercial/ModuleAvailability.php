<?php

declare(strict_types=1);

namespace App\Commercial;

use App\Approval\ApprovalPolicyChanges;
use App\Approval\ApprovalPolicySources;
use App\Authorization\MainPortalAccess;
use App\Communication\BusinessNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Commercial availability only: never an authorization, assignment or approval grant. */
final class ModuleAvailability
{
    public function __construct(private readonly MainPortalAccess $portal) {}

    public function catalogue(string $actor): array
    {
        abort_unless($this->portal->allows($actor, 'commercial.manage'), 403);

        return DB::table('business_module_definitions as module')->join('business_module_applicability as context', 'context.module_code', '=', 'module.code')
            ->orderBy('module.code')->orderBy('context.entity_kind')->get(['module.code', 'module.name', 'context.entity_kind', 'context.available', 'context.version'])
            ->map(fn ($row) => ['code' => $row->code, 'name' => $row->name, 'entity_kind' => $row->entity_kind, 'available' => (bool) $row->available, 'version' => (int) $row->version])->all();
    }

    /** Restrict only registered module features; unrelated commercial feature/capacity semantics remain unchanged. */
    public static function apply(string $business, string $kind, array $features): array
    {
        $rows = DB::table('business_module_definitions as module')
            ->leftJoin('business_module_applicability as context', function ($join) use ($kind): void {
                $join->on('context.module_code', '=', 'module.code')->where('context.entity_kind', $kind);
            })->leftJoin('business_module_overrides as override', function ($join) use ($business): void {
                $join->on('override.module_code', '=', 'module.code')->where('override.business_id', $business);
            })->join('commercial_entitlement_definitions as entitlement', 'entitlement.code', '=', 'module.feature_code')
            ->get(['module.feature_code', 'context.available', 'override.decision', 'entitlement.type', 'entitlement.composition']);
        foreach ($rows as $row) {
            $base = isset($features[$row->feature_code]);
            unset($features[$row->feature_code]);
            if (! (bool) $row->available || $row->type !== 'feature' || $row->composition !== 'any') {
                continue;
            }
            $available = match ($row->decision) {
                'grant' => true,
                null, 'inherit' => $base,
                default => false,
            };
            if ($available) {
                $features[$row->feature_code] = true;
            }
        }

        return $features;
    }

    public function overrides(string $actor, string $business): array
    {
        abort_unless($this->portal->allows($actor, 'commercial.manage'), 403);
        $kind = DB::table('business_identities')->where('id', $business)->whereIn('kind', ['Organization', 'Distributor', 'Shop'])->value('kind');
        abort_unless(is_string($kind), 404);
        $features = app(EffectiveEntitlements::class)->forBusiness($business)['feature_codes'];

        return DB::table('business_module_definitions as module')->join('business_module_applicability as context', 'context.module_code', '=', 'module.code')
            ->leftJoin('business_module_overrides as override', function ($join) use ($business): void {
                $join->on('override.module_code', '=', 'module.code')->where('override.business_id', $business);
            })->where('context.entity_kind', $kind)->orderBy('module.code')
            ->get(['module.code', 'module.name', 'module.feature_code', 'context.available', 'override.decision', 'override.version'])
            ->map(fn ($row) => ['code' => $row->code, 'name' => $row->name, 'type_available' => (bool) $row->available,
                'decision' => $row->decision ?? 'inherit', 'version' => (int) ($row->version ?? 0), 'effective' => in_array($row->feature_code, $features, true)])->all();
    }

    public function setAvailability(string $actor, string $module, string $kind, bool $available, int $version, string $reason): array
    {
        $portal = $this->portalBusiness();

        return app(ApprovalPolicyChanges::class)->submitConfiguration($actor, $portal, ApprovalPolicySources::MODULE_AVAILABILITY,
            ['module' => $module, 'kind' => $kind, 'available' => $available, 'expected_version' => $version, 'reason' => $reason]);
    }

    public function setOverride(string $actor, string $business, string $module, string $decision, int $version, string $reason): array
    {
        return app(ApprovalPolicyChanges::class)->submitConfiguration($actor, $this->portalBusiness(), ApprovalPolicySources::MODULE_OVERRIDE,
            ['target_business' => $business, 'module' => $module, 'decision' => $decision, 'expected_version' => $version, 'reason' => $reason]);
    }

    private function portalBusiness(): string
    {
        $portal = DB::table('portal_installation')->where(['id' => 1, 'stage' => 'ready'])->value('portal_id');
        abort_unless(is_string($portal), 403);

        return $portal;
    }

    /** Commercial settings are approved in the installed Main Portal's policy context. */
    public function plan(string $actor, string $portal, string $operation, array $input): array
    {
        abort_unless(DB::transactionLevel() > 0, 409);
        $this->lockPortal($actor);
        abort_unless($portal === $this->portalBusiness(), 403);
        abort_unless(in_array($operation, [ApprovalPolicySources::MODULE_AVAILABILITY, ApprovalPolicySources::MODULE_OVERRIDE], true), 422);
        $availability = $operation === ApprovalPolicySources::MODULE_AVAILABILITY;
        $input = validator($input, ['module' => 'required|string|max:100', 'expected_version' => 'required|integer|min:'.($availability ? '1' : '0'),
            'reason' => 'required|string|max:1000', 'reviewers' => 'missing', 'independent_reviewers' => 'missing', ...($availability ? ['kind' => 'required|string|max:50', 'available' => 'required|boolean']
                : ['target_business' => 'required|uuid', 'decision' => 'required|in:inherit,grant,restrict'])])->validate();
        abort_if(trim($input['reason']) === '', 422);
        $this->lockModule($input['module']);
        $kind = $availability ? $input['kind'] : DB::table('business_identities')->where('id', $input['target_business'])->whereIn('kind', ['Organization', 'Distributor', 'Shop'])->lockForUpdate()->value('kind');
        abort_unless(is_string($kind), 404);
        $context = DB::table('business_module_applicability')->where(['module_code' => $input['module'], 'entity_kind' => $kind])->lockForUpdate()->first();
        abort_if($context === null, 422, 'This module does not support this entity type.');
        $row = $availability ? $context : DB::table('business_module_overrides')->where(['business_id' => $input['target_business'], 'module_code' => $input['module']])->lockForUpdate()->first();
        $version = (int) $input['expected_version'];
        abort_unless((int) ($row?->version ?? 0) === $version, 409, 'Reload the current module configuration.');
        if (! $availability) {
            abort_if($input['decision'] === 'grant' && ! (bool) $context->available, 422, 'Enable module availability for this supported entity type first.');
        }
        $command = ['module' => $input['module'], 'expected_version' => $version, 'reason' => $input['reason'], ...($availability
            ? ['kind' => $kind, 'available' => (bool) $input['available']]
            : ['target_business' => $input['target_business'], 'decision' => $input['decision']])];

        return ['input' => $command, 'context' => (array) $context, 'before' => $row === null ? null : (array) $row];
    }

    public function execute(string $actor, string $operation, array $plan, ?string $approval): array
    {
        abort_unless(in_array($operation, [ApprovalPolicySources::MODULE_AVAILABILITY, ApprovalPolicySources::MODULE_OVERRIDE], true), 422);
        app(ApprovalPolicyChanges::class)->requireConfigurationExecution($actor, $operation, $plan, $approval);
        $input = $plan['input'];
        $module = $input['module'];
        $version = $input['expected_version'];
        if ($operation === ApprovalPolicySources::MODULE_AVAILABILITY) {
            $binding = ['module_code' => $module, 'entity_kind' => $input['kind']];
            $before = DB::table('business_module_applicability')->where($binding)->value('available');
            DB::table('business_module_applicability')->where($binding)->update(['available' => $input['available'], 'version' => $version + 1]);
            $this->audit($actor, null, 'commercial.module_availability_changed', ['module' => $module, 'entity_kind' => $input['kind'], 'before' => (bool) $before,
                'after' => $input['available'], 'version' => $version + 1, 'reason' => $input['reason'], 'approval_id' => $approval]);

            return ['available' => $input['available'], 'version' => $version + 1];
        }
        $business = $input['target_business'];
        $binding = ['business_id' => $business, 'module_code' => $module];
        $before = DB::table('business_module_overrides')->where($binding)->value('decision');
        // Retain the inherit row and monotonically increasing version; removal cannot revive stale writes.
        DB::table('business_module_overrides')->upsert([...$binding, 'decision' => $input['decision'], 'version' => $version + 1], ['module_code', 'business_id']);
        $this->audit($actor, $business, 'commercial.module_override_changed', ['module' => $module, 'before' => $before ?? 'inherit',
            'after' => $input['decision'], 'version' => $version + 1, 'reason' => $input['reason'], 'approval_id' => $approval]);

        return ['decision' => $input['decision'], 'version' => $version + 1];
    }

    public function reviewSummary(array $input): array
    {
        return ['Module' => DB::table('business_module_definitions')->where('code', $input['module'])->value('name') ?? 'Unavailable module',
            ...(isset($input['kind']) ? ['Entity type' => $input['kind'], 'Available' => $input['available'] ? 'Yes' : 'No']
                : ['Business' => DB::table('business_identities')->where('id', $input['target_business'])->value('professional_name') ?? 'Unavailable business',
                    'Override' => match ($input['decision']) {
                        'grant' => 'Complimentary grant', 'restrict' => 'Restrict', default => 'Inherit subscription'
                    }]),
            'Expected version' => $input['expected_version'], 'Reason' => $input['reason']];
    }

    private function lockPortal(string $actor): void
    {
        abort_unless($this->portal->allows($actor, 'commercial.manage'), 403);
        $portal = DB::table('portal_installation')->where(['id' => 1, 'stage' => 'ready'])->value('portal_id');
        abort_if($portal === null || DB::table('business_identities')->where('id', $portal)->lockForUpdate()->first(['id']) === null, 403);
        abort_unless($this->portal->allows($actor, 'commercial.manage'), 403);
    }

    private function lockModule(string $module): void
    {
        $row = DB::table('business_module_definitions')->where('code', $module)->lockForUpdate()->first();
        abort_if($row === null, 404);
        abort_unless(DB::table('commercial_entitlement_definitions')->where(['code' => $row->feature_code, 'type' => 'feature', 'composition' => 'any'])->exists(), 409);
    }

    private function audit(string $actor, ?string $business, string $action, array $details): void
    {
        $eventId = (string) Str::uuid7();
        DB::table('portal_events')->insert(['id' => $eventId, 'actor_id' => $actor, 'subject_id' => $business,
            'action' => $action, 'recorded_at' => now(), 'details' => json_encode($details, JSON_THROW_ON_ERROR)]);
        BusinessNotifications::record($business ?? $this->portalBusiness(),
            $business === null ? 'module.availability_changed' : 'module.override_changed', $eventId);
    }
}
