@extends('layout')

@if(isset($jsonLd))
@section('structured_data')
<script type="application/ld+json">
@json($jsonLd, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
</script>
@endsection
@endif

@section('styles')

    @vite(['resources/css/app.css', 'resources/css/pages/reader.css'])
    @endsection
@section('content')

{{-- FULL-LOAD DEEP-LINK flash guard. The browser strips a URL #hash from the request, so the server
     prerenders the LOWEST chunk into <main> (wrong when deep-linking deep into the book). This runs
     BEFORE <main> is parsed/painted: if the hash is a content target, hide the prerendered chunk so
     it never flashes — the client then renders the real target chunk (see internalNav fast-path).
     Regex MIRRORS resources/js/utilities/deepLinkHash.ts:isDeepLinkHash — keep in sync. (Not used on
     SPA navigations, which forward ?target= so the prerender is already the correct chunk.) --}}
<style>html.dl-pending main .chunk[data-prerendered]{display:none}</style>
<script>
  (function(){var h=(location.hash||'').replace(/^#/,'');
    if(h&&(h.indexOf('hypercite_')===0||h.indexOf('HL_')===0||/(^|_)Fn\d/.test(h)||/^\d+(\.\d+)?$/.test(h)))
      document.documentElement.classList.add('dl-pending');})();
</script>
{{-- /mega/{book} column (iframe[data-mega-frame]): a hypercite link clicked before the rail has
     mounted would be followed NATIVELY — the column silently becomes the other book, unknown to
     the host. Swallow it until resources/js/megaReader/rail.ts sets __megaRailReady (it then
     opens the link's card; the host opens columns). Mirrors isMegaEmbed() in embeddedReader.ts. --}}
<script>
  (function(){try{var f=window.frameElement;if(!f||!f.hasAttribute('data-mega-frame'))return;}catch(e){return;}
    document.addEventListener('click',function(e){if(window.__megaRailReady)return;
      var a=e.target&&e.target.closest&&e.target.closest('a[href*="#hypercite_"]');if(a)e.preventDefault();},true);})();
</script>

@if(!empty($textPageCanonicalBookPath ?? null))
{{-- Deep-section entry (/{book}/text?page=N): tidy the address bar to the
     canonical book path BEFORE any module JS runs. Inline parse-time script
     beats every deferred @vite module, so app.ts, LinkNavigationHandler's
     extractBookSlugFromPath, loadHyperText's first-segment read and the
     popstate convergence all see a plain /{slug} URL — the SPA, history stack
     and deep-link machinery run on home turf with zero JS changes. Crawlers
     attribute the content to the URL they FETCHED; this is post-delivery URL
     tidying of identical content, not cloaking. --}}
<script>history.replaceState(null, '', @json($textPageCanonicalBookPath));</script>
@endif


<div id="app-container">

  <!-- Logo Navigation Wrapper -->
  <div id="logoNavWrapper" translate="no">
    <button
      type="button"
      id="logoContainer"
      aria-label="Toggle navigation menu"
    >
      <img
        src="{{ asset('images/logoa.svg') }}"
        id="logo"
        alt="Logo"
      >
    </button>

    <!-- Hidden navigation menu (appears below logo when toggled) -->
    <div id="logoNavMenu" class="logo-nav-menu hidden">
      <!-- User Button -->
      <div id="userButtonContainer">
        <button type="button" class="open menu-row-btn" id="userButton" aria-label="Account">
          <svg
            id="userLogo"
            xmlns="http://www.w3.org/2000/svg"
            xmlns:xlink="http://www.w3.org/1999/xlink"
            version="1.1"
            width="20" height="20"
            viewBox="198 40 604 582">
            <g transform="matrix(1,0,0,-1,197.42373,1300.6102)">
              <path d="M473.1,779.8c-15.2-14.5-35.4-21.7-60.6-21.7H139.4 c-25.2,0-45.4,7.2-60.6,21.7s-19.5,56.4-17.3,68.6s4.9,23.5,8.3,33.9c3.3,10.4,7.8,20.6,13.4,30.5s12.1,18.3,19.4,25.3 c7.3,7,16.2,12.6,26.7,16.7s22.1,6.2,34.8,6.2c1.9,0,6.2-2.2,13.1-6.7s14.6-9.5,23.3-15s19.9-10.5,33.8-15 c13.9-4.5,27.8-6.7,41.7-6.7s27.9,2.2,41.7,6.7s25.1,9.5,33.8,15s16.4,10.5,23.3,15s11.2,6.7,13.1,6.7c12.7,0,24.3-2.1,34.8-6.2 c10.5-4.2,19.4-9.7,26.7-16.7c7.3-7,13.8-15.4,19.4-25.3s10.1-20.1,13.4-30.5c3.3-10.4,6.1-21.7,8.3-33.9 S488.3,794.3,473.1,779.8z M395.9,1061.1c0-33.1-11.7-61.4-35.2-84.8s-51.7-35.2-84.8-35.2s-61.4,11.7-84.8,35.2 s-35.2,51.7-35.2,84.8s11.7,61.4,35.2,84.8s51.7,35.2,84.8,35.2s61.4-11.7,84.8-35.2S395.9,1094.2,395.9,1061.1z"/>
            </g>
          </svg>
          <span class="logo-nav-label">Account</span>
        </button>
      </div>

      <!-- Home Button -->
      <a href="{{ url('/') }}" id="homeButtonNav" class="menu-row-btn" aria-label="Go to home">
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" data-supported-dps="24x24" fill="currentColor" class="mercado-match" width="24" height="24" focusable="false">
          <path d="M23 9v2h-2v7a3 3 0 01-3 3h-4v-6h-4v6H6a3 3 0 01-3-3v-7H1V9l11-7z"/>
        </svg>
        <span class="logo-nav-label">Home</span>
      </a>

      <!-- Open Book Button -->
      <button type="button" id="openBookButton" class="menu-row-btn" aria-label="Open a book">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M12 7v14"/>
          <path d="M3 18a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1h5a4 4 0 0 1 4 4 4 4 0 0 1 4-4h5a1 1 0 0 1 1 1v13a1 1 0 0 1-1 1h-6a3 3 0 0 0-3 3 3 3 0 0 0-3-3z"/>
        </svg>
        <span class="logo-nav-label">Open</span>
      </button>

      <!-- New Book Button -->
      <button type="button" id="newBookButton" class="open menu-row-btn" aria-label="New book">
        <svg class="icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M12 5v14M5 12h14"/>
        </svg>
        <span class="logo-nav-label">New</span>
      </button>
    </div>
  </div>

  {{-- Tab order = visual reading order (WCAG 2.4.3): top-left logo cluster,
       then this top-right cloudRef — it sits here in the DOM (position:fixed,
       so placement is visually free), BEFORE the content. --}}
  <div id="topRightContainer" class="loading" translate="no">
      <button type="button" id="cloudRef" aria-label="Sync status">
          <svg
            id="cloudRef-svg"
            xmlns="http://www.w3.org/2000/svg"
            viewBox="0 0 503.23 309.68"
            width="36"
            height="36"
            preserveAspectRatio="xMidYMid meet"
          >
          <rect width="503.23" height="309.68" />
          <path class="cls-1" d="M503.23,219.35c0-35.07-20.41-66.75-51.68-81.56C449.35,61.43,386.55,0,309.68,0c-54.39,0-103.11,30.53-127.01,78.67-4.94-.84-9.92-1.25-14.93-1.25-35.1,0-66.79,20.43-81.57,51.7C38.28,131.3,0,170.94,0,219.35s40.53,90.32,90.32,90.32h322.58c49.79,0,90.32-40.52,90.32-90.32ZM25.81,219.35c0-35.57,28.94-64.52,64.52-64.52.8,0,1.57.06,2.36.12l11.02.67,3.21-9.2c9.06-25.83,33.51-43.2,60.83-43.2,6.28,0,12.55.93,18.61,2.76l11.28,3.39,4.41-10.92c17.86-44.14,60.09-72.66,107.64-72.66,64.04,0,116.13,52.1,116.13,116.13l-.54,13.46,8.94,3.14c25.85,9.06,43.21,33.51,43.21,60.83,0,35.57-28.94,64.52-64.52,64.52H90.32c-35.57,0-64.52-28.94-64.52-64.52Z"/>
          <path class="cls-2" d="M247.54,243.04h-67.31v-51.84c0-19.08,3.97-34.15,11.92-45.19,7.94-11.04,21.56-20.79,40.85-29.25l14.55,27.54c-11.86,5.57-20.07,11.12-24.6,16.64-4.54,5.52-7.07,12.05-7.58,19.58h32.19v62.52ZM326,243.04h-67.31v-51.84c0-19.08,3.97-34.15,11.92-45.19,7.94-11.04,21.56-20.79,40.85-29.25l14.55,27.54c-11.86,5.57-20.07,11.12-24.6,16.64-4.54,5.52-7.07,12.05-7.58,19.58h32.19v62.52Z"/>
          </svg>
      </button>
  </div>

      <div class="spacer"></div>
      <div class="reader-content-wrapper">
  <!-- Load the content of the main-text.md file -->
  <span id="main-start" tabindex="-1"></span>
  <main id="{{ $book }}" class="main-content" data-slug="{{ $slug ?? '' }}" contenteditable="{{ $editMode ? 'true' : 'false' }}">
@if(!empty($prerenderHtml ?? null))
{{-- Server-rendered target chunk = a real chunk element. Crawlers index the article body and
     users get an instant first paint. On init the lazy loader renders this chunk through its
     NORMAL path (createChunkElement) and swaps the fully-annotated result in place over this
     placeholder — see the render-in-place branch in resources/js/lazyLoader/index.ts
     (loadChunkInternal) + the dispatch in resources/js/pageLoad/lazyLoaderRegistry.ts. --}}
<div class="chunk" data-chunk-id="{{ $prerenderChunkId }}" data-prerendered="true">{!! $prerenderHtml !!}</div>
@endif
      </main>
      <div id="keyboard-spacer"></div>
      </div>
      <div class="spacer"></div>

{{-- Crawler-facing links, deliberately OUTSIDE <main>: the SPA adopts/replaces
     main's children, and these must survive the render. Crawlers follow <a href>
     (never buttons, never scroll), so this is how a bot walks a book the way a
     human scrolls it. .visually-hidden = clip-path pattern in base/foundation.css. --}}
@if(!empty($fullTextPath ?? null))
  <a class="visually-hidden" href="{{ $fullTextPath }}">Full text of {{ $pageTitle ?? 'this book' }}</a>
@endif
@if(!empty($textPagePrev ?? null))
  <a class="visually-hidden" href="{{ $textPagePrev }}">Previous page of {{ $pageTitle ?? 'this book' }}</a>
@endif
@if(!empty($textPageNext ?? null))
  <a class="visually-hidden" href="{{ $textPageNext }}">Next page of {{ $pageTitle ?? 'this book' }}</a>
@endif

<!-- In reader.blade.php -->

<!-- Buttons for hyper-lighting -->
<div id="hyperlight-buttons" translate="no" style="display: none; position: absolute; z-index: 9999;">

  <!-- Delete Button -->
  <button id="delete-hyperlight" type="button">
    <svg
      id="svgDeleter"
      viewBox="0 0 24 24"
      xmlns="http://www.w3.org/2000/svg"
    >
      <path d="M3 6h18" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
      <path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
    </svg>
  </button>
  
  <!-- Hyperlight Button (Pink Square) -->
  <button id="copy-hyperlight" type="button">
    <svg
      id="svgHighlighter"
      viewBox="0 0 24 24"
      xmlns="http://www.w3.org/2000/svg"
    >
      <!-- The color is now a class so CSS can control it -->
      <rect class="hyperlight-color" width="24" height="24" rx="4" ry="4" />
    </svg>
  </button>


  <!-- Hypercite Button -->
  <button id="copy-hypercite" type="button">
    <svg xmlns="http://www.w3.org/2000/svg" version="1.1" viewBox="0 0 36 36">
  <path class="st0" d="M17.71,24.31h-4.82v-3.71c0-1.36.28-2.44.85-3.23.57-.79,1.54-1.49,2.92-2.09l1.04,1.97c-.85.4-1.44.8-1.76,1.19-.32.39-.51.86-.54,1.40h2.3v4.47h0ZM23.32,24.31h-4.82v-3.71c0-1.36.28-2.44.85-3.23.57-.79,1.54-1.49,2.92-2.09l1.04,1.97c-.85.4-1.44.8-1.76,1.19-.32.39-.51.86-.54,1.40h2.3v4.47h0Z"/>
  <path class="st0" d="M30.34,2.51h-13.47c-2.97,0-5.39,2.42-5.39,5.39-2.97,0-5.39,2.42-5.39,5.39v13.47c0,2.97,2.42,5.39,5.39,5.39h13.47c2.97,0,5.39-2.42,5.39-5.39,2.97,0,5.39-2.42,5.39-5.39V7.9c0-2.97-2.42-5.39-5.39-5.39ZM27.65,26.76c0,1.49-1.21,2.69-2.69,2.69h-13.47c-1.49,0-2.69-1.21-2.69-2.69v-13.47c0-1.49,1.21-2.69,2.69-2.69h13.47c1.49,0,2.69,1.21,2.69,2.69v13.47ZM33.04,21.37c0,1.49-1.21,2.69-2.69,2.69v-10.78c0-2.97-2.42-5.39-5.39-5.39h-10.78c0-1.49,1.21-2.69,2.69-2.69h13.47c1.49,0,2.69,1.21,2.69,2.69v13.47Z"/>
    </svg>
  </button>

  <!-- Brain Button -->
  <button id="brain-hyperlight" type="button">
    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
      <path class="brain-icon-path" d="M12 5a3 3 0 1 0-5.997.125 4 4 0 0 0-2.526 5.77 4 4 0 0 0 .556 6.588A4 4 0 1 0 12 18Z"/>
      <path class="brain-icon-path" d="M12 5a3 3 0 1 1 5.997.125 4 4 0 0 1 2.526 5.77 4 4 0 0 1-.556 6.588A4 4 0 1 1 12 18Z"/>
      <path class="brain-icon-path" d="M15 13a4.5 4.5 0 0 1-3-4 4.5 4.5 0 0 1-3 4"/>
      <path class="brain-icon-path" d="M17.599 6.5a3 3 0 0 0 .399-1.375"/>
      <path class="brain-icon-path" d="M6.003 5.125A3 3 0 0 0 6.401 6.5"/>
      <path class="brain-icon-path" d="M3.477 10.896a4 4 0 0 1 .585-.396"/>
      <path class="brain-icon-path" d="M19.938 10.5a4 4 0 0 1 .585.396"/>
      <path class="brain-icon-path" d="M6 18a4 4 0 0 1-1.967-.516"/>
      <path class="brain-icon-path" d="M19.967 17.484A4 4 0 0 1 18 18"/>
    </svg>
  </button>

  <!-- Translate Button (lucide languages) -->
  <button id="translate-hyperlight" type="button" aria-label="Translate selection" title="Translate">
    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
      <path class="translate-icon-path" d="m5 8 6 6"/>
      <path class="translate-icon-path" d="m4 14 6-6 2-3"/>
      <path class="translate-icon-path" d="M2 5h12"/>
      <path class="translate-icon-path" d="M7 2h1"/>
      <path class="translate-icon-path" d="m22 22-5-10-5 10"/>
      <path class="translate-icon-path" d="M14 18h6"/>
    </svg>
  </button>
</div>

<div id="word-count-display" translate="no" style="display: none;"></div>

  {{-- Paginated reading mode page-turn buttons — [hidden] until the paginator
       engages (components/pageNav/pageNav.ts toggles visibility) --}}
  <button type="button" id="pageNavPrev" class="page-nav-btn" aria-label="Previous page" hidden>&#8249;</button>
  <button type="button" id="pageNavNext" class="page-nav-btn" aria-label="Next page" hidden>&#8250;</button>
  <div id="pageNavPercent" class="page-nav-percent" aria-live="polite" hidden translate="no"></div>

  <div id="bottom-left-buttons" class="loading" translate="no"> <!-- bottom left buttons -->
      <button type="button" id="settingsButton" aria-label="Settings">
          <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 50 50" width="50" height="50">
          <path d="M47.16,21.221l-5.91-0.966c-0.346-1.186-0.819-2.326-1.411-3.405l3.45-4.917c0.279-0.397,0.231-0.938-0.112-1.282 l-3.889-3.887c-0.347-0.346-0.893-0.391-1.291-0.104l-4.843,3.481c-1.089-0.602-2.239-1.08-3.432-1.427l-1.031-5.886 C28.607,2.35,28.192,2,27.706,2h-5.5c-0.49,0-0.908,0.355-0.987,0.839l-0.956,5.854c-1.2,0.345-2.352,0.818-3.437,1.412l-4.83-3.45 c-0.399-0.285-0.942-0.239-1.289,0.106L6.82,10.648c-0.343,0.343-0.391,0.883-0.112,1.28l3.399,4.863 c-0.605,1.095-1.087,2.254-1.438,3.46l-5.831,0.971c-0.482,0.08-0.836,0.498-0.836,0.986v5.5c0,0.485,0.348,0.9,0.825,0.985 l5.831,1.034c0.349,1.203,0.831,2.362,1.438,3.46l-3.441,4.813c-0.284,0.397-0.239,0.942,0.106,1.289l3.888,3.891 c0.343,0.343,0.884,0.391,1.281,0.112l4.87-3.411c1.093,0.601,2.248,1.078,3.445,1.424l0.976,5.861C21.3,47.647,21.717,48,22.206,48 h5.5c0.485,0,0.9-0.348,0.984-0.825l1.045-5.89c1.199-0.353,2.348-0.833,3.43-1.435l4.905,3.441 c0.398,0.281,0.938,0.232,1.282-0.111l3.888-3.891c0.346-0.347,0.391-0.894,0.104-1.292l-3.498-4.857 c0.593-1.08,1.064-2.222,1.407-3.408l5.918-1.039c0.479-0.084,0.827-0.5,0.827-0.985v-5.5C47.999,21.718,47.644,21.3,47.16,21.221z M25,32c-3.866,0-7-3.134-7-7c0-3.866,3.134-7,7-7s7,3.134,7,7C32,28.866,28.866,32,25,32z"></path>
          </svg>
      </button>
  </div>

  <div id="bottom-right-buttons" class="loading" translate="no"> <!-- bottom right buttons -->
      <button type="button" id="editButton" aria-label="Toggle edit mode">
          <svg viewBox="0 0 24 24" width="100%" height="100%" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M12 20h9" />
          <path d="M16.5 3.5a2.121 2.121 0 1 1 3 3L7 19l-4 1 1-4 12.5-12.5z" />
          </svg>
          </button>
      
      <button type="button" id="toc-toggle-button" aria-label="Table of contents">
          <svg width="36" height="36" viewBox="0 0 24.75 24.75" version="1.1" xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink">
          <rect width="24.75" height="24.75" />
          <g>
          <path d="M0,3.875c0-1.104,0.896-2,2-2h20.75c1.104,0,2,0.896,2,2s-0.896,2-2,2H2 C0.896,5.875,0,4.979,0,3.875z" />
          <path d="M22.75,10.375H2c-1.104,0-2,0.896-2,2c0,1.104,0.896,2,2,2h20.75c1.104,0,2-0.896,2-2 C24.75,11.271,23.855,10.375,22.75,10.375z" />
          <path d="M22.75,18.875H2c-1.104,0-2,0.896-2,2s0.896,2,2,2h20.75c1.104,0,2-0.896,2-2 S23.855,18.875,22.75,18.875z" />
          </g>
          </svg>
      </button>
  </div>


  <!-- toggle hidden containers -->
  <div id="toc-container" class="hidden">
    <div class="scroller"></div>
    <div class="mask-top" style="position: absolute !important; top: 0 !important; left: 0 !important; right: 0 !important; height: 1em !important; pointer-events: none !important; z-index: 9999 !important; opacity: 1 !important; visibility: visible !important; display: block !important; transition: none !important; animation: none !important; transform: none !important; will-change: auto !important;"></div>
    <div class="mask-bottom" style="position: absolute !important; bottom: 0 !important; left: 0 !important; right: 0 !important; height: 20px !important; pointer-events: none !important; z-index: 10 !important; opacity: 1 !important; visibility: visible !important; display: block !important; transition: none !important; animation: none !important; transform: none !important; will-change: auto !important;"></div>
    <div class="resize-edge resize-right" title="Resize width"></div>
  </div>
  <div id="hyperlit-container" class="container-panel hidden">
    <div class="scroller"></div>
    <div class="mask-top"></div>
    <div class="mask-bottom"></div>
    <div class="resize-edge resize-left" title="Resize width"></div>
  </div>
 
  <div id="source-container" class="hidden"></div>
  <div id="source-overlay"></div>


  <div id="toc-overlay"></div>
  <div id="ref-overlay"></div>
  

  <div id="user-overlay"></div>
  <div id="user-container" class="hidden" style="visibility: hidden;"></div>

  @include('partials.newbook-container')

  @include('partials.openbook-container')

  <x-settings-panel />

</div><!-- Close app-container -->

  @include('partials.edit-toolbar')


  {{-- semantic: reader only — the feed pages' synthetic books are never embedded --}}
  @include('partials.search-toolbar', ['semantic' => true])

  <!-- Audio player pill — appears only while TTS audio is playing or
       generating (components/audioPlayer); opened via the settings menu.
       A dotted grip (drag to move the pill, double-click to reset — see
       playerDrag.ts) beside a stack of two rows: info
       (counter/speed/highlight/follow/stale) over transport. The grip is NOT
       .audio-playback-only, so the pill stays movable while generating. -->
  <div id="audio-player-bar">
    <button type="button" id="audio-drag-handle" class="audio-drag-handle"
            aria-label="Move the audio player — drag, or use the arrow keys. Double-click to reset."
            title="Drag to move · double-click to reset">
      <svg viewBox="0 0 6 22" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false">
        <circle cx="1.5" cy="3" r="1" /><circle cx="4.5" cy="3" r="1" />
        <circle cx="1.5" cy="7" r="1" /><circle cx="4.5" cy="7" r="1" />
        <circle cx="1.5" cy="11" r="1" /><circle cx="4.5" cy="11" r="1" />
        <circle cx="1.5" cy="15" r="1" /><circle cx="4.5" cy="15" r="1" />
        <circle cx="1.5" cy="19" r="1" /><circle cx="4.5" cy="19" r="1" />
      </svg>
    </button>
    <div class="audio-pill-stack">
      <div class="audio-pill-row audio-pill-info">
        <span id="audio-status-text"></span>
        <button type="button" id="audio-speed" class="audio-playback-only" aria-label="Playback speed">1×</button>
        <button type="button" id="audio-highlight" class="audio-playback-only" aria-label="Toggle read-along highlight">
          <svg viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg">
            <path d="m20.707 5.826-3.535-3.533a.999.999 0 0 0-1.408-.006L7.096 10.82a1.01 1.01 0 0 0-.273.488l-1.024 4.437L4 18h2.828l1.142-1.129 3.588-.828c.18-.042.345-.133.477-.262l8.667-8.535a1 1 0 0 0 .005-1.42zm-9.369 7.833-2.121-2.12 7.243-7.131 2.12 2.12-7.242 7.131zM4 20h16v2H4z" />
          </svg>
        </button>
        <button type="button" id="audio-resume-follow" class="audio-hidden">Resume following</button>
      </div>
      <div class="audio-pill-row audio-pill-transport">
        <button type="button" id="audio-restart" class="audio-playback-only" aria-label="Restart from top of book">
          <svg viewBox="0 0 24 24" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <line x1="5" y1="5" x2="5" y2="19" />
            <polygon points="13 5 5 12 13 19 13 5" />
            <polygon points="20 5 12 12 20 19 20 5" />
          </svg>
        </button>
        <button type="button" id="audio-prev" class="audio-playback-only" aria-label="Previous paragraph">
          <svg viewBox="0 0 24 24" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <line x1="7" y1="6" x2="7" y2="18" />
            <polygon points="18 6 9 12 18 18 18 6" />
          </svg>
        </button>
        <button type="button" id="audio-play-pause" class="audio-playback-only" aria-label="Play">
          <svg class="audio-icon-play" viewBox="0 0 24 24" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <polygon points="6 4 20 12 6 20 6 4" />
          </svg>
          <svg class="audio-icon-pause" viewBox="0 0 24 24" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <line x1="8" y1="5" x2="8" y2="19" />
            <line x1="16" y1="5" x2="16" y2="19" />
          </svg>
        </button>
        <button type="button" id="audio-next" class="audio-playback-only" aria-label="Next paragraph">
          <svg viewBox="0 0 24 24" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <polygon points="6 6 15 12 6 18 6 6" />
            <line x1="17" y1="6" x2="17" y2="18" />
          </svg>
        </button>
        <button type="button" id="audio-stop" aria-label="Stop">
          <svg viewBox="0 0 24 24" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <rect x="6" y="6" width="12" height="12" rx="1" />
          </svg>
        </button>
      </div>
    </div>
  </div>

  <!-- Citation search toolbar - deprecated, will be removed after migration -->
  <!-- Keeping temporarily for rollback capability -->
  <!--
  <div id="citation-toolbar">
    <input type="text" id="citation-search-input" placeholder="Search library for citation..." autocomplete="off" />
    <div id="citation-toolbar-results"></div>
  </div>
  -->

@endsection


@section('scripts')

<script src="{{ asset('js/crypto-js.min.js') }}"></script>
<script src="{{ asset('js/rangy-core.min.js') }}"></script>
<script src="{{ asset('js/rangy-classapplier.min.js') }}"></script>
<script src="{{ asset('js/rangy-highlighter.min.js') }}"></script>

<script>
    window.editMode = @json($editMode);
    window.autoOpenChain = @json($autoOpenChain ?? null);
    window.timeMachineTimestamp = @json($timeMachineTimestamp ?? null);
    window.realBook = @json($realBook ?? null);
  </script>

  {{-- Now load your reader‑specific JS via Vite --}}
  {{-- drag.js is no longer a standalone @vite entry: it self-instantiated on full page
       load only, so the resize dragger was missing after in-SPA book opens. It is now
       imported via components/registerComponents.js and lifecycle-managed by ButtonRegistry
       ('containerDragger', pages: ['reader']), so it (re)initialises on every reader entry. --}}
  @vite(['resources/js/components/utilities/containerCustomization.ts', 'resources/js/pageLoad/readerEntry.ts'])
@endsection
    

