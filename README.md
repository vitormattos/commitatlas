# CommitAtlas

An independent, open-source GitHub activity index. No follower threshold, contribution ceiling or arbitrary top-N. PHP 8.4, SQLite, Jigsaw and GitHub Pages.

**Coverage is partial and grows incrementally.** This project does not claim to enumerate every GitHub account or every event. GitHub counts and archive observations are distinct metrics. See [architecture](docs/architecture.md) and the site methodology.

## Run locally

Requires PHP 8.4+, Composer, curl, PDO SQLite, zlib and the gzip executable.

    composer install
    composer test
    composer lint
    php bin/atlas.php collect 2
    php bin/atlas.php discover 2
    GITHUB_TOKEN=... php bin/atlas.php refresh 240 240
    php bin/atlas.php export state/public
    composer build
    cp -a state/public build_production/data
    php -S localhost:8000 -t build_production

Use a public-only read credential for GraphQL. The Pages workflow uses its repository-scoped GITHUB_TOKEN; never use a token with private repository or organization access for published counts. The token is not written to disk or sent to archive servers.

Collect downloads recent and historical hourly files, preserving completed checkpoints and hashes. Discover walks public user IDs with a persistent cursor. Refresh retries individual failures and saves successful daily snapshots. Export requires a fresh output directory; no arbitrary ranking limit. Set ATLAS_DB to change the state file. Set ARCHIVE_SOURCE=opendigger to use OpenDigger for dates from 2026-09-06; do not mix sources for the same hour. The default GH Archive is inexpensive but known to be incomplete.

## Publication and data retention

The GitHub Actions workflow restores the newest checkpoint artifact, runs bounded work, exports all discovered accounts and deploys Jigsaw to GitHub Pages. Runtime data is not versioned in Git. The checkpoint artifact expires after 90 days; production requires a durable backup outside Actions. GitHub Pages has a 1 GB published-site limit; oversized exports fail rather than silently truncate. Larger deployments need external object storage for JSON and persistent database storage.

For a removal request, add the immutable numeric GitHub user ID to config/opt-out.json, run the publish workflow, and remove older data artifacts. Suppression prevents future rediscovery; deletion cascades to history. Do not log identifying details unnecessarily.

## Credits

Inspired by [most-active-github-users-counter](https://github.com/lauripiispanen/most-active-github-users-counter), [committers.top](https://github.com/ashkulz/committers.top) and [commit-rank](https://github.com/iradoweck/commit-rank). Independently implemented in PHP; no upstream source copied. Data sources: [GH Archive](https://www.gharchive.org/), [OpenDigger archive](https://github.com/igrigorik/gharchive.org/issues/323), and [GitHub API](https://docs.github.com/en/graphql/reference/users).

License: AGPL-3.0-or-later.
