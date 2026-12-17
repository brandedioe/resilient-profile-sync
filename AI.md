# AI use

**Tools:** Muse for the first draft; other AI assistants to review it; Claude to rewrite the queue handling, live fetch, workload and tests, and to run them in a Linux sandbox.

**Incorrect output caught:**
- The first workload never dispatched a job and had two "before" figures typed in.
- The fixture transport returned made-up data for unknown usernames.
- An unchanged profile (same revision) was treated as stale and stayed due.
- Missing `bootstrap/cache` and storage folders broke a fresh install.
- A suggestion to use Octane for queue scaling: Octane serves web requests, not queue jobs.
- One AI review said the draft's 137 assertions should be about 95. Running it showed 137.

**Run by the AI assistant:** tests, reproduction, workload and crash test (outputs in `evidence/`).

**Checked by me:** I ran the test suite from a fresh install (19 passed) and reviewed the README, workload and crash-test evidence before submission. I also ran the live fetch on Windows twice; it timed out (upstream status 0) and changed no stored data.

**Not verified:** live retrieval from upstream.com, Docker build and run, live memory use, MySQL/PostgreSQL, behaviour at 50 million jobs a day.
