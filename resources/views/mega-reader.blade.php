<!DOCTYPE html>
{{-- /mega/{book?} — the wide-screen multi-column reader. Standalone, non-SPA host page:
     a library rail, then one same-origin iframe per open book (the real reader, which
     renders its own connections rail in mega mode). See MegaReaderController and
     resources/js/megaReader/main.ts. --}}
<html lang="en" class="mega-root">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $start ? $start['title'] . ' — ' : '' }}Mega reader — Hyperlit</title>
    <meta name="robots" content="noindex">
    @vite(['resources/css/pages/mega-reader.css'])
</head>
<body class="mega-host">
    @include('partials.maintainer-theme')

    <div id="mega-shell">
        <aside id="mega-library" aria-label="Library">
            <div class="mega-lib-head">
                <a href="/" class="mega-lib-home" aria-label="Hyperlit home">Hyperlit</a>
                <button type="button" id="mega-lib-toggle" class="mega-lib-toggle" aria-expanded="true" aria-controls="mega-lib-body" title="Hide library">⟨</button>
            </div>
            <div id="mega-lib-body" class="mega-lib-body">
                <label class="mega-lib-field">
                    <span>Scope</span>
                    <select id="mega-lib-shelf"><option value="hyperlit">Hyperlit — the whole archive</option></select>
                </label>
                <div class="mega-lib-search" role="search">
                    <input type="search" id="mega-lib-q" aria-label="Search the selected scope" autocomplete="off">
                    <select id="mega-lib-mode" aria-label="Search by">
                        <option value="library">Titles</option>
                        <option value="fulltext">Text</option>
                        <option value="semantic">Meaning</option>
                    </select>
                </div>
                <label class="mega-lib-field">
                    <span>Sort</span>
                    <select id="mega-lib-sort"></select>
                </label>
                <div id="mega-lib-list" class="mega-lib-list" role="list"></div>
            </div>
            <div id="mega-lib-resize"></div>
        </aside>

        <main id="mega-columns" aria-label="Open books">
            <p id="mega-empty" class="mega-empty" @if($start) hidden @endif>Choose a book from the library to start reading.</p>
        </main>
    </div>

    <script>window.__megaReader = { start: @json($start), userName: @json($userName) };</script>
    @vite(['resources/js/megaReader/main.ts'])
</body>
</html>
