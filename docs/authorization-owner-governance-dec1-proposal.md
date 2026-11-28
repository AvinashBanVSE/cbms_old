# DEC-1 — Owner Account Governance Decision Proposal

## Purpose

This document isolates the unresolved Regular Owner Account designation and replacement jurisdiction. It does not approve or implement a new governance model. The existing Main Portal Owner recovery mechanism remains console-only and installation-bound.

## Existing invariants that remain approved

- Legal ownership is represented by `ownership_links` and `ownership_holders`; an account designation never changes legal ownership.
- `business_owner_accounts` binds an existing eligible account to an existing ownership link.
- `BusinessOwnerAccounts::bind` is an interactive console operation, requires exact business/ownership/account identifiers, rejects ambiguous identities, rejects Main Portal Owner reuse, requires an existing recoverable account, requires explicit replacement proof, and audits the change.
- Account ownership does not itself create a permission or scope.
- A designated Owner may be suspended when compromised.
- Irreversible termination of a designated Owner is blocked until replacement.
- Main Portal Owner recovery remains exclusively through the existing VPS/console path in `PortalOwnerRecovery`.
- Credential recovery, lifecycle restoration, emergency restriction, Direct Deny, scope, and session/token invalidation remain separate authorities and mechanisms.

## Decision matrix

| Entity level | Operation | Existing approved authority | Current implementation | Missing jurisdiction/decision | Privilege and lockout risk | Recommendation | Post-decision implementation/verification |
|---|---|---|---|---|---|---|---|
| Main Portal | Designate/replacement of installation Owner | Installation-bound console recovery/installation ownership only | Initial Owner is created by installation flow; later recovery is `PortalOwnerRecovery`; no ordinary web designation | None for recovery; ordinary replacement outside the approved console recovery rule must not be inferred | Web designation could create platform-wide authority or orphan the installation | Preserve console-only path; any broader designation requires explicit decision | If expanded, add an installation-bound console operation, transaction/lock proof, audit, session invalidation and protected tests |
| Organization | Bind first Owner Account to an existing legal ownership link | Existing `accounts:bind-business-owner` console command and `BusinessOwnerAccounts::bind` | Implemented; exact account, association, state, identity and ownership-link checks | Which actor/jurisdiction may invoke this outside maintenance console is unspecified | Local manager could self-promote or bypass legal ownership; no Owner could make recovery unrecoverable | Keep maintenance-console-only until owner jurisdiction is approved | If delegated, define exact authority, reviewer independence, replacement proof, lockout invariant and runtime tests |
| Organization | Replace designated Owner Account | Existing command supports `--replace` with exact previous account code | Implemented through `BusinessOwnerAccounts::bind`; replacement is atomic and audited | Whether Organization Owner, parent, Main Portal, or independent recovery authority may initiate | Self-replacement, unauthorized takeover, or simultaneous replacement race | Require explicit governing authority; recommended default is parent/Main Portal-controlled operation, not local Owner self-service | Add approved route/permission only after decision; test concurrent replacement, old-owner loss, sessions, recovery and audit |
| Organization | Remove Owner Account without replacement | Existing lifecycle blocks termination of designated Owner; suspension remains allowed | `AccountLifecycle::restrict` rejects termination while bound; suspension permitted | Whether unbinding without replacement is ever allowed | Unbinding can destroy the last recovery path | Reject removal without replacement; permit suspension only for compromise | Verify all account, role, deny, scope and recovery paths preserve one viable replacement or parent recovery path |
| Organization | Owner credential recovery | Existing hierarchical recovery rules and configured recovery policy | `AccountRecoveryAccess::requireTarget` protects Owner targets from delegated/local authority; parent/Main Portal path remains | Exact governing jurisdiction for non-Main Portal Owner replacement/recovery is unresolved | A compromised Owner could recover itself or a local manager could recover the Owner | Preserve current parent/Main Portal and explicit owner rules; no delegated recovery of legal Owner | After decision, test every lifecycle/recovery actor and pending-recovery exclusion |
| Sub-Portal | Bind first Owner Account | Existing console maintenance operation | `BusinessOwnerAccounts::bind` verifies provider account and ownership link | Exact provider-vs-Main Portal jurisdiction for designation | Provider self-promotion could create provider-wide authority | Require explicit provider owner-governance decision; keep console-only meanwhile | Add only approved provider-scoped authority and independent verification |
| Sub-Portal | Replace designated Owner Account | Existing `--replace` command | Atomic exact replacement and audit | Whether provider Owner or Main Portal controls replacement | Provider Owner could replace itself or remove the last administrator | Recommended: Main Portal or explicitly approved provider governance, never implicit ownership permission | Test replacement race, old sessions, recovery authority, termination guard and audit |
| Sub-Portal | Remove/terminate Owner Account | Existing termination guard | Designated Owner cannot be terminated before replacement; suspension allowed | No unresolved safety rule; authority jurisdiction for replacement remains open | Unrecoverable provider administration | Keep termination guard | Runtime test with replacement and failed replacement |
| Sub-Portal | Owner credential recovery | Provider recovery authority exists for protected Owner target | `AccountRecoveryAccess` allows provider recovery only when actor has `provider.organizations.recover_owner`; delegated/local paths reject Owner | Whether this permission is sufficient for designation/replacement is not approved | Broad provider recovery can compromise legal Owner account | Keep recovery permission separate from designation/replacement; do not conflate them | Verify cross-provider and ownership-link isolation |
| Distributor / Shop | Designate a system Owner Account | No approved Owner Account designation requirement identified | No `business_owner_accounts` designation for these kinds; ownership is persisted through shared ownership links | Whether these entities require an independent Owner Account concept | Inventing one would create a new business concept and authority path | Do not add Owner Account designation without a new approved decision | If required, define legal ownership, recovery, replacement, lockout and permission semantics first |

## Options for the unresolved jurisdiction

### Option 1 — Main Portal-controlled designation and replacement (recommended)

The installed Main Portal or an explicitly authorized Main Portal console operator performs designation/replacement for Organization and Sub-Portal entities. Local Owner status remains a recovery fact, not a permission. This minimizes privilege escalation and preserves an independent parent recovery path.

### Option 2 — Parent/provider-controlled designation with independent review

The governing parent or provider may designate/replace a child Owner using a new operation-specific permission and configured independent approval. This provides delegated administration but requires a new jurisdiction contract, reviewer eligibility, lockout proof, and extensive regression coverage.

### Option 3 — Local Owner-controlled replacement

The current designated Owner may replace itself or another Owner. This is the highest-risk option: a compromised Owner could transfer recovery control, and a mistaken action could remove the last administrative path. It is not recommended without explicit safeguards and approval.

## Decision requested

For Organization and Sub-Portal entities, select the authority permitted to designate and replace `business_owner_accounts` bindings: Main Portal only, governing parent/provider with independent review, or another explicitly defined authority. Confirm that Distributor and Shop entities do not receive a new Owner Account concept unless separately approved.

Until this decision is recorded, the current safe implementation remains: interactive console-only binding, exact replacement proof, no self-service designation, no Owner termination without replacement, and preserved Main Portal console recovery.

---

## Recovery reconciliation (authorized documentation update)

This proposal is retained for provenance. The architectural decision recovery pass established that **most questions in the matrix above are already answered by the approved Master Decisions and are not open**:

| DEC-1 question | Authoritative answer (existing approved decision) | Classification |
|---|---|---|
| Legal Ownership vs System Owner Account vs User account | Master Decisions §3.8 "An owner… is not the same thing as a User account"; §3.8.1 "Owner ID is not a login credential or User ID"; §4.3 "Ownership is independent of authority"; §20.5 worked example | PREVIOUSLY APPROVED — EXPLICIT |
| Distributor/Shop ownership | §3.9, §3.10, §3.12, §20.1–20.3: Distributor/Shop Owner-ID set equals the Parent Organization's; "the Organization entity itself is not the legal Owner" | PREVIOUSLY APPROVED — EXPLICIT |
| Independent Owner-Account concept for Distributor/Shop | No such designation concept exists in the approved structure; ownership is via Ownership Links against the Organization Owner-ID set | RESOLVED BY EXISTING APPROVED ARCHITECTURE |
| Hierarchical recovery jurisdiction | §15.9: "The Organization Owner may recover Organization and its structural Distributor/Shop accounts… An associated Sub-Portal's authorized actor may recover the Organization Owner; Main Portal's authorized actor may recover that Owner directly… No fixed role name confers this authority." | PREVIOUSLY APPROVED — EXPLICIT |
| Main Portal Owner recovery mechanism | §15.9: "exclusively through an internal command executed from the authorized VPS console. No web, REST, desktop/mobile recovery route… is permitted for that account." | PREVIOUSLY APPROVED — EXPLICIT |
| Lockout protection / viable recovery path | §15.9 "Preserve a viable administrative/recovery path without requiring a compromised account to remain active."; §15.10 termination effects; D3 emergency restriction/restoration | PREVIOUSLY APPROVED — EXPLICIT |
| Identity-verification attestation | §15.9: "The application must not impose or track an identity-verification method, documents, workflow, verification status or attestation." | PREVIOUSLY APPROVED — EXPLICIT |

### Narrow remaining open item (only one)

**Console Owner-Account designation/replacement operator.** §15.9 fixes the *recovery* authority by role-relationship and constrains Main Portal Owner recovery to the VPS console. It does **not** explicitly name the operating actor permitted to run the already-approved interactive `business_owner_accounts` bind/replace command outside maintenance, nor does it establish that console-only handling applies to designation/replacement of every other Owner Account. This is a narrow **PARTIALLY DECIDED** implementation detail — not an undecided ownership hierarchy.

Options 2 and 3 in this proposal (parent/provider-delegated designation; local Owner self-service) would introduce a governance hierarchy absent from §15.9 and are **not approved**; they must not be adopted without explicit project-owner approval. Option 1 (console under Main Portal maintenance authority) is the only option consistent with §15.9. Until the operator is established, the existing safe implementation is preserved unchanged. No Owner-Account concept is introduced for Distributor or Shop.
