# KeepAlive - Learning Project Handoff

Handoff date: 2026-12-02

## Objective and roles

Build a useful open-source, self-hostable uptime monitoring platform while learning backend engineering beyond CRUD. The learner has prior Laravel REST API and business workflow experience and is learning Docker/DevOps. Keep lessons beginner-friendly for new concepts but avoid repeating mastered fundamentals. Backend first; the learner codes, Codex mentors and reviews actual files. Agent Mode is opt-in only (see `AGENTS.md`).

This document records the ChatGPT tutorial, NOT an audit of the current repository. Reconcile everything with code and learner evidence before marking a phase complete. PHP 8.4 is indicated by the supplied Laravel Boost instructions, but installed versions and the database engine have not been verified. PostgreSQL was recommended, MySQL accepted. Sanctum and Pest are expected; confirm. Redis, Horizon, Next.js, Docker and CI/CD are future options, not confirmed dependencies.

## Current position: Phase 4 - Monitor Management API

| Phase | Status at handoff | Evidence / notes |
| --- | --- | --- |
| 1. Project foundation and API config | Learner proceeded | Tutorial covered API installation, `/api/v1/health`, database and versioning. Actual files/tests unreviewed. |
| 2. Database design and relationships | Incident challenge reviewed; rest not independently verified | Tinker output showed successful incident creation, count and resolution. |
| 3. Authentication and authorization | Two challenges reviewed; one correction recommended | Logout-all correct if protected; password composition rule needed correction unless centralized defaults were configured. Verify actual fix and tests. |
| 4. Monitor management API | Lesson delivered; implementation status unverified; challenges explicitly not implemented yet | Inspect actual controllers/requests/resources/routes and tests. Resume, statistics and optional sorting remain pending. |
| 5-12 | Not started in tutorial | Do not jump ahead before Phase 4 checkpoint. |

## What to inspect first

Read AGENTS.md and scoped rules. Inspect `git status --short`, relevant diffs, composer metadata, routes, models, migrations, policy, Form Requests, resources, controllers and tests. Avoid secrets and state-changing commands. Note file/line references. Do not assume Phase 4 base CRUD is complete or incomplete without inspecting. Do not redo earlier lessons unless a specific issue needs remediation.

## Proposed existing database contract (Phase 2)

- `users`: Laravel defaults; `User::monitors()` hasMany, Sanctum HasApiTokens.
- `monitors`: id, user_id FK (cascade delete), name (100), url (2048), interval_minutes (default 5), timeout_seconds (default 10), status (pending/up/down, default pending), is_active (default true), nullable last_checked_at and next_check_at, timestamps. Index user_id and (is_active, next_check_at). Monitor belongsTo User; hasMany HealthCheck and Incident. Fillable was name, url, interval_minutes, timeout_seconds, is_active; internal state set explicitly. Cast dates and numeric/boolean fields.
- `health_checks`: id, monitor_id FK (cascade), status up/down, nullable status_code, nullable response_time_ms, nullable error_message, checked_at, timestamps; index (monitor_id, checked_at). BelongsTo Monitor.
- `incidents`: id, monitor_id FK (cascade), started_at, nullable resolved_at, nullable reason, timestamps; indexes (monitor_id, started_at) and (monitor_id, resolved_at). BelongsTo Monitor; unresolved when resolved_at is null.
- Design decisions: simple string statuses, integer IDs, single-user ownership, hard deletes/cascades for MVP. UTC timestamps preferred. Revisit retention, concurrency and database-level constraints before production.

### Phase 2 review evidence

Learner created an incident via `$monitor->incidents()->create([...])`, confirmed one incident, attempted `$monitor->incidents->update(...)` (collection has no update method), then succeeded using `$monitor->incidents()->update(...)`. Timestamps showed start 05:12:10 and resolution 05:15:12 on 2026-12-01. Explained property vs query method and that an unscoped relationship bulk update changes ALL incidents for that monitor. Suggested scoping `whereNull('resolved_at')` or selecting a specific incident. Later enforce one ongoing incident and concurrency safety. Bonus uptime calculation not confirmed.

## Proposed authentication contract (Phase 3)

- Public: GET `/api/v1/health`, POST `/api/v1/register`, POST `/api/v1/login` (auth routes rate limited).
- Protected: GET `/api/v1/me`, POST `/api/v1/logout`, POST `/api/v1/logout-all`.
- Bearer tokens for Postman, seven-day expiry proposed; revisit first-party SPA cookie/CSRF auth when implementing Next.js. Separate register/login; UserResource for safe serialization.
- MonitorPolicy viewAny/create allow authenticated users; view/update/delete check owner. Listings must be scoped independently.
- Files expected: `app/Http/Controllers/Api/V1/AuthController.php`, `app/Http/Requests/Auth/{RegisterRequest,LoginRequest}.php`, `app/Http/Resources/UserResource.php`, `app/Policies/MonitorPolicy.php`, `routes/api.php`.

### Phase 3 review evidence

Learner submitted `logoutAll(Request $request): JsonResponse` calling `$request->user()->tokens()->delete()` then returning 200 JSON; correct if route is inside auth:sanctum. This revokes all personal access tokens, not browser sessions. Verify middleware and tests including another user's tokens remain active.

Learner submitted password rules `required`, `confirmed`, `Password::min(12)`, `max:72`, `Password::default()`. Reviewed: defaults alone do not guarantee mixed case/numbers/symbols; suggested explicit single `Password::min(12)->mixedCase()->numbers()->symbols()` plus string, confirmed, max:72. Actual revision not confirmed. Bcrypt 72-byte limit needs attention beyond character count, especially for Unicode. Consider production password policy separately. Optional active-token listing challenge not confirmed.

## Phase 4 - current lesson requirements

All routes protected by auth:sanctum; expected base endpoints:

| Method | Route | Purpose |
| --- | --- | --- |
| GET | /api/v1/monitors | List own monitors; search, filter, paginate |
| POST | /api/v1/monitors | Create monitor (201) |
| GET | /api/v1/monitors/{monitor} | Show authorized monitor |
| PATCH | /api/v1/monitors/{monitor} | Partial config update |
| DELETE | /api/v1/monitors/{monitor} | Delete monitor (204) |
| PATCH | /api/v1/monitors/{monitor}/pause | Pause monitoring |
| PATCH | /api/v1/monitors/{monitor}/resume | Pending challenge |
| GET | /api/v1/monitors/statistics | Pending challenge; static route before dynamic route or constrain binding |

Expected files: `app/Http/Controllers/Api/V1/MonitorController.php`, `app/Http/Requests/Monitor/{StoreMonitorRequest,UpdateMonitorRequest,IndexMonitorRequest}.php`, `app/Http/Resources/MonitorResource.php`, MonitorPolicy, Monitor model and API routes.

### Proposed behavior

- Creation validates name, HTTP(S) URL, interval in [1,5,15,30], optional timeout 1-30 seconds. Owner derived from authenticated relationship. Status pending, active true, next_check_at now. `make()` then set internal fields/save/refresh was the reference approach. No outgoing requests yet.
- URL immutable for MVP to avoid mixing history. PATCH supports name/interval/timeout, validates only present fields. Internal fields cannot be changed by client. When active interval changes, schedule now + new interval. Decide whether unsupported fields should be explicitly rejected or ignored; test either behavior.
- Listing scopes to user, groups name/url OR conditions, filters status and is_active, validates per_page 1-100 (default 15), returns paginated MonitorResource with query string. Boolean filter use 0/1. Case sensitivity depends on DB; verify. Sort default newest ID first.
- Show/update/delete/pause/resume enforce ownership via policies; expected 403 for other owner and 404 for missing monitor. Delete cascades history. Pause sets is_active false and next_check_at null, preserves status. No jobs are running yet.
- Check owner isolation including search, validation, status/scheduling tampering, pagination and delete behavior in tests.
- SSRF: HTTP/HTTPS validation only stores syntactically acceptable URLs. No network requests to arbitrary user input until centralized SSRF controls and transport/egress safeguards are designed and verified.

### Pending independent assignments (learner explicitly deferred these to Codex)

1. Resume monitor: authorize update; if paused, set active true and next_check_at now; preserve last status; save/return MonitorResource. Repeated resume of active monitor preserves existing schedule. Test owner, non-owner, state and repeat calls. Do not write the solution before the learner tries.
2. Statistics: GET /api/v1/monitors/statistics; return `total`, `active`, `paused`, `up`, `down`, `pending` as integer counts. Last three count ACTIVE monitors only. Scope all queries to current user, return zero for empty data, use DB-level counts, do not load every model. Avoid builder condition accumulation. Register static route before dynamic or constrain dynamic parameter. Example: total 10, active 8, paused 2, up 5, down 2, pending 1.
3. Optional sorting: `sort_by` allowlist name/created_at/interval_minutes; `sort_direction` asc/desc; validate via IndexMonitorRequest and implement deterministic ordering (secondary key if needed). No arbitrary SQL identifiers.

Phase 4 checkpoint: inspect existing implementation; learner completes missing work; verify positive/negative and cross-user tests; review code and knowledge before moving to Phase 5. The previous tutorial asked for resume and statistics code review. No Phase 4 challenge completion is claimed.

## Remaining roadmap

5. HTTP health-check engine: service layer, SSRF-safe outbound transport, Laravel HTTP Client, timeout/exception handling, elapsed response time, persistence, statuses/enums if helpful, manual execution with fakes/trusted targets, tests. No arbitrary outbound requests before protection.
6. Scheduler: due checks, UTC, command/console schedule, safe dispatch/claims.
7. Jobs/queues/Redis: workers, retry/backoff, timeouts, deduplication, overlapping jobs, crash recovery and monitoring. Introduce Redis/Horizon when justified.
8. Incidents: state transitions, transaction boundaries, one ongoing incident, concurrency and stale results, pause/unobserved periods.
9. Notifications: events/listeners, downtime/recovery alerts, after-commit dispatch, idempotency/retry.
10. Analytics/optimization: check-based vs time-based availability, latency, aggregate queries/indexing, caching, retention.
11. Automated testing/API documentation: consolidate coverage throughout project, OpenAPI/Swagger if justified, documentation.
12. Docker, CI/CD and deployment: containers, persistent scheduler and workers, production config/security, logs and backups; avoid sleeping hosting for monitor execution.

## First Codex session expected output

A concise evidence-based progress audit, relevant findings with file/line references, gaps/risks and the next small learner assignment. Remain in Mentor Mode. No edits, commands that mutate state, or solution to pending challenge until requested. If files/tests cannot be inspected, state that limitation rather than inventing progress.
