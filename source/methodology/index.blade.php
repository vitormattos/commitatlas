@extends('_layouts.main')
@section('body')
<h1>Methodology &amp; coverage</h1>
<p>CommitAtlas is an independent index of public GitHub account activity. It is not a census of GitHub, a measure of developer quality, or a GitHub endorsement.</p>
<h2>Discovery</h2>
<p>Accounts are discovered from public hourly event archives and GitHub's public user listing, ordered by immutable numeric ID. No minimum follower count, contribution ceiling or fixed top-N is applied. Organizations are not individual accounts. Bot-like logins are marked, not removed based on volume.</p>
<h2>Metrics</h2>
<p>GitHub commits and contributions use the GraphQL contributions collection for a 365-day UTC window ending at the previous midnight. The public estimate is the contribution calendar total minus restricted contributions. The visible total can include aggregate restricted counts shared by the profile owner. These are GitHub's counts, not independent measurements of every Git commit.</p>
<p>Archive event, push, PR, issue and review counts describe only observed records. OpenDigger is preferred for new hours from September 6, 2026; earlier hours and previously ingested records retain their original archive source. A push is not a commit. Archive data has known gaps and payload changes; the hours processed are not a guarantee of event completeness. Missing GraphQL counts remain pending; old successful counts remain visible with their sampling date. Unknown locations are not inferred from nationality or IP address.</p>
<h2>Ranking</h2>
<p>Each metric is ordered descending; ties use the case-insensitive login, then account ID. Every account with a known metric is published in paginated, gzip-compressed JSON, with no fixed top-N. The manifest identifies the encoding and lookup shard size. Event rankings include all discovered accounts, including zero observed events. A partial index must not be represented as an exhaustive global leaderboard.</p>
<h2>Privacy &amp; provenance</h2>
<p>We publish only public account identifiers, inferred country, counts and sample dates. No email addresses, names, repository contents, raw locations or private repository details are collected for publication. To request removal or correct a location, <a href="https://github.com/vitormattos/commitatlas/issues">contact the maintainers</a>. The suppression list prevents re-ingestion by account ID. Historical state artifacts have limited retention; maintainers must also remove older artifacts when processing a removal.</p>
<h2>Data access</h2>
<p><a href="{{ $page->baseUrl }}/data/manifest.json">Coverage and ranking manifest (JSON)</a> · <a href="{{ $page->baseUrl }}/data/coverage.json">Hourly archive provenance (JSON)</a> · <a href="https://github.com/vitormattos/commitatlas">Source and reproducibility documentation</a>.</p>
@endsection
