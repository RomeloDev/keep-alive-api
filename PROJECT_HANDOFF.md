# KeepAlive - Project Handoff

Verified against the working tree and Pest on 3 December 2026. Phase 6 manual execution, attempt ownership and the 45-second whole-check deadline are implemented. Ownership was previously verified on isolated MySQL. The deadline passed local tests with real child processes and fake DNS and HTTP. Outbound monitoring remains disabled pending deployment checks.

## Product goal

Build an open-source, self-hostable uptime monitoring application for authorized public websites and HTTP APIs. A user can register, create and manage monitors, see current availability and response-time history, review downtime incidents, and receive downtime/recovery alerts. The application should work reliably without a frontend calling it to trigger checks. It is not a tool to circumvent hosting providers' inactivity or usage policies.

Backend first: Laravel REST API under `/api/v1`, with a Next.js dashboard planned after the core backend is functional. Prioritize a usable MVP, straightforward Laravel architecture, secure outbound monitoring, trustworthy data, and ease of self-hosting. Avoid unnecessary packages and abstractions. The user reviews the code; Codex implements scoped features in Agent Mode by default under `AGENTS.md`.

## Environment verified locally

- Repository: `D:/Laravel_Projects/practice`.
- PHP 8.4.27, Laravel 13.44.1, Sanctum 4.5.0, Pest 5.3.7, Scramble 0.13.55.
- Native PHP cURL 8.4.27, libcurl 8.23.0 with OpenSSL 3.0.22, Guzzle PSR-7 3.6.0, and Symfony HttpFoundation 8.2.0. The Composer lock-file platform check passed for PHP and `ext-curl`.
- Local development selects MySQL. The standard suite uses in-memory SQLite, array cache and sessions, and a synchronous queue. The opt-in ownership suite passed on disposable MySQL 8.4.3. MySQL optimizer behavior remains unverified.
- Redis, queue workers, Docker and the Next.js frontend are planned, not assumed installed or approved.

## Roadmap and verified checkpoints

| Phase | Scope | Status |
| --- | --- | --- |
| 1 | Laravel foundation and versioned API | Implemented |
| 2 | Database schema, relationships | Implemented |
| 3 | Sanctum authentication and authorization | Implemented; password byte-limit hardening remains |
| 4 | Monitor management API | Implemented; CRUD, filters, pagination, sorting, pause/resume, statistics tested |
| 5 | HTTP health-check engine | Application-level complete: 189 Pest cases, 497 assertions; native transport and deployment verification pending |
| 6 | Scheduler, schedule advancement, concurrency and whole-check deadline | Application milestone complete for the manual command. The deadline passed local fake-based tests. Deployment verification remains pending. |
| 7 | Jobs, queues, Redis | Pending; choose queue approach before introducing dependencies; Horizon optional |
| 8 | Incident and downtime management | Pending |
| 9 | Downtime/recovery notifications | Pending |
| 10 | History, availability statistics and optimization | Pending |
| 11 | Regression testing and API documentation | Ongoing throughout; final hardening pending |
| 12 | Docker, CI/CD and production deployment | Pending |

### Most recent test evidence

- `php vendor/bin/pest --compact tests/Feature/MysqlMonitorOwnershipTest.php` passed **5 tests with 57 assertions** on an approved, disposable MySQL 8.4.3 instance at `127.0.0.1:13306`. It verified row locking across separate connections, a single winner, expired-claim replacement, pause/resume invalidation, and rollback. The temporary instance shut down cleanly. The existing MySQL listener was untouched.
- After adding the deadline, `php vendor/bin/pest --compact` reported **238 passed, 5 skipped, and 1,124 assertions**. The five opt-in cases skip during the regular SQLite run. The separate MySQL result above predates the deadline change.
- `php vendor/bin/pest --compact tests/Feature/MonitorCheckDeadlineTest.php tests/Feature/RunDueMonitorsTest.php` passed **22 tests with 307 assertions**. Two tests stopped actual PHP child processes blocked in fake DNS or fake HTTP and verified that each child released its file lock before the claim was released. The suite also covers successful and unsuccessful responses, policy rejection, an already exhausted budget, deadline expiry during the monitor read, and claim-safe cleanup.
- `php vendor/bin/pest --compact tests/Feature/MonitorScheduleVersionTest.php` passed all **20 tests with 168 assertions**. The existing regression confirmed the interval-only update correction. The new repair test failed before the pause correction and passed afterward.
- These tests used isolated SQLite, HTTP fakes with stray requests blocked, and DNS/native cURL mocks. Outbound monitoring remains disabled.

## Existing architecture and contracts

Verify exact paths, method signatures and fields in the current repository before edits.

### API and models

- Versioned Laravel API; Sanctum bearer-token authentication, Policies/Gates, Form Requests, API Resources, authenticated owner scoping. Route model binding does not grant authorization.
- Users own monitors; monitors own health checks and incidents. Monitor URL immutable for MVP. Existing fields include name, URL, interval_minutes (1/5/15/30), timeout_seconds (1-30), status, is_active, last_checked_at, next_check_at and schedule_version (default 0, integer cast, internal only).
- `status` is observed availability (`pending`, `up`, `down`); `is_active` is monitoring eligibility. Pause must not change observed state. Resume a paused monitor immediately; repeat resume on an active monitor must preserve schedule. Statistics return total/active/paused/up/down/pending for the owner; status counts include only active monitors. List sorting is allowlisted and deterministic.
- Health checks contain monitor_id, status, nullable status_code/response_time_ms/error_message and checked_at. Incidents have monitor_id, started_at, nullable resolved_at and reason; incident engine not yet implemented.
- Persist UTC timestamps. Current indexes include `(is_active, next_check_at)` and `(monitor_id, checked_at)` on the respective tables; verify actual migrations.

### Secure check execution

- `app/Services/MonitorUrlPolicy.php`: strict domain-based HTTP(S) validation and normalization, standard ports only, no literal IPs, localhost, userinfo, query strings, fragments or malformed paths. Applied at monitor creation and execution. Last URL policy suite: 70 passed, 87 assertions.
- `DnsLookup` and `PublicIpv4Resolver`: resolve fresh IPv4 A records, validate every returned A address, fail closed on unsafe destinations, no IPv6 fallback.
- `PinnedHttpTransport`: native cURL with approved-IP pinning, original host/TLS verification, proxies/redirects disabled, fresh non-reused connection, HTTP(S) only; GET, connect timeout <=5 seconds (or monitor timeout if lower), transfer timeout 1-30 seconds, 1 MiB body and 32 KiB headers; body and headers discarded. Aborted transfer is currently treated as a generic connection failure.
- `SecureMonitorHttpClient`: centralized URL -> DNS -> approved address -> transport flow. `config/keepalive.php` and `KEEPALIVE_OUTBOUND_ENABLED=false` gate real monitoring.
- `MonitorCheckRunner`: use current stored URL and timeout. `checkDue()` is the current application entry point for monitoring execution. Future production execution paths must use its ownership and deadline checks.
- `MonitorCheckProcess` starts `app/Console/probe-monitor.php` directly through PHP. The CLI child runs the existing secure client and probe and returns only the classified result. The URL and timeout arrive through standard input. The main process owns the claim and writes to the database. Native process termination is used because Symfony's Windows stop command was denied access in local testing.
- `HealthCheckProbe::check(callable)`: measure elapsed milliseconds with `hrtime(true)` and `intdiv`; 2xx is up, other final HTTP status is down; preserve HTTP status code and measured duration. ConnectionException returns down, null code/time, generic `Connection failed`. Policy rejection propagates without history or observed-state updates. Timing through the secure callable includes DNS and policy work for successful HTTP transfers.
- The probe runs outside the write transaction. `HealthCheckService` locks the monitor and rechecks activity and version. Scheduled completion also verifies the attempt token, claim expiry and whole-check deadline after acquiring the lock. Accepted results persist history and observed state on the same locked model, and scheduled calls advance the schedule and clear the claim in the same transaction. Failed writes roll back together.

### Current scheduler

- `Monitor::scopeDueForCheck(Builder, CarbonInterface)`: active, non-null next_check_at, timestamp <= cutoff.
- `app/Console/Commands/FindDueMonitors.php`: `monitors:due`, read-only preview, oldest first then ID, at most 100 records; no DNS/HTTP, claims, jobs or history.
- `routes/console.php`: preview every minute, local environment only.
- `app/Console/Commands/RunDueMonitors.php`: manual `monitors:run-due`, up to 100 active due candidates in schedule order. It exits before selecting or claiming work when outbound is disabled. The preview remains the only scheduled command.
- `MonitorCheckRunner::checkDue()` locks an eligible row and claims it using a UUID and a 60-second lease. A live lease excludes other attempts. A separate 45-second elapsed-time deadline starts at claim time and covers process startup, DNS and HTTP. At the deadline the main process terminates the child. A timed-out result never changes history or observed status. Once the child is confirmed stopped, guarded cleanup may release and defer its claim. If the stop cannot be confirmed, the claim is left to expire. An accepted result advances `next_check_at` to `checked_at + interval` without catching up missed intervals.
- HTTP and generic connection failures count as observed downtime and advance the schedule. Policy rejection and unexpected failures preserve history and observed state. An owned, still-current failure releases its claim and defers for one minute. Stale cleanup can only release its own token, and an abandoned token can be reclaimed after expiry.
- `MonitorController::update()`, `pause()`, and `resume()` authorize and mutate the current row in a short transaction. Only an actual interval change rewrites `next_check_at`. Active monitors move to UTC now plus the new interval, and paused monitors get null. Timeout changes increment `schedule_version` while preserving the schedule. Name-only and unchanged edits preserve both fields, including on legacy paused rows.
- Pause increments `schedule_version` when transitioning from active or when clearing a stale timestamp on an already-paused monitor. Repeating pause after repair leaves the row unchanged. Resume makes a paused monitor immediately due and increments the version once. The check service compares the captured version with the locked row before persisting results.

## Isolated MySQL ownership suite

`tests/Feature/MysqlMonitorOwnershipTest.php` uses separate PHP processes to test row-lock contention, competing claims, expiry and replacement, pause/resume, and rollback. `tests/mysql-monitor-worker.php` runs the real claim and completion code with a fake process launcher backed by mocked DNS and transport. Deadline enforcement has separate local child-process coverage.

On an approved disposable MySQL instance bound to loopback on a dedicated port, supply `KEEPALIVE_MYSQL_TEST_DATABASE` (a schema named `keepalive_test_<run>`), `KEEPALIVE_MYSQL_TEST_PORT` (a non-default port), `KEEPALIVE_MYSQL_TEST_USERNAME` (a dedicated non-root account), and `KEEPALIVE_MYSQL_TEST_PASSWORD` in the shell. Run `php vendor/bin/pest --compact tests/Feature/MysqlMonitorOwnershipTest.php`. The suite applies pending migrations and leaves fixtures in that test schema. It refuses cached app configuration and checks the selected schema before writes. The normal SQLite connection settings and outbound configuration stay unchanged.

## Recommended next implementation

Verify deadline and crash recovery on the intended worker platform using fake DNS and HTTP. Confirm that an abruptly stopped parent cannot leave its child running beyond the claim, and verify PHP CLI process permissions and private temporary file access. Rerun the five claim-ownership cases against approved disposable MySQL when available. Keep live outbound execution disabled. Phase 7 queue dispatch and retry design follows this checkpoint and requires approval.

## Release gates and technical backlog

- Real outbound monitoring remains disabled until authorized controlled staging tests verify actual socket selection/pinning, TLS trust/SNI/hostname verification, no proxy or redirect bypass, resource limits, DNS and end-to-end job time budgets, and independent worker egress restrictions (private/internal/metadata destinations, including internal services with public IPs). No unauthorized live probes.
- Verify deadline enforcement and recovery on the deployment worker before enabling concurrent workers. Define bounded retries, per-user quotas, monitor limits, minimum intervals, per-host/resource controls and retention before public release.
- Harden bcrypt registration and login byte-length handling; test multibyte/oversized input. Review URL/resource redaction and discourage secrets in URL paths. Do not expose internal scheduling fields or remote bodies/errors.
- Incidents: ensure only one open incident per monitor, preserve resolved history, handle repeated failures/recovery atomically. Notifications: after-commit dispatch with deduplication and bounded retries. Availability: define paused/unobserved periods explicitly.
- Production requires continuously available scheduler and worker processes, appropriate DB/queue services, deployment configuration, backups and observability. Hosting provider and network enforcement are not finalized.

## Progress update convention

At each completed checkpoint, update this file with the actual implementation, test command and counts, verified behavior, remaining blockers, decisions and the next task. Keep durable operating instructions in `AGENTS.md`. No independent challenges or knowledge assessments are required; the user learns by reviewing implemented code.
