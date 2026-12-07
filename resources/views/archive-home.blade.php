@extends('layout')

{{-- This page is Hyperlit's own English UI (not book content), so it declares
     its language. The layout emits no `lang` unless a page sets this — see the
     comment there. --}}
@php($htmlLang = 'en')

{{-- Archive home page (/a/{slug}): journal-home.blade.php adapted to an
     archive_sources row over a public shelf (see docs/web-scrape-import.md).
     Same design invariants as home.blade.php / journal-home.blade.php:
       - NO .arranger-button has the `active` class and there are NO <main>
         elements — that defers homepageDisplayUnit's initial auto-load; a feed
         loads only when a tab is pressed.
       - The three feed buttons are visitor-shelf-tabs (data-filter="shelf")
         driving the PUBLIC shelf render endpoint with sort=published|connected|lit
         — the archive's documents, no pseudo-books.
       - #app-container carries .lava-lamp-background; #lava-lamp-mount is the
         sibling AFTER it (the dim rule is `#app-container.content-active ~ #lava-lamp-mount`).
       - The crawlable SEO body is the .welcome-copy section (the maintainer's
         hand-written about copy, edited in the shelf-import console).
     Differences from the journal page: no registry-composed about (custom copy
     only) and no hypercite map (deferred — archives start with zero hypercites). --}}

@if(isset($jsonLd))
@section('structured_data')
<script type="application/ld+json">
@json($jsonLd, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
</script>
@endsection
@endif

@section('styles')
    @vite(['resources/css/app.css', 'resources/css/pages/journal.css'])
    @if(!empty($backgroundImage) && !empty($mediaBook))
    {{-- Owner-minted archive customization (same contract as user.blade's
         #user-page-settings-css): ABSOLUTE url, validator-checked filename. --}}
    <style id="user-page-settings-css">
      #app-container.archive-hero {
        --up-bg-image: url('{{ url('/' . $mediaBook . '/media/' . $backgroundImage) }}');
      }
    </style>
    @endif
@endsection

@section('content')

{{-- .archive-hero: an owner-minted archive (customizable like a user page —
     userPageHero.css's background/art/logo rules match it). bg-art-{name} =
     the owner's background-art pick. --}}
<div id="app-container" class="lava-lamp-background{{ !empty($mediaBook) ? ' archive-hero' : '' }}{{ !empty($backgroundArt) && $backgroundArt !== 'hills' ? ' bg-art-' . $backgroundArt : '' }}">

  @include('partials.logo-nav-flyout')

  {{-- Right Column: the archive button (cloud, reader parity). Opens the
       archive panel for this corpus. --}}
  @include('partials.archive-ref', ['archiveScopeType' => 'archive', 'archiveScopeId' => $archive->slug])

  <!-- Center column: hero card (logo + journal name + search + feed buttons), no preloaded content -->
  <div class="home-content-wrapper journal-content-wrapper">
    <div class="fixed-header">
      {{-- Journal logo lockup: the hyperlit colon (the two gradient squares,
           cropped from the wordmark SVG — same gradients, same geometry) +
           the journal's name where "hyperlit" would be. The colon links home. --}}
      <div id="imageContainer" class="top-content journal-logo-lockup">
        <a href="/" aria-label="Hyperlit home" class="journal-colon-link">
        @if(!empty($logoImage) && !empty($mediaBook))
        <img class="journal-colon user-page-logo" src="/{{ $mediaBook }}/media/{{ $logoImage }}" alt="">
        @else
        <svg class="journal-colon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 28.33 85" aria-hidden="true">
          <defs>
            <linearGradient id="New_Gradient_Swatch_copy" data-name="New Gradient Swatch copy" x1="14.17" y1="28.33" x2="14.17" y2="0" gradientTransform="translate(28.33 28.33) rotate(-180)" gradientUnits="userSpaceOnUse">
              <stop offset="0" stop-color="#ff8700"/>
              <stop offset="1" stop-color="#00afaf"/>
            </linearGradient>
            <linearGradient id="New_Gradient_Swatch_copy_4" data-name="New Gradient Swatch copy 4" x1="-169.77" y1="-.18" x2="-169.77" y2="82.14" gradientTransform="translate(183.94)" gradientUnits="userSpaceOnUse">
              <stop offset="0" stop-color="#ee4b96"/>
              <stop offset=".33" stop-color="#00afaf"/>
              <stop offset=".66" stop-color="#ff8700"/>
              <stop offset="1" stop-color="#ee4b96"/>
            </linearGradient>
          </defs>
          <rect width="28.33" height="28.33" transform="translate(28.33 28.33) rotate(180)" fill="url(#New_Gradient_Swatch_copy)"/>
          <rect y="56.67" width="28.33" height="28.33" fill="url(#New_Gradient_Swatch_copy_4)"/>
        </svg>
        @endif
        </a>
        <h1 id="archiveTitle" class="journal-title">{{ $archive->display_name }}</h1>
      </div>
      <div class="arranger-buttons-container">
        <!-- Shelf-scoped search — the journal-* ids are deliberate: the
             journalSearch component keys off them and this page runs the
             journal component set (pageType 'journal'). -->
        @include('partials.search-box', [
          'containerId'      => 'journal-search-container',
          'inputId'          => 'journal-search-input',
          'resultsId'        => 'journal-search-results',
          'fulltextToggleId' => 'journal-fulltext-toggle',
          'semanticToggleId' => 'journal-semantic-toggle',
          'placeholder'      => 'Search titles & authors...',
          'fulltextTitle'    => 'Search within document content',
          'shelfId'          => $shelfId,
          'archivist'        => true,
        ])
        {{-- NO `active` class here: that is what defers the initial content load.
             data-content stays EMPTY (parity with user.blade visitor shelf tabs):
             the shelf branch fetches the render endpoint and caches the bookId. --}}
        @if($shelfId)
        <button class="arranger-button" data-content="" data-filter="shelf" data-shelf-id="{{ $shelfId }}" data-sort="published">Most Recent</button>
        <button class="arranger-button" data-content="" data-filter="shelf" data-shelf-id="{{ $shelfId }}" data-sort="connected">Most Connected</button>
        <button class="arranger-button" data-content="" data-filter="shelf" data-shelf-id="{{ $shelfId }}" data-sort="lit">Most Lit</button>
        @endif
        @include('partials.archivist-brain-button')
        {{-- visible only while a feed is open; homepageHero closes back to the hero --}}
        <button type="button" id="copy-feed-close" aria-label="Close feed" title="Close feed">&times;</button>
      </div>
    </div>

    {{-- Archive about copy: the maintainer's hand-written text (edited in the
         shelf-import console), paragraph-split onto the welcome-copy scroll-
         reveal machinery. Crawlable SEO body for the archive page. --}}
    <span id="main-start" tabindex="-1"></span>
    <section class="welcome-copy journal-about" aria-label="About this archive">
      @php($aboutParas = array_values(array_filter(array_map('trim', preg_split('/\R{2,}/', (string) ($archive->about ?? ''))))))
      @if(!empty($overviewNodes))
        {{-- The shelf's nominated OVERVIEW book (ShelfOverview): the course
             intro / readme. A book in its own right — read-only here (it is
             edited at its own URL), capped, with a link to the whole text.
             Node content is sanitized on the write path, as for every book. --}}
        <div id="archive-overview-book" class="sub-book-content">
          @foreach($overviewNodes as $n)
            {{-- Drop the block's own id/data-node-id: this is a read-only
                 excerpt, and node ids ("100") collide with the feed cards'. --}}
            {!! preg_replace('/^(<\w+)((?:\s+(?!id=|data-node-id=)[\w-]+(?:="[^"]*")?)*)(?:\s+(?:id|data-node-id)="[^"]*")+/', '$1$2', $n->content) !!}
          @endforeach
        </div>
        <p class="archive-overview-more"><a href="{{ $overviewUrl }}">{{ !empty($overviewTruncated) ? 'Keep reading the overview' : 'Open the overview' }} &rarr;</a></p>
      @elseif(!empty($aboutNodes))
        {{-- Owner-minted archive: the About BOOK (shelf_about_{shelfId}) in
             the editor's DOM contract (.chunk > block[id=startLine][data-node-id]),
             same as the user page's #user-about-book — the pencil attaches the
             full editToolbar/divEditor stack inline (archivePageEditor). Node
             content is sanitized on the write path, as for every book. --}}
        <div id="archive-about-book" class="sub-book-content" data-book-id="{{ $aboutBookId }}" contenteditable="false">
          <div class="chunk" data-chunk-id="0">
            @foreach($aboutNodes as $n)
              {!! preg_replace('/^<(\w+)/', '<$1 id="' . e($n->startLine) . '" data-node-id="' . e($n->node_id) . '"', $n->content) !!}
            @endforeach
          </div>
        </div>
      @elseif(!empty($aboutParas))
        {{-- Raw output is deliberate: about copy may carry links to the scraped
             source. Sanitized via NodeHtmlSanitizer on save AND in the
             controller before render. --}}
        @if(!empty($aboutIsPlain))
        {{-- Owner-minted: the shelf description, plain text → escaped. --}}
        <h1 class="mega">{{ $aboutParas[0] }}</h1>
        @foreach(array_slice($aboutParas, 1) as $para)
          <h2 class="journal-about-meta">{{ $para }}</h2>
        @endforeach
        @else
        <h1 class="mega">{!! $aboutParas[0] !!}</h1>
        @foreach(array_slice($aboutParas, 1) as $para)
          <h2 class="journal-about-meta">{!! $para !!}</h2>
        @endforeach
        @endif
      @else
        <h1 class="mega">{{ $archive->display_name }} — a hypertext archive on Hyperlit.</h1>
      @endif
      @if($hyperciteMap ?? null)
        {{-- Connection map (owner-toggleable, default on): the shelf's public
             documents' hypercite network — journalHyperciteMap is generic over
             this wrapper/expand id, as on the user page. --}}
        <div class="journal-hypercite-map">
          {!! $hyperciteMap !!}
          <div class="journal-map-actions">
            <button type="button" id="journal-map-expand" tabindex="-1" aria-label="Expand the hypercite network"><span class="map-action-glyph" aria-hidden="true">&#10530;</span>Expand diagram</button>
          </div>
        </div>
      @endif
      @if(!empty($authorSources['locations']) || !empty($authorSources['contributors']))
        {{-- Author page credit (AuthorPageSources): the archives the texts were taken
             from, then the Hyperlit users who brought them in. Names and hosts are escaped. --}}
        @if(!empty($authorSources['locations']))
        <h2 class="journal-about-meta journal-about-sources">Texts from
          @foreach($authorSources['locations'] as $loc)<a href="{{ $loc['url'] }}" rel="noopener">{{ $loc['label'] }}</a> ({{ $loc['count'] }})@if(!$loop->last), @endif @endforeach
        </h2>
        @endif
        @if(!empty($authorSources['contributors']))
        <h2 class="journal-about-meta journal-about-sources journal-about-contributors">Contributed by
          @foreach($authorSources['contributors'] as $who)<a href="{{ $who['url'] }}">{{ $who['name'] }}</a>@if(!$loop->last), @endif @endforeach
        </h2>
        @endif
      @endif
      @if(!empty($archiveAuthors))
        {{-- The people this collection's texts are by (ArchiveAuthors): only
             authors whose own /a/{slug} page is live, so every name links. Capped;
             the rest are counted. Names are escaped. --}}
        @php($authorCap = 30)
        <h2 class="journal-about-meta journal-about-authors">Authors so far:</h2>
        <ul class="journal-about-authors-list">
          @foreach(array_slice($archiveAuthors, 0, $authorCap) as $au)
            <li><a href="/a/{{ $au['slug'] }}" tabindex="-1">{{ $au['name'] }} · {{ number_format($au['count']) }} text{{ $au['count'] === 1 ? '' : 's' }} <span class="open-icon">↗</span></a></li>
          @endforeach
          @if(count($archiveAuthors) > $authorCap)
            <li class="journal-about-authors-more">and {{ count($archiveAuthors) - $authorCap }} more</li>
          @endif
        </ul>
      @endif
      <h2 class="journal-about-counts">{{ number_format($readable) }} document{{ $readable === 1 ? '' : 's' }} readable on Hyperlit.@if(!$shelfId) Not yet public.@endif</h2>
    </section>
    {{-- No <main> containers: homepageDisplayUnit creates a fresh .main-content
         inside .home-content-wrapper when a feed button is pressed. --}}
  </div>

  {{-- scroll affordance for the hero state --}}
  <div class="copy-scroll-hint" aria-hidden="true">&darr;</div>

</div> <!-- End of #app-container -->

{{-- Lava-lamp background mount (must be AFTER #app-container: the dimming rule
     uses the sibling selector #app-container.content-active ~ #lava-lamp-mount) --}}
<div id="lava-lamp-mount" aria-hidden="true"></div>

@if(!empty($archiveEdit))
{{-- Owner-only edit toggle for an owner-minted archive (archivePageEditor):
     the user page's #editButton structure, so it gets the same pencil styling
     and perimeter handling. Title + about edit in place and save to the shelf. --}}
<script>window.userPageSettings = @json((object) ($pageSettings ?? []));</script>
<div id="bottom-right-buttons" class="loading" data-archive-edit='@json($archiveEdit)'>
  <button type="button" id="editButton" aria-label="Edit this archive" title="Edit this archive">
    <svg viewBox="0 0 24 24" width="100%" height="100%" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
      <path d="M12 20h9" />
      <path d="M16.5 3.5a2.121 2.121 0 1 1 3 3L7 19l-4 1 1-4 12.5-12.5z" />
    </svg>
  </button>
</div>
@endif

<!-- Bottom left settings button -->
<div id="bottom-left-buttons" class="loading">
  <button type="button" id="settingsButton" aria-label="Settings">
    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 50 50" width="50" height="50">
      <path d="M47.16,21.221l-5.91-0.966c-0.346-1.186-0.819-2.326-1.411-3.405l3.45-4.917c0.279-0.397,0.231-0.938-0.112-1.282 l-3.889-3.887c-0.347-0.346-0.893-0.391-1.291-0.104l-4.843,3.481c-1.089-0.602-2.239-1.08-3.432-1.427l-1.031-5.886 C28.607,2.35,28.192,2,27.706,2h-5.5c-0.49,0-0.908,0.355-0.987,0.839l-0.956,5.854c-1.2,0.345-2.352,0.818-3.437,1.412l-4.83-3.45 c-0.399-0.285-0.942-0.239-1.289,0.106L6.82,10.648c-0.343,0.343-0.391,0.883-0.112,1.28l3.399,4.863 c-0.605,1.095-1.087,2.254-1.438,3.46l-5.831,0.971c-0.482,0.08-0.836,0.498-0.836,0.986v5.5c0,0.485,0.348,0.9,0.825,0.985 l5.831,1.034c0.349,1.203,0.831,2.362,1.438,3.46l-3.441,4.813c-0.284,0.397-0.239,0.942,0.106,1.289l3.888,3.891 c0.343,0.343,0.884,0.391,1.281,0.112l4.87-3.411c1.093,0.601,2.248,1.078,3.445,1.424l0.976,5.861C21.3,47.647,21.717,48,22.206,48 h5.5c0.485,0,0.9-0.348,0.984-0.825l1.045-5.89c1.199-0.353,2.348-0.833,3.43-1.435l4.905,3.441 c0.398,0.281,0.938,0.232,1.282-0.111l3.888-3.891c0.346-0.347,0.391-0.894,0.104-1.292l-3.498-4.857 c0.593-1.08,1.064-2.222,1.407-3.408l5.918-1.039c0.479-0.084,0.827-0.5,0.827-0.985v-5.5C47.999,21.718,47.644,21.3,47.16,21.221z M25,32c-3.866,0-7-3.134-7-7c0-3.866,3.134-7,7-7s7,3.134,7,7C32,28.866,28.866,32,25,32z"></path>
    </svg>
  </button>
</div>

<!-- Floating & overlay elements (same as home so shared components find their DOM) -->

<!-- Buttons for hyper-lighting -->
<div id="hyperlight-buttons" style="display: none; position: absolute; z-index: 9999;">

  <!-- Delete Button -->
  <button id="delete-hyperlight" type="button">
    <svg id="svgDeleter" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg">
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
      <rect class="hyperlight-color" width="24" height="24" rx="4" ry="4" />
    </svg>
  </button>

  <!-- Hypercite Button -->
  <button id="copy-hypercite" type="button">
    <svg id="Layer_1" xmlns="http://www.w3.org/2000/svg" version="1.1" viewBox="0 0 36 36">
  <path class="st0" d="M17.71,24.31h-4.82v-3.71c0-1.36.28-2.44.85-3.23.57-.79,1.54-1.49,2.92-2.09l1.04,1.97c-.85.4-1.44.8-1.76,1.19-.32.39-.51.86-.54,1.4h2.3v4.47h0ZM23.32,24.31h-4.82v-3.71c0-1.36.28-2.44.85-3.23.57-.79,1.54-1.49,2.92-2.09l1.04,1.97c-.85.4-1.44.8-1.76,1.19-.32.39-.51.86-.54,1.4h2.3v4.47h0Z"/>
  <path class="st0" d="M30.34,2.51h-13.47c-2.97,0-5.39,2.42-5.39,5.39-2.97,0-5.39,2.42-5.39,5.39v13.47c0,2.97,2.42,5.39,5.39,5.39h13.47c2.97,0,5.39-2.42,5.39-5.39,2.97,0,5.39-2.42,5.39-5.39V7.9c0-2.97-2.42-5.39-5.39-5.39ZM27.65,26.76c0,1.49-1.21,2.69-2.69,2.69h-13.47c-1.49,0-2.69-1.21-2.69-2.69v-13.47c0-1.49,1.21-2.69,2.69-2.69h13.47c1.49,0,2.69,1.21,2.69,2.69v13.47ZM33.04,21.37c0,1.49-1.21,2.69-2.69,2.69v-10.78c0-2.97-2.42-5.39-5.39-5.39h-10.78c0-1.49,1.21-2.69,2.69-2.69h13.47c1.49,0,2.69,1.21,2.69,2.69v13.47Z"/>
    </svg>
  </button>

  @include('partials.brain-hyperlight-button')
</div>

<div id="toc-container" class="hidden">
  <div class="mask-top" style="position: absolute !important; top: 0 !important; left: 0 !important; right: 0 !important; height: 1em !important; pointer-events: none !important; z-index: 10 !important; opacity: 1 !important; visibility: visible !important; display: block !important; transition: none !important; animation: none !important;"></div>
  <div class="mask-bottom" style="position: absolute !important; bottom: 0 !important; left: 0 !important; right: 0 !important; height: 1em !important; pointer-events: none !important; z-index: 10 !important; opacity: 1 !important; visibility: visible !important; display: block !important; transition: none !important; animation: none !important;"></div>
</div>
<div id="highlight-container" class="hidden" contenteditable="true"></div>
<div id="hypercite-container" class="hidden"></div>

{{-- The hyperlit container: annotation panel for highlights/hypercites. On
     hero pages it serves the AI-answer book renders (and feed marks) — the
     container code REQUIRES this static element (hyperlitContainer/core.ts
     bails without it; it is never created by JS). Same structure as
     reader.blade.php's copy. --}}
<div id="hyperlit-container" class="container-panel hidden">
  <div class="scroller"></div>
  <div class="mask-top"></div>
  <div class="mask-bottom"></div>
  <div class="resize-edge resize-left" title="Resize width"></div>
</div>
<div id="source-container" class="hidden"></div>
<div id="source-overlay"></div>

{{-- Archive panel (the #archiveRef button): whole-corpus citation + vault/SQLite
     downloads. Shares #source-overlay (click-outside-close), newbook precedent. --}}
<div id="archive-container" class="hidden"></div>
<div id="ref-container" class="hidden"></div>

<div id="user-container" class="hidden">
  <div class="scroller">
    <div id="user-content">
      <h2>User Login</h2>
    </div>
  </div>
  <div class="mask-bottom"></div>
  <div class="mask-top"></div>
</div>

@include('partials.newbook-container')

{{-- The logo-nav flyout's Open row needs its container --}}
@include('partials.openbook-container')

<div id="toc-overlay"></div>
<div id="ref-overlay"></div>
<div id="user-overlay"></div>

<x-settings-panel />

@if(!empty($archiveEdit))
{{-- The inline About-book editor's toolbar — same partial as the reader/user page. --}}
@include('partials.edit-toolbar')
@endif

@include('partials.search-toolbar')

@endsection

@section('scripts')
<script src="{{ asset('js/crypto-js.min.js') }}"></script>
<script src="{{ asset('js/rangy-core.min.js') }}"></script>
<script src="{{ asset('js/rangy-classapplier.min.js') }}"></script>
<script src="{{ asset('js/rangy-highlighter.min.js') }}"></script>
@vite([
    'resources/js/pageLoad/readerEntry.ts'
])
@endsection
