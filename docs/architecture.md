# Architecture and scale

## Why not a literal port of the Go project?

- [Issue 13](https://github.com/ashkulz/committers.top/issues/13): follower-based pagination could skip equal-follower accounts after errors.
- [PR 149](https://github.com/ashkulz/committers.top/pull/149): expensive GraphQL users prevented entire regions from refreshing.
- [Commit-Rank](https://github.com/iradoweck/commit-rank): static JSON and request deadlines are useful; it retains follower-based sampling.
- [GH Archive issue 326](https://github.com/igrigorik/gharchive.org/issues/326) and [issue 323](https://github.com/igrigorik/gharchive.org/issues/323): event coverage and payloads are unreliable; OpenDigger offers an alternate hourly archive. Do not treat events as a complete census.
- [GitHub Events API payload changes](https://github.blog/changelog/2025-08-08-upcoming-changes-to-github-events-api-payloads/): push records cannot be reliably converted to commit counts.

## Data flow

Pinned checkpoint -> compact archive plan + bounded API work plan -> independent archive and API deltas -> generation-checked transactional merge -> daily history and incremental rolling totals -> gzip paginated JSON -> Jigsaw -> GitHub Pages.

Every observed account remains discoverable, even when metrics are missing or zero. Numeric IDs deduplicate discovery; account renames are checked via REST. GraphQL results are isolated by alias and failed batches split recursively; single failures retry with separated fields and backoff. Last successful counts and window dates are preserved. REST enumeration starts from ID 0 and is incremental; eventual coverage depends on API quotas, new account growth and ongoing operation.

SQLite is suitable for a single collector and initial data. Hourly ingestion validates gzip before starting a transaction; checkpoints commit atomically. The archive source and checksum are recorded. The event timestamp, not archive observation hour, determines the daily aggregate. Identical records within an hour are deduplicated; cross-hour source duplicates and upstream omissions are possible, and clearly documented. The archive is not a commit ledger.

Rankings are independently ordered by metric, country and worldwide; unknown countries remain in the world list. Countries use exact declared location components, selected aliases and Symfony Intl. Location is not citizenship. Accounts are never excluded based on follower or contribution counts. The static site distinguishes unknown GitHub counts from zero and identifies bot-like accounts without automatic exclusion.

## Scale and limits

Initial pipeline is deliberately bounded per run, not per ranking. GitHub API quotas constrain enrichment; increasing PHP worker concurrency cannot remove these quotas. REST discovery and archive work can exceed enrichment throughput; measure pending and stale metrics and grow the capacity deliberately. A complete 365-day backfill and all-account census are not delivered by the MVP.

OpenDigger may produce hundreds of MB per hour; it is now preferred from 2026-09-06. GH Archive is used before that date and remains an explicit alternative, with known capture gaps. For larger coverage, import deduplicated data using a dedicated collector, durable object storage, and partitioned PostgreSQL/ClickHouse or analytical Parquet. Keep static UI on Pages; move JSON shards to object storage with CORS and immutable versioned manifests. Do not work around GitHub rate limits by rotating credentials.

GitHub Pages is limited to 1 GB; do not silently truncate rankings or provision additional paid storage. This configuration uses the latest two verified GitHub Actions checkpoint/plan sets, with 90-day expiry, and removes merged temporary artifacts. State checkpoints precede export. The public site publishes the latest sample with per-user dates and coverage. Expired daily rows and obsolete GraphQL snapshot history are discarded; current daily totals are required for exact rolling-window expiry. There is no indefinite historical snapshot archive.

## Further validation

- Compare measured throughput and API error rates over full adaptive cycles, including very expensive accounts.
- Continue extending fixture tests for partial GraphQL responses, timeouts, rate limits, rename handling, and extreme activity.
- Comparative archive quality checks, source manifests and cross-hour duplicate detection.
- Continue within GitHub Actions and Pages without paid storage; measure capacity before changing any infrastructure.
- Verify opt-out against older state artifacts and cached copies; a GitHub Pages update cannot retract third-party copies.


## Interruption recovery and publication control

Production recovery accepts only completed runs of the same publish workflow,
from main in the same repository. API and archive artifacts carry the exact
base artifact ID in their names and sealed SQLite metadata; API deltas also
validate the base generation, and new archive plans propagate their generation.
A missing or invalid recovered file falls back to a fresh lane. A publisher
checks for available sealed artifacts even when an upstream job has failed.
A new base is not created if neither lane produced recoverable work.
Only uploaded, sealed deltas can be recovered: termination before sealing or
upload still loses that runner's uncommitted or unuploaded work.

The archive budget uses full-cycle throughput and disk pressure while retaining
two workers, a 25-minute collection window and the existing disk reserve.
The API controller reallocates unused time among profile discovery, annual
sampling and REST enumeration, retaining the serial API model and cooldowns.
REST enumeration always follows the annual lane.

A semantic fingerprint includes public actor fields, rolling metrics, archive
coverage and quality indicators, the UTC window and code revision. Compare it
with the actually served Pages manifest; never assume a checkpoint upload was
a successful deployment. Queue-only changes can save a new checkpoint without
rebuilding and deploying a duplicate public dataset. Timing diagnostics remain
at their last publication until meaningful data changes. The site defaults to
gzip level 6, escalates to level 9 near capacity and never stores a duplicate
permanent export. The 900 MB internal safety threshold remains in effect.
