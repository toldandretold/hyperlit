@extends('layout')

{{-- This page is Hyperlit's own English UI (not book content), so it declares
     its language. The layout emits no `lang` unless a page sets this — see the
     comment there. --}}
@php($htmlLang = 'en')

{{-- Homepage: lava-lamp animated background + centered glass hero.
     Design invariants (guarded by tests/Feature/HomeSeoTest.php +
     tests/e2e/specs/smoke/home-lava-homepage.spec.js):
       - NO .arranger-button has the `active` class and there are NO <main>
         elements — that is exactly what defers homepageDisplayUnit's initial
         auto-load; content loads only when a tab is pressed (the click path
         creates the .main-content). Re-adding a `class="main-content"`
         element here silently re-enables the auto-load.
       - the crawlable SEO body is the .welcome-copy section (real <h1> tagline +
         feature vocabulary) — there is no card prerender anymore.
       - #app-container carries .lava-lamp-background (homepage.css + homepageHero key off it)
       - #lava-lamp-mount enables the lavaLampBackground component (inert elsewhere) --}}

@if(isset($jsonLd))
@section('structured_data')
<script type="application/ld+json">
@json($jsonLd, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
</script>
@endsection
@endif

@section('styles')
    @vite(['resources/css/app.css', 'resources/css/pages/home.css'])
@endsection

@section('content')

<div id="app-container" class="lava-lamp-background">

  <!-- Left Column: The User Button -->
  <div id="userButtonContainer" class="loading">
    <button type="button" class="open" id="userButton" aria-label="Account">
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
    </button>
  </div>

  {{-- Right Column: The New Book Button. Sits directly after the user button
       in the DOM so Tab order = visual reading order, top-left → top-right
       (WCAG 2.4.3); position:fixed makes DOM placement visually free. --}}
  <div id="topRightContainer" class="loading">
    <button type="button" id="newBookButton" class="open"><span class="icon">+</span></button>
  </div>

  <!-- Center column: hero card (logo + search + arranger buttons), no preloaded content -->
  <div class="home-content-wrapper">
    <div class="fixed-header">
      <div id="imageContainer" class="top-content">
        <svg id="top" data-name="Layer 1" xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 432.49 110.22">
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
          <polygon points="112.41 35.83 67.35 35.83 67.35 .21 56.32 .21 56.32 85.01 67.35 85.01 67.35 45.15 112.41 45.15 112.41 85.01 123.44 85.01 123.44 .21 112.41 .21 112.41 35.83" fill="var(--logo-text-color, #f1f2f2)"/>
          <path d="M162.38,63.93c-.32.81-.55,1.39-.67,1.76-.12.36-.35.95-.67,1.76-.25.81-.44,1.41-.6,1.82-.17.4-.36,1.01-.61,1.82-.89-2.42-1.81-4.8-2.79-7.15l-14.54-37.32h-11.51l23.38,56.34-10.66,27.26h11.03l31.38-83.6h-10.91l-12.84,37.32Z" fill="var(--logo-text-color, #f1f2f2)"/>
          <path d="M236.4,28.68c-4.07-2.66-8.86-4-14.36-4-4.12,0-7.92.97-11.39,2.91-3.48,1.94-6.1,4.28-7.88,7.03v-8h-10.42v83.6h10.42v-33.32c1.94,3.07,4.56,5.49,7.88,7.27,3.31,1.78,7.03,2.67,11.15,2.67,5.33,0,10.05-1.31,14.17-3.94,4.12-2.62,7.31-6.28,9.57-10.97,2.26-4.68,3.4-10.1,3.4-16.23s-1.07-11.31-3.21-15.99c-2.14-4.68-5.25-8.36-9.33-11.02ZM235.86,67.69c-1.45,3.47-3.53,6.18-6.24,8.12-2.71,1.94-5.84,2.91-9.39,2.91s-6.69-.97-9.39-2.91c-2.71-1.94-4.83-4.64-6.36-8.12-1.54-3.47-2.3-7.47-2.3-11.99s.76-8.62,2.3-12.06c1.53-3.43,3.67-6.08,6.42-7.94,2.75-1.86,5.86-2.79,9.33-2.79s6.69.97,9.39,2.91c2.71,1.94,4.79,4.62,6.24,8.06,1.45,3.43,2.18,7.37,2.18,11.81s-.72,8.52-2.18,11.99Z" fill="var(--logo-text-color, #f1f2f2)"/>
          <path d="M297.86,28.49c-4.04-2.54-8.92-3.82-14.66-3.82-5.25,0-10,1.33-14.24,4-4.24,2.67-7.56,6.34-9.93,11.02-2.39,4.69-3.58,9.98-3.58,15.87,0,6.63,1.15,12.28,3.45,16.96,2.3,4.68,5.57,8.24,9.81,10.66,4.24,2.42,9.27,3.64,15.09,3.64,5.25,0,9.75-.91,13.51-2.73,3.76-1.82,6.65-4.22,8.66-7.21,2.02-2.99,3.23-6.3,3.64-9.93h-10.3c-.65,4.2-2.38,7.21-5.21,9.02-2.83,1.82-6.22,2.73-10.18,2.73-3.39,0-6.44-.83-9.15-2.48-2.71-1.65-4.84-4.06-6.42-7.21-1.57-3.15-2.4-6.9-2.48-11.27h44.34v-2.06c0-6.3-1.05-11.77-3.15-16.42-2.1-4.64-5.17-8.24-9.21-10.78ZM266.24,50.36c.4-5.01,2.14-9.17,5.21-12.48,3.07-3.31,6.98-4.97,11.75-4.97,5,0,8.9,1.58,11.69,4.72,2.79,3.15,4.18,7.39,4.18,12.72h-32.83Z" fill="var(--logo-text-color, #f1f2f2)"/>
          <path d="M337.52,27.89c-3.19,2.14-5.56,4.95-7.09,8.42v-9.69h-10.42v58.4h10.42v-30.89c0-4.28.68-7.85,2.06-10.72,1.37-2.87,3.37-5.01,6-6.42,2.62-1.41,5.84-2.12,9.63-2.12,1.05,0,2.14.08,3.27.24v-10.3c-.65-.08-1.54-.12-2.67-.12-4.28,0-8.02,1.07-11.2,3.21Z" fill="var(--logo-text-color, #f1f2f2)"/>
          <polygon points="357.73 .21 357.73 8.81 357.73 76.41 357.73 85.01 368.16 85.01 368.16 76.41 368.16 .21 362.95 .21 357.73 .21" fill="var(--logo-text-color, #f1f2f2)"/>
          <rect x="380.16" y="3.11" width="12.12" height="12.48" fill="var(--logo-text-color, #f1f2f2)"/>
          <polygon points="381.13 26.62 381.13 35.22 381.13 76.41 381.13 85.01 391.55 85.01 391.55 76.41 391.55 26.62 386.34 26.62 381.13 26.62" fill="var(--logo-text-color, #f1f2f2)"/>
          <path d="M428.12,76.65c-2.75,0-4.87-.68-6.36-2.06s-2.24-3.68-2.24-6.91v-32.47h12.12v-8.6h-12.12V7.35h-10.42v19.26h-10.91v8.6h10.91v33.56c0,6.06,1.55,10.44,4.66,13.15,3.11,2.71,7.09,4.06,11.93,4.06,1.21,0,2.38-.06,3.52-.18,1.13-.12,2.22-.3,3.27-.54v-8.96c-1.7.24-3.15.36-4.37.36Z" fill="var(--logo-text-color, #f1f2f2)"/>
          <rect width="28.33" height="28.33" transform="translate(28.33 28.33) rotate(180)" fill="url(#New_Gradient_Swatch_copy)"/>
          <rect y="56.67" width="28.33" height="28.33" fill="url(#New_Gradient_Swatch_copy_4)"/>
        </svg>
      </div>
      <div class="arranger-buttons-container">
        {{-- Homepage search (homepageSearch.ts keys off these ids) --}}
        @include('partials.search-box', [
          'containerId'      => 'homepage-search-container',
          'inputId'          => 'homepage-search-input',
          'resultsId'        => 'search-results-container',
          'fulltextToggleId' => 'fulltext-search-toggle',
          'semanticToggleId' => 'semantic-search-toggle',
          'placeholder'      => 'Search titles & authors...',
          'fulltextTitle'    => 'Search within book content',
          'archivist'        => true,
        ])
        {{-- NO `active` class here: that is what defers the initial content load --}}
        <button class="arranger-button" data-content="most-recent">Most Recent</button>
        <button class="arranger-button" data-content="most-connected">Most Connected</button>
        <button class="arranger-button" data-content="most-lit">Most Lit</button>
        @include('partials.archivist-brain-button')
        {{-- visible only while a feed is open; homepageHero closes back to the hero --}}
        <button type="button" id="copy-feed-close" aria-label="Close feed" title="Close feed">&times;</button>
      </div>
    </div>

    {{-- Intro copy: big headings over the lava, revealed by scrolling in the hero
         state, hidden while a feed is open. Crawlable marketing/help text. --}}
    <span id="main-start" tabindex="-1"></span>
    {{-- Content links carry tabindex="-1": Tab is chrome-only (keyboard model,
         docs/a11y-findings.md); the contentHopper (n/p) reaches these. --}}
    <section class="welcome-copy" aria-label="What is Hyperlit?">
      <h1 class="mega">Read, Write & Publish Hypertext Literature</h1>
      <h2>1. <a href="/welcome" tabindex="-1">Read</a> about hyperciting, hyperlighting and the origins of hyperlit <a href="/welcome" tabindex="-1"><span class="open-icon">↗</span></a></h2>
      <h2>2. <a class="import-auth-link import-auth-register" tabindex="-1">Register</a> or <a class="import-auth-link import-auth-login" tabindex="-1">login</a></h2>
      <h2>3. <a href="#" class="copy-import" tabindex="-1">Create a new text</a>, or <a href="#" class="copy-import" tabindex="-1">convert</a> a word.doc, epub or PDF.</h2>
      <h2>4. While reading, use the cloud-ref button <svg id="cloudRef-svg" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 503.23 309.68" width="36" height="36" preserveAspectRatio="xMidYMid meet">
          <rect width="503.23" height="309.68"></rect>
          <path class="cls-1" d="M503.23,219.35c0-35.07-20.41-66.75-51.68-81.56C449.35,61.43,386.55,0,309.68,0c-54.39,0-103.11,30.53-127.01,78.67-4.94-.84-9.92-1.25-14.93-1.25-35.1,0-66.79,20.43-81.57,51.7C38.28,131.3,0,170.94,0,219.35s40.53,90.32,90.32,90.32h322.58c49.79,0,90.32-40.52,90.32-90.32ZM25.81,219.35c0-35.57,28.94-64.52,64.52-64.52.8,0,1.57.06,2.36.12l11.02.67,3.21-9.2c9.06-25.83,33.51-43.2,60.83-43.2,6.28,0,12.55.93,18.61,2.76l11.28,3.39,4.41-10.92c17.86-44.14,60.09-72.66,107.64-72.66,64.04,0,116.13,52.1,116.13,116.13l-.54,13.46,8.94,3.14c25.85,9.06,43.21,33.51,43.21,60.83,0,35.57-28.94,64.52-64.52,64.52H90.32c-35.57,0-64.52-28.94-64.52-64.52Z"></path>
          <path class="cls-2" d="M247.54,243.04h-67.31v-51.84c0-19.08,3.97-34.15,11.92-45.19,7.94-11.04,21.56-20.79,40.85-29.25l14.55,27.54c-11.86,5.57-20.07,11.12-24.6,16.64-4.54,5.52-7.07,12.05-7.58,19.58h32.19v62.52ZM326,243.04h-67.31v-51.84c0-19.08,3.97-34.15,11.92-45.19,7.94-11.04,21.56-20.79,40.85-29.25l14.55,27.54c-11.86,5.57-20.07,11.12-24.6,16.64-4.54,5.52-7.07,12.05-7.58,19.58h32.19v62.52Z"></path>
          </svg> to export to markdown, word or epub.</h2>
      <h2>5. Write with citations, footnotes and endlessly-nested highlights.</h2>
        
        <h1 class="copy-statement">Hyperlit is an <a href="https://github.com/toldandretold/hyperlit" tabindex="-1">open-source</a> docuverse for open-access text. Use it to grow and till the digital knowledge commons.</h1>

        {{-- What we are importing and systematically hyperciting, in up to three
             groups: the journals we host (/j/{slug}, certified registry rows —
             CertifiedJournalsQuery, docs/journal-harvest.md), then certified
             archives split by their homepage section (archive_sources.homepage_group:
             curated ARCHIVES and reading-list COURSES, both /a/{slug} —
             CertifiedArchivesQuery, docs/web-scrape-import.md). Every row is
             certified by an operator AND holds at least one readable text, so
             this never links to an empty page. A group is absent when empty, and
             the intro is absent when all three are (never an intro over nothing).
             copy-journal-list keeps meaning "journals": the journal tests assert
             its ABSENCE when nothing is certified, and an archive must not trip
             that. Lives INSIDE .welcome-copy deliberately: that's what gets the
             scroll-fade mask and the display:none when a feed opens. --}}
        @php($homeCourses = array_values(array_filter($certifiedArchives ?? [], fn ($a) => ($a['group'] ?? 'archive') === 'course')))
        @php($homeArchives = array_values(array_filter($certifiedArchives ?? [], fn ($a) => ($a['group'] ?? 'archive') !== 'course')))
        @if (!empty($certifiedJournals) || !empty($homeArchives) || !empty($homeCourses))
          <h2 class="copy-journals-intro">We are currently importing, and systematically hyperciting:</h2>

          @if (!empty($certifiedJournals))
            <h2 class="copy-group-heading">Diamond open access journals</h2>
            <ul class="copy-journal-list">
              @foreach ($certifiedJournals as $journal)
                <li><a href="/j/{{ $journal['slug'] }}" tabindex="-1"><span class="copy-list-name">{{ $journal['display_name'] }}</span>&nbsp;<span class="open-icon">↗</span> <span class="copy-list-count">· {{ $journal['readable'] }} article{{ $journal['readable'] === 1 ? '' : 's' }}</span></a></li>
              @endforeach
            </ul>
          @endif

          @if (!empty($homeArchives))
            <h2 class="copy-group-heading">Archives</h2>
            <ul class="copy-archive-list">
              @foreach ($homeArchives as $archive)
                <li><a href="/a/{{ $archive['slug'] }}" tabindex="-1"><span class="copy-list-name">{{ $archive['display_name'] }}</span>&nbsp;<span class="open-icon">↗</span> <span class="copy-list-count">· {{ $archive['readable'] }} document{{ $archive['readable'] === 1 ? '' : 's' }}</span></a></li>
              @endforeach
            </ul>
          @endif

          @if (!empty($homeCourses))
            <h2 class="copy-group-heading">Courses</h2>
            <ul class="copy-archive-list copy-course-list">
              @foreach ($homeCourses as $course)
                <li><a href="/a/{{ $course['slug'] }}" tabindex="-1"><span class="copy-list-name">{{ $course['display_name'] }}</span>&nbsp;<span class="open-icon">↗</span> <span class="copy-list-count">· {{ $course['readable'] }} text{{ $course['readable'] === 1 ? '' : 's' }}</span></a></li>
              @endforeach
            </ul>
          @endif
        @endif

        {{-- The docuverse itself: the CONNECTED CORE of the public library as the
             same server-rendered SVG the journal and user heroes use
             (JournalHyperciteMap, via HomeController::hyperciteMap).

             It is also the homepage's crawl path. Googlebot reaches a page by
             following links, and the three arranger tabs above are <button>s it
             cannot click — so before this the homepage was a dead end and every
             book was sitemap-only, which is how 2 of 324 URLs came to be indexed.
             This replaced a 1x1 clipped anchor that did the same job invisibly;
             real content a reader can see is the honest version of it.

             Every dot is an <a href> (tabindex="-1" — contentHopper's n/j keys
             are the keyboard route, and .welcome-copy is one of its roots).
             Hidden with the rest of the hero when a feed opens, via
             #app-container.content-active .welcome-copy { display: none }. --}}
        @if ($hyperciteMap ?? null)
          <div class="journal-hypercite-map">
            {!! $hyperciteMap !!}
            <div class="journal-map-actions">
              <button type="button" id="journal-map-expand" tabindex="-1" aria-label="Expand the hypercite network"><span class="map-action-glyph" aria-hidden="true">&#10530;</span>Expand diagram</button>
              {{-- Whole-docuverse 3D deep link (the journal page's twin points at
                   /3d/j/{slug}). target="_blank": /3d/* is standalone, non-SPA;
                   LinkNavigationHandler skips /3d/ links too. --}}
              <a href="/3d/docuverse" target="_blank" rel="noopener" tabindex="-1" aria-label="See the whole docuverse in 3D">@include('partials.icons.view-in-3d')See in 3D network &rarr;</a>
            </div>
          </div>
        @endif

        {{-- CRAWLER ONLY. There is NO visible link to /books on this page and
             there must not be one: the feeds and the map above are the reader's
             way into the texts, and a "browse all texts" link sends them to a
             flat list that is worse UX than either. It has been added visibly
             twice by mistake — don't.

             It exists at all because Googlebot reaches a page by following
             links, and the three arranger tabs are <button>s it cannot click.
             The map's dots are followable, but the map only renders once
             something is hypercited, so this is the path that is always there.

             Clipped, NOT display:none — clipped content stays in the
             accessibility tree and is treated as real content, where
             display:none links are discounted hardest.

             Guarded by HomeSeoTest (present, hidden, and never visible copy). --}}
        <a class="seo-crawl-link" href="/books">All texts on Hyperlit</a>
    </section>
    {{-- No <main> containers: homepageDisplayUnit creates a fresh .main-content
         inside .home-content-wrapper when an arranger button is pressed. --}}
  </div>

  {{-- scroll affordance for the hero state --}}
  <div class="copy-scroll-hint" aria-hidden="true">&darr;</div>

</div> <!-- End of #app-container -->

{{-- Lava-lamp background mount (must be AFTER #app-container: the dimming rule
     uses the sibling selector #app-container.content-active ~ #lava-lamp-mount) --}}
<div id="lava-lamp-mount" aria-hidden="true"></div>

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

<div id="toc-overlay"></div>
<div id="ref-overlay"></div>
<div id="user-overlay"></div>

<x-settings-panel />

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
