# Operations: health, logs, alerts, accounts

Written for B3 (2026-12-16). Nothing here has been run against Render: statements about production are marked
**unverified** until someone checks them there.

## Health

| URL | Answers | Use |
|---|---|---|
| `GET /up` | 200 while the PHP process is alive | Render's `healthCheckPath`. Decides routing only. |
| `GET /api/health` | 200 `{"status":"ok","checks":{"database":"ok","migrations":"ok"}}`; 503 with `down` (database unreachable) or `degraded` (migrations pending) | Point an uptime checker here. No version, host or error text is returned. |

An uptime checker on `/api/health` every 5 minutes, with an email to the operator on two failures in a row, is the whole
alerting requirement for the beta. A free tier of an uptime service is enough (provider and account: operator decision
OD-26; none was created here). A free Render API sleeps after 15 minutes idle, so the first ping after a quiet period can
take about a minute: use a timeout of at least 90 seconds, or accept one false alarm per wake-up (OD-8).

## Request correlation

Every API response carries `X-Request-Id`, and every log line written while handling it carries the same `request_id`.
A tester who reports a failure can be matched to its lines by that id. A client may send its own `X-Request-Id`
(8 to 64 safe characters); otherwise one is generated.

## Log events (one line each, JSON context, stderr)

Identifiers are an HMAC of the email or address under `APP_KEY`, shortened to 12 characters: the same account or client
can be recognised across lines, nobody can be recognised from the log alone.

| Event | Level | Fields | When to care |
|---|---|---|---|
| `auth.login_failed` | warning | `account`, `client` | Many for one `account` or `client` in a few minutes: guessing |
| `auth.token_rejected` | warning | `route`, `client` | A burst: a stolen or expired token being tried |
| `rate_limit.exceeded` | warning | `route`, `method`, `client`, `user_id`, `retry_after` | Many distinct `client` values on one route: abuse; one `client`: ordinary |
| `password_reset.requested` / `.completed` / `.failed` | info / info / warning | `account`, `client`, `accepted` | `failed` bursts |
| `password_reset.mail_failed` | error | `account`, `error` (class only) | Any: the mail provider is down or misconfigured |
| `ai.blocked` | warning | `user_id`, `reason` | `no_eligibility_established` is a code defect: fix at once |
| `ai.provider_timeout` / `ai.provider_http_error` / `ai.provider_malformed` / `ai.provider_no_candidates` | warning | `status`, `provider_status`, `body_bytes` | A run of them: provider outage or quota |
| `account.age_status_set`, `account.age_self_attested`, `account.deleted`, `account.deletion_refused` | info/warning | `user_id` | Audit trail of operator and account actions |
| `consent.accepted` | info | `user_id`, `documents`, `source` | |
| `health.down` / `health.degraded` / `health.database_unreachable` | error | `database`, `migrations`, `error` (class only) | Any |

Never logged: passwords, tokens, reset links, API keys, request bodies, prompts, messages, recovery notes, workout or
weight records. (Provider error bodies are not logged either: they can quote the request.)

## Migration failures

`docker/entrypoint.sh` runs `php artisan migrate --force` before the web server starts and exits non-zero after 30
attempts. Render then shows the deploy as failed and keeps serving the previous version, so a failed migration does not
take the site down. `/api/health` reports `migrations: pending` if a version ever serves against an unmigrated schema.

## Deployment checks before real testers

```bash
php artisan beta:gates     # lists what is still closed (draft legal text, no mailer, no AI key...). Exits 1 while any is.
```

## Environment variables introduced by B3

| Variable | Default | Meaning |
|---|---|---|
| `TRUSTED_PROXIES` | production: private address ranges; elsewhere: nobody | Who may report the real client address. Comma list of addresses/CIDR, `private`, or `none`. `*` is refused. **Unverified** that Render's balancer arrives from a private address; if it does not, rate limits stay per-balancer (today's behaviour) until this is set from Render's documented ranges. |
| `FRONTEND_URL` | `http://localhost:5173` | Where reset links point. Must be the web app's public URL. |
| `PASSWORD_RECOVERY_ENABLED` | off | Also needs a real mailer. In production with `MAIL_MAILER=log` or `array` it reports "not available". |
| `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_SCHEME`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | log | Standard Laravel SMTP settings. |
| `ACCOUNT_DELETION_ENABLED` | off | Irreversible deletion. Enable only after OD-22. |
| `AGE_SELF_ATTESTATION_ENABLED` | off | Lets an existing account with no age standing confirm for itself. Leave off while a child's account exists (OD-20). |
| `FITNESS_VOIDING_ENABLED` | off | B2.1: removing and restoring records. |

## Email: what is needed and what it is expected to cost (estimates, not quotes)

Password recovery needs a service that delivers transactional email. Nothing was bought or created. Requirements:
a sender address on a domain the operator owns, DNS records (SPF, DKIM and ideally DMARC) so mail is not marked as spam,
and SMTP credentials stored as environment variables. Volume is tiny (a handful of resets a month for a beta of about
five people). Transactional email providers commonly have free tiers of hundreds to thousands of messages a month, so
the expected cost is **0 to roughly 20 USD a month**, plus the domain (about 10 to 15 USD a year if one is not already
owned). These figures were not checked against current price lists in this session. Until a provider is chosen, the
documented fallback is an operator-assisted reset (OD-2).

## Accounts, age and the AI

- An account may reach the AI provider only if all hold: its age standing is `adult`; it is not restricted; its profile
  age (if any) is 18 or more; it accepted the current AI notice. The check is on the server at every entry point and again,
  as a gate, in front of the provider itself.
- **Existing accounts have no age standing**, so the AI is off for all of them after deploy until an operator confirms each
  adult: `php artisan accounts:age-status <id> adult`. Restrict a child's account **first**:
  `php artisan accounts:age-status <id> supervised_child`. Neither command changes the account or any of its records.
- Restricted accounts keep login, history, plans and manual logging. They cannot delete themselves.

## Account deletion and data policy (needs operator approval, OD-22/OD-24)

What deletion removes (one account, by its own id, after password re-entry): profile, schedule, plans, workouts (voided
included), activities, weight, recovery check-ins, summaries, conversations and messages, memories, notice
acknowledgements, age standing, every API token, pending reset tokens, and the cached dashboard recommendation.
What it does not: shared exercise images (not personal), operational log lines (ids only), and **encrypted backups,
which keep a copy until they expire** (the proposed schedule is 30 days; not yet approved or implemented).
Voiding a workout is a different thing: it is kept and can be restored.

Data export is **not implemented**. Proposal for approval: a JSON file of the account's own rows, generated on request
by an operator command for the beta, delivered by the operator, within an agreed number of days.
