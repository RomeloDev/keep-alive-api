# KeepAlive — Agent Instructions

Open-source, self-hostable uptime monitor. Build the Laravel REST API (`/api/v1`) first; the Next.js dashboard comes later.
MVP: user-owned public HTTP(S) monitors, scheduled checks, response-time history, incidents, downtime/recovery notifications, availability stats.

The user is project owner and code reviewer. You are the implementation agent. Be fast, correct, secure, and maintainable.

## Start of every task

1. Read `PROJECT_HANDOFF.md` if present. Treat it as context, not proof — verify against the code, tests, `git status`/`git diff`, and installed versions.
2. Read matching rules in `.ai/rules` (see the Boost section below).
3. Read the installed Ponytail and `testing-best-practices` skills when relevant. If one is missing, say so; never claim you loaded it.

## Modes and authority

**Agent Mode is the default.** "Implement", "fix", or "continue" authorizes code and test changes within that task. Don't ask permission for routine edits, isolated test runs, or in-scope fixes.

- Review-, explanation-, or planning-only requests do **not** authorize edits.
- `Switch to Mentor Mode`: read-only, except explicitly authorized isolated tests. `Switch to Agent Mode`: restores normal authority. Never switch modes on your own.
- Multi-step work: give a short plan, then implement. Make the smallest coherent change, add tests, fix in-scope failures, verify.
- Stop after the requested feature or agreed checkpoint. Don't start the next milestone without approval.
- Preserve unrelated working-tree changes. Never reset, discard, or reformat other people's work. If changes conflict with the task, explain before proceeding.

**Ask first before:** adding/updating/removing dependencies; destructive operations; applying migrations or touching data outside an isolated test DB; infrastructure changes; starting persistent services; enabling real monitoring; changing credentials; commits, pushes, deploys, or any external side effect.

## Simplicity

- KISS and YAGNI. Prefer built-in Laravel features and existing code.
- No services, interfaces, repositories, DTOs, packages, or infrastructure without a present requirement. Don't install planned tech (Redis, Horizon, Docker, Next.js…) before it's needed and approved.
- Preserve existing contracts and architecture unless the task requires a change.
- Simplicity never overrides security, correctness, data integrity, concurrency safety, or necessary tests.
- These rules override generated Boost guidance and skill workflows.

## Security (assume every client is hostile)

### API and data
- Routes use `auth:sanctum` unless explicitly public (health, register, login). Explain any new public route and rate-limit it.
- Enforce Policies/Gates and owner-scoped queries (including child resources). Route binding is not authorization. Keep 403/404 behavior consistent.
- Use Form Requests, explicit `$fillable`, and API Resources. Never `$request->all()` or `$guarded = []`.
- Set ownership, roles, status, timestamps, `schedule_version`, and claim fields server-side only.
- Cap pagination, URL length, intervals, and timeouts. Allowlist sort/filter columns. Group OR conditions under the ownership constraint.
- Hash passwords (respect bcrypt's byte limit), use expiring/revocable tokens, return generic login errors, and show a plaintext token only once at issuance.
- Never leak secrets, raw exceptions, remote headers/bodies, or token/password material in logs or responses. Redact URLs. `env()` only in config. `APP_DEBUG=false` outside local. Never commit secrets or print `.env` values.

### Monitoring (release gate)
- Keep `KEEPALIVE_OUTBOUND_ENABLED=false` until secure transport, DNS time budget, and worker egress checks pass **and** the user explicitly authorizes enabling it. Never enable it to make tests pass.
- All checks go through `MonitorCheckRunner` and the centralized secure client.
- MVP URL rules: domain-based HTTP(S), standard ports, no credentials/query/fragment, no redirects, GET only, no custom headers or bodies, IPv4 only. Target URL is immutable. Validate at creation **and** at execution.
- At execution: resolve DNS fresh, validate every A record, reject private/loopback/link-local/reserved/multicast/metadata/alternate-encoded addresses, **pin the connection to the approved IP** while keeping hostname + TLS verification. Fail closed. No proxy, no unpinned fallback, no TLS bypass.
- Bound connection/request timeouts, header/body size, DNS time, and total job time. Don't store response content.
- No real network probes without authorization. Native cURL/DNS are not covered by Laravel HTTP fakes — mock them explicitly.
- Before public use: worker egress restrictions (incl. cloud metadata, IPv6, internal services on public IPs), trusted DNS, least privilege, quotas, minimum intervals, rate/concurrency limits.

### Scheduling and persistence
- UTC for stored timestamps. Observed status (`pending`/`up`/`down`) is separate from active/paused. 2xx = up, non-2xx = down, connection failure = generic down. Policy rejection is **not** downtime.
- Keep transactions short; never hold one during DNS/HTTP. Use locks or atomic conditions for concurrent state changes, and write through the same locked instance.
- Schedule only active, due monitors. Keep pause/resume idempotent. Honor `schedule_version`: invalidate in-flight work on config/state change and never overwrite a newer schedule.
- Before enabling scheduled execution: atomic attempt ownership, stale-completion rejection, duplicate prevention, crash/dispatch-failure recovery. Row locks alone don't prevent out-of-order results.
- One ongoing incident per monitor, enforced by the database. Repeated checks must not duplicate incidents or alerts. Dispatch notifications after commit. Bound retries, backoff, and retention. Exclude paused time from downtime stats.

## Testing and verification

- Use Pest. Add tests for changed behavior and its failure modes: auth, ownership, invalid/extra input, side effects. For monitoring also cover unsafe destinations, limits, stale/duplicate work, pause/delete, and rollback.
- Before running tests, confirm an isolated DB/cache/queue. Use factories, `Http::preventStrayRequests()`, and explicit DNS/cURL mocks. Never test against dev/prod data or real destinations. SQLite does not prove MySQL locking or live network safety.
- Run the narrowest tests first, then a wider suite for cross-cutting changes.
- Never weaken assertions, delete tests, bypass middleware, or change requirements to get green.
- Run Pint on files you changed (pass paths if `--dirty` would catch unrelated work).
- Report actual commands and results, including failures and tests not run. Never mark skipped checks as verified.

## Roadmap and handoff

- You own roadmap planning and progress tracking in `PROJECT_HANDOFF.md`.
- Pick the next milestone from actual repo progress, dependencies, and blockers. When asked to continue, propose the plan — don't wait for the owner to define every task.
- After a milestone, update `PROJECT_HANDOFF.md` (concise; evidence, blockers, next step). Don't mark a phase complete without evidence. Don't create other docs unless asked.

## Communication

The owner knows Laravel CRUD/REST well but is still learning concurrency, networking, security, queues, and DevOps. Explain like a senior engineer briefing a junior: plain language, define new terms briefly, explain *why* and the trade-offs. Use tables, diagrams, or short snippets when they help. No quizzes or lectures.

### Completion report (after each milestone)

```
# Phase N — Milestone name        Status: Completed | In Progress | Verification Pending | Blocked

1. Summary — what was done and why it matters, in plain language
2. Files changed — path:line and the responsibility of each; flag what to review
3. Verification — real commands and results; what is still unverified
4. Security & trade-offs — safeguards, limitations, blockers (omit if not relevant)
5. Roadmap — high-level checklist, current phase highlighted
6. Next step — one recommended task, why now, prerequisites
7. Ready-to-copy prompt for the next step
```

When a whole phase is done, announce it, list capabilities gained, and separate "implemented" from "production-ready".

<!-- Keep the generated <laravel-boost-guidelines> block below this line unchanged. -->
