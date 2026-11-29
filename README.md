# RYICHIE BULK MESSENGER

Multi-tenant bulk SMS + WhatsApp SaaS (PHP 8.3, MySQL 8). **Build status: Phases 1–6 of 8 (4b WhatsApp pending).**

## Status honesty
Written but **NOT executed or tested** — the authoring sandbox had no PHP/MySQL. Run `composer install`, `vendor/bin/phpunit`, and walk the install steps below before trusting anything.

| Phase | Status |
|---|---|
| 1 Foundation (auth, registration, email verification, RBAC, tenants, schema, public site) | Written, untested |
| 2 Contacts, groups, CSV import, consent + suppression, SMS templates | Written, untested |
| 3 Campaigns, preflight, cost estimate, queue, worker, history | Written, untested |
| 4a Zambox SMS live path: provider keys, connection test, canary SMS, status polling, sender IDs, reconcile, webhook receiver | Written, untested |
| 4b WhatsApp (Zambox + Meta Cloud API) | Not started |
| 5 Wallet ledger, reservations, manual MoMo top-ups, markup pricing, invoices/receipts, subscriptions + limits, minimal admin billing | Written, untested |
| 6 Platform admin: overview, tenants (create/edit/suspend), providers + rate cards, system/queue/DB health, maintenance mode, audit + security log, support tickets; plus password reset and team management | Written, untested |
| 7–8 | Not started |

Not yet in Phase 1: password reset flow (table exists), team management UI, SMTP mailer (uses PHP `mail()`; local mode logs to `storage/logs/mail.log`), most public-page copy, charts.

## Install (Linux VPS)
1. `cp .env.example .env`; set `APP_URL` (https), DB_*; generate `APP_KEY`:
   `php -r "echo base64_encode(random_bytes(32)),PHP_EOL;"`
2. `composer install --no-dev` (optional now; a fallback autoloader exists)
3. Create DB: `CREATE DATABASE ryichie_messenger CHARACTER SET utf8mb4;` + a dedicated DB user.
4. `php bin/migrate.php` (applies schema + role/permission seed once each)
5. `php bin/create-admin.php "Your Name" you@example.com`
6. Point the web server document root at `public/` only. Keep `.env` outside the web root or deny access.
7. Enable HTTPS (certbot). Set `APP_ENV=production`.

Nginx sketch: `root /var/www/rbm/public; location / { try_files $uri /index.php?$query_string; } location ~ \.php$ { fastcgi_pass unix:/run/php/php8.3-fpm.sock; include fastcgi_params; fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name; }`

## Design rules in force
- Tenant id comes from the server-side session only, never request input.
- Tokens (email verify/reset) stored as SHA-256 hashes. Passwords via `password_hash`.
- CSRF on every POST; session id regenerated on login; idle timeout; login throttling.
- Provider secrets will use `Crypto` (AES-256-GCM) with `APP_KEY`.

## Zambox notes (from the live OpenAPI v0.4.4, checked 2026-11-16)
- Bearer auth. Single/bulk SMS **request schemas are empty in the OpenAPI**, so the body shape must be confirmed with Zambox/docs before Phase 4; do not guess fields.
- Responses documented: single `{id,status,channel}`; bulk `{batchId,count,messages[]}`.
- Single SMS mentions `Idempotency-Key` (409 on conflict) and an unrendered-placeholder guard (422).
- Sender ID statuses: draft, pending_signature, pending_carrier, active, rejected.
- Webhook signature algorithm was NOT in the part of the spec retrieved; must be read from the docs page before implementing verification.

## Phase 2 notes
- Run `php bin/migrate.php` again to apply migration 002.
- Consent: only an explicit opt-in with a recorded source counts. CSV "yes" is honoured only if the importer ticks the confirmation box and gives a source; everything else imports as `unknown`. Opt-out always writes to the suppression list; re-opting-in is refused until the number is removed from it (with a reason, audited).
- Suppression is **per business** (an opt-out for one sender is not assumed to apply to another). A platform-wide list can be added if you want it.
- Templates: SMS only. Unknown variables are rejected on save; empty values are reported as unresolved and Phase 3 must block those sends. Segment/encoding counting arrives with campaigns in Phase 3.
- Not yet: subscription contact limits (Phase 5), contact bulk-edit beyond group/tag/delete, import error-file download (first 50 errors are stored in `contact_imports.errors`).
- Uploaded CSVs live in `storage/imports/<tenant>/` (outside the web root) and are deleted after import.

## Phase 3 notes
- Apply migration 003 + seed 002 (`php bin/migrate.php`). New env var `SMS_MODE` (`test` default).
- **Test mode:** with `SMS_MODE=test` the worker uses `TestProvider`, which appends to `storage/logs/test-sms.log` and sends nothing; those messages are recorded with provider `test` and never advance past `submitted`. `SMS_MODE=live` currently has **no adapter**, so launch is blocked with a clear message until Phase 4 adds Zambox.
- **Worker:** `php bin/worker.php` (long-running; use Supervisor) or `--once`. Cron: `* * * * * php bin/scheduler.php`.
  Supervisor sketch: `command=php /var/www/rbm/bin/worker.php` `autorestart=true` `user=www-data`.
- **Queue safety:** claims use `SELECT … FOR UPDATE SKIP LOCKED` (MySQL 8 / MariaDB 10.6+). Each job has a stable idempotency key. If a provider call may have been accepted (timeout/exception/worker crash mid-call) the job goes to `reconcile`, never to a blind retry. Phase 4 must build the reconciler against Zambox before enabling live sending.
- **Consent re-checked at send time.** Unresolved `{{variables}}` block a message. Launch requires a checkbox plus a signed preflight token, so a changed audience/cost forces re-review.
- **Statuses:** "completed" means every message was *submitted*; delivered/read come only from provider reports (Phase 4 webhooks/polling).
- **Cost estimate:** integer ZMW ten-thousandths; tier chosen from the tenant's projected monthly segments using DB rate cards (seeded from the published Zambox card). It is the provider cost estimate only. Wallet reservation, markup and charging are Phase 5. Whether Zambox tiers apply to the whole month's volume or marginally must be confirmed with Zambox.
- Segment counting is an estimate (GSM-7/UCS-2, extension chars, UTF-16 units); a carrier may count differently at part boundaries.
- Not yet: WhatsApp/both channels, sender IDs, wallet checks, subscription campaign limits, per-minute provider rate limiting, campaign progress auto-refresh.

## Phase 4a notes (Zambox SMS)
Apply migration 004; new cron/daemon: `php bin/poll-status.php` (every minute with `--once`, or run as a daemon).

**What Zambox's published spec does and does not say (OpenAPI 0.4.4, checked 2026-11-16/17)**
- Documented: Bearer auth; `POST /sms/send` → 201 `{id,status:"queued",channel}`; `Idempotency-Key` header (409 on reuse with a different body or while in progress); 422 `sms_unrendered_placeholder`; 429; `GET /messages/{id}`; wallet; sender-ID endpoints.
- **Not documented:** the SMS request body fields (both single and bulk show only `"string"`), the message status vocabulary, the webhook signature algorithm and payload.
- Therefore: we send only `{to, body}` (the shape in your brief, consistent with the documented WhatsApp/email schemas) and never optional fields. Bulk SMS is **not** used; each personalised message goes through the single endpoint. Sender-ID selection is **not** attached to messages (field unknown). The first real test SMS is the compatibility check: if Zambox returns a validation error, the request shape needs adjusting.
- Live sending is blocked until the tenant (1) saves a key, (2) passes the read-only connection test, (3) sends one deliberate real test SMS (SMS_MODE=live only; 3/hour limit).
- Delivery status = authenticated polling of `GET /messages/{id}` for 72h. Only sent/delivered/read/failed/undelivered/rejected/expired are mapped; unknown words are logged as `unmapped` and change nothing. "delivered" time is when we first observed it. Messages never move backwards.
- Webhooks: endpoint `/webhooks/zambox/{token}` stores de-duplicated events but **never changes message status**. Signature verification (Standard-Webhooks HMAC) is implemented but only runs if you set `ZAMBOX_WEBHOOK_SCHEME=standard-webhooks` after Zambox confirms it; that is an assumption, not a documented fact.
- Timeouts/5xx → `reconcile` (not retried automatically). Set `ZAMBOX_IDEMPOTENCY_VERIFIED=1` only after confirming Zambox replays the original message for a repeated key; then the worker resubmits with the same key automatically. Otherwise a person chooses Resubmit / Mark failed on the campaign page.
- Confirmed provider charges are **not** recorded (Zambox gives no per-message charge in the documented responses); `cost_units` stays NULL. Reconcile against Zambox's wallet in Phase 5.
- Mocked tests (`tests/Phase4Test.php`) check our handling only; they do not prove the live API accepts our requests.
- Not yet: WhatsApp and Meta Cloud (4b), platform-managed key UI (Phase 6), per-provider rate limiting, bulk endpoint.

## Phase 5 notes (money)
Apply migration 005 + seed 003. Cron `scheduler.php` now also runs subscription renewals. **Seed plan prices are K0 placeholders and markup is 0%: set real values in Admin → Billing before launch.** Optional DB-level append-only triggers: `database/optional/append_only_triggers.sql`.

- **Units:** all money is integer ten-thousandths of ZMW; no floats. Markup rounds up.
- **Two billing modes** (set per tenant by a platform admin): **BYOK** (tenant's own Zambox key; Zambox bills them; the wallet is not touched for messaging) and **platform-managed** (platform Zambox key via `php bin/platform-provider.php set|test|test-sms`; tenant wallet is charged). The RYICHIE wallet is never presented as Zambox money.
- **Ledger:** append-only `wallet_transactions` (balance and reserved deltas, balances after), unique `(tenant, reference)` for idempotency, row-locked wallet, DB CHECK against negative or over-reserved balances.
- **Charging policy (platform-managed):** launch reserves `segments × unit price`; each message is charged from the reservation when **Zambox accepts it** (HTTP acceptance = a charge, not a delivery claim); unused reservation is released when the campaign ends or is cancelled; a charge is refunded **only** when polling shows Zambox itself reported failed/rejected (toggle in admin). A timeout never triggers a refund. If a message is accepted but cannot be charged it is marked `unbilled` and logged for manual follow-up.
- **Not verified with Zambox:** whether Zambox itself refunds failed messages and when it debits its wallet. Reconcile platform charges against your real Zambox wallet statements before relying on the margin.
- **Top-ups:** manual MTN/Airtel only. Tenant submits amount, payer number, transaction reference (unique per network) and optional proof (JPG/PNG/PDF ≤3 MB, stored outside the web root, served only through authenticated actions). Admin approval credits once and issues a receipt. No automatic confirmation; a gateway adapter is future work (no `payment_transactions` table yet).
- **Subscriptions:** 14-day trial on Starter (editable), limits are explicit numbers (no silent unlimited), upgrades/downgrades apply immediately paid from the wallet (no proration; downgrade blocked if usage exceeds the new limits), cancel = no renewal, renewals via cron with a grace period, then expired. Expired subscriptions cannot add contacts or launch campaigns. Enforced at: contact add, CSV import (stops at limit and says so), campaign launch. Team/user limits will be enforced when team management is built.
- **Invoices:** printable HTML receipts (PDF export in Phase 7); no tax lines configured.
- Not yet: per-tenant markup UI, rate-card editor, WhatsApp pricing/billing, low-balance notifications (Phase 7), tenant-owner team management.

## Phase 6 notes
Apply migration 006 + seed 004. Optional `.env`: `BACKUP_DIR=/var/backups/rbm` to show newest-backup age on Admin → System.

- **Roles in the console:** Super Admin gets everything. **Support Admin** (tenants.view + support.manage only) sees the overview without money/health panels, tenant detail without wallet figures, and the ticket queue; no provider, system, billing or settings pages. No role is ever shown a stored API key (only the last 4 characters).
- **Tenants:** create (owner gets an emailed link to set their own password, you never set it), edit, suspend (reason required, audited; users are signed out on their next request and queued messages are held) and activate. Per-tenant plan limits come from the plan; per-tenant overrides are not built.
- **Password reset:** single-use hashed tokens (1h; 48h for invitations), same reply whether or not the address exists, max 3 per user/hour, and a successful reset signs the user out everywhere (`users.session_epoch`). There is no per-IP limit on `/forgot` yet; add one at the web server (e.g. nginx `limit_req`).
- **Team management:** invite/role/disable with the plan's user limit enforced; the owner cannot be changed or disabled by others and users cannot change themselves. Role or status changes take effect immediately (session epoch bump).
- **Support tickets:** tenant-scoped on the customer side; staff replies set the ticket to *pending*; customers reopen by replying. No email notifications yet (Phase 7).
- **Admin overview money figures are gross** (top-ups, subscription invoices, wallet usage charges, refunds, outstanding balances) and are not profit; real margin needs your Zambox statements.
- **Maintenance mode** blocks everyone except platform staff, `/login` and webhooks. Workers keep running.
- Not yet: logo/favicon upload, SMTP settings UI (still `.env`), per-tenant limit overrides, announcements, impersonation (intentionally omitted), tenant deletion/data export (retention tooling arrives in Phase 8).


## Phase 7 — reports, charts, notifications and SMTP
Apply the new migration with `php bin/migrate.php` after uploading the Phase 7 files.

- Tenant reports: `/reports` with date range, campaign performance, daily activity and CSV/PDF exports.
- Dashboard: server-rendered SVG chart; no Chart.js or CDN dependency.
- Notifications: `/notifications`, unread count in the navigation, mark-one/read-all actions. Campaign completion/failure notifications are created by the queue worker; low-wallet reminders are generated once per day when the dashboard is opened.
- SMTP: set `MAIL_HOST`, `MAIL_PORT`, `MAIL_ENCRYPTION` (`starttls`, `ssl`, or `none`), `MAIL_USER`, `MAIL_PASS`, and `MAIL_FROM` in `.env`. The mailer uses a small native PHP socket client with AUTH LOGIN and TLS; it sends plain-text UTF-8 messages. Local mode without a configured host logs to `storage/logs/mail.log`.
- `mail_log` records sent/failed/logged outcomes. SMTP credentials must be kept private and never committed to Git.

Implementation notes / limitations:
- SVG charts are generated by the server and need no third-party assets.
- PDF export is a deliberately small, dependency-free PDF writer for simple text reports (one page, Helvetica, up to 48 lines). It is not a full document-layout engine and does not embed logos or complex charts.
- SMTP delivery depends on the hosting provider allowing outbound SMTP and the supplied credentials/port being correct. Test with a real mailbox after deployment. Some shared hosts block outbound SMTP; use their supported relay if so.
- Campaign report counts are based on recipient rows and their current statuses. Provider status polling remains the source of delivery truth.
