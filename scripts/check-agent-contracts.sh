#!/usr/bin/env bash

set -euo pipefail

repo_root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
reference="$repo_root/docs/agent-contracts.md"

if [[ ! -f "$reference" ]]; then
    echo "agent contracts: missing docs/agent-contracts.md" >&2
    exit 1
fi

# Keep this list limited to sources cited by the high-risk reference. A new durable
# contract must add its authoritative source here in the same change.
contract_sources=(
    'backend/app/Accounts/LoginIdentity.php'
    'backend/app/Accounts/PortalOwnerAccount.php'
    'backend/app/Accounts/BusinessOwnerAccounts.php'
    'backend/app/Accounts/AccountRecovery.php'
    'backend/app/Authorization/AccountRecoveryAccess.php'
    'backend/app/Console/Commands/BindBusinessOwnerAccount.php'
    'backend/database/migrations/2026_11_26_000079_bind_business_owner_accounts.php'
    'backend/database/migrations/2026_11_26_000080_register_protected_recovery_authority.php'
    'backend/app/Accounts/PortalOwnerRecovery.php'
    'backend/app/Accounts/PasswordHistory.php'
    'backend/app/Console/Commands/RecoverPortalOwner.php'
    'backend/database/migrations/2026_11_26_000072_add_portal_owner_account_state.php'
    'backend/database/migrations/2026_11_26_000073_register_structural_child_permission_management.php'
    'backend/database/migrations/2026_11_26_000074_register_local_policy_authority.php'
    'backend/database/migrations/2026_11_26_000075_register_operation_review_authority.php'
    'backend/app/Accounts/SetupDelivery.php'
    'backend/app/Communication/ApprovedEmail.php'
    'backend/app/Communication/BusinessNotifications.php'
    'backend/app/Http/Controllers/BusinessNotificationController.php'
    'backend/database/migrations/2026_11_26_000076_create_business_notifications.php'
    'frontend/src/views/apps/authorization/notification-settings.tsx'
    'backend/app/Commercial/ModuleAvailability.php'
    'backend/app/Http/Controllers/ModuleAvailabilityController.php'
    'backend/database/migrations/2026_11_26_000077_create_module_availability.php'
    'backend/database/migrations/2026_11_26_000078_register_configuration_review_authority.php'
    'frontend/src/views/apps/authorization/module-availability.tsx'
    'backend/app/Authorization/ShadowComparison.php'
    'backend/app/Accounts/ExpiredSetupProofs.php'
    'backend/routes/console.php'
    'backend/app/Accounts/UserCode.php'
    'backend/app/Accounts/AccountProvisioning.php'
    'backend/app/Accounts/AccountLifecycle.php'
    'backend/app/Authorization/MappingAccessChanges.php'
    'backend/app/Http/Controllers/AccountLifecycleController.php'
    'backend/app/Authorization/MainPortalAccess.php'
    'backend/app/Authorization/OrganizationAccessDelegation.php'
    'backend/app/Authorization/PermissionCatalogue.php'
    'backend/app/Authorization/EntityRoleAccess.php'
    'backend/app/Authorization/EffectiveGrants.php'
    'backend/app/Authorization/RecordTargets.php'
    'backend/database/migrations/2026_11_25_000059_create_deny_exception_targets.php'
    'backend/app/Authorization/AuthorizationBoundary.php'
    'backend/app/Authorization/AssignedScope.php'
    'backend/app/Authorization/ScopeAdministration.php'
    'backend/database/migrations/2026_11_25_000057_create_authorization_scope_profiles.php'
    'backend/app/Http/Controllers/ScopeAdministrationController.php'
    'backend/app/Http/Controllers/AuthorizationContextController.php'
    'backend/app/Authorization/AuthorizationContextProjection.php'
    'backend/app/Commercial/EffectiveEntitlements.php'
    'backend/app/Authorization/AuthorizationEvaluator.php'
    'backend/app/Authorization/AuthorizationDecision.php'
    'backend/app/Authorization/AuthorizationVersion.php'
    'backend/app/Authorization/DenyExceptions.php'
    'backend/app/Authorization/EntityRoles.php'
    'backend/app/Authorization/AuthorizationAudit.php'
    'backend/app/Approval/ApprovalStages.php'
    'backend/app/Approval/BusinessClosureApproval.php'
    'backend/database/migrations/2026_11_20_000036_add_business_closure_approvals.php'
    'backend/database/migrations/2026_11_20_000040_add_closure_approval_votes.php'
    'backend/database/migrations/2026_11_20_000041_create_business_transition_policies.php'
    'backend/app/Approval/RoleApprovers.php'
    'backend/app/Approval/ApprovalPolicyResolver.php'
    'backend/app/Approval/ApprovalPolicySources.php'
    'backend/app/Approval/ApprovalPolicyChanges.php'
    'backend/database/migrations/2026_11_26_000066_govern_approval_policy_changes.php'
    'backend/database/migrations/2026_11_26_000065_create_approval_policy_sources.php'
    'backend/app/Authorization/RestrictionChanges.php'
    'backend/database/migrations/2026_11_25_000058_create_restriction_changes.php'
    'backend/app/Authorization/CustomerPermissionGrants.php'
    'backend/app/Authorization/OrganizationBusinessRoles.php'
    'backend/app/Http/Controllers/EntityRoleController.php'
    'backend/app/Http/Controllers/OrganizationAccessController.php'
    'backend/app/Http/Controllers/OrganizationUserController.php'
    'backend/app/Http/Controllers/OrganizationDelegationController.php'
    'backend/app/Http/Controllers/ProviderUserController.php'
    'backend/database/migrations/2026_11_20_000010_add_role_assignment_approvals.php'
    'backend/database/migrations/2026_11_20_000034_add_role_approval_expiration.php'
    'backend/database/migrations/2026_11_24_000053_generalize_entity_roles.php'
    'backend/app/Authorization/MappingPermissions.php'
    'backend/app/Authorization/CustomerBusinessAccess.php'
    'backend/app/Authorization/OrganizationOnboardingAccess.php'
    'backend/app/Authorization/OrganizationTimePresentationAccess.php'
    'backend/app/Http/Controllers/PermissionCatalogueController.php'
    'backend/database/migrations/2026_11_24_000052_create_permission_catalogue.php'
    'backend/database/migrations/2026_11_26_000071_label_permission_catalogue.php'
    'backend/app/Http/Controllers/BusinessTimePresentationController.php'
    'frontend/src/views/apps/authorization/roles.tsx'
    'backend/app/Authorization/ProviderAccess.php'
    'backend/app/Accounts/CredentialProjection.php'
    'backend/app/Models/User.php'
    'backend/app/Clients/ClientActivation.php'
    'backend/app/Accounts/Authenticator.php'
    'backend/app/Http/Controllers/AuthenticatorController.php'
    'backend/database/migrations/2026_11_20_000048_create_client_activations.php'
    'backend/database/migrations/2026_11_26_000064_retire_device_credential_digests.php'
    'backend/app/Domain/BusinessLifecycle.php'
    'backend/database/migrations/2026_11_20_000012_add_business_entity_lifecycle.php'
    'backend/app/Domain/BusinessStructure.php'
    'backend/app/Http/Controllers/AccountRecoveryController.php'
    'backend/app/Http/Controllers/BusinessLifecycleController.php'
    'backend/app/Http/Controllers/BusinessMappingController.php'
    'backend/app/Http/Controllers/BusinessStructureController.php'
    'backend/app/Http/Controllers/LegalIdentityController.php'
    'backend/app/Authorization/LegalIdentityProjection.php'
    'backend/app/Http/Controllers/ClientActivationController.php'
    'backend/app/Http/Controllers/InstallationController.php'
    'backend/app/Http/Controllers/UserLoginIdentifierController.php'
    'backend/app/Http/Controllers/ReservedUsernameController.php'
    'backend/app/Http/Controllers/OrganizationCredentialController.php'
    'backend/app/Http/Controllers/OrganizationMfaController.php'
    'backend/app/Http/Controllers/WorkspaceAccessController.php'
    'backend/app/Http/Middleware/ValidateOrganizationSession.php'
    'backend/app/Mapping/MappingGate.php'
    'backend/app/Authorization/TrustedMappingContext.php'
    'backend/app/Authorization/TrustedOwnership.php'
    'backend/app/Domain/ServiceProviderMigration.php'
    'backend/app/Authorization/ContextualAuthorization.php'
    'backend/app/Authorization/MappingContextPolicy.php'
    'backend/app/Authorization/DataClassification.php'
    'backend/app/Authorization/ClassifiedFields.php'
    'backend/app/Authorization/AuditEventProjection.php'
    'backend/app/Authorization/MappingHistoryProjection.php'
    'backend/app/Http/Controllers/AuditTrailController.php'
    'backend/app/Authorization/EffectiveClearance.php'
    'backend/app/Authorization/ClearanceAdministration.php'
    'backend/app/Authorization/ClearanceChanges.php'
    'backend/database/migrations/2026_11_25_000062_create_clearance_changes.php'
    'backend/database/migrations/2026_11_25_000063_create_role_clearance_changes.php'
    'backend/database/migrations/2026_11_25_000061_register_clearance_management.php'
    'backend/database/migrations/2026_11_25_000060_create_data_clearance_grants.php'
    'backend/config/mapping_types.php'
    'backend/app/Validation/PermanentPassword.php'
    'backend/app/Http/SafeExceptionDiagnostics.php'
    'backend/bootstrap/app.php'
    'backend/composer.json'
    'backend/routes/api.php'
    'backend/routes/browser.php'
    'backend/tools/check-coverage.php'
    'frontend/src/views/apps/authorization/restriction-approvals.tsx'
    'frontend/src/views/apps/role-approvals/role-approvals.tsx'
    'frontend/src/views/apps/authorization/restriction-contract.ts'
    'frontend/src/views/apps/authorization/catalogue-contract.ts'
    'frontend/src/views/apps/authorization/permissions.tsx'
    'frontend/src/views/apps/authorization/client.tsx'
    'frontend/src/views/apps/authorization/scopes.tsx'
    'frontend/src/views/apps/authorization/clearances.tsx'
    'frontend/src/views/apps/authorization/scope-clearance-contract.ts'
    'frontend/src/app/(pages)/apps/clearances/page.tsx'
    'frontend/src/configs/navConfig.tsx'
    'frontend/src/views/apps/authorization/business-lifecycle.tsx'
    'frontend/src/views/apps/authorization/access-operation-contract.ts'
    'frontend/src/views/apps/authorization/access-operations.tsx'
    'frontend/next.config.ts'
    'frontend/src/views/pages/onboarding/portal-setup/index.tsx'
    'frontend/package.json'
    'frontend/src/views/pages/auth/login/login-v3/index.tsx'
    'frontend/src/views/pages/auth/login/login-v3/login-v3-form.tsx'
)

manifest="$repo_root/docs/agent-contracts.sha256"
if [[ "${1:-}" == "--refresh" ]]; then
    : > "$manifest"
    for source in "${contract_sources[@]}"; do
        if [[ -f "$repo_root/$source" ]]; then
            (cd "$repo_root" && sha256sum "$source") >> "$manifest"
        else
            echo "Missing contract source: $source" >&2
            exit 1
        fi
    done
    echo "agent contracts: manifest refreshed; review and commit it with the sources"
    exit 0
fi
if [[ ! -f "$manifest" ]]; then
    echo "agent contracts: missing committed source manifest" >&2
    exit 1
fi
for source in "${contract_sources[@]}"; do
    if ! grep -Fqx "$(cd "$repo_root" && sha256sum "$source")" "$manifest"; then
        echo "agent contracts: stale: $source" >&2
        exit 1
    fi
done
echo "agent contracts: fresh"
