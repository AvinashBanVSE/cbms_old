# Group C — Administrative Lockout and Provider Lifecycle Evidence

## Scope and current result

Group C is **not yet Verified Complete** because DEC-1 Owner designation/replacement jurisdiction remains unresolved and broader final acceptance is still required. The independently actionable implementation paths below are present and were verified against disposable PostgreSQL by the focused regression run. No new recovery authority or Owner governance model was introduced.

Focused command:

```text
backend/./vendor/bin/phpunit \
  tests/Feature/ProviderAccountTest.php \
  tests/Feature/OrganizationUserSetupTest.php \
  tests/Feature/ClientActivationTest.php \
  tests/Feature/ServiceProviderMigrationTest.php \
  tests/Feature/PlatformBoundaryTest.php \
  tests/Feature/BusinessLifecycleTest.php \
  tests/Feature/BusinessNotificationTest.php \
  tests/Feature/PermissionCatalogueTest.php
```

Result: **123 tests, 2,237 assertions, 0 failures**.

## Independent Group C scenario matrix

| Requirement | Entity / entry point | Authoritative implementation | Current enforcement | Evidence | Result |
|---|---|---|---|---|---|
| Hierarchical administrative recovery | Organization and Sub-Portal account recovery routes | `AccountRecoveryAccess`, `AccountRecovery`, `ApprovalPolicyChanges` | Main Portal, provider, Owner, local, and delegated recovery authorities are distinct; legal Owner targets are protected from delegated/local recovery; exact target and current authority are rechecked | `OrganizationUserSetupTest::test_explicit_owner_binding_limits_provider_recovery_and_preserves_independent_review`, protected recovery tests | IMPLEMENTED AND VERIFIED |
| Pending recovery authority freeze | Recovery initiation and credential completion | `AccountRecovery::pendingProofs`, `AccountRecovery`, `AuthorizationBoundary` | Pending recovery removes effective authority; proof completion does not change lifecycle state; target, state, epoch, and setup proof are revalidated | `OrganizationUserSetupTest::test_recovery_proof_never_changes_account_lifecycle_and_blocks_effective_authority` | IMPLEMENTED AND VERIFIED |
| Last-administrator protection | Role, scope, restriction, catalogue and lifecycle mutation paths | `MainPortalAccess`, `AuthorizationBoundary`, `EntityRoles`, `ScopeAdministration`, `RestrictionChanges` | Mutations require preservation of an independently viable administrative or console-recovery path; retained grants and emergency restriction rules are preserved | `PlatformBoundaryTest`, `OrganizationUserSetupTest`, protected boundary tests | IMPLEMENTED AND VERIFIED for covered paths |
| Direct permission removal | Role/direct-access/restriction writers | `EntityRoles`, `MappingAccessChanges`, `RestrictionChanges` | Removal authority is separate from grant authority; exact target, business, scope, association, grant ceiling, inactive status, and current authority are rechecked | `OrganizationUserSetupTest`, `EntityRolesTest`, protected deny/delegation suites | IMPLEMENTED AND VERIFIED |
| Role modification and revocation | Entity role controller and shared role writer | `EntityRoleController`, `EntityRoles` | Assigned-role edits, revocations, emergency restrictions, retained inactive permissions, and reviewer revalidation use the canonical role writer | `EntityRolesTest`, `OrganizationUserSetupTest` | IMPLEMENTED AND VERIFIED |
| Permission deactivation | Catalogue mutation and effective grant resolver | `PermissionCatalogue`, `EffectiveGrants`, `AuthorizationEvaluator` | Global inactive state suppresses effective access, freezes stored grants, prevents new assignment, and restores authority only after reactivation subject to Deny/scope | `PermissionCatalogueTest`, populated-data evidence recorded in backlog | IMPLEMENTED AND VERIFIED |
| Direct Deny | Deny creation/removal/expiry/exception paths | `EntityRoles`, `RestrictionChanges`, `DenyExceptions` | Deny is exact-principal/action/business context; record exceptions require valid `RecordTargets`; foreign/unknown targets fail closed | `DenyExceptionsTest`, `CrossEntityDenyIsolationTest`, `MandatoryBoundaryTest` | IMPLEMENTED AND VERIFIED |
| Scope and association removal | Scope, association, direct-access and mapping writers | `ScopeAdministration`, `MappingAccessChanges`, `AuthorizationBoundary` | Scope/association is independent of role/grant content; removal narrows access and cannot manufacture authority; exact entity and live relationship are checked | `PlatformBoundaryTest`, `OrganizationUserSetupTest` | IMPLEMENTED AND VERIFIED |
| Account suspension | Organization, Sub-Portal, and Main Portal Owner paths | `AccountLifecycle`, `PortalOwnerRecovery` | Suspension increments session state, revokes client instances, clears recovery delivery state, preserves recoverability, and permits compromised Owner suspension | `OrganizationUserSetupTest::test_account_lifecycle_revokes_sessions_and_preserves_business_records`, `ProviderAccountTest::test_designated_owner_can_be_suspended_but_not_terminated_before_replacement` | IMPLEMENTED AND VERIFIED |
| Account restoration | Organization and Sub-Portal lifecycle routes | `AccountLifecycle::restorationPlan`, `ApprovalPolicyChanges`, `AccountLifecycle::restore` | Exact account/business/state/session/authority fingerprint, configured policy, current reviewer, lock, transaction, and completed-plan proof are required | `OrganizationUserSetupTest::test_restoration_approval_invalidates_on_session_epoch_or_retained_authority_change` | IMPLEMENTED AND VERIFIED |
| Account termination | Organization and Sub-Portal lifecycle routes | `AccountLifecycle::restrict` | Termination is irreversible, revokes sessions/tokens and recovery setup, retains audit/history, and rejects designated Owner termination before replacement | `ProviderAccountTest::test_designated_owner_can_be_suspended_but_not_terminated_before_replacement`, lifecycle suite | IMPLEMENTED AND VERIFIED for covered paths |
| Provider account lifecycle | Sub-Portal provider account routes | `AccountLifecycle` with provider context | Provider business, account, state, reviewer, and restoration policy are exact; provider access is separate from Organization access | `ProviderAccountTest`, `OrganizationUserSetupTest` | IMPLEMENTED AND VERIFIED for covered paths |
| Provider migration | Provider migration route and service | `ServiceProviderMigration` | Scope, source/destination, tenant manifest, relationship, epochs, lock and transaction are revalidated; notifications fan out only to affected businesses | `ServiceProviderMigrationTest` | IMPLEMENTED AND VERIFIED |
| Existing Owner Account protection | Owner designation and lifecycle routes | `BusinessOwnerAccounts`, `AccountLifecycle`, `AccountRecoveryAccess` | Existing eligible account only; no Main Portal Owner reuse; exact replacement proof; no-op replacement rejected; termination blocked without replacement | `ProviderAccountTest`, `OrganizationUserSetupTest` owner-binding scenarios | IMPLEMENTED AND VERIFIED |
| Compromised administrator restriction | Lifecycle, emergency role restriction, Direct Deny | `AccountLifecycle`, `EntityRoles`, `RestrictionChanges` | Compromised administrator can be suspended/restricted immediately; restrictive operations do not require positive-grant approval; reason and audit are mandatory | lifecycle, role, restriction and protected suites | IMPLEMENTED AND VERIFIED |
| Session and token invalidation | Recovery, suspension, deactivation, termination, provider migration | `AccountLifecycle`, `AccountRecovery`, `PortalOwnerRecovery`, `ClientActivation`, `AuthorizationVersion` | Session epochs increment; client instances/tokens are revoked; account and installation epochs are incorporated into effective authorization | `ClientActivationTest`, `OrganizationUserSetupTest`, `PlatformBoundaryTest` | IMPLEMENTED AND VERIFIED |
| Independent recovery/restoration authority | Recovery and lifecycle approval paths | `AccountRecoveryAccess`, `ApprovalPolicyChanges`, `AccountLifecycle` | Recovery and restoration use distinct operation permissions and configured policies; requester-supplied reviewer nominations are rejected; current authority is revalidated | `OrganizationUserSetupTest`, approval suites | IMPLEMENTED AND VERIFIED |

## Confirmed defects and corrections

No independently actionable Group C defect was confirmed by the focused source review and 123-test PostgreSQL run. The remaining Group C limitation is governance scope, not an identified failed implementation: the authority permitted to designate or replace Regular Owner Accounts for Organization and Sub-Portal entities is not approved. DEC-1 is recorded separately in `docs/authorization-owner-governance-dec1-proposal.md`.

## Decision-independent completion update

The focused Group C acceptance matrix was re-executed against the disposable PostgreSQL test schema and the full backend suite. No independently actionable Group C defect was found in the existing authoritative lifecycle, recovery, lockout, provider, migration, Direct Deny, scope, deactivation, session/token, restoration, or replay paths.

| Exact acceptance reference | Fresh/populated scenario | Regression evidence | Result |
|---|---|---|---|
| Account lifecycle, session/token invalidation, stale effective authority | Fresh PostgreSQL entities with existing accounts, grants, scopes, sessions and client instances; suspension/restoration/termination paths | `OrganizationUserSetupTest::test_account_lifecycle_revokes_sessions_and_preserves_business_records`; `ClientActivationTest` lifecycle/revocation methods; full backend suite | PASS |
| Existing Owner suspension and termination guard | Fresh PostgreSQL Sub-Portal with existing Owner binding; suspension attempted before replacement and termination rejected | `ProviderAccountTest::test_designated_owner_can_be_suspended_but_not_terminated_before_replacement` | PASS; DEC-1 jurisdiction unchanged |
| Hierarchical recovery and protected-target restrictions | Fresh PostgreSQL Organization/Sub-Portal accounts with explicit Owner binding, provider/local/delegated actors, pending recovery, and terminal states | `OrganizationUserSetupTest::test_explicit_owner_binding_limits_provider_recovery_and_preserves_independent_review`; `test_protected_recovery_requires_explicit_scoped_permission_and_never_recovers_owner_or_terminal_accounts`; `test_recovery_proof_never_changes_account_lifecycle_and_blocks_effective_authority` | PASS |
| Inactive permission freeze and retained authority | Populated disposable schema with existing role/direct/delegated grants and inactive catalogue permissions | `OrganizationUserSetupTest::test_inactive_permission_freezes_existing_delegation_revocation`; `PermissionCatalogueTest::test_global_status_freezes_grants_and_restoration_revalidates_impact`; full backend suite | PASS |
| Provider migration and relationship isolation | Fresh PostgreSQL source/destination providers with populated tenant/business relationships and stale scope conditions | `ServiceProviderMigrationTest::test_scope_is_revalidated_and_migration_preserves_tenant_bound_records` | PASS |
| Direct Deny, scope, association and role lockout boundaries | Populated disposable entities with direct grants, restrictions, role assignments, associations and scopes | Protected `CrossEntityDenyIsolationTest`, `DelegationDenyTest`, `GrantResolverBypassTest`, `MandatoryBoundaryTest`; `PlatformBoundaryTest`; `EntityRolesTest` | PASS |
| Restoration replay and current-authority invalidation | Populated account with prior session epoch and retained authority changed after request creation | `OrganizationUserSetupTest::test_restoration_approval_invalidates_on_session_epoch_or_retained_authority_change` | PASS |
| Transactional/concurrent authority mutation safety | PostgreSQL independent-connection lock scenarios and transactional writers | `AuthorityMutationLockTest`; full backend suite | PASS |

Current Group C evidence execution: full backend **497 tests, 5,991 assertions, 0 failures** with PCOV; the focused Group C/D additions and existing suites passed. The only remaining Group C implementation decision is DEC-1 Owner designation/replacement jurisdiction. No new Owner authority or Distributor/Shop Owner concept was introduced.

- Complete DEC-1 decision and implement/verify only the selected Owner designation jurisdiction.
- Execute any additional decision-specific recovery and replacement regressions.
- Complete broader Group C integration and final acceptance evidence without weakening the existing console-only Main Portal Owner recovery boundary.
