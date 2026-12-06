<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="{{ $page->description }}">
    <title>{{ $page->title }}</title>
    <meta name="atlas-data-url" content="{{ $page->dataUrl }}">
    <link rel="stylesheet" href="{{ $page->baseUrl }}/assets/site.css?v={{ $page->styleVersion }}">
</head>
<body>
<header><div class="shell masthead"><a class="brand" href="{{ $page->baseUrl }}/">CommitAtlas<span> / open activity data</span></a><nav><a href="{{ $page->baseUrl }}/countries/">Countries</a><a href="{{ $page->baseUrl }}/methodology/">Methodology</a><a href="https://github.com/vitormattos/commitatlas">Source</a></nav></div></header>
<main class="shell">@yield('body')</main>
<footer class="shell">Independent open-source project. Not affiliated with GitHub or committers.top. <a href="https://github.com/vitormattos/commitatlas/issues">Corrections and removal requests</a>.</footer>
</body>
</html>
