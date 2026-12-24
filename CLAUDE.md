# Webhook Gateway — Agent Rules

A multi-tenant webhook gateway: it receives webhooks from providers, stores them
byte-exact, delivers them to customer endpoints with retries, and lets users
replay any event. The full plan is in `docs/ROADMAP.md`.

## Stack
- PHP 8.3+, Laravel 13, Laravel Sail (Docker)
- PostgreSQL (main data), Redis (queues, cache, locks, rate limits)
- Horizon (queues), Reverb (live updates), Sanctum (API tokens)
- MongoDB (payload store, Phase 8 only)
- Pest (tests), Larastan level 6+, Pint

All commands run through Sail: `./vendor/bin/sail artisan ...`, `./vendor/bin/sail test`.

## How to work
1. Work on ONE phase at a time, as named in the prompt. Do not start the next phase.
2. Before coding, read the phase in `docs/ROADMAP.md` and write a short plan, with a check for each step:
   ```
   1. [Step] → verify: [test or command that proves it works]
   2. [Step] → verify: [...]
   ```
3. Make one commit per task, with a message like `phase-3: add delivery state machine`.
4. After each task, run:
   ```
   ./vendor/bin/sail test
   ./vendor/bin/sail composer pint -- --test
   ./vendor/bin/sail composer phpstan
   ```
   All three must pass before you commit. Never delete or skip a failing test to make it pass.
5. At the end of a phase, tick its checkboxes in `docs/ROADMAP.md`, then stop and
   give me a summary: what you built, what you decided, what is left, and how to test it by hand.

## Behaviour guidelines
These favour care over speed. For trivial tasks, use judgment.

### 1. Think before coding
- State your assumptions. If you are unsure, ask instead of guessing.
- If a requirement can be read more than one way, list the readings. Don't pick one silently.
- If a simpler approach exists than the roadmap describes, say so before building. Push back when it is warranted.
- If something is unclear or conflicts with existing code, stop, name what is confusing, and ask.

### 2. Simplicity first
- Write the minimum code that meets the current phase. Nothing speculative.
- No features, options or settings beyond what the roadmap or I ask for.
  The interfaces and config values the roadmap names (verifiers, `PayloadStore`, `config/gateway.php`) count as asked for.
- No abstractions for code used in one place.
- No error handling for impossible cases. Real failure cases (timeouts, bad signatures, lost jobs) are not impossible: handle them.
- If you wrote 200 lines and it could be 50, rewrite it. Ask: "Would a senior engineer call this overcomplicated?"

### 3. Surgical changes
- Touch only what the task needs. Every changed line should trace back to the task.
- Don't "improve" nearby code, comments or formatting, and don't refactor what isn't broken.
- Match the existing style, even if you would do it differently.
- Remove imports, variables and functions that your own change made unused.
- If you notice unrelated dead code or a bug, mention it in your summary. Don't change it.

### 4. Goal-driven execution
- Turn each task into something you can verify:
  - "Add validation" → write tests for invalid input, then make them pass
  - "Fix a bug" → write a test that reproduces it, then make it pass
  - "Refactor" → tests pass before and after
- Keep working until the checks pass. Don't report a task as done on "it should work".

## Non-negotiable rules
- **Tenant isolation:** every query on a team-owned model is scoped to the current team.
  Every controller action is authorized by a policy. Every new resource gets a test proving
  team A cannot read, change or replay team B's data.
- **Ingest must be fast:** the ingest endpoint only verifies, stores and responds.
  No outbound HTTP calls inside the ingest request.
- **Store raw bodies byte-exact:** use `$request->getContent()`, never re-encoded JSON.
  Signature checks depend on the exact bytes.
- **Dispatch after commit:** jobs that read rows created in a transaction use
  `afterCommit()`.
- **Secrets:** signing secrets, verifier secrets and custom headers use the `encrypted` cast.
  Never log them, never return them from the API after creation.
- **SSRF:** every outbound URL goes through the `SafeUrl` guard (http/https only, no private,
  loopback, link-local or metadata IPs after DNS resolution, re-check every redirect).
- **No real network in tests:** use `Http::fake()` and `Http::preventStrayRequests()`.
- **Money/time values:** use `now()` and `Carbon`, so tests can use `$this->travel()`.
- Do not add packages that are not listed in the roadmap without asking me first.

## Conventions
- IDs: ULIDs for public-facing records (events, deliveries, sources, destinations).
- Enums: PHP backed enums in `app/Enums` for every status column.
- Business logic lives in `app/Actions` (single-purpose classes), not in controllers or jobs.
- Jobs are thin: load the record, call an Action.
- Config values (retry schedule, body size limit, retention days) live in `config/gateway.php`.