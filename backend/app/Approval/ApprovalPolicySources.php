<?php

declare(strict_types=1);

namespace App\Approval;

use App\Authorization\AuthorizationBoundary;
use App\Authorization\OrganizationBusinessRoles;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Persisted, explicitly targeted policy sources. This service does not authorize writes or actions. */
final class ApprovalPolicySources
{
    public const SOURCE_KINDS = ['inherited', 'user', 'role'];

    public const ASSIGN = 'assign';

    public const REVOKE = 'revoke';

    public const EDIT = 'edit';

    public const ROLE_OPERATIONS = [self::ASSIGN, self::REVOKE, self::EDIT];

    public const SCOPE = 'scope';

    public const USER_CLEARANCE = 'user_clearance';

    public const ROLE_CLEARANCE = 'role_clearance';

    public const DENY_REMOVE = 'deny_remove';

    public const DENY_EXPIRY = 'deny_expiry';

    public const DENY_EXCEPTION = 'deny_exception';

    /** Bind stored restriction request operations to their independent approval policies. */
    public const RESTRICTION_OPERATIONS = [
        'remove' => self::DENY_REMOVE,
        'expiry' => self::DENY_EXPIRY,
        'exception_save' => self::DENY_EXCEPTION,
    ];

    public const CATALOGUE_EXPANSION = 'catalogue_expansion';

    public const PROVISION = 'account_provision';

    public const RESTORE_ACCOUNT = 'account_restore';

    public const RECOVER_ACCOUNT = 'account_recovery';

    public const DIRECT_ACCESS = 'direct_access';

    public const DELEGATE_ACCESS = 'delegate_access';

    public const POLICY_CHANGE = 'approval_policy_change';

    public const NOTIFICATION_CHANGE = 'notification_configuration_change';

    public const MODULE_AVAILABILITY = 'module_availability_change';

    public const MODULE_OVERRIDE = 'module_override_change';

    public const CONFIGURATION_OPERATIONS = [self::NOTIFICATION_CHANGE, self::MODULE_AVAILABILITY, self::MODULE_OVERRIDE];

    public const TYPED_SETTING_AND_RECOVERY_OPERATIONS = [...self::CONFIGURATION_OPERATIONS, self::RECOVER_ACCOUNT];

    public const MAPPING_ACCESS_OPERATIONS = [self::DIRECT_ACCESS, self::DELEGATE_ACCESS];

    public const ACCESS_POLICY_OPERATIONS = [self::PROVISION, self::RESTORE_ACCOUNT, ...self::MAPPING_ACCESS_OPERATIONS];

    public const OPERATION_EDITOR_OPERATIONS = [...self::ROLE_OPERATIONS, ...self::ACCESS_POLICY_OPERATIONS, self::POLICY_CHANGE, ...self::TYPED_SETTING_AND_RECOVERY_OPERATIONS, self::DENY_REMOVE, self::DENY_EXPIRY, self::DENY_EXCEPTION, self::SCOPE, self::USER_CLEARANCE, self::ROLE_CLEARANCE];

    public const OPERATIONS = [self::CATALOGUE_EXPANSION, ...self::OPERATION_EDITOR_OPERATIONS];

    public static function supportsKind(string $operation, string $kind): bool
    {
        return match ($operation) {
            self::CATALOGUE_EXPANSION, self::MODULE_AVAILABILITY, self::MODULE_OVERRIDE => $kind === 'Main Portal',
            self::NOTIFICATION_CHANGE, self::POLICY_CHANGE => in_array($kind, ['Main Portal', 'Sub-Portal', ...AuthorizationBoundary::CUSTOMER_KINDS], true),
            self::PROVISION => in_array($kind, ['Organization', 'Sub-Portal', 'Shop', 'Distributor'], true),
            self::RESTORE_ACCOUNT => in_array($kind, ['Organization', 'Sub-Portal'], true),
            self::SCOPE => in_array($kind, ['Main Portal', 'Sub-Portal', 'Organization'], true),
            self::RECOVER_ACCOUNT => in_array($kind, ['Organization', 'Sub-Portal'], true),
            self::DIRECT_ACCESS => in_array($kind, AuthorizationBoundary::CUSTOMER_KINDS, true),
            self::DELEGATE_ACCESS => in_array($kind, ['Shop', 'Distributor'], true),
            default => in_array($operation, self::OPERATIONS, true),
        };
    }

    /** Nearest structural governor first, then the installed portal; never the entity itself. */
    public static function inheritedGovernors(string $business): array
    {
        $entity = DB::table('business_identities')->where('id', $business)->first(['id', 'kind', 'parent_id']);
        if ($entity === null) {
            return [];
        }
        $portal = DB::table('portal_installation')->where('id', 1)->where('stage', 'ready')->value('portal_id');
        self::requireValid($portal === null || DB::table('business_identities')->where(['id' => $portal, 'kind' => 'Main Portal'])->exists());

        return self::governorsFor($entity, $portal);
    }

    /** Use the same trusted relationship ordering when resolution already has the entity. */
    private static function governorsFor(object $entity, ?string $portal): array
    {
        $parent = in_array($entity->kind, ['Shop', 'Distributor'], true)
            ? DB::table('business_identities')->where(['id' => $entity->parent_id, 'kind' => 'Organization'])->value('id') : null;

        return array_values(array_unique(array_filter([$parent, $portal], fn ($id): bool => is_string($id) && $id !== $entity->id)));
    }

    public static function assignmentOperation(bool $assign): string
    {
        return $assign ? self::ASSIGN : self::REVOKE;
    }

    /** @return array{stages: array, expiry_minutes: ?int} */
    public static function resolve(string $business, string $operation, string $actor, bool $businessDefaultsOnly = false): array
    {
        $policy = self::details($business, $operation, $actor, $businessDefaultsOnly);

        return ['stages' => $policy['stages'], 'expiry_minutes' => $policy['expiry_minutes']];
    }

    /** Internal governance metadata; never grants authority or permits an unapproved write. */
    public static function details(string $business, string $operation, string $actor, bool $businessDefaultsOnly = false): array
    {
        self::requireValid(in_array($operation, self::OPERATIONS, true));
        $entity = DB::table('business_identities')->where('id', $business)->first();
        self::requireValid($entity !== null);
        $portal = DB::table('portal_installation')->where('id', 1)->where('stage', 'ready')->value('portal_id');
        self::requireValid($portal === null || DB::table('business_identities')->where(['id' => $portal, 'kind' => 'Main Portal'])->exists());
        self::requireValid($operation !== self::CATALOGUE_EXPANSION || ($portal === $business && $entity->kind === 'Main Portal'));
        self::requireValid(self::supportsKind($operation, $entity->kind));
        $governors = self::governorsFor($entity, $portal);
        $roleIds = ! $businessDefaultsOnly && AuthorizationBoundary::allows($actor, $business)
            ? OrganizationBusinessRoles::assignedRoles($actor)->where('role.business_id', $business)->orderBy('role.id')->pluck('role.id')->unique()->all()
            : [];
        $local = DB::table('role_approval_policies')->where(['business_id' => $business, 'operation' => $operation])->first();
        self::requireValid($local === null || (int) $local->version > 0);
        $roles = [];
        $user = null;
        $inherited = [];
        foreach (DB::table('approval_policy_sources')->where(['business_id' => $business, 'operation' => $operation])->orderBy('id')->get() as $row) {
            self::requireValid((int) $row->version > 0);
            self::requireValid($row->expiry_minutes === null || ((int) $row->expiry_minutes >= 1 && (int) $row->expiry_minutes <= 525600));
            $noSubject = $row->user_id === null && $row->role_id === null;
            self::requireValid(! $row->explicit_no_approval || ($row->source === 'user' && ApprovalStages::decodePolicy($row->stages) === []));
            switch ($row->source) {
                case 'inherited':
                    self::requireValid($noSubject && in_array($row->governing_business_id, $governors, true));
                    self::requireValid(! isset($inherited[$row->governing_business_id]));
                    $inherited[$row->governing_business_id] = $row;
                    break;
                case 'user':
                    self::requireValid($row->governing_business_id === $business && $row->user_id !== null && $row->role_id === null);
                    if (! $businessDefaultsOnly && $row->user_id === $actor) {
                        self::requireValid($user === null);
                        $user = $row;
                    }
                    break;
                case 'role':
                    self::requireValid($row->governing_business_id === $business && $row->user_id === null && $row->role_id !== null
                        && DB::table('organization_business_roles')->where(['id' => $row->role_id, 'business_id' => $business])->exists());
                    if (in_array($row->role_id, $roleIds, true)) {
                        self::requireValid(! isset($roles[$row->role_id]));
                        $roles[$row->role_id] = $row;
                    }
                    break;
                default:
                    self::requireValid(false);
            }
        }
        ksort($roles);
        // Nearest explicitly configured governing default wins, never an unrelated business.
        $ancestor = null;
        foreach ($governors as $governor) {
            if (isset($inherited[$governor])) {
                $ancestor = $inherited[$governor];
                break;
            }
        }
        foreach ($inherited as $candidate) {
            ApprovalStages::decodePolicy($candidate->stages);
        }
        self::requireValid($local === null || $local->expiry_minutes === null || ((int) $local->expiry_minutes >= 1 && (int) $local->expiry_minutes <= 525600));
        // A versioned, authorized user override carries its own explicit exemption.
        // Empty user policies without explicit exemption authority fail closed.
        $exemption = (bool) ($user?->explicit_no_approval ?? false);
        $stages = ApprovalPolicyResolver::resolve(
            user: $user?->stages,
            roles: array_column($roles, 'stages'),
            business: $local?->stages,
            inherited: $ancestor?->stages,
            explicitUserNoApproval: $exemption,
        );
        // Existing workflow stage columns can represent at most 255 stage indexes.
        self::requireValid(count($stages) <= ApprovalStages::MAX_STAGES);
        $defaults = $user !== null ? [$user] : ($roles !== [] ? array_values($roles) : array_filter([$local ?? $ancestor]));
        $expiries = array_filter(array_column($defaults, 'expiry_minutes'), fn ($value): bool => $value !== null);

        return [
            'stages' => RoleApprovers::expand($business, $operation, $stages), 'expiry_minutes' => $expiries === [] ? null : (int) min($expiries),
            'configured' => $local !== null || $ancestor !== null || $user !== null || $roles !== [],
            'default_source' => $user !== null ? 'user' : ($roles !== [] ? 'role' : ($local !== null ? 'business' : ($ancestor !== null ? 'inherited' : null))),
        ];
    }

    /** Conservative frozen state: relevant business sources, installed jurisdiction and requester role changes. */
    public static function fingerprint(string $business, string $actor, ?string $operation = null): string
    {
        $entity = DB::table('business_identities')->where('id', $business)->first(['id', 'kind', 'parent_id']);
        $state = [
            $entity,
            DB::table('portal_installation')->where('id', 1)->first(['portal_id', 'stage']),
            $entity?->parent_id === null ? null : DB::table('business_identities')->where('id', $entity->parent_id)->first(['id', 'kind', 'parent_id']),
            DB::table('role_approval_policies')->where('business_id', $business)->when($operation !== null, fn ($query) => $query->where('operation', $operation))->orderBy('operation')->get()->all(),
            DB::table('approval_policy_sources')->where('business_id', $business)->when($operation !== null, fn ($query) => $query->where('operation', $operation))->orderBy('id')->get()->all(),
            OrganizationBusinessRoles::assignedRoles($actor)->where('role.business_id', $business)->orderBy('role.id')->get(['role.id', 'role.version'])->all(),
            AuthorizationBoundary::allows($actor, $business),
        ];

        $definitions = [];
        foreach ([...$state[3], ...$state[4]] as $policy) {
            array_push($definitions, ...ApprovalStages::decodePolicy($policy->stages));
        }
        $roleFingerprint = RoleApprovers::fingerprint($definitions);
        if ($roleFingerprint !== null) {
            $state[] = $roleFingerprint;
        }

        return hash('sha256', json_encode(['configured-approval-v3', $state], JSON_THROW_ON_ERROR));
    }

    private static function requireValid(bool $valid): void
    {
        if (! $valid) {
            throw ValidationException::withMessages(['approval' => 'The stored approval policy source is invalid or outside its governing jurisdiction.']);
        }
    }
}
