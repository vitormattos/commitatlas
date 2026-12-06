@extends('_layouts.main')
@section('body')
<section class="intro">
    <p class="eyebrow">OPEN DATA · EXPLICIT COVERAGE</p>
    <h1>Every contribution counts.</h1>
    <p>Explore public developer activity without a minimum follower count or maximum contribution threshold. The index grows incrementally; missing data is not zero activity.</p>
</section>
<section id="summary" aria-label="Worldwide summary" class="stats">
    <div><span>Accounts discovered</span><strong id="accounts">—</strong></div>
    <div><span>GitHub counts available</span><strong id="known">—</strong></div>
    <div><span id="activity-label">Archive hours processed</span><strong id="hours">—</strong></div>
</section>
<p id="coverage" class="notice" role="status">Loading coverage metadata…</p>
<section class="panel">
    <h2>Find a GitHub account</h2>
    <form id="lookup"><label for="login">GitHub username</label><div class="lookup"><input id="login" type="search" maxlength="80" placeholder="octocat" required><button>Find account</button></div></form>
    <div id="profile" aria-live="polite"></div>
</section>
<section class="panel">
    <h2>Rankings</h2>
    <div class="controls">
        <label>Region<select id="region"><option value="world">Worldwide</option></select></label>
        <label>Metric<select id="metric"><option value="commits">GitHub commits</option></select></label>
    </div>
    <p id="ranking-status" role="status"></p>
    <div class="table-scroll"><table><thead><tr><th scope="col">Rank</th><th scope="col">GitHub account</th><th scope="col">Country</th><th scope="col">Count</th><th scope="col">GitHub sample</th></tr></thead><tbody id="rows"></tbody></table></div>
    <div class="paging"><button id="prev" disabled>Previous</button><label>Page <input type="number" id="page" min="1" value="1"></label><button id="go">Go</button><button id="next" disabled>Next</button></div>
</section>
<script src="{{ $page->baseUrl }}/assets/site.js?v={{ $page->scriptVersion }}" defer></script>
@endsection
