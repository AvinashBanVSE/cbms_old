## Mandatory Development Planning, Execution and Completion Discipline

Before implementing any assigned task, fully understand its approved requirements, existing implementation, dependencies, affected components, authorization boundaries, business rules, edge cases, and acceptance criteria.

Every assigned task must have a precise and measurable Definition of Done before implementation begins.

Implementation, validation, integration, security enforcement, regression testing, runtime verification, defect correction, cross-impact analysis, and applicable documentation updates are inseparable parts of the same task.

A task must not be considered complete merely because its code, component, page, route, API, or database operation has been implemented.

Complete and verify every independently executable requirement within the authorized task scope before stopping.

Do not voluntarily defer unfinished requirements to a subsequent session, increment, or assignment.

If a defect is discovered during verification, correct its root cause, review all affected functionality, and repeat the necessary verification within the same assignment.

For every applicable operation, verify:

- Correct authorized actor and target context.
- Actual business prerequisites.
- Successful functional execution.
- Correct persisted state and refreshed application state.
- Applicable authorization, scope, restrictions, clearance, entitlement, and approval requirements.
- Relevant invalid, unauthorized, boundary, and failure scenarios.
- Cross-impact on existing functionality.
- Meaningful regression protection.

Do not substitute partial evidence, successful page rendering, API availability, historical test results, or passing unrelated tests for actual functional acceptance.

If a genuine blocker prevents completion, document its exact cause, supporting evidence, attempted resolutions, affected requirements, and required decision or external dependency. Continue every unaffected authorized requirement.

Never introduce unauthorized business concepts or architectural changes to bypass a blocker.

Do not weaken security controls, validation, tests, acceptance criteria, or coverage requirements to obtain a successful result.

Report completion against the original acceptance criteria. Do not redefine the assigned scope or Definition of Done to match partially completed work.

Implementation completion, verified completion, and project-owner acceptance must remain separate statuses.

Do not begin the next development milestone until the current milestone satisfies its applicable completion requirements and receives the required project-owner authorization.

## Mandatory Acceptance Scope Preservation

The original approved task scope and acceptance criteria must remain authoritative throughout all development sessions, continuations, checkpoints, and handovers.

An outstanding requirement must never disappear from the acceptance matrix merely because it was omitted from a subsequent progress report.

Every original requirement must remain explicitly tracked until it is verified complete, formally determined not applicable, or blocked with documented evidence.

Before declaring a milestone complete, reconcile the entire original acceptance matrix against actual current evidence.

Do not derive the remaining scope solely from the latest progress report or the most recent agent's suggested next task.

Previously verified evidence may be reused only when it remains valid for the current implementation.

Any regression, changed requirement, invalidated evidence, or newly discovered cross-impact must be explicitly reconciled.

Never reduce or redefine the original acceptance scope to match the work already completed.

## Mandatory Execution Efficiency and Resumable Operation Completion

Organize development and verification into manageable, independently measurable operation batches.

Complete each operation, including its applicable persistence verification, security checks, defect correction, and cross-impact review, before voluntarily moving to another operation.

Maintain an operation-level persistent checkpoint throughout execution, rather than relying solely on end-of-session summaries.

When an unavoidable execution limit is reached, preserve the exact completed state, outstanding acceptance criteria, and next safe executable action.

On continuation, resume directly from that checkpoint without repeating completed investigations, valid environment setup, or unaffected verification.

Execution limits may interrupt work, but must never cause loss of scope, loss of evidence, inaccurate completion claims, or unnecessary repetition.

Do not confuse an unfinished prerequisite with an unavoidable blocker.

## Mandatory Workflow Prerequisite Analysis

Before implementing or integrating any business operation, trace its complete authoritative backend execution path and identify all mandatory configuration, data, lifecycle, authorization, approval, credential, and external-service prerequisites.

Implement appropriate prerequisite handling, validation, and failure-state presentation before exposing the operation through the frontend.

Distinguish successful record creation from subsequent delivery, activation, approval, and operational readiness.

Do not introduce artificial prerequisites or rely exclusively on frontend validation.

Verify all applicable prerequisite conditions and their failure scenarios within the same assignment.