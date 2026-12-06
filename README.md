# CommitAtlas

An independent, open-source GitHub activity index. No follower threshold, contribution ceiling or arbitrary top-N. PHP 8.4, SQLite, Jigsaw and GitHub Pages.

**Coverage is partial and grows incrementally.** This project does not claim to enumerate every GitHub account or every event. GitHub counts and archive observations are distinct metrics. See [architecture](docs/architecture.md) and the site methodology.

## Run locally

Requires PHP 8.4+, Composer, curl, PDO SQLite, zlib and the gzip executable.

    composer install
    composer test
    composer lint
    php bin/atlas.php collect 4 240 1
    php bin/atlas.php discover 10 45
    GITHUB_TOKEN=... php bin/atlas.php refresh 600 180
    php bin/atlas.php export state/public
    composer build
    cp -a state/public build_production/data
    php -S localhost:8000 -t build_production

Use a public-only read credential for GraphQL. The Pages workflow uses its repository-scoped GITHUB_TOKEN; never use a token with private repository or organization access for published counts. The token is not written to disk or sent to archive servers.

The collect command accepts historical hours, a time budget in seconds, and recent mirror hours. It uses OpenDigger for new hours from 2026-09-06 and GH Archive for older hours, interleaving both ranges. Set ARCHIVE_SOURCE=gharchive to explicitly use the original archive instead. Independently verified manifests are checked for size, SHA-256 and record count. Previously ingested hours keep their original provenance; do not sum overlapping sources.

Discover walks public account IDs with a persistent cursor. Profiles resolves identity and country in inexpensive serial batches, independently of annual metrics. Official opaque node IDs returned by the API are cached. Refresh groups known node IDs, adapts its serial GraphQL batch size, persists rate-limit cooldowns, and fairly interleaves recent, active, old and stale accounts. Verified locations are reused for up to 90 days. The export command requires a fresh output directory and writes gzip-compressed pages and hashed profile shards (schema 7), with plain JSON manifest and coverage files. Profile shards use lossless sparse columns, and small content-version catalogs allow browser reuse across publications without retaining duplicate data files. Set ATLAS_EXPORT_PLAIN=1 for uncompressed exports; ATLAS_GZIP_LEVEL controls gzip level 3–9 (default 6). ATLAS_DATA_URL can point the static UI at a compatible separately hosted data origin.

Bulk discovery is supported via import-users FILE SOURCE, taking newline-delimited JSON with id, login and seen_at. It adds identities only, not inferred contribution counts. See [performance notes](docs/performance.md) for the BigQuery query and measurements.

## Publication and data retention

The hourly workflow pins one base checkpoint by artifact ID, runs archive collection and REST/GraphQL enrichment in parallel using separate bounded work plans, and merges only changed API records and nonoverlapping archive deltas transactionally. Only the publisher normally restores the complete database. Sealed deltas from interrupted trusted production runs are recoverable for the exact same base artifact, avoiding a repeat collection. The first run after migration can use the full-database fallback if the matching API plan does not yet exist. The combined checkpoint is compacted and uploaded before export. Only the latest two verified checkpoint/plan sets are retained; merged intermediate artifacts are removed automatically. The checkpoint artifacts have a 90-day expiry guard. No paid service, external database or separate data origin is required by this configuration. The checkpoint holds only the latest GitHub sample, partial fields, current rolling-window daily totals and resume/verification metadata. Expired daily totals and obsolete sample history are discarded. If the complete publication no longer fits Pages, the workflow retains the checkpoint and previous website without uploading an oversized duplicate export.

The GitHub Pages published site has a 1 GB limit. The workflow reserves a safety margin, saves the checkpoint if the publication budget is exceeded, and keeps the last published site instead of truncating rankings or retaining a duplicate oversized export. No external service is provisioned; fitting the entire dataset into Pages remains a finite-capacity constraint.

For a removal request, add the immutable numeric GitHub user ID to config/opt-out.json, run the publish workflow, and remove older data artifacts. Suppression prevents future rediscovery; deletion cascades to history. Do not log identifying details unnecessarily.

## Credits

Inspired by [most-active-github-users-counter](https://github.com/lauripiispanen/most-active-github-users-counter), [committers.top](https://github.com/ashkulz/committers.top) and [commit-rank](https://github.com/iradoweck/commit-rank). Independently implemented in PHP; no upstream source copied. Data sources: [GH Archive](https://www.gharchive.org/), [OpenDigger archive](https://github.com/igrigorik/gharchive.org/issues/323), and [GitHub API](https://docs.github.com/en/graphql/reference/users).

License: AGPL-3.0-or-later.

Country and territory rankings have shareable URLs directly under /<iso-code>/ (for example /br/?metric=commits). The complete country directory is /countries/. Former /country/<code>/ links redirect to the new routes, retaining query parameters. All profile lookups and global zero-valued positions share the same ordered data blocks.

Observed event totals use exactly 365 completed UTC days, excluding today until midnight. Cold daily counters are packed losslessly by date using delta-coded account IDs, variable-length integers and gzip; new events and expiry update the rolling cache without re-downloading processed hours. The current and previous checkpoint remain resumable.

Avatars are loaded lazily by visitors directly from GitHub's avatar CDN. The site does not download or store avatar images in checkpoints or published data; a failed image falls back to the account's initial. Profile lookup uses the recorded numeric account ID, while compact rankings use the recorded login.
