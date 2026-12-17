# Resilient Profile Sync Service

A Laravel 13 service that keeps creator-profile data correct when an upstream API changes its response format, rate-limits, or fails. Built as a take-home engineering challenge (company details removed for this public version), with AI assistance disclosed in `AI.md` — I reviewed, tested and own the result.

Laravel 13, Redis, Horizon, Scout (database driver).

## Run it (Docker)
```bash
docker compose up --build -d
docker compose exec app php artisan test
docker compose exec app php artisan test tests/Reproduction   # old handler: 4 failures expected
docker compose exec app php artisan upstream:workload          # before/after on real Horizon workers
docker compose exec app php artisan upstream:crash-test        # about 45s
docker compose exec app php artisan upstream:fetch-profile samplecreator
```
## Run it (Linux or WSL: PHP 8.3+, Composer, Redis)
```bash
composer install && cp .env.example .env && php artisan key:generate
touch database/database.sqlite && php artisan migrate
php artisan horizon          # keep running in a second terminal
```
Then the same `php artisan` commands as above.

## Retrieving the real profile
Fixtures are the default so tests are repeatable. Live mode needs Node 18+:
```bash
npm ci && npx playwright install --with-deps chromium
UPSTREAM_TRANSPORT=live php artisan upstream:fetch-profile samplecreator
```
`browser/fetch-profile.mjs` opens the public profile page in headless Chromium and reads the profile JSON the page itself requests: no login, no request forging, no challenge solving. The user object is stored in `profiles.profile_data`. `favoritedCount` is used as likes. There is no upstream revision, so the request start time (ms) orders live responses; this assumes synchronised clocks across workers. Images, media, fonts and stylesheets are blocked, the body is capped at 256 KB, and each fetch closes its browser.

**Status:** tested against a local stand-in page. Run against upstream.com on 16 Dec 2026 from Windows (PHP 8.3, Playwright Chromium): outcome=timeout, upstream status 0, twice. No stored data was changed. Live retrieval is therefore not verified; bot protection or network timeout is the likely cause, not confirmed.

## The failure
Upstream moved `likes` under `profile`. The old handler used `$payload['likes'] ?? 0` and marked every response successful. `evidence/broken-handler.txt` shows it: the nested format, an empty 500 and a 429 each wipe likes to 0, and a late revision overwrites newer data. These are the correct expectations run against the preserved old handler.

## The fix
- Both formats accepted. Likes and revision are validated before writing. Missing likes is invalid; numeric 0 is valid.
- Failures write only attempt and error columns. `last_attempt_at`, `last_successful_refresh_at` and `last_error_*` are separate.
- Conditional updates: newer revision writes; same revision and likes is `unchanged` (still a successful refresh); same revision with other likes is `revision_conflict`; older is `stale_revision`.
- Unique username; an atomic pending claim stops double scheduling (abandoned after 15 minutes).
- Due every 24h above 100,000 likes, otherwise 72h. The scheduler checks hourly.
- Every log line carries account, profile, username, job and attempt. No headers, cookies or bodies are logged.

## Queue behaviour
| Result | Handling |
|---|---|
| 429 | `Retry-After` if present, else random doubling delay; cools down the whole account |
| 5xx, timeout, network | random doubling delay |
| other 4xx | fails at once, lands in `failed_jobs` |
| invalid payload, conflict | fails at once, stored data untouched |

At most 5 upstream calls per job, within a 10 minute `retryUntil`. Releases for cooldown or overlap do not use up that budget.

**Timeouts:** browser 12s < process 17s < job 20s < Horizon worker 25s < Redis `retry_after` 40s. Because `retry_after` exceeds the worker timeout, a running job is not handed to a second worker. The `WithoutOverlapping` lock (30s) guards per profile and expires before redelivery. The conditional update is the final protection.

**Isolation:** accounts A and B have their own queue and worker. In production I would use a fixed number of queue shards plus per-account limits, not one queue per customer.

## Results
`evidence/workload.txt`: 12 jobs for A, then 4 for B, 2 workers in both phases, 0.2s latency, A failing for 6s.
- Before: 0 of 16 correct, 16 wiped to 0, 16 attempts.
- After: 16 of 16 correct, none wiped, B finished in about 1s while A was still limited.
- A takes longer overall after the fix (about 9s against 1.5s in the saved run) because it now retries until it succeeds.

Delays are shortened in `.env.example` (1-2s; production default 5-15s).

`evidence/crash-test.txt`: a worker was SIGKILLed after the database write and before the ack. Redis redelivered after about 41s, the result was `unchanged`, and there was still one profile.

The crash test covers one worker process dying. It does not cover a lost host, a Redis restart or failover, or a crash between the profile update and the attempt row.

## Scaling to 50 million jobs a day
About 579/s on average; peak and retry amplification are unknown. I would measure p95/p99 arrivals, job duration, concurrency (arrival rate x duration), attempts per success, DB write latency and lock waits, Redis CPU and memory, upstream limits and the largest accounts.

The likely first bottleneck is this design's one browser per live fetch: RAM and start-up time per job. First change: measure peak memory per worker, then move to a long-lived browser pool or a lighter HTTP client, subject to what upstream permits. SQLite would also be replaced by PostgreSQL or MySQL.

## Production plan
**First 15 minutes:** check Horizon is running; queue depth and oldest job age per queue; attempt statuses (invalid payload against 429/5xx); count of likes recently set to 0. Stop the writing handler if data is being corrupted, pause the noisy account's supervisor, do not flush queues.

**Rollout:** canary queue, then one shard, then all, watching success rate, invalid rate, oldest age and DB lock waits.

**Rollback:** if failed jobs, invalid rate or healthy-account age rise. Pause refreshes rather than returning to the old handler, which corrupts data.

**Recovery:** `last_successful_refresh_at` advancing, no new zeros, oldest age falling, attempts per success near 1. Re-fetch corrupted profiles; do not guess values.

## Limits
- Live retrieval attempted against Upstream 16 Dec 2026: timeout twice, unverified. Check Upstream' terms before any volume.
- Live memory use not measured. Docker image does not include Chromium.
- Docker files not run in the environment used to prepare this.
- A profile fetched live keeps a time-based revision, so fixture responses for it are then stale.

**Time spent:** about 2.5 hours in total across the first draft, reviews and fixes on 16 Dec 2026 (approximate).
