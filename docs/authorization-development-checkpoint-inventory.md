# Authorized Development Checkpoint Inventory

Baseline: branch `cbms/authorized-continuation`, HEAD `2f90d6dc6c9b33ba1ac7207509726d46348d1d7e`. This inventory classifies the cumulative working tree without staging, committing, deleting, or reverting anything.

## Include in a future authorized checkpoint

### Application source

All modified files under `backend/app/`, `backend/routes/`, and the modified frontend source under `frontend/src/`. These are cumulative application implementation changes and must be reviewed as one checkpoint rather than selectively discarded.

### Automated tests

All modified files under `backend/tests/` and `frontend/tests/`, plus the newly added frontend component tests under `frontend/src/**/*.test.tsx`. Protected tests remain included only in their current authorized state.

### Dependency manifests and lockfiles

- `frontend/package.json`
- `frontend/package-lock.json`

These should be included only with the corresponding frontend source/test changes because they describe the current test/build dependency graph.

### Authoritative documentation

- `_DEVELOPMENT_REPORT.md`
- `docs/authorization-development-backlog.md`
- `docs/authorization-implementation-status.md`
- `docs/agent-contracts.sha256` (only if the associated tracked contract sources remain part of the checkpoint)
- `docs/authorization-group-a-auth11-matrix.md`
- `docs/authorization-notification-event-matrix.md`
- `docs/authorization-owner-governance-dec1-proposal.md`
- `docs/authorization-communication-dec2-proposal.md`
- this inventory

The Group A/AUTH-11 matrix is the single focused acceptance matrix. The notification matrix is the single event-to-producer evidence register. DEC-1 and DEC-2 are decision proposals, not approved architecture.

### Required configuration

Include only tracked project configuration changes that are required by the corresponding source/tests, such as frontend test/build configuration and existing backend test configuration. Do not include local environment files or package-manager configuration.

## Keep outside Git

### Generated output

- `frontend/coverage-frontend/`
- Any generated coverage, build, cache, log, or report directories produced by local verification

The current frontend coverage directory is generated output and is not a source deliverable.

### Temporary or environment-specific files

- `.agents_tmp/`
- `/tmp/group-a-auth11-final.log`
- `/tmp/group-cd-baseline.log`
- Any local shell/probe output

These are execution artifacts and must not be committed.

### Potentially sensitive files

- `.env`, `.env.*.local`, credentials, provider secrets, private keys, mail configuration containing credentials, and database dumps
- Any generated delivery payload or local notification transport output

No sensitive file was intentionally added to the checkpoint. Secrets must remain outside Git and outside served/project documentation.

## Current status facts

- Current status has approximately 100 entries because it includes substantial cumulative source, test, frontend, documentation, manifest, generated-output, and temporary changes.
- No file was staged or committed by this assignment.
- No file was indiscriminately deleted or reverted.
- Protected hashes remain documented in `docs/authorization-group-a-auth11-matrix.md` and verified separately.
- Before a future checkpoint, remove or ignore generated output and temporary files through the normal repository process; do not mix that cleanup with functional review of the cumulative implementation.

## Exact proposed checkpoint path manifest
### Include
- `_DEVELOPMENT_REPORT.md`
- `backend/app/Accounts/AccountLifecycle.php`
- `backend/app/Accounts/AccountProvisioning.php`
- `backend/app/Accounts/AccountRecovery.php`
- `backend/app/Accounts/SetupDelivery.php`
- `backend/app/Approval/ApprovalPolicyChanges.php`
- `backend/app/Approval/ApprovalPolicyResolver.php`
- `backend/app/Approval/BusinessClosureApproval.php`
- `backend/app/Authorization/AccountRecoveryAccess.php`
- `backend/app/Authorization/AuthorizationAudit.php`
- `backend/app/Authorization/AuthorizationBoundary.php`
- `backend/app/Authorization/ClearanceChanges.php`
- `backend/app/Authorization/ContextualAuthorization.php`
- `backend/app/Authorization/EffectiveGrants.php`
- `backend/app/Authorization/EntityRoleAccess.php`
- `backend/app/Authorization/EntityRoles.php`
- `backend/app/Authorization/MappingAccessChanges.php`
- `backend/app/Authorization/MappingContextPolicy.php`
- `backend/app/Authorization/OrganizationAccessDelegation.php`
- `backend/app/Authorization/PermissionCatalogue.php`
- `backend/app/Authorization/RestrictionChanges.php`
- `backend/app/Authorization/ScopeAdministration.php`
- `backend/app/Authorization/TrustedOwnership.php`
- `backend/app/Commercial/EffectiveEntitlements.php`
- `backend/app/Commercial/ModuleAvailability.php`
- `backend/app/Communication/BusinessNotifications.php`
- `backend/app/Console/Commands/BindBusinessOwnerAccount.php`
- `backend/app/Http/Controllers/AccountLifecycleController.php`
- `backend/app/Http/Controllers/AccountRecoveryController.php`
- `backend/app/Http/Controllers/AuthorizationContextController.php`
- `backend/app/Http/Controllers/BusinessLifecycleController.php`
- `backend/app/Http/Controllers/BusinessNotificationController.php`
- `backend/app/Http/Controllers/CommercialController.php`
- `backend/app/Http/Controllers/EntityRoleController.php`
- `backend/app/Http/Controllers/ModuleAvailabilityController.php`
- `backend/app/Http/Controllers/OrganizationAccessController.php`
- `backend/app/Http/Controllers/OrganizationDelegationController.php`
- `backend/app/Http/Controllers/OrganizationUserController.php`
- `backend/app/Http/Controllers/PermissionCatalogueController.php`
- `backend/app/Http/Controllers/ProviderUserController.php`
- `backend/app/Http/Controllers/ScopeAdministrationController.php`
- `backend/routes/browser.php`
- `backend/routes/console.php`
- `backend/tests/Feature/BusinessLifecycleTest.php`
- `backend/tests/Feature/BusinessNotificationTest.php`
- `backend/tests/Feature/ClientActivationTest.php`
- `backend/tests/Feature/DelegationDenyTest.php`
- `backend/tests/Feature/EntityRolesTest.php`
- `backend/tests/Feature/ModuleAvailabilityTest.php`
- `backend/tests/Feature/OrganizationUserSetupTest.php`
- `backend/tests/Feature/PermissionCatalogueTest.php`
- `backend/tests/Feature/PlatformBoundaryTest.php`
- `backend/tests/Feature/PortalBootstrapTest.php`
- `backend/tests/Feature/ProviderAccountTest.php`
- `backend/tests/Feature/SafeExceptionDiagnosticsTest.php`
- `backend/tests/Feature/ShadowComparisonTest.php`
- `docs/agent-contracts.sha256`
- `docs/authorization-communication-dec2-proposal.md`
- `docs/authorization-development-backlog.md`
- `docs/authorization-development-checkpoint-inventory.md`
- `docs/authorization-group-a-auth11-matrix.md`
- `docs/authorization-group-c-evidence.md`
- `docs/authorization-implementation-status.md`
- `docs/authorization-notification-event-matrix.md`
- `docs/authorization-owner-governance-dec1-proposal.md`
- `frontend/package-lock.json`
- `frontend/package.json`
- `frontend/src/views/apps/authorization/access-operation-contract.ts`
- `frontend/src/views/apps/authorization/access-operations.test.tsx`
- `frontend/src/views/apps/authorization/access-operations.tsx`
- `frontend/src/views/apps/authorization/business-lifecycle.test.tsx`
- `frontend/src/views/apps/authorization/business-lifecycle.tsx`
- `frontend/src/views/apps/authorization/catalogue-contract.ts`
- `frontend/src/views/apps/authorization/clearances.test.tsx`
- `frontend/src/views/apps/authorization/clearances.tsx`
- `frontend/src/views/apps/authorization/client.test.tsx`
- `frontend/src/views/apps/authorization/client.tsx`
- `frontend/src/views/apps/authorization/module-availability.test.tsx`
- `frontend/src/views/apps/authorization/module-availability.tsx`
- `frontend/src/views/apps/authorization/notification-settings.test.tsx`
- `frontend/src/views/apps/authorization/notification-settings.tsx`
- `frontend/src/views/apps/authorization/permissions.test.tsx`
- `frontend/src/views/apps/authorization/permissions.tsx`
- `frontend/src/views/apps/authorization/restriction-approvals.test.tsx`
- `frontend/src/views/apps/authorization/restriction-approvals.tsx`
- `frontend/src/views/apps/authorization/restriction-contract.ts`
- `frontend/src/views/apps/authorization/roles.test.tsx`
- `frontend/src/views/apps/authorization/roles.tsx`
- `frontend/src/views/apps/authorization/scope-clearance-contract.ts`
- `frontend/src/views/apps/authorization/scopes.test.tsx`
- `frontend/src/views/apps/authorization/scopes.tsx`
- `frontend/src/views/apps/role-approvals/role-approvals.test.tsx`
- `frontend/src/views/apps/role-approvals/role-approvals.tsx`
- `frontend/src/views/pages/auth/login/login-v3/login-v3-form.test.tsx`
- `frontend/src/views/pages/auth/login/login-v3/login-v3-form.tsx`
- `frontend/src/views/pages/onboarding/portal-setup/index.tsx`
- `frontend/tests/access-operation-contract.test.mjs`
- `frontend/tests/catalogue-contract.test.mjs`
- `frontend/tests/client-contract.test.mjs`
- `frontend/tests/restriction-contract.test.mjs`
- `frontend/tests/scope-clearance-contract.test.mjs`
- `frontend/vitest.config.ts`
- `frontend/vitest.setup.ts`

### Keep outside Git
- `.agents_tmp/`
- `frontend/coverage-frontend/`
