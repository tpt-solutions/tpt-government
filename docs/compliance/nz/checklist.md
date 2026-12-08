# New Zealand compliance checklist (draft, unreviewed)

Written for: agency staff and reviewers deciding whether a New Zealand agency can use the platform.

**Status: draft. No row has been reviewed by a qualified person. Do not treat any row as meeting a legal requirement until `REVIEW.md` is complete.**

Rows follow the reference profile in [`../README.md`](../README.md). Each row cites a source in [`SOURCES.md`](SOURCES.md) by its number.

| Obligation | What the platform does | What the agency must do | Evidence |
|---|---|---|---|
| Collect personal information only for a lawful purpose connected with the agency's function (IPP 1, S1) | Collection fields are defined per module. Nothing in the platform decides the purpose. | Document the purpose for each form and module before it goes live. | `src/php/modules/*/` `$tables` and form definitions; `src/php/migrations/gdpr_schema.sql` (processing register) |
| Tell people what is collected and why (IPP 3, S1) | Privacy notice text is not provided by the platform. The processing register can hold it. | Write and publish the notice. | `src/php/migrations/gdpr_schema.sql` |
| Keep personal information secure (IPP 5, S1) | Password hashes, hashed reset tokens, audit trail of security events. | Set access rules per role, review the audit trail, and manage backups. | `src/php/migrations/0000_users.sql`, `src/php/migrations/audit_schema.sql`, `src/php/migrations/password_reset_schema.sql` |
| Disclose personal information outside New Zealand only with safeguards (IPP 12, S2) | Notification email is sent through the configured provider, which may be outside New Zealand. | Choose a provider and document where data is held. | `scripts/deliver-notifications.php` (provider is configured by environment) |
| Keep records for the period the disposal authority requires, then dispose or transfer them (S3, S4) | A retention manager exists. Per-module retention is not yet set. | Obtain or confirm the disposal authority for each service. Set retention per record type. | `src/php/core/DataRetentionManager.php` |
| Transfer records to Archives New Zealand when due, unless the default is changed (S3, S4) | Not implemented. | Plan transfer of records reaching the transfer age. | None |
| Decide a building consent on the statutory test: the work will comply with the Building Code if built to the plans and specifications (S5, S6) | The Building Consents module records applications, documents, inspections and decisions. It does not assess compliance with the Building Code. | Assess each application against the Code. The platform records the decision; it does not make it. | `src/php/modules/BuildingConsents/BuildingConsentsModule.php` (`approveBuildingConsentApplication`) |
| Make public-facing web content accessible to WCAG 2.2 AA (S7) | Accessibility tests and a Lighthouse configuration exist. Not enforced in CI (see `todo.md`). | Audit the pages the agency publishes. | `lighthouserc.js`, `tests/Accessibility/` |
