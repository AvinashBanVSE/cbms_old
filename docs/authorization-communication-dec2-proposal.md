# DEC-2 — SMS and WhatsApp Communication Decision Proposal

## Existing approved requirements

- CBM supports OTP delivery through email, SMS to a registered mobile number, and WhatsApp to a registered mobile number.
- OTP and temporary-password delivery must not contain URLs, links, QR codes, or equivalent link actions.
- Optional business notifications currently use exact-business configuration, authorized user/role recipients, versioned policies, audit/outbox history, and approved email only.
- Optional notification messages must not contain credentials, target identity, links, or untrusted event payloads.
- Communication delivery and notification routing remain separate concerns.

Authoritative references include the Master Business and Architecture Decisions, `BusinessNotifications`, `ApprovedEmail`, `SetupDelivery`, `AccountRecovery`, and the current notification event matrix at `docs/authorization-notification-event-matrix.md`.

## Current implementation

| Area | Current state | Evidence |
|---|---|---|
| Optional notification catalogue | 21 selectable events | `BusinessNotifications::EVENTS` |
| Optional notification configuration | Exact business, user/role recipients, version, configured approval | `BusinessNotifications`, notification controller/routes |
| Optional delivery | Email only | `ApprovedEmail::send`, `BusinessNotifications::deliverPending` |
| Credential/OTP delivery | Existing email-oriented `SetupDelivery` path with no-link protections | `SetupDelivery`, account setup/recovery tests |
| Delivery history | Pending/sending/sent/failed/cancelled rows | `business_notification_deliveries` |
| Audit | Domain audit event plus notification delivery record | `portal_events`, notification delivery table |
| Recipient authorization | Effective `notifications.receive` rechecked at claim time | `BusinessNotifications::selected`, `deliverPending` |
| Retry behavior | No automatic replay after an ambiguous external send | `deliverPending` claim/send flow |
| External provider configuration | No SMS or WhatsApp provider configured | Source/configuration inspection |

## Missing capabilities and decisions

| Decision area | Missing question | Security/operational consequence |
|---|---|---|
| Channel scope | Are SMS/WhatsApp for OTP only, optional notifications, or both? | Optional notifications have different consent, content, recipient, and audit requirements from OTP |
| Configuration ownership | Main Portal, Business Entity, or both? | Wrong jurisdiction can allow cross-entity delivery configuration |
| Mobile verification | What proves the registered number is controlled by the account? | A login alias is not proof of SMS/WhatsApp ownership; unverified numbers enable account takeover |
| Provider selection | Which provider(s), regions, and data-processing terms are approved? | Provider choice affects privacy, residency, delivery status, and idempotency |
| Credential management | Where are provider credentials stored and rotated? | Secrets must remain outside source/config commits and be access-controlled |
| Failure handling | What is a permanent failure versus temporary failure? | Incorrect classification can silently lose OTPs or expose repeated attempts |
| Retry policy | Which messages may retry, with what limit/backoff? | OTP replay and duplicate notifications create security and usability risks |
| Ambiguous delivery | What happens when provider acceptance is unknown? | Blind retry can duplicate OTPs or security notifications |
| Deduplication | What is the idempotency key? | Provider/application mismatch can duplicate messages |
| Sensitive notifications | Which events may use SMS/WhatsApp? | Short channels can expose sensitive state and have weaker privacy controls |
| Opt-in/consent | Is optional notification channel opt-in required? | Unauthorized messages may violate business/security requirements |

## Viable options

### Option A — Email-only operational baseline (recommended until decision)

Keep current implementation as the only active channel. Continue to prepare channel-neutral notification contracts, but do not advertise or configure SMS/WhatsApp. This avoids unapproved providers, secret handling, ambiguous-delivery semantics, and false availability claims.

### Option B — OTP-only SMS/WhatsApp first

Implement provider-backed SMS/WhatsApp only for OTP and temporary-password flows. Require verified mobile ownership, per-account channel availability, provider credentials in a secret manager, bounded attempts, provider idempotency keys, and explicit ambiguous-send handling. Keep optional business notifications email-only until separately approved.

### Option C — OTP and selected optional notifications

Extend Option B to a decision-approved subset of low-sensitivity events. Add channel-specific policy configuration, content templates, consent, rate limits, provider delivery status, and event/channel deduplication. Sensitive events remain email-only or are prohibited.

## Technical recommendation

Adopt **Option A immediately** and decide whether to authorize **Option B** as a separate implementation increment. Do not implement Option C without an approved event-by-event sensitivity and consent decision. If Option B is approved, implementation must first define provider, credential storage, verified-number lifecycle, message templates, rate limiting, idempotency, failure taxonomy, ambiguous-send handling, audit fields, and PostgreSQL/integration regression scenarios. No provider should be selected, purchased, activated, or configured as part of this assignment.

## Decision requested

1. Are SMS and WhatsApp authorized for OTP delivery in the next implementation increment?
2. If yes, which approved provider/region and credential-management mechanism apply?
3. Are either channel authorized for optional notifications? If yes, identify the exact event subset, configuration owner, consent rule, and sensitive-information restrictions.
4. Define retry and ambiguous-delivery semantics before implementation.
