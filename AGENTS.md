# CBMS agent entry point

Use this file before exploring the repository.

1. Run `scripts/check-agent-contracts.sh`.
2. If it reports `fresh`, read `docs/agent-contracts.md` and then inspect only the files relevant to the task. Do not inventory or rescan the whole tree.
3. If it reports `stale`, inspect only the changed contract-source files it prints. Reconcile `docs/agent-contracts.md` before relying on the affected statements.
4. Treat cited source code as evidence of implemented behavior. Approved Master Decisions and authorization-policy-decisions.md govern intended behavior. The reference is a navigation aid, never a substitute for authorization, validation, or tests. Check the stable backlog before extending an incomplete contract.

## Contract ownership

The agent that changes a contract source owns the reference in the same change:

- If observable contract semantics changed, update the affected statement and its source citation.
- If the edit was semantic-neutral, review the affected statement without rewriting it.
- In either case, refresh the verified source tree using the procedure in `docs/agent-contracts.md` and run the checker again.
- Add a new durable statement only when a fact crosses modules or stacks, is expensive to reconstruct, and being wrong can cause a real defect. Do not add inventories, implementation walkthroughs, or task status.

Keep project documentation in English. Do not change product behavior merely to make it match the reference.

## Development-only baseline (mandatory)

CBMS has not entered production. Implement the final approved architecture directly. Do not retain obsolete business rules, API fields, legacy-only UI, migration shims, or compatibility branches solely to support an earlier development snapshot. Correct original migrations, contracts, and fixtures together where necessary. Preserve approved security boundaries, business concepts, audit requirements, and valid existing functionality. This does not authorize resetting or deleting a developer's existing database, changing production state, or rewriting Git history. Document schema changes that require a fresh disposable development/test database; do not claim runtime verification without executing the required tests.

## Single source of truth (mandatory)

Before changing a cross-cutting rule, identify its authoritative implementation or persisted definition and inspect its consumers. Reuse that owner; do not add a second permission evaluator, policy resolver, eligibility predicate, catalogue, or independently maintained copy of a business rule. Stable identifiers in schemas and API contracts are not independent decision sources. Keep operation-specific authority in the existing authority service and shared mechanics in their existing shared owner. A projection, cache, workflow snapshot, or UI validation must not become an independent enforcement authority. If duplication is found, reconcile it against the approved architecture and existing authoritative source before extending that path; never silently change a business decision. Review affected consumers and add regression coverage in the same change. Record development progress only against the stable workstream IDs in `docs/authorization-development-backlog.md`; historical reports are evidence, not a second current backlog. Do not treat a passing source checksum or syntax check as runtime acceptance.
