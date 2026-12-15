# Collection and publication performance

## Evidence and related projects

- GitHub [GraphQL limits](https://docs.github.com/en/graphql/overview/rate-limits-and-query-limits-for-the-graphql-api): the Actions token has 1,000 primary points/hour/repository. Secondary resource and CPU-time limits apply; serial requests are recommended. Reuse connections, monitor response times, honor Retry-After/reset headers, and stop rather than rotate tokens.
- [Committers.top issue 13](https://github.com/ashkulz/committers.top/issues/13) and [PR 149](https://github.com/ashkulz/committers.top/pull/149): follower pagination gaps and expensive users blocking entire locations. CommitAtlas uses ID discovery, per-account backoff and adaptive alias batches.
- [Commit-Rank](https://github.com/iradoweck/commit-rank): static JSON and deadline-aware segmented updates, but still follower sampling.
- [ClickHouse GitHub Explorer](https://github.com/ClickHouse/github-explorer) and [GitTrends](https://github.com/ClickHouse/gitTrends): columnar aggregation, query separation and lazy data fetching. Their event metrics are not GitHub contribution-calendar counts.
- [GH Archive capture regression](https://github.com/igrigorik/gharchive.org/issues/326), [OpenDigger replacement](https://github.com/igrigorik/gharchive.org/issues/323), and [ClickHouse fork](https://github.com/ClickHouse/gharchive): public event streams are incomplete; prefer the richer source where available and retain provenance. OpenDigger supports hourly manifests but not daily aggregate downloads.
- [Pages limits](https://docs.github.com/en/pages/getting-started-with-github-pages/github-pages-limits): 1 GB published size, 100 GB/month soft bandwidth, 10-minute deployment timeout. Do not evade these limits by fragmenting the project into many Pages repositories.

## Measured on Poland, 2026-12-05

Using the existing Docker PHP 8.4 environment and an independent OpenDigger hour (14:00 UTC):

| Measurement | Result |
| --- | ---: |
| Valid observed events | 673,062 |
| Distinct discovered accounts | 183,540 |
| Download, integrity checks and ingestion | 62.80 s |
| Uncompressed export payload | 127,084,863 B |
| Gzip export payload | 19,179,103 B |
| Gzip export elapsed | 5.58 s |

Gzip reduced the payload by 84.9%; it does not change membership or rankings. The results include one hourly file, not a full 365-day backfill or a census. Network throughput, event volume, SQLite size and GitHub response latency will vary.

## Applied algorithms

1. Use a bounded disk-backed staging table for unique event identities, then grouped SQL upserts. Avoid a PHP hash table for an entire high-volume hour.
2. Maintain a rolling aggregate per account incrementally; subtract expired dates from the materialized totals before pruning expired daily rows.
3. Use one stable sort per metric; stream simultaneously into global and regional page buffers. Compress independent pages; grow login hash shards as the index grows.
4. Adapt GraphQL batch size with additive increase/multiplicative decrease, cap batch size, and avoid concurrent GraphQL requests. Reuse TLS connections. Keep quotas/cooldowns in state. Newly failed aliases enter a separate retry lane. When both lanes have eligible work, reserve roughly 20% of the cycle's time and account budget for retries, with ID-based rename recovery and split-field fallback. Partial successes are committed without recursively blocking new batches.
5. Use a fair interleaving of recent, high observed activity, older unmeasured and stale accounts. No threshold changes membership.
6. Run archival and API work in separate jobs against the same pinned checkpoint, merge only disjoint hours, and persist the checkpoint before deployment. Hourly full budgets: up to 36 older GH Archive files and 6 OpenDigger files (25 minutes); up to 500 REST pages with a reserved 150-point REST budget and 4,000 GraphQL accounts (30 minutes), bounded by actual server response and rate limits. These are budgets, not measured achieved rates. New users found by the archive are eligible for enrichment the following cycle.
7. Store per-cycle telemetry in the public manifest (last_collect, last_refresh, export). Separate actual completed work from configured capacity.

## Production validation and remaining bottleneck

The first parallel production run (47546394640) processed five archive files (979,438 valid events) in 53.16 seconds and published 244,281 accounts. GraphQL enriched only 62 accounts in 182.68 seconds: recursive fallback consumed most of the query budget. The separate retry lane was introduced in response to that measured regression. Regression tests cover partial response isolation, deferred recovery, stale data retention and cooldown. This is not a measured throughput improvement until subsequent live runs confirm it.

## Bulk bootstrap without replaying all gzip files locally

The [GH Archive BigQuery public dataset](https://www.gharchive.org/#bigquery) can aggregate account IDs on the server. For example, run a bounded partition query in a Google Cloud project:

    SELECT
      CAST(actor.id AS INT64) AS id,
      ARRAY_AGG(actor.login ORDER BY created_at DESC LIMIT 1)[OFFSET(0)] AS login,
      FORMAT_TIMESTAMP('%Y-%m-%dT%H:%M:%SZ', MAX(created_at), 'UTC') AS seen_at
    FROM `githubarchive.day.202612*`
    WHERE _TABLE_SUFFIX BETWEEN '01' AND '04'
      AND actor.id IS NOT NULL AND actor.login IS NOT NULL
    GROUP BY actor.id

Use a dry run and explicit maximum bytes billed, then export newline-delimited JSON. Import with:

    php bin/atlas.php import-users users.jsonl bigquery

The import is transactional, deduplicated by account ID and idempotent by file checksum. It imports identities only: GH Archive events cannot reproduce the GitHub contribution calendar. Do not overlap aggregate event imports with already ingested hourly data. No cloud project, credentials, billing, public demo database load or BigQuery job has been provisioned.

## Scale limits and next architectural boundary

The full annual archive contains orders of magnitude more activity than this prototype. Better capture also discovers accounts faster, which grows the enrichment queue. The latest state contains history, but short-lived Actions artifacts are not durable archival storage. The six initial GH Archive hours from December 5 remain recorded as lower-fidelity observations; replacing those hours requires a verified reversible per-hour rebuild, not adding a second copy.

At millions of accounts, avoid transferring the whole SQLite database through every job and publishing every page through Pages. Move event aggregation to partitioned ClickHouse/Parquet or PostgreSQL, keep a persistent queue, store gzip/columnar data in object storage, and serve the Jigsaw site from Pages with a configurable HTTPS/CORS data origin. Validate permission and costs before deployment. Preserve the full dataset, including pending counts and zero values, rather than imposing top-N or follower thresholds.

## Checkpoint, cache and publication audit (2026-12-05)

The authoritative SQLite checkpoint is the latest nonexpired atlas-state artifact.
It contains identities, hourly provenance, daily event aggregates, rolling counts,
GraphQL samples, partial fields, cursors, retry deadlines and suppression records.
No raw hourly archives are retained. Successfully ingested hours are not downloaded
again in normal operation. A new metric requiring raw repository/event details
would need the original source; archive gaps cannot be recovered from counts.

The archive job now receives a compact atlas-plan SQLite artifact from the same
pinned checkpoint, containing only completed hours, failure deadlines and
suppression IDs. For the initial migration it restores the previous full checkpoint
if the corresponding plan is absent. Two bounded archive workers process disjoint
hours and merge transactionally; GraphQL remains serial. OpenDigger downloads
use its direct .net endpoint and balance recent and historical gaps. Full cycles
allow up to 72 older and 12 mirror hours per 25-minute archive budget, not a
guaranteed throughput.

GraphQL caches validated partial scalar results for exactly the same 365-day
window, requests missing fields only and retains successful aliases on a partial
rate-limit response. High-observed-activity cohorts have separate small batches;
the remainder uses adaptive batches of 2–32. This is a scheduling heuristic, not
a filter. Partial fields never become a complete sample without all three
validated counts. The earlier seven-day universal target was replaced by the age/activity policy below; window_end determines freshness. The manifest includes
sanitized error categories, cache use, and archive quality indicators.

Schema 3 groups 1,000 ranking rows in one gzip object, keeping the UI page size
200 and caching a bounded number of chunks in the browser. On the same verified
357,262-account production checkpoint, old and new full ranking streams matched
exactly for every region and metric (SHA-256 of canonical rows). The plan was
86,016 bytes versus 87,965,696 bytes for the full database. The export contained
4,156 files versus 18,456, with 35,908,623 versus 36,525,895 bytes of payload.
Local elapsed times were 14.73 and 16.36 seconds, respectively. Pages still
requires a complete publication and has a 1 GB limit; external storage is needed
at larger scale.

An independent local backup utility, bin/backup-checkpoint.py, downloads and
checks the newest artifact, keeps two verified snapshots outside Git, and refuses
to replace them when disk capacity or integrity is inadequate. Run with an
authenticated gh CLI. On the Poland machine it is installed as a user-level
hourly systemd timer. It is not an always-on remote backup: it depends on machine
availability and available space. Do not store credentials in the repository.
Recovery requires a verified checkpoint and a suitable restore/upload path.

Known limitations: initial low-fidelity GH Archive hours after September 6 are
explicitly counted in the manifest. Correcting them requires a verified source
rebuild without double-counting or silently discarding previously captured
events. Neither archive guarantees a complete event stream, and the collector
does not claim exact cross-hour deduplication. GitHub contribution samples and
observed archive events are distinct.


### Legacy source reconciliation and manifest fix

The first six GH Archive hours imported after the OpenDigger start date were
ingested using the original raw-record deduplication algorithm. Reconciliation
prepares one bounded repair per cycle: redownload the original and verify its
recorded size and SHA-256; reproduce its counts with the legacy algorithm; fetch
the mirror and validate its manifest; build a union of the two streams using
the current composite event identity. Concatenated gzip members avoid
decompression and recompression. The publisher verifies the original checkpoint
again, refuses any loss of prior per-account/day counts, subtracts only the
reproduced original counts, applies the union and refreshes affected rolling
totals in a transaction. The original and mirror checksums remain in coverage
metadata. Other hours and GitHub samples are preserved. If upstream data changed,
the repair is rejected and the old checkpoint remains intact. The selected
legacy hour rotates across cycles, so one rejected repair need not block others.

OpenDigger URL filenames use unpadded hours, but its manifests use padded hours.
Six downloads in full cycle 47547884078 failed on this mismatch. Validation now
accepts either exact representation of the requested UTC hour, preserving size,
SHA-256 and line-count verification.

Live test against a verified copy of run 47547042565, 2026-12-05
13:00 UTC: reproduced all 7,920 original events and verified both source
checksums. The OpenDigger file contained 666,134 lines; the deduplicated union
contained 668,395 events. The reconstructed database retained all 724 existing
GraphQL samples and passed SQLite quick_check. The test added a gzip member
containing a newline when the original archive's final record had no delimiter.
This is a source-specific repair, not a promise of complete capture.

Split-field fallback now continues fetching the remaining independent scalars
when one scalar is unavailable but the immutable account ID is verified.
Successful fields remain cached for that exact window. The fallback observes
rate-limit responses and is included in query-count and latency telemetry.


## Minimal GitHub-only checkpoint and publication (2026-12-05)

The user requires no paid infrastructure and no extra retained datasets. Keep
one current verified state plus its predecessor and the compact plans, solely
to resume and recover the website. No raw hourly archive or longitudinal
GraphQL snapshot is kept. Intermediate artifacts are removed once merged;
state/plan pairs older than the most recent two are pruned after a new
checkpoint and plan are saved. A 90-day artifact expiry protects against
temporary interruptions, but is not permanent storage. A previous Pages
publication remains available if export exceeds the safety budget. No oversized
duplicate data export is retained. The GitHub Pages capacity limit still
applies.

An annual sample is reused until its window has aged at least seven days and
observed activity is newer than that window, or until it is 30 days old for a
nonzero total or 90 days old for a zero total. A fixed-window partial response
uses cached fields. These are freshness policies, not claims of unchanged or
exact present-day counts. Missing observations do not prove inactivity; an
annual total cannot be exactly rolled forward from that scalar alone. All
sample dates and the policy are exposed in the manifest.

Schema 4 shares alphabetically sorted zero rows across the four archive
rankings pushes, PRs, issues and reviews. Bitmasks and cumulative indexes
reconstruct exactly the original zero tail after the positive rows. The
browser can jump to any page without downloading the entire dataset. This
changes encoding, not ranking membership. On a real 832,547-account
checkpoint the original and new full streams matched across 512 rankings
and 8,335,952 rows. Payload 81,333,506 to 52,604,980 bytes; files 12,936 to
8,846; export 31.07 to 17.17 seconds on Poland. SQLite checkpoint shrank
from 207,339,520 to 170,307,584 bytes. Expired daily rows (398) and redundant
snapshot/index data were removed, not any in-window or published rank.

A correctness audit found the GitHub public PullRequestReviewEvent action
is created (not submitted). The raw OpenDigger test file at 2026-12-05 13 UTC
contained 22,276 created, 3,292 updated and 371 dismissed review events before
deduplication. New hours classify created correctly. Old hours need a bounded,
one-time review-only replay against the original recorded checksums; existing
event, push, PR and issue counts are unchanged. The checkpoint marks each
corrected hour, so ordinary collection will never repeat that repair. Legacy
source reconciliation also corrects review classification. The manifest
reports remaining affected hours; treat reviews as partial until repaired.

## Identity lookup and dense ranking reuse (2026-12-05)

### Measured API comparison

A bounded read-only sample of eight public accounts queried the same annual
window and fields using user(login), node aliases and a grouped nodes(ids)
request. All returned identical contribution values; elapsed times were
3.155 s, 3.767 s and 2.883 s, respectively, including CLI/network overhead.
All three reported GraphQL cost 1. A separate identity-only query returned
64 of 64 profiles in 1.559 s (40 nonempty location strings, not necessarily
40 resolved countries), with cost 1. These samples are not a throughput
guarantee for the entire GitHub population.

The new profiles lane checks up to 4,000 candidate identities within 120 s
per full cycle (512 candidates/20 s for push smoke cycles). It alternates
recent activity and oldest unverified accounts. It does not invent annual
counts. Group known opaque node IDs by identical requested field selection;
associate results by verified numeric account ID, not response order.
Cache a root NOT_FOUND as requiring a REST ID resolution. A confirmed
immutable-ID HTTP 404/410 is deferred for 30 days, retaining its account and
last sample. A location field omitted or failed does not erase a cached
country. Locations already verified (including null) are reused for 90 days
during annual sampling. Request budgets remain serial; do not parallelize
GraphQL or rotate tokens.

The annual refresh budget for a full hourly cycle is now 6,000 candidates
and 2,400 seconds, up from 4,000/1,800; actual completion depends on
GitHub limits and latency. The refresh job timeout is 55 minutes. The
separate archive job stays at its existing limits. A complete run may
exceed the hourly cadence as the dataset grows; production concurrency
continues to protect the single checkpoint.

### External sources and alternative algorithms

- GitHub official [global node IDs](https://docs.github.com/en/graphql/guides/using-global-node-ids)
  and [migration guidance](https://docs.github.com/en/graphql/guides/migrating-graphql-global-node-ids):
  use IDs returned by GitHub as opaque strings, request the new representation,
  never synthesize IDs or decode them. The [GraphQL rate limits](https://docs.github.com/en/graphql/overview/rate-limits-and-query-limits-for-the-graphql-api)
  include compute limits in addition to points. Keep serial requests.
- [ClickHouse Playground](https://clickhouse.com/docs/getting-started/playground)
  exposes a public github_events table. A bounded DESCRIBE on 2026-12-05
  confirmed actor_login but no immutable actor_id or event_id in that schema;
  a short max(created_at) query returned HTTP 500. The public service has
  usage quotas and is a demo, not a production dependency. It cannot
  safely replace ID-based archive aggregation or GitHub annual counts.
- [OpenDigger metrics](https://open-digger.cn/en/docs/user_docs/metrics/metrics_usage_guide)
  offers preaggregated monthly, quarterly and yearly metrics. Their semantics
  differ from contributionCollection and the exact rolling 365-day window.
  A probe of the older documented user activity URL returned HTTP 404.
  The already used hourly archive remains useful, without adding a new
  dependency or substituting external estimates for official counts.
- [GH Archive in BigQuery](https://www.gharchive.org/#bigquery) remains an
  optional research/bootstrap source. It needs a project and quota/billing
  controls. No project or billable query is created. The public archive
  still has capture gaps; it cannot reconstruct all contribution calendar data.
- [sql.js-httpvfs](https://github.com/phiresky/sql.js-httpvfs) demonstrates
  read-only SQLite queries on static hosting via HTTP Range. It introduces
  browser WASM, range/header compatibility issues (see [pages-gem #952](https://github.com/github/pages-gem/issues/952)),
  and multiple indexes. Prefer small compressed, directly seekable static
  chunks for this workload rather than publishing the private checkpoint.
- [SQLite partial indexes](https://sqlite.org/partialindex.html) and
  [query planning](https://sqlite.org/queryplanner.html) favor small targeted
  queue indexes and incremental counts over repeatedly scanning all history.
- [GitHub-hosted runner specifications](https://docs.github.com/en/actions/reference/runners/github-hosted-runners):
  public Linux standard runners offer 4 vCPUs, 16 GB RAM and 14 GB storage.
  Further archive worker parallelism should be benchmarked against network,
  temporary disk and merge overhead; it does not accelerate serial GraphQL.
- [GitHub Pages limits](https://docs.github.com/en/pages/getting-started-with-github-pages/github-pages-limits)
  remain 1 GB for the published site and a soft bandwidth limit. No encoding
  can make unlimited accounts fit a finite storage budget. Do not provision
  additional services or silently truncate positions.

### Schema 5

Reuse world chunks for dense unknown-location regional streams only when
at least 1,000 qualifying rows and at least half the qualifying global
stream belong to that region. Sparse prefix counts permit binary search
to the target chunk; the browser filters the existing global chunk, and
validates the expected count. Sparse countries keep their materialized
streams to avoid many network calls. Zero observed events now share the
existing zero rows with pushes, PRs, issues and reviews. No user is removed.

On the same 832,547-account production checkpoint, compared schema 4
(52,604,980 bytes, 8,846 files, 18.52 s) and schema 5 (35,407,140 bytes,
6,661 files, 17.62 s). Every canonical row hash matched across 512
rankings and 8,335,952 rows. The JavaScript decoder matched 566 pages
including zero/positive boundaries and dense shared global-region chunks.
The newer 1,317,795-account checkpoint had 1,317,340 unknown-location
accounts; the density rule avoids duplicate streams without assuming
this distribution stays constant.

Future highest-leverage work: a compact API work plan plus a transactional
metrics delta, analogous to the archive plan, to avoid round-trip transfer
of the whole checkpoint to the enrichment job. Benchmark compressed
columnar profile encoding and immutable content hashes for browser cache
reuse; do not add a second persistent dataset. Validate these separately
because publication is already much faster than the GraphQL lane.

## Bounded API work plans and mutation deltas (2026-12-05)

Before this change the API worker downloaded the full SQLite checkpoint and
uploaded it again after enrichment; the publisher then downloaded that full
artifact. Now the publisher generates an atlas-api-plan from the same sealed
checkpoint as the archive plan. It selects the same recent/old/active/stale
and retry cohorts used by the live collector, with bounded reserve candidates
for the next two hours. It copies only their API fields, cached partial
results, opaque IDs and rolling activity priorities, plus opt-outs and API
cursors/cooldowns. No historical daily event rows are copied. The worker
rechecks eligibility at execution time; its priority scores are a bounded
snapshot and may lag if the window moves.

SQLite triggers in the temporary work database journal modified actors,
node IDs and partial samples. The sealed atlas-api-delta contains only those
actors and the API-owned metadata. The publisher restores the full base once,
checks the delta's immutable generation marker, applies planned updates
in-place without cascading deletes, then merges the archive delta. REST
enumeration runs last so it cannot accidentally resample an account already
cached outside the bounded plan. Such identities are merged with conservative
upserts; their existing samples and checked locations are not overwritten.
New identities can enter the next cycle's plan. Replay, incorrect generation,
missing planned records and unplanned annual/partial samples are rejected.
Suppressed accounts cannot reappear. Expired partial samples are pruned
globally at checkpoint compaction. The two latest verified checkpoint/plan
sets are retained; merged temporary deltas are removed. First migration or a
missing matching plan falls back to the prior complete database route.
Artifact selection checks plan creation against checkpoint creation to avoid
selecting obsolete plans after interrupted reruns.

Local benchmark using a real 832,547-account checkpoint (compacted
170,323,968 bytes): selected 16,936 candidates in 0.914 s, plan size
2,277,376 bytes, a 98.66% reduction in raw input to the API worker. A purely
synthetic local workload changed 4,000 planned profiles (2,200 annual
samples) and enumerated 50,000 new identities. Delta size 6,139,904 bytes;
seal 0.838 s; merge 0.656 s. The resulting 882,547-account database passed
quick_check and foreign_key_check, and the sum of daily events was unchanged.
Synthetic records were never sent to GitHub or published. The compressed
artifact sizes and real workload throughput will depend on actual accounts
and changes. Test fixtures additionally cover completion of cached fields,
discovery of identities outside the plan, suppression, wrong generations and
duplicate application.

The prior full production cycle processed 84 archive hours in 234.79 s
(two workers, no failures), far below its 25-minute work budget. Increase
the candidate budget to 144 older hours + 24 mirror hours, without adding
workers or extending the budget. Check free space before each download and
stop safely with a 5 GiB reserve for temporary files and database merges;
unprocessed hours remain eligible for the next run. The new capacity is not
a measured throughput guarantee. The annual API remains the limiting lane.


## Sparse profile columns, content versions and adaptive active batches (2026-12-05)

The profile lookup used repeated JSON object keys and default values for
every account, even though most annual samples and countries were pending.
Schema 6 represents a profile shard as [ids, logins, columns]. The manifest
defines the default of each column. Unknown annual counts and timestamps
remain null; unobserved public-event counts remain zero; unresolved country
remains ZZ. Columns that contain only defaults are omitted. Dense columns
use a regular vector; sufficiently sparse columns use an object with key s
and alternating positive index deltas and non-default values (initial
index -1). The client reconstructs all original fields for a lookup and
lists ambiguous logins separately by immutable account ID. Repeated lookups
share the existing bounded LRU cache. Stale responses from aborted lookups
cannot replace newer results.

A bounded benchmark of encodings on a real 832,547-account checkpoint
found compressed sparse columns substantially smaller than compressed row
arrays or JSON objects. PHP full-export validation compared the previous
and new implementations against that same checkpoint:
- All 832,547 reconstructed profile objects match the prior data exactly.
- All 2,563 ranking/index files are byte-identical after decompression.
- All 6,659 rank and profile content digests match their version catalogs.
- Profile payload: 18,435,095 -> 13,008,014 bytes (29.44% less).
- Total published bytes including manifest: 35,452,780 -> 30,205,464
  (14.80% less); 6,661 -> 6,696 files. The additional catalog files occupy
  144,614 bytes; manifest 45,640 -> 80,791 bytes.
- Local export: 18.69 -> 21.48 seconds. This trades a small build-time cost
  for reduced published storage and potentially less visitor bandwidth.
- Browser regression tests cover sparse defaults, duplicate logins, gzip
  and transparent decoding, stable URLs across publication timestamps,
  bounded cache, missing shards, mismatched versions, and legacy schema
  compatibility. Headless Chrome also rendered the real schema 6 dataset.

The version catalog partitions numeric ranking chunks in groups of 128
and profile buckets by prefix. Small groups are inline; larger groups
are separate gzip objects loaded only as needed. Every rank/profile file
and external catalog is identified by the first 128 bits of SHA-256 over
its exact uncompressed JSON bytes. Unlike the former global timestamp
query string, unchanged contents keep the same URL across publications.
The browser checks the digest after decompression, requests a reload once
on mismatch, then reports a changed dataset instead of silently combining
inconsistent snapshots. A listed resource returning HTTP 404 is also a
version error. The manifest remains revalidated. CSS and JavaScript URLs
include their own content versions. No service worker, second dataset or
historical objects are retained. Stable URLs permit ordinary browser
cache reuse, not a guarantee of saved bandwidth: early bootstrap causes
frequent changes and GitHub Pages controls its own HTTP cache headers.
A live HEAD/conditional request returned Cache-Control max-age=600 and
HTTP 304 for a matching ETag on an unchanged ranking object.

A separate bounded serial GraphQL test used four previously measured
high-activity public accounts and four lower-activity accounts. Combined
versus split contributionCollection scalar queries returned identical
counts for all eight: active 2.086 vs 2.957 s; ordinary 3.119 vs 3.498 s
(including CLI/network overhead). Do not split successful combined queries
by default; use the existing partial-field recovery path. The small sample
is not a general throughput prediction.

The formerly fixed two-account active batch now has a separate AIMD
controller with range 1--8. Complete fast batches grow by one; whole
failures or latency >=8.5 s halve the size. Partial successes do not grow
the batch. The ordinary controller is unchanged. Persist both controllers
through compact API plans/deltas and expose cohort timing and completion
counts in the refresh telemetry. Keep all API requests serial; the
official GitHub GraphQL limits include compute and timeout constraints.
Production throughput improvements from this controller remain to be measured.

The website still publishes an entire Pages artifact per deploy. Content
versions improve browser caching, not incremental deployment on GitHub
Pages. Automatic reuse of completed deltas after a failed publisher remains
a separate improvement; any recovery must be tied to the exact pinned base
generation and must not silently apply incompatible data.

## Adaptive cycles, recoverable deltas and no-op deployments (2026-12-05)

The production workflow now binds sealed archive and API artifacts to the
exact pinned base artifact ID. Recovery candidates must come from a completed
run of the same workflow, on main, in the same repository. Archive and API
SQLite artifacts are integrity-checked and their seal is verified before
merging. New archive plans propagate the checkpoint generation as well.
Wrong generations are rejected; pre-migration archive plans still have the
exact artifact seal. The publisher checks for sealed artifacts even if a
producer's subsequent step fails. Failed recovery downloads or invalid seals
fall back to fresh collection. Work not sealed and uploaded before a runner
terminates is not recoverable. Temporary deltas expire after one day; no
additional permanent datasets are retained.

Full archive budgets start at 144 historical and 24 mirror hours, bounded
to 72–384 and 12–60 respectively. Use the previous full-cycle throughput
to increase the candidate budget only when the previous budget was substantially
consumed; reduce it under disk pressure or worker errors. The 25-minute
collection window and two workers remain unchanged. The API controller uses
observed lane throughput, persistent cooldowns, and a shared 45-minute budget
for full cycles. Profile candidates range from 4,000 to 8,000; annual candidates
from 6,000 to 12,000, within the prepared work plan. REST enumeration is last
and can use otherwise unused time (bounded to ten minutes). The short
production smoke cycle remains bounded to 245 seconds. Requests stay serial;
an individual in-flight request may finish after a phase deadline.

SQLite already appends the integer rowid as a secondary-index tie-breaker.
Remove duplicate explicit rowid columns. The pending-ID index is dropped
when more than 70% of accounts are pending; recreated below 50% once there
are at least 1,000 actors. The hysteresis avoids oscillation. On the same
832,547-account checkpoint:
- Current compacted SQLite: 170,323,968 bytes; slim indexes and dense
  pending-ID index removal: 151,314,432 bytes (11.16% smaller).
- ZIP artifact benchmark: 47,159,675 -> 44,834,125 bytes (4.93% smaller).
- All three tested candidate-selection queries returned identical records
  in identical order. The old-ID query remained a rowid table scan.
- Larger 8/16 KiB pages did not improve compressed artifact size; retain
  SQLite's 4 KiB page size. Vacuum only with sufficient disk reserve.

On the same real checkpoint and schema 6, compare original compression
(rank/catalog level 3, profiles level 6), all level 6, and all level 9:
- Original: 30,124,673 payload bytes, 20.27 s export.
- Level 6: 28,591,634 bytes, 20.70 s (5.09% smaller).
- Level 9: 27,669,896 bytes, 27.09 s (8.15% smaller).
All 6,694 compressed profile, ranking and catalog objects are byte-identical
after decompression in all three exports. Default to 6; use 9 if the previous
published payload is at least 600 MB, or retry once at level 9 after deleting
a near-capacity level-6 temporary export. Preserve the 900 MB Pages safety
budget; no extra stored export or external infrastructure.

The semantic publication fingerprint took 3.177 seconds for 832,547 actors.
It includes public profile and ranking rows, rolling window, quality/coverage,
UTC day and code revision, not volatile execution diagnostics. A queue-only
change does not alter the fingerprint. Compare against the served site, not
a local checkpoint, and only skip export/build/deploy on an exact match.
Unreachable or missing site data always triggers publication. A saved
checkpoint is still required even when the public data did not change.

Review-only correction increased from two to at most three hours per run.
Offline tests cover exact generation and recovery provenance, wrong or
unfinished seals, query order after index migration, density hysteresis,
adaptive bounds, and publication invalidation on real visible changes.
Production validation of recovery and the no-op branch still requires those
conditions to occur; no live production failure is intentionally induced.


## Schema 7: one ordered profile stream, country routes (2026-12-06)

The old schema duplicated all accounts in hashed profile shards and in the
worldwide alphabetic zero tail. The new schema stores one ordered profile
stream in 2,048-row compressed columnar blocks. Cumulative per-metric zero
counts locate the requested zero rank with binary search; lookup binary
searches the case-insensitive last-login boundary of each block, including
duplicate logins crossing boundaries. Dense unknown-location rankings reuse
the global blocks. Sparse country zero tails are still materialized for
bounded network reads. Positive ranks use column vectors and sparse defaults;
no ranks are dropped and all exact values and IDs are retained. Browser
decoding supports the preceding schema. Static country pages and a country
directory provide stable routes with metric/page query parameters.

Real 832,547-account checkpoint, same gzip level 6: old 28,591,655 payload
bytes, 6,696 files, 20.76 s; new 18,732,620 bytes, 2,156 files, 17.65 s.
All 512 ranking streams (8,335,952 rows) match exactly, and all 832,547
profiles match source SQLite fields. Browser fixtures cover zero/positive
page boundaries and duplicate logins crossing block boundaries. This is a
sample benchmark, not a guarantee of fit for the complete future population.

## Exact completed-day UTC window and packed day blocks (2026-12-06)

Observed and official GitHub contribution metrics now use the same 365
completed UTC days: [UTC midnight minus 365 days, UTC midnight today).
Today is ingested and checkpointed but enters the annual rolling aggregate
at the next midnight. Only the leaving and entering date ranges are
subtracted/added. The legacy lower-bound-only aggregate migrates by
subtracting the incomplete current day; it does not need a historical
download. Expired daily SQL rows and compressed blocks are deleted.
An official annual sample whose entire window has expired is cleared,
preserving the identity and marking its metrics pending instead of
asserting a current zero. Sample windows and current-day staged coverage
are exposed in the manifest. Source-file coverage is distinct from event
created_at dates. A one-day file checkpoint guard is retained to avoid
recollecting old files around the boundary. Private/retroactive GitHub
contributions still require authoritative API measurements; archive
events cannot replace them.

Daily SQL rows are a hot write buffer. A bounded cold compactor takes
up to 8,192 sorted actor/day rows, encodes increasing IDs by delta LEB128
and five unsigned counters by LEB128, compresses with gzip, and atomically
replaces the SQL rows with the block. The date, row count and ID range
remain explicit. Late arrivals can form additional independent blocks.
A completed day can be subtracted directly from the packs; the codec
validates decompressed count, range and values. Exceptional source
repairs restore only affected dates to the write buffer and adjust rolling
totals by their exact difference. Account opt-outs remove their records
from cold blocks as well. Archive deltas can pack before upload, and the
publisher copies nonoverlapping packs and uses the already materialized
rolling counts if their windows match; otherwise it recomputes eligible
ranges. Suppressions added since planning are respected. No raw event
history is retained.

Benchmark with 989,837 real daily rows (4,874,348 observed events) on the
832,547-account checkpoint: daily table and date index occupied
49,319,936 bytes. Packed payload 3,026,148 bytes in 777 blocks, total
SQLite pages for daily data and indexes 3,149,824 bytes. Packing took
26.43 seconds. Every aggregate sum and all rolling totals remained
unchanged; SQLite quick_check returned ok. This is a 93.6% reduction in
the daily subsystem of that test, not in the entire database or a
guaranteed production compression ratio. The publisher migrates old rows
in bounded batches (240 seconds, at most approximately 20 million rows
per cycle), and deltas compact independently before upload. Freed pages
are reused. VACUUM INTO may reclaim physical space when the compact copy
fits the free disk; the old file is replaced only after verification.
Tests include midnight transition, pack decode, repair and opt-out,
packed delta merging with a changed window and new suppression.

### Scheduling and geographic coverage

The archive runner can use three processes only with at least 16 GiB
free at launch; the existing 5 GiB per-download disk reserve remains.
Full-cycle source candidate caps are 480 original hours and 96 mirror
hours, subject to the same 25-minute collection budget. Source-specific
throughput is reported and the mirror budget increases when consumed.
The last measured two-worker run 47685482292 processed 152 original hours
(7.45 s/hour per worker) and 53 mirror hours (35.39 s/hour). Actual
three-worker gain must be measured on the hosted runner.

The API profile lane interleaves high-observed-activity, recent and
oldest accounts. Annual selection mixes region-stratified candidates
with oldest and deterministic ID-range exploration (not a statistically
uniform sample), alongside existing active, recent, stale and retry
cohorts. Verified country membership is required for the region lane.
The scheduler retains eligibility for all accounts and serial requests.
These choices improve useful coverage, not a proof of global Top-K or
a one-week exact census. A later successful deployment permits pruning
superseded Pages upload artifacts from completed runs of this workflow.

## Adaptive source cost, directed geography and schema 8 (2026-12-06)

The archive planner computes eligible missing hours per source, estimates
worker-seconds per file from measured throughput, and chooses proportional
coverage of the remaining cost rather than equal file counts. It can use
2,100 seconds of parallel collection while reserving time for merge and
upload; disk-pressure/worker-error fallback remains bounded. Greedy
load balancing uses measured per-source cost. Typical bounded files use
in-memory SQLite staging, larger files retain disk staging; connections
reuse TLS. The 365-day boundary and sealed nonoverlapping-hour merges
remain unchanged.

The geography lane uses the official GitHub user search with location and
creation-time intervals, splits intervals with more than 1,000 results,
and persists per-term interval/page cursors. It rotates all ISO locations
and curated aliases, not follower thresholds. Up to 48 serial search
requests and 300 seconds per full cycle, with at least 2.5 seconds between
search starts and persisted API cooldowns. GraphQL verifies batches of
at most 64 opaque node IDs and their numeric account IDs and actual public
locations. Search results alone never assign a country. Incomplete
responses are retried; finished search ranges are revisited after 90 days
because profile locations can change. The search index is not an exhaustive
population. Geo-only verified fields are merged separately from planned
annual samples, preserving existing contributions and suppressions. Raw
location strings are not retained. A live 3-day Brazil search returned 75
candidates, all verified by two GraphQL queries; 73 resolved to Brazil and
2 remained unknown in 1.96 s. This is a smoke test, not a global yield
guarantee.

Schema 8 uses the profile stream as a shared ordinal dictionary. A rank
chunk with at least 100 positions can use signed delta/unsigned LEB128
references when at most three profile blocks are needed; other chunks
remain standalone. Equal count runs are compacted. Browser decoding
verifies asset hashes and rejects invalid ordinals, lengths and fan-out.
A complete comparison on 832,547 real accounts at gzip level 9: schema 7
18,696,129 bytes and 16.91 s; schema 8 15,293,095 bytes and 20.31 s.
All 1,244,638 positive positions in 1,597 chunks match; all profile,
zero-tail and index files match. 591 reference chunks (588,905 positions).
18.2% smaller; the extra export CPU on the sample is a trade-off, not a
claimed speedup. Schema 7 remains readable by the new browser code.

Retries with identical missing contribution fields, sample intervals and
verified node IDs are grouped (up to six); identity recovery remains
separate and failures are deferred, not expanded recursively. Test:
six partial accounts resolved in two requests. Annual GraphQL totals
remain dated samples; there is no demonstrated exact low-cost replacement
for GitHub commit and restricted contribution counts.

New archive hours retain a deterministic 1/1,024 sample of compact
fingerprints (not event JSON or actor IDs); compare adjacent hours when
both were sampled and expose pair/sample counts. An opt-out invalidates
affected historical samples, and stale samples expire with hour metadata.
Source-relative median anomalies flag <25% or >400% volume against at
least eight comparable hours, without discarding events. Previously
processed hours are not re-downloaded. Sampling does not prove absence of
duplicates and does not claim exact cross-hour deduplication.

Checkpoint compression benchmark: 207 MB real historical SQLite,
deflate level 6: 60.33 MB / 6.03 s; zstd level 6: 59.73 MB / 2.96 s;
zstd level 9: 57.38 MB / 4.47 s (local CPU, not hosted end-to-end time).
An adjacent historical checkpoint pair differed in 45,373 of 50,620
4 KiB pages (89.6%); compressed physical delta was 55.4 MB, compared
with a 59.7 MB compressed full target. Physical page deltas are therefore
not enabled: they save little and restoring requires the old checkpoint
plus the delta. Prefer bounded logical replay of the sealed archive/API
mutations, with a verified full checkpoint fallback.


### Verified logical checkpoint journal (shadow mode)

A candidate journal contains the two sealed logical deltas and their
SHA-256/length metadata, exact parent artifact/run and generation, next
generation, and fixed UTC compaction clock. The producer reconstructs a
disposable full parent and compares a deterministic SHA-256 over every
logical table row (including actor queues, packed history, samples and
metadata). SQLite integrity checks, generation and delta recovery seals
must pass. A mismatch or insufficient reduction falls back to the full
checkpoint. Only a single journal over a full parent is supported;
repair cycles, new cold packing, insufficient disk, and large deltas
force consolidation. The parent of either retained journal is protected
from pruning. Older complete artifacts remain readable.

Local real 832,547-account base with a synthetic 1,000-event archive
delta and a bounded API delta: parent SQLite 230,912,000 bytes; journal
258,724 bytes, exact all-table replay in 16.69 s (28.76 s end-to-end
fixture benchmark). This is a small-change recovery benchmark, not a
production saving estimate. The hosted workflow tests candidates only
after the cold migration catches up and only at limited shadow
opportunities. It still uploads full checkpoints unless the repository
variable ATLAS_LOGICAL_JOURNAL is explicitly true. Before activation,
verify full-scale timing, retention, replay across UTC midnight and
compatibility across code/schema revisions. Local backup hosts also
need the PHP runtime to replay a journal. No journal candidate is
retained permanently in shadow mode.

### Annual-window equivalence experiment

Live GraphQL comparison on eight moderate-contribution public profiles:
365-day query 5.553 s; 358-day query 5.641 s; seven-day query 1.922 s.
All eight commit totals were additive in this sample, but restricted
counts and calendar totals matched the two subwindows in only seven of
eight profiles. Different request-time snapshots or boundary/provider
semantics can invalidate a rolling sum. Do not publish incremental
estimates as authoritative annual GitHub metrics. Retain full dated
measurements and existing exact incremental observed-event counters.

## Lessons from Git City (2026-12-06)

Upstream reference: https://github.com/srizzon/git-city (AGPL-3.0).
Relevant files: src/lib/github-api.ts, src/lib/contribution-refresh.ts,
src/app/api/cron/refresh-buildings/route.ts, and
supabase/migrations/172_lighter_rank_recalc.sql. Its calendar-year cache
reduces lifetime contribution refreshes, but cannot be substituted for
our exact trailing 365 completed UTC days. Past contributions can also
change retroactively; our previous live additivity test found a calendar
and restricted-count discrepancy. No upstream source was copied.

Git City's indexed, bounded freshness cohorts motivated separating pending,
retry and measured queues. In SQLite all measured age tiers can use the
same expression index, so scanning them three times is unnecessary.
Replace the metrics_at index with a partial index on
COALESCE(window_end,metrics_at) WHERE metrics_at IS NOT NULL. A measured
range walk filters by the existing activity-based TTL and orders by actual
sample end, not retry completion time. A real 832,547-account historical
fixture (1,747 measured accounts, synthetic aging of two subsets, 1,114
eligible) confirmed equivalent eligible sets. The first three-query
experiment was slower (7.36 ms versus 4.20 ms); the final single range
query was 4.05 ms versus 5.15 ms, medians of 40 alternating runs. This
measures local queue selection, not end-to-end GraphQL performance.

Freshness is now reported for each region and globally from measured rows:
official samples, samples ending within seven days, and samples due under
the 7/30/90-day policy. Profile URLs and exact indexed rank lookup are
client-side: the existing sorted streams are searched by block boundary,
including the shared zero tail. No per-user HTML files, additional rank
index, external API calls or tracking of visitor activity are required.
If a login corresponds to multiple immutable IDs, do not assign a single
position. Unknown official counts remain pending. No 3D/game infrastructure,
lifetime rankings or follower cutoffs were introduced.

## Measured throughput improvements (2026-12-07 UTC)

Real production baseline: run 47729235126 processed 239 archive hours
(121 original, 118 mirror) in 2,245.94 s; 3,706 official samples in
2,039.31 s. Profile, annual, geography and REST lanes took about
181, 2,039, 120 and 86 seconds respectively. The 2,700-second API
budget finished after 2,425 s, leaving 275 s unused. Freeze annual
candidates before REST/location discovery adds unplanned identities,
run the capped discovery lanes first and give annual sampling the actual
remaining deadline. A new REST cooldown may be secondary, so stop
instead of proceeding with GraphQL. No extra request concurrency or
longer overall budget. Replay of those rounded-up timings gives 2,313
seconds available for annual sampling rather than 2,039, an extra
274 seconds (13.4%); actual sample throughput will be measured on the
runner. Candidate-freeze regression tests verify newly enumerated
unplanned accounts cannot acquire samples until the next plan.

Cold aggregation benchmark on 989,837 real daily rows / 777 blocks:
one block per transaction 26.78 and 29.26 s; up to sixteen blocks per
transaction 12.80 and 13.06 s. Median 28.02 -> 12.93 s (53.9% lower).
Exact SHA-256 of all serialized packed rows, 3,026,148 payload bytes,
row counts and quick_check match. Secure deletion, per-block row-count
validation, deadlines and atomic rollback are retained. Memory remains
bounded to one block at a time.

Optional simdjson 4.0.0 (Apache-2.0), installed only for archive workers:
real GH Archive 2026-02-01 06:00 UTC, 147,487 events, native 6.498/5.245 s
versus SIMD 4.830/4.275 s, median 5.871 -> 4.553 s (22.5% lower).
OpenDigger 2026-10-01 08:00 UTC, 603,120 events, native 25.549/30.591 s
versus SIMD 21.771/24.760 s, median 28.070 -> 23.265 s (17.1% lower).
Alternating execution order; identical full-table signatures including
identities, daily, rolling, hours, duplicate counts, audit fingerprints
and review markers for each source. These times exclude downloading
the already-cached benchmark files. Runtime version and parity checks
guard the optional path; native json_decode remains the fallback,
including malformed or unsupported input handling. CI installation
overhead and hosted end-to-end gain still need measurement.

Rejected experiments:
- Annual hasAnyContributions/hasAnyRestrictedContributions probe:
  84 paired accounts (24 prior zero, 24 ordinary, 24 pending with no
  observed rolling row, 12 active), all 84 comparable; 28 zero
  confirmations, no false zeros in this sample. Full queries 39.10 s,
  probes 34.13 s plus required full queries for 56 nonzero accounts.
  On the all-zero cohort, probe 4.70 s vs full 4.62 s. Not an
  economical shortcut and no claim that sample proves universal parity.
- Opaque nodes vs login aliases on 36 paired accounts: 11.949 vs
  11.987 s, all 36 totals equal. Keep stable node identity.
- 80-row stage inserts: original median 5.824 vs 5.796 s; mirror
  32.672 vs 30.674 s, small sample and insufficient consistent gain.
- Intermediate hourly aggregate table: original median 6.018 vs
  6.569 s, slower. Keep the original SQL.
- gzip levels 6/9 on 832,547 accounts: ~15.33/15.29 MB, median
  21.07/23.20 s, individual measurements vary; level 3 increased
  size to 16.14 MB. No compression policy change.

All benchmark source files and working databases are temporary. We
retain no raw archive copies or additional historical metrics beyond
the production checkpoint. Exact global annual GraphQL coverage in
24 hours remains unproven: the 30.7M-account snapshot would require
roughly 355 verified samples/s even without further discovery.

## Grouped geographic discovery and larger profile blocks (2026-12-07)

Upstream: committers.top (MIT), revision
31adfc4102ca65454514a5aefcaeedde444c19d4, presets.go.
The complete source preset data and original license notice are retained
under config/geo/: 150 country/territory presets (1,673 include entries)
and 47 terms from two cross-border presets. Localized country names,
accent variants and additional Brazilian municipalities supplement the
import. All include entries are search hints; exclusions are used for
disambiguation, not to remove accounts from discovery. Conflicting
locations and ambiguous cross-border declarations remain unknown.

Three paired live tests using 41 Brazil terms returned identical identities
and locations for 217 accounts: direct grouped GraphQL search took 5.537 s
and 3 calls, versus REST search plus verification at 7.139 s and 8 calls.
A live 130-term US query also succeeded. The expanded BR query returned
645,565 candidates (129 terms). A targeted smoke test processed 700
distinct profiles in 8 calls / 20.18 s, resolving 660 to BR, 3 to other
countries and 37 to unknown. Candidate estimates are not verified country
totals and can overlap.

Version 2 uses bounded creation-date intervals, opaque page cursors,
expected counts and up to 1,000 IDs to detect cross-page repetition.
Small candidate populations use one whole-history interval. Oversized or
drifting intervals are narrowed without skipping earlier dates. Every
fourth request reserves round-robin service; other requests finish active
page intervals or favor large waiting populations. The old term-specific
cursors restart once, while existing identities and metrics remain intact.
Search is serial with at least 2.5 s between starts and shared cooldowns.
The geography lane now has up to 600 seconds / 240 calls within the
existing 2,700-second API budget, trading some annual sampling time for
geographic coverage. Search index churn and ambiguous locations prevent
a guarantee of exhaustive identification.

On the same 832,547-account real checkpoint (gzip 9), profile dictionary
blocks of 4,096 rather than 2,048 rows reduced publication size from
15,293,095 to 13,737,044 bytes (-10.2%), files from 2,156 to 1,951,
and export time from 21.82 to 20.89 s. The 8,192-row option was smaller
(12,987,687 bytes) but slower (27.70 s) and increases individual
client reads further. Adopt 4,096, retain the same schema and three-block
rank-reference bound. All 832,547 decoded profiles and 8,335,952 positions
across 512 ranking streams, including zero tails, matched exactly.
Full-scale storage savings and end-to-end geography throughput remain
to be verified on GitHub Actions.

## Restore publication headroom (2026-12-15)

The public site was stuck on December 9 (39,930,857 accounts, 22,495
BR accounts, 898,688,654 payload bytes). Completed run 49541919984
on December 15 preserved 48,078,057 accounts in its checkpoint,
but skipped deployment after exporting 1,085,944,230 bytes. The
900 MB preventive Pages budget is enforced by our workflow, not an
upstream deployment rejection. The latest bounded API plan showed
647,279 BR location-search candidates and a BR creation-date cursor
in November 2024. Search candidates are not verified country totals.

Schema 9 packs profile IDs into unsigned little-endian 32-bit vectors
when the entire block fits, with an exact array fallback otherwise.
In 48 sampled production profile blocks (196,608 profiles), this
reduced gzip payload size by 9.1%. Dense low-value observed ranking
suffixes use the canonical sorted profile stream with separate
per-value prefix-count indexes, rather than repeating names or
ordinals. Sparse country rankings remain materialized. The selection
threshold is one account in 128 and at least 1,000 accounts for each
consecutive low score; it is a density heuristic, not a worst-case
browser fan-out bound.

Real 832,547-account checkpoint, gzip 9:
schema 8: 13,737,048 bytes / 1,951 files / 23.97 s;
schema 9: 10,536,805 bytes / 850 files / 17.18 s.
All 832,547 decoded profiles and 8,335,952 positions across 512
regional/metric streams matched exactly. 2,251,994 shared tie
positions were represented without duplicate rank chunks. Sample
tie-page profile-block reads: median 1, p95 4, maximum 8.
Actual production savings and fan-out need measurement; the benchmark
does not prove the full 48M-account snapshot will fit.

The API cycle now reuses remaining deadline slack after the annual
lane completes, up to 1,200 additional seconds, for geographic
discovery without increasing concurrency or shortening its pacing.
The measured December 15 cycle used only 1,888 of 2,700 seconds,
so the new scheduler would have reclaimed 807 seconds. Search and
GraphQL/REST cooldowns remain shared. The pipeline logs country counts
even if publication is blocked, and reports a blocked publication as
a failure after the checkpoint and plans have been saved.
