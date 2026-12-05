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
2. Maintain a rolling aggregate per account incrementally; subtract expired dates from the materialized totals without deleting historical daily rows.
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
