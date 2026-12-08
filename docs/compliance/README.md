# Compliance profile (jurisdiction-neutral)

This page describes what the platform does for common compliance obligations, what an agency must still do itself, and where the evidence is in the code. It does not name a jurisdiction. A jurisdiction pack (for example, for a specific country's privacy law) is a separate folder and is not written yet.

Written for: agency staff and reviewers deciding what to deploy and what to put in place around it.

This is an engineering statement, not legal advice. Nothing here says the platform conforms to any law. A qualified reviewer must check each claim before an agency relies on it.

## How packs are laid out

Each pack is a folder under `docs/compliance/`:

- `checklist.md`: one row per obligation, with columns *Obligation*, *What the platform does*, *What the agency must do*, *Evidence*.
- `config/`: settings the platform needs for the pack (retention periods, consent text, and so on), when a pack needs any.
- `SOURCES.md`: the primary legislation or standard each row was taken from, with version and date. No row is written from memory or from secondary summaries.
- `REVIEW.md`: name and role of the qualified reviewer, date reviewed, and open points. A pack is not marked ready until this file is filled in.

## Reference profile

### 1. Access control and authentication

| Area | What the platform does | What the agency must do | Evidence |
|---|---|---|---|
| Passwords | Stored as password hashes; the hash is never returned by `Core\Auth::login()`. | Set a password policy that suits the agency. | `src/php/core/Auth.php`, `src/php/migrations/0000_users.sql` |
| Multi-factor authentication | TOTP, one-time codes, WebAuthn and recovery codes exist. | Decide which roles must use MFA and enforce it. | `src/php/migrations/mfa_schema.sql`, `src/php/core/MultiFactorAuth.php` |
| Password reset | Tokens are stored as SHA-256 hashes, are single-use and expire. The response does not reveal whether an address is registered. | Set the token lifetime if the default is not acceptable. | `src/php/core/Auth.php`, `src/php/migrations/password_reset_schema.sql` |
| Rate limiting | A rate limiter and its storage table exist. Which endpoints it covers is not yet verified. | Confirm coverage for login and the API, and set the limits. | `src/php/migrations/rate_limit_schema.sql`, `src/php/core/RateLimiter.php` |

### 2. Audit and accountability

| Area | What the platform does | What the agency must do | Evidence |
|---|---|---|---|
| Audit trail | Security and data events are written to `audit_logs` with user, address, risk level and data. | Decide who reviews the trail, how often, and how long it is kept. | `src/php/migrations/audit_schema.sql`, `src/php/core/Auth.php` (`logAction`) |
| Alerts and retention rules | Tables exist for security alerts, retention rules and compliance reports. | Set the rules. The platform does not decide them. | `src/php/migrations/audit_schema.sql` |

### 3. Personal information (data protection)

| Area | What the platform does | What the agency must do | Evidence |
|---|---|---|---|
| Processing register | Tables for processing activities, privacy policies and transfers exist. | Fill them in for each service. The platform cannot know the lawful basis. | `src/php/migrations/gdpr_schema.sql` |
| Consent records | Consent records and cookie consent are stored. | Write the consent wording and decide when consent is the basis. | `src/php/migrations/gdpr_schema.sql` |
| Access, correction and erasure requests | Tables and a `GDPRCompliance` class exist for these requests. | Set response times and run the process. The erasure path is not yet verified end to end. | `src/php/migrations/gdpr_schema.sql`, `src/php/core/GDPRCompliance.php` |
| Breach records | A table exists for recording breaches. | Write the notification process and name who makes the decision. | `src/php/migrations/gdpr_schema.sql` |
| Automated decisions | A table exists for recording automated decisions. | Decide where human review is required (see I3 in `todo.md`). | `src/php/migrations/gdpr_schema.sql` |

### 4. Accessibility

| Area | What the platform does | What the agency must do | Evidence |
|---|---|---|---|
| WCAG 2.2 AA | Accessibility tests and a Lighthouse configuration exist. The accessibility gate is **not yet enforced in CI** (see `todo.md`, Automation). | Commission an audit of the pages the agency publishes. | `lighthouserc.js`, `tests/Accessibility/` |

### 5. Records management

| Area | What the platform does | What the agency must do | Evidence |
|---|---|---|---|
| Retention | A retention manager exists. Per-service retention is planned (I9 in `todo.md`). | Write the records policy and retention schedule. | `src/php/core/DataRetentionManager.php` |
| Export and deletion | Data export is exposed in the module base class. | Decide the format and who may request it. | `src/php/modules/ServiceModule.php` (`exportData`) |

## What is not covered

- Lawful-basis decisions, privacy notices, and the agency's policies. These are the agency's to write.
- Hosting, backup and disaster recovery. These are covered by the deployment docs, not by this profile.
- Any module's own legal rules, such as planning or licensing law. Each module needs its own review before going live.

## Jurisdiction packs

### New Zealand (`nz/`): draft, unreviewed

The first pack targets New Zealand, following the spec's suggestion. It is a draft. Its status is in [`nz/REVIEW.md`](nz/REVIEW.md): no reviewer has signed it off, so it is not ready for use. Each row cites a source in [`nz/SOURCES.md`](nz/SOURCES.md). Some sources were read only through guidance pages and need checking against the Act. Some instruments that apply (for example the Land Transport Act 1998) are listed there as not yet sourced, and no rows were written for them.

### Adding another jurisdiction

1. Create `docs/compliance/<jurisdiction>/` with the four files above.
2. Take every row from the primary legislation. Record the version and date in `SOURCES.md`.
3. Have a qualified reviewer in that jurisdiction complete `REVIEW.md` before the pack is shown as ready.
