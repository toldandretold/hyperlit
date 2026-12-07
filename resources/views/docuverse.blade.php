<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $focusTitle ? $focusTitle . ' — in the Docuverse' : (($focusJournal['name'] ?? null) ? $focusJournal['name'] . ' — in the Docuverse' : 'The Docuverse — Hyperlit') }}</title>
    <meta name="robots" content="noindex">
    @vite(['resources/css/pages/docuverse.css'])
</head>
<body>
    {{-- Theme before paint: the READER's storage key, so the page opens in
         whatever theme the user reads in (docuverse3d/main.ts writes the same
         key back when the picker below changes it). --}}
    <script>
        (function () {
            var t = 'sepia';
            try { t = localStorage.getItem('hyperlit_theme_preference') || 'sepia'; } catch (e) {}
            if (['dark', 'light', 'sepia'].indexOf(t) === -1) t = 'dark';
            document.body.classList.add('theme-' + t);
        })();
    </script>

    <div id="dv-stage" aria-label="3D docuverse map"></div>

    <header class="dv-header">
        @if($focusBook)
            <h1>{{ $focusTitle }}</h1>
            <span class="dv-header-sub">in the docuverse</span>
            <a href="/{{ $focusBook }}">&larr; Book</a>
            <a href="/3d/docuverse">Whole docuverse &rarr;</a>
        @elseif($focusJournal)
            <h1>{{ $focusJournal['name'] }}</h1>
            <span class="dv-header-sub">lit up in the docuverse</span>
            <a href="/j/{{ $focusJournal['slug'] }}">&larr; Journal</a>
            <a href="/3d/docuverse">Whole docuverse &rarr;</a>
        @else
            <h1>The Docuverse</h1>
            <a href="/">&larr; Hyperlit</a>
        @endif
    </header>

    {{-- Connection-layer control: which edges wire the map (refetches on change) --}}
    <fieldset class="dv-layers dv-glass" aria-label="Connection layers">
        <legend>
            <button type="button" class="dv-collapse-toggle" data-target="dv-layers-body" aria-expanded="true">Connected by</button>
        </legend>
        <div id="dv-layers-body">
            <label><input type="checkbox" data-layer value="hypercite" checked>
                <span class="swatch" style="background:linear-gradient(to right, var(--hyperlit-pink), var(--hyperlit-orange), var(--hyperlit-aqua))"></span>Hypercites</label>
            {{-- ONE citations layer: the API's verified/auto split is not a
                 user-facing distinction (verification is a rare manual act —
                 splitting them made citations look absent). The compound value
                 requests both kinds; main.ts splits on ','. --}}
            <label><input type="checkbox" data-layer value="citation_verified,citation_auto" checked>
                <span class="swatch" style="background:var(--dv-edge-citation)"></span>Citations</label>
            {{-- Layout, not data: adds faint springs between works that cite the
                 same things / are cited together, so schools form their own
                 clusters. Re-settles in place (no refetch) — scene.ts owns it. --}}
            {{-- A VIEW of the same data (main.ts heldOnly, no refetch): drops
                 citations we hold no source material for — the orange spheres. --}}
            <label class="dv-layout-opt" title="Hide citations with no source material in Hyperlit — show only texts we hold and how they link">
                <input type="checkbox" id="dv-held-only" checked>Only texts in Hyperlit</label>
            {{-- Citations shape the map either way; this only draws their lines
                 (off by default so the hypercites read clearly). scene.ts. --}}
            <label class="dv-layout-opt dv-layout-opt-follow" title="Citations always shape the map — this just draws their lines">
                <input type="checkbox" id="dv-citation-lines">Draw citation lines</label>
            <label class="dv-layout-opt dv-layout-opt-follow" title="Works that cite the same things (or are cited together) drift into clusters of their own">
                <input type="checkbox" id="dv-shared">Shared-reference pull</label>
            {{-- How hard unrelated groups push apart (layout.ts SPREAD_LEVELS); re-settles on release. --}}
            <label class="dv-layout-opt dv-layout-opt-follow dv-spread" title="How far apart unrelated groups of texts sit">
                Spread <input type="range" id="dv-spread" min="1" max="5" step="1" value="3" aria-label="Spread between unrelated groups"></label>
        </div>
    </fieldset>

    <div class="dv-legend dv-glass">
        <button type="button" class="dv-collapse-toggle" data-target="dv-legend-body" aria-expanded="true">Legend</button>
        <div id="dv-legend-body">
            @if($focusBook)
                <div><span class="dot" style="background:var(--color-text)"></span>This book</div>
            @endif
            @if($focusJournal)
                {{-- Lit journal nodes keep their kind colour, are enlarged and wear
                     an aqua glow shell; "Fade others" ghosts the rest of the map. --}}
                <div><span class="dot dv-dot-halo"></span>This journal&rsquo;s articles</div>
                <div class="dv-legend-sub dv-journal-count" id="dv-journal-count"></div>
                <label class="dv-legend-opt"><input type="checkbox" id="dv-fade" checked>Fade everything else</label>
            @endif
            <div><span class="dot" style="background:var(--dv-node-held)"></span>Canonical source <span class="dv-legend-sub">&mdash; verified on an external database</span></div>
            <div><span class="dot" style="background:var(--dv-node-book)"></span>Source <span class="dv-legend-sub">&mdash; in hyperlit, not linked to an external record</span></div>
            <div><span class="dot" style="background:var(--dv-node-canonical)"></span>Citation <span class="dv-legend-sub">&mdash; no source material yet</span></div>
            <div class="dv-years" hidden>
                <div class="dv-years-head">Years <span id="dv-year-label"></span></div>
                <input type="range" id="dv-year-min" aria-label="Earliest year shown" step="1">
                <input type="range" id="dv-year-max" aria-label="Latest year shown" step="1">
            </div>
            <div class="dv-axis-note">closer = more cited together &middot; hypercites pull hardest</div>
            <div class="dv-layout-status" id="dv-layout-status" role="status" hidden></div>
        </div>
    </div>

    {{-- Theme picker (bottom-left): dark / light / sepia, reader-shared --}}
    <div class="dv-theme" id="dv-theme">
        <div class="dv-theme-picker dv-glass" id="dv-theme-picker" hidden>
            <button type="button" data-theme="dark">Dark</button>
            <button type="button" data-theme="light">Light</button>
            <button type="button" data-theme="sepia">Sepia</button>
        </div>
        <button type="button" class="dv-theme-toggle" id="dv-theme-toggle" aria-label="Switch theme" aria-haspopup="true" aria-expanded="false">&#9681;</button>
    </div>

    {{-- View controls (centre-bottom): zoom / reset / spaceship + how-to hint --}}
    <div class="dv-controls dv-glass" aria-label="View controls">
        <button type="button" id="dv-zoom-out" aria-label="Zoom out">&minus;</button>
        <button type="button" id="dv-reset" aria-label="Reset view">&#10226;</button>
        <button type="button" id="dv-zoom-in" aria-label="Zoom in">+</button>
        <button type="button" id="dv-fly" aria-label="Spaceship mode" aria-pressed="false">
            {{-- Mini Sputnik: sphere + four swept antennae --}}
            <svg viewBox="0 0 24 24" width="17" height="17" aria-hidden="true">
                <circle cx="15.5" cy="8.5" r="4.6" fill="currentColor"/>
                <g stroke="currentColor" stroke-width="1.2" stroke-linecap="round" fill="none">
                    <path d="M12.4 11.9 L2.5 20.5"/>
                    <path d="M13.6 13 L7.5 22.5"/>
                    <path d="M11.8 9.9 L1.5 14.5"/>
                    <path d="M15.2 13.2 L13.5 23"/>
                </g>
            </svg>
        </button>
        <span class="dv-controls-hint" id="dv-controls-hint">drag to orbit &middot; scroll to zoom &middot; right-drag to pan</span>
    </div>

    {{-- Touch flight deck (fly mode on coarse pointers): thrust+boost left, joystick right --}}
    <div class="dv-fly-touch" id="dv-fly-touch" hidden>
        <div class="dv-fly-touch-left">
            <button type="button" id="dv-touch-boost" class="dv-glass">BOOST</button>
            <button type="button" id="dv-touch-thrust" class="dv-glass">THRUST</button>
        </div>
        <button type="button" id="dv-touch-exit" class="dv-glass" aria-label="Exit spaceship mode">&#10005;</button>
        <div class="dv-joystick dv-glass" id="dv-joystick" aria-label="Steering joystick">
            <div class="dv-joystick-knob"></div>
        </div>
    </div>

    {{-- Click-selected work: citation details + links (bottom-left, above the theme button) --}}
    <aside class="dv-panel dv-glass" id="dv-panel" hidden aria-label="Selected work"></aside>

    <div class="dv-tooltip" id="dv-tooltip" role="status"></div>
    {{-- Server-rendered so the blob shows before JS boots; main.ts setStatus()
         rebuilds it (same SVG as components/aiArchivist/stepManager brainLoaderSvg). --}}
    <div class="dv-status" id="dv-status"><span class="dv-status-lines"><span class="dv-status-main">Charting the docuverse&hellip;</span><span class="dv-status-detail" id="dv-status-detail"></span></span><svg class="brain-blobs" viewBox="0 0 100 100" aria-hidden="true"><defs><filter id="brainGoo"><feGaussianBlur in="SourceGraphic" stdDeviation="8" result="b"/><feColorMatrix in="b" type="matrix" values="1 0 0 0 0  0 1 0 0 0  0 0 1 0 0  0 0 0 18 -7"/></filter></defs><g filter="url(#brainGoo)" class="brain-goo-g"><circle class="bg-pink" cx="50" cy="44" r="19"/><circle class="bg-orange" cx="56" cy="53" r="19"/><circle class="bg-aqua" cx="44" cy="53" r="19"/></g></svg></div>

    <script>
        window.__docuverse = { focus: @json($focusBook), journal: @json($focusJournal['slug'] ?? null) };
    </script>
    @vite(['resources/js/docuverse3d/main.ts'])
</body>
</html>
