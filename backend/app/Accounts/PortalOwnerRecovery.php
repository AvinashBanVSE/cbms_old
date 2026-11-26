<?php

declare(strict_types=1);

namespace App\Accounts;

use App\Approval\ApprovalPolicyChanges;
use App\Authorization\AuthorizationAudit;
use App\Authorization\AuthorizationBoundary;
use App\Authorization\AuthorizationVersion;
use App\Authorization\EffectiveGrants;
use App\Authorization\MainPortalAccess;
use App\Authorization\PermissionCatalogue;
use App\Authorization\RestrictionChanges;
use App\Clients\ClientActivation;
use App\Validation\PermanentPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/** Console-only recovery of the existing installation Owner; never a normal grant or setup flow. */
final class PortalOwnerRecovery
{
    public const OPERATIONS = ['password', 'mfa', 'authority', 'suspend', 'restore'];

    /** A recoverable path is not effective authority and never grants access to a web caller. */
    public function hasRecoverableAdministrativePath(): bool
    {
        $installation = PortalOwnerAccount::binding()->where('stage', 'ready')->first(['portal_id', 'owner_user_id', 'owner_account_state']);
        if ($installation === null || ! in_array($installation->owner_account_state, ['Active', 'Suspended'], true)
            || ! DB::table('business_identities')->where(['id' => $installation->portal_id, 'kind' => 'Main Portal'])->exists()
            || ! AuthorizationBoundary::hasUnambiguousAccount($installation->owner_user_id)) {
            return false;
        }

        return $this->administrativeGrantPlan($installation->portal_id, $installation->owner_user_id) !== null;
    }

    /** Null means recovery cannot restore this entry point under the current catalogue. */
    private function administrativeGrantPlan(string $portal, string $owner): ?bool
    {
        $action = MainPortalAccess::ADMINISTRATION_PERMISSION;
        if (! in_array($action, PermissionCatalogue::actions('Main Portal'), true)) {
            return null;
        }
        $retained = DB::query()->fromSub(EffectiveGrants::candidates($owner, $portal), 'retained')->where('action', $action)->exists();

        if (! $retained && ! in_array($action, PermissionCatalogue::actions('Main Portal', assignable: true), true)) {
            return null;
        }

        return $retained;
    }

    public function execute(string $code, string $operation, ?string $password = null): void
    {
        abort_unless(app()->runningInConsole() && in_array($operation, self::OPERATIONS, true), 403);
        if ($operation === 'password') {
            abort_unless(is_string($password), 422);
            validator(['password' => $password], ['password' => PermanentPassword::rules()])->validate();
        } else {
            abort_unless($password === null, 422);
        }

        DB::transaction(function () use ($code, $operation, $password): void {
            // Use the catalogue writer's lock order before changing installation authority.
            $portal = app(ApprovalPolicyChanges::class)->lockCatalogue();
            abort_if(DB::table('business_identities')->where(['id' => $portal, 'kind' => 'Main Portal'])->lockForUpdate()->first(['id']) === null, 409);
            $installation = DB::table('portal_installation')->where(['id' => 1, 'stage' => 'ready', 'portal_id' => $portal])->lockForUpdate()->first();
            abort_if($installation === null, 409);
            abort_unless(is_string($installation->owner_user_id), 409);
            $owner = DB::table('users')->where(['id' => $installation->owner_user_id, 'code' => $code])->lockForUpdate()->first();
            abort_if($owner === null, 404);
            $id = $owner->id;
            abort_unless(AuthorizationBoundary::hasUnambiguousAccount($id), 409);
            $state = $installation->owner_account_state;
            abort_unless(in_array($state, ['Active', 'Suspended'], true), 409);
            $details = ['operation' => $operation, 'source' => 'console', 'business_id' => $portal,
                'state_before' => $state, 'session_version_before' => (int) $installation->owner_session_version];

            if ($operation === 'password') {
                PasswordHistory::retire($id, $owner->password, $password);
                DB::table('users')->where('id', $id)->update(['password' => Hash::make($password)]);
            } elseif ($operation === 'mfa') {
                $factor = DB::table('user_authenticators')->where('user_id', $id)->lockForUpdate()->first();
                abort_unless($factor?->secret !== null || ($factor?->reenrollment_required ?? false), 409);
                DB::table('user_authenticators')->where('user_id', $id)->update([
                    'secret' => null, 'last_used_step' => null, 'reenrollment_required' => true,
                    'version' => (int) $factor->version + 1,
                ]);
            } elseif ($operation === 'authority') {
                $details += $this->restoreAdministrativePath($portal, $id);
            } elseif ($operation === 'suspend') {
                abort_unless($state === 'Active', 409);
                $state = 'Suspended';
            } else {
                abort_unless($state === 'Suspended', 409);
                $state = 'Active';
            }

            DB::table('portal_installation')->where('id', 1)->update([
                'owner_account_state' => $state, 'owner_session_version' => (int) $installation->owner_session_version + 1,
            ]);
            // Owner cannot activate a customer device; also retire any retained user-bound token.
            $tokens = ClientActivation::revokeUserInstances($id);
            AuthorizationVersion::bump($portal);
            if ($operation === 'authority' && $state === 'Active') {
                abort_unless(app(MainPortalAccess::class)->allows($id, MainPortalAccess::ADMINISTRATION_PERMISSION), 409);
            }
            app(AuthorizationAudit::class)->audit('portal_owner.recovered', $id, null,
                $details + ['state_after' => $state,
                    'session_version_after' => (int) $installation->owner_session_version + 1,
                    'revoked_user_tokens' => $tokens, 'result' => 'success']);
        }, attempts: 3);
    }

    /** Restore only the established administrative entry point, never an arbitrary permission set. */
    private function restoreAdministrativePath(string $portal, string $owner): array
    {
        $action = MainPortalAccess::ADMINISTRATION_PERMISSION;
        $grant = ['user_id' => $owner, 'business_id' => $portal, 'permission' => $action];
        $binding = ['user_id' => $owner, 'business_id' => $portal];
        PermissionCatalogue::requireActiveGrantMutation([$action]);
        $hasGrant = $this->administrativeGrantPlan($portal, $owner);
        abort_if($hasGrant === null, 409);
        // This exact owner-only emergency path is not a general deny override. Preserve all unrelated denies.
        $denies = app(RestrictionChanges::class)->removeOwnerRecoveryDenies($portal, $owner);
        $exclusion = DB::table('authorization_scope_exclusions')->where($binding)->delete();
        $scope = DB::table('entity_user_scopes')->insertOrIgnore($binding);
        $added = $hasGrant ? 0 : DB::table('portal_grants')->insertOrIgnore($grant);
        if ($exclusion > 0 || $scope > 0) {
            DB::table('authorization_scope_profiles')->where('user_id', $owner)->increment('version');
        }

        return ['administrative_permission' => $action, 'grant_added' => $added, 'scope_added' => $scope,
            'scope_exclusion_removed' => $exclusion, 'removed_denies' => $denies];
    }
}
