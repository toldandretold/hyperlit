/**
 * Component Registration - Register all UI components with ButtonRegistry
 *
 * This file is the single source of truth for component lifecycle management.
 * All buttons/components that need initialization should be registered here.
 *
 * Import this file early in the application lifecycle to ensure components
 * are registered before any initialization attempts.
 */

import { buttonRegistry } from './buttonRegistry';

// Import initialization and cleanup functions
import {
  initializeSettingsManager,
  destroySettingsManager
} from '../settingsButton/settingsButton';

import {
  initializeSearchToolbar,
  destroySearchToolbar,
  checkHighlightParam
} from '../../search/inTextSearch/searchToolbar';

import {
  initAudioPlayer,
  destroyAudioPlayer
} from '../audioPlayer/index';

import {
  initializeUserContainer,
  destroyUserContainer
} from '../userButton/userButton';

import {
  initializeOpenBookContainer,
  destroyOpenBookContainer
} from '../openbookButton/openbookButton';

import {
  initializeTocManager,
  destroyTocManager
} from '../tocToggleButton/tocToggleButton';

import {
  initializeNewBookContainer,
  destroyNewBookContainer
} from '../newBookButton/newBookButton';

import {
  initializeFileDropTarget,
  destroyFileDropTarget
} from '../fileDropTarget/fileDropTarget';

import {
  initializeImageExpand,
  destroyImageExpand
} from '../imageExpand/imageExpand';

import TogglePerimeterButtons from '../togglePerimeterButtons/togglePerimeterButtons';

import { initMegaRail, destroyMegaRail } from '../../megaReader/rail';

import {
  initializeEditButtonListeners,
  destroyEditButtonListeners
} from '../editButton/index';

import {
  initializeSourceButtonListener,
  destroySourceButtonListener
} from '../cloudRef/cloudRefButton';

import {
  initializeArchivePanelListener,
  destroyArchivePanelListener
} from '../archivePanel/archiveRefButton';

import {
  initializeLogoNav,
  destroyLogoNav
} from '../logoNav/logoNav';

import {
  initContentHopper,
  destroyContentHopper
} from '../contentHopper/contentHopper';

import {
  initPageNav,
  destroyPageNav
} from '../pageNav/pageNav';

import {
  initializeHomepageSearch,
  destroyHomepageSearch
} from '../../search/postgreSQLsearch/homepageSearch';

import {
  initializeJournalSearch,
  destroyJournalSearch
} from '../journal/journalSearch';

import {
  initializeUserSearch,
  destroyUserSearch
} from '../userProfile/userSearch';

import {
  initUserPageEditor,
  destroyUserPageEditor
} from '../userProfile/userPageEditor';

import {
  initMoneyOverlay,
  destroyMoneyOverlay
} from '../moneyOverlay/moneyOverlay';
import {
  initStatsOverlay,
  destroyStatsOverlay
} from '../statsOverlay/statsOverlay';
import {
  initDataSovereigntyOverlay,
  destroyDataSovereigntyOverlay
} from '../dataSovereignty/dataSovereigntyOverlay';
import {
  initApiTokensOverlay,
  destroyApiTokensOverlay
} from '../apiTokens/apiTokensOverlay';
import {
  initCiteGroupRouter,
  destroyCiteGroupRouter
} from '../aiArchivist/citeGroupRouter';
import {
  initNotificationsOverlay,
  destroyNotificationsOverlay
} from '../notificationsOverlay/notificationsOverlay';
import {
  initPageViewTelemetry,
  destroyPageViewTelemetry,
} from '../../scrolling/pageViewTelemetry';
import {
  initAiArchivist,
  destroyAiArchivist,
} from '../aiArchivist/archivistPanel';

import {
  initJournalHyperciteMap,
  destroyJournalHyperciteMap
} from '../journalHyperciteMap';

import {
  initializeHomepageButtons,
  destroyHomepageDisplayUnit
} from '../homepage/homepageDisplayUnit';

import {
  initializeHomepageBookActions,
  destroyHomepageListeners
} from '../homepage/homepage';

import {
  initializeUserProfilePage,
  destroyUserProfilePage
} from '../userProfile/userProfilePage';

import {
  initializeShelfTabs,
  destroyShelfTabs
} from '../shelves/shelfTabs';

import {
  initializeFootnoteCitationListeners,
  destroyFootnoteCitationListeners
} from '../../hyperlitContainer/footnotesCitations';

import { initFootnoteTapExtender } from '../../hyperlitContainer/footnoteTapExtender';

import {
  initHyperlightVisibility,
  destroyHyperlightVisibility
} from '../../hyperlitContainer/hyperlightVisibilityControl';

import {
  initSuggestedEdit,
  destroySuggestedEdit
} from '../../hyperlitContainer/suggestedEditControl';

import {
  initContainerDragger,
  destroyContainerDragger
} from '../containerDragger/containerDragger';

import {
  initSelectionAutoScroll,
  destroySelectionAutoScroll
} from '../../scrolling/selectionAutoScroll';

import {
  initPaginatedSelectionBand,
  destroyPaginatedSelectionBand
} from '../../scrolling/paginatedSelectionBand';

import {
  initLavaLampBackground,
  destroyLavaLampBackground
} from '../homepage/lavaLampBackground';

import {
  initHomepageHero,
  destroyHomepageHero
} from '../homepage/homepageHero';

import {
  initWheelScrollForwarder,
  destroyWheelScrollForwarder
} from '../../scrolling/wheelScrollForwarder';

import {
  initCodeBlockControls,
  destroyCodeBlockControls
} from '../../codeBlocks/codeBlockControls';

import {
  initLockedCardTitles,
  destroyLockedCardTitles
} from '../../e2ee/ui/lockedCardTitles';

import {
  initImportQueue,
  destroyImportQueue
} from '../importQueue/importQueue';

import {
  initCustomScrollbar,
  destroyCustomScrollbar
} from '../customScrollbar/index';

import { verbose } from "../../utilities/logger";

/**
 * Register all components
 * This function should be called once during app initialization
 */
export function registerAllComponents() {
  // ====================================================================
  // CORE NAVIGATION COMPONENTS
  // Initialize first - needed on all pages
  // ====================================================================

  buttonRegistry.register({
    name: 'logoNav',
    initFn: initializeLogoNav,
    destroyFn: destroyLogoNav,
    pages: ['reader', 'home', 'user', 'journal'],
    dependencies: [],
    required: false
  });

  // Keyboard hop layer for content (n/p/j/k/Enter — WCAG 2.1.1). Content is
  // never in the Tab order (chrome-only Tab model); this is the way in, on
  // EVERY page. Document-delegated singleton: create-once init.
  buttonRegistry.register({
    name: 'contentHopper',
    initFn: initContentHopper,
    destroyFn: destroyContentHopper,
    pages: ['reader', 'home', 'user', 'journal'],
    dependencies: [],
    required: false
  });

  // Paginated reading mode page-turn controls (buttons + keys) + the
  // engagement re-sync on every reader entry. Document-delegated singleton:
  // create-once init, per-entry syncEngagement.
  buttonRegistry.register({
    name: 'pageNav',
    initFn: initPageNav,
    destroyFn: destroyPageNav,
    pages: ['reader'],
    dependencies: [],
    required: false
  });

  buttonRegistry.register({
    name: 'userContainer',
    initFn: initializeUserContainer,
    destroyFn: destroyUserContainer,
    pages: ['reader', 'home', 'user', 'journal'],
    dependencies: [],
    required: false
  });

  buttonRegistry.register({
    name: 'openBookContainer',
    initFn: initializeOpenBookContainer,
    destroyFn: destroyOpenBookContainer,
    pages: ['reader', 'user', 'journal'], // only pages whose logo-nav menu has the Open row
    dependencies: [],
    required: false
  });

  // ====================================================================
  // PERIMETER BUTTON CONTROLS
  // Depends on nothing, controls global UI visibility
  // ====================================================================

  // Note: togglePerimeterButtons is a class instance, not a function
  // We need to handle it differently
  let perimeterButtonsInstance: any = null;

  buttonRegistry.register({
    name: 'perimeterButtons',
    initFn: () => {
      if (!perimeterButtonsInstance) {
        perimeterButtonsInstance = new TogglePerimeterButtons({
          elementIds: [
            "bottom-right-buttons",
            "bottom-left-buttons",
            "logoNavWrapper",
            "topRightContainer",
            "userButtonContainer",
            // Reading-progress % (both scroll + paginated modes) is reading
            // chrome — tap-to-hide the perimeter buttons fades it too.
            "pageNavPercent",
          ],
          tapThreshold: 15,
        });
        perimeterButtonsInstance.init();
      } else {
        // Already exists, just rebind
        perimeterButtonsInstance.rebindElements();
        perimeterButtonsInstance.updatePosition();
      }
    },
    destroyFn: () => {
      if (perimeterButtonsInstance) {
        perimeterButtonsInstance.destroy();
        perimeterButtonsInstance = null;
      }
    },
    pages: ['reader', 'home', 'user', 'journal'],
    dependencies: [],
    required: false
  });

  // ====================================================================
  // READER-SPECIFIC COMPONENTS
  // Only needed on reader pages
  // ====================================================================

  buttonRegistry.register({
    name: 'editButton',
    initFn: initializeEditButtonListeners,
    destroyFn: destroyEditButtonListeners,
    pages: ['reader'],
    dependencies: [],
    required: false
  });

  buttonRegistry.register({
    name: 'sourceButton',
    initFn: initializeSourceButtonListener,
    destroyFn: destroySourceButtonListener,
    pages: ['reader'],
    dependencies: [],
    required: false
  });

  // The top-right #archiveRef cloud on hero pages: opens the archive panel
  // (whole-corpus citation + vault/SQLite downloads). Archive home runs
  // pageType 'journal', so 'journal' covers /a/{slug} too.
  buttonRegistry.register({
    name: 'archivePanel',
    initFn: initializeArchivePanelListener,
    destroyFn: destroyArchivePanelListener,
    pages: ['user', 'journal'],
    dependencies: [],
    required: false
  });

  buttonRegistry.register({
    name: 'toc',
    initFn: initializeTocManager,
    destroyFn: destroyTocManager,
    pages: ['reader'],
    dependencies: [],
    required: false
  });

  buttonRegistry.register({
    name: 'settings',
    initFn: initializeSettingsManager,
    destroyFn: destroySettingsManager,
    pages: ['reader', 'home', 'user', 'journal'],
    dependencies: [],
    required: false
  });

  buttonRegistry.register({
    name: 'searchToolbar',
    initFn: () => {
      initializeSearchToolbar();
      // Check if navigating from homepage search with highlight param
      checkHighlightParam();
    },
    destroyFn: destroySearchToolbar,
    pages: ['reader', 'home', 'user', 'journal'],
    dependencies: [],
    required: false
  });

  // "Listen to this book" — per-node TTS player (play button + bottom bar).
  // Reader-only: playback follows the open book's nodes.
  buttonRegistry.register({
    name: 'audioPlayer',
    initFn: initAudioPlayer,
    destroyFn: destroyAudioPlayer,
    pages: ['reader'],
    dependencies: [],
    required: false
  });

  // Mega-reader connections rail: only does anything when this reader is a column of
  // /mega/{book} (isMegaEmbed) — re-inits on every reader entry so in-frame SPA nav keeps it.
  buttonRegistry.register({
    name: 'megaRail',
    initFn: initMegaRail,
    destroyFn: destroyMegaRail,
    pages: ['reader'],
    dependencies: [],
    required: false
  });

  buttonRegistry.register({
    name: 'footnoteCitationListeners',
    initFn: initializeFootnoteCitationListeners,
    destroyFn: destroyFootnoteCitationListeners,
    pages: ['reader'],
    dependencies: [],
    required: false
  });

  // Resize/drag of hyperlit-container, toc-container and stacked containers.
  // Delegated document listeners (page-agnostic), so a session singleton is enough —
  // initContainerDragger() creates once and clears stale state on re-entry. Previously
  // loaded only via reader.blade.php's @vite, so it was missing after in-SPA book opens.
  buttonRegistry.register({
    name: 'containerDragger',
    initFn: initContainerDragger,
    destroyFn: destroyContainerDragger,
    pages: ['reader', 'home', 'user', 'journal'], // containers can open anywhere; the dragger is inert without a .resize-edge under the pointer
    dependencies: [],
    required: false
  });

  // Per-highlight visibility picker in the hyperlit container (.hl-visibility-control).
  // Document-delegated singleton — inert unless a control is in the DOM, so it survives
  // container open/close and SPA nav; init clears stale open-panel state on re-entry.
  buttonRegistry.register({
    name: 'hyperlightVisibility',
    initFn: initHyperlightVisibility,
    destroyFn: destroyHyperlightVisibility,
    pages: ['reader', 'home', 'user', 'journal'], // the hyperlit container can open anywhere
    dependencies: [],
    required: false
  });

  // Suggested edits on hyperlights: the ✎ button, per-node suggestion editor,
  // before/after diff, and the book owner's Accept/Like/Decline row — all inside
  // the highlight's blockquote. Document-delegated singleton, inert unless a
  // suggestion element is clicked (hyperlightVisibility pattern).
  buttonRegistry.register({
    name: 'suggestedEdit',
    initFn: initSuggestedEdit,
    destroyFn: destroySuggestedEdit,
    pages: ['reader', 'home', 'user', 'journal'], // the hyperlit container can open anywhere
    dependencies: [],
    required: false
  });

  // Tames the native selection auto-scroll that races the reader upward during a drag-select
  // (caused by scroll-padding-top:192px inflating the browser's auto-scroll trigger band).
  // Document-level listeners → session singleton, re-init just clears stale state.
  buttonRegistry.register({
    name: 'selectionAutoScroll',
    initFn: initSelectionAutoScroll,
    destroyFn: destroySelectionAutoScroll,
    pages: ['reader'],
    dependencies: [],
    required: false
  });

  // Whole-book scrollbar + minimap for the chunk-windowed reader (native
  // scrollbar geometry only ever sees the ~7-chunk DOM window, so scrollbars
  // are hidden globally). Body-level fixed widget; binds to the active reader
  // loader after the first chunk lands, rebinds on every reader entry (full
  // load AND SPA nav). Read + scroll mode only — hides itself in paginated
  // and edit modes.
  buttonRegistry.register({
    name: 'customScrollbar',
    initFn: initCustomScrollbar,
    destroyFn: destroyCustomScrollbar,
    // home/user: plain-DOM mode drives the feed/hero scroll; chunk mode engages
    // once an arranger collection loads a lazy loader into the wrapper.
    pages: ['reader', 'home', 'user', 'journal'],
    dependencies: [],
    required: false
  });

  // Draws the text-selection band ourselves in paginated mode — iOS Safari doesn't
  // reliably PAINT the native selection over scrolled multicol content, though the
  // selection geometry (getClientRects) is correct. Document-level listeners →
  // session singleton, re-init just clears stale bands. Inert in scroll mode.
  buttonRegistry.register({
    name: 'paginatedSelectionBand',
    initFn: initPaginatedSelectionBand,
    destroyFn: destroyPaginatedSelectionBand,
    pages: ['reader'],
    dependencies: [],
    required: false
  });

  let footnoteTapExtenderHandle: any = null;

  buttonRegistry.register({
    name: 'footnoteTapExtender',
    initFn: () => {
      footnoteTapExtenderHandle = initFootnoteTapExtender();
    },
    destroyFn: () => {
      if (footnoteTapExtenderHandle) {
        footnoteTapExtenderHandle.destroy();
        footnoteTapExtenderHandle = null;
      }
    },
    pages: ['reader'],
    dependencies: [],
    required: false
  });

  // ====================================================================
  // HOME/USER PAGE COMPONENTS
  // Only needed on home and user pages
  // ====================================================================

  buttonRegistry.register({
    name: 'newBookButton',
    initFn: initializeNewBookContainer,
    destroyFn: destroyNewBookContainer,
    pages: ['home', 'user', 'reader', 'journal'],
    dependencies: ['userContainer'], // Needs user auth state
    required: false
  });

  // Money overlay (account/billing panel from the userButton flyout). Built
  // on demand by the menu click — registry lifecycle exists so an overlay
  // left open across an SPA transition is closed and its focus trap released
  // before the body swap orphans the DOM.
  buttonRegistry.register({
    name: 'moneyOverlay',
    initFn: initMoneyOverlay,
    destroyFn: destroyMoneyOverlay,
    pages: ['home', 'user', 'reader', 'journal'],
    dependencies: [],
    required: false
  });

  // Stats overlay (creator reading stats from the userButton flyout). Same
  // lifecycle rationale as the Money overlay above.
  buttonRegistry.register({
    name: 'statsOverlay',
    initFn: initStatsOverlay,
    destroyFn: destroyStatsOverlay,
    pages: ['home', 'user', 'reader', 'journal'],
    dependencies: [],
    required: false
  });

  // Data sovereignty overlay (userButton flyout). Same lifecycle rationale as
  // the Stats overlay above: built on demand, registered so SPA navigation
  // destroys an open overlay cleanly.
  buttonRegistry.register({
    name: 'dataSovereigntyOverlay',
    initFn: initDataSovereigntyOverlay,
    destroyFn: destroyDataSovereigntyOverlay,
    pages: ['home', 'user', 'reader', 'journal'],
    dependencies: [],
    required: false
  });

  // API tokens / AI access overlay (userButton flyout). Same lifecycle
  // rationale: built on demand, registered so SPA navigation destroys an
  // open overlay cleanly.
  buttonRegistry.register({
    name: 'apiTokensOverlay',
    initFn: initApiTokensOverlay,
    destroyFn: destroyApiTokensOverlay,
    pages: ['home', 'user', 'reader', 'journal'],
    dependencies: [],
    required: false
  });

  // Multi-source citation router (a[data-cite-group] ↗ arrows) — opens the
  // hyperlit container with one Reference section per cited passage. Historically
  // only the AI-archivist panel initialised it, but cite_passage (MCP) now
  // merges stacked citations into group arrows inside ORDINARY book nodes, so
  // the router must be alive wherever book content renders. Create-once
  // document delegate — cheap to register broadly.
  buttonRegistry.register({
    name: 'citeGroupRouter',
    initFn: initCiteGroupRouter,
    destroyFn: destroyCiteGroupRouter,
    pages: ['home', 'user', 'reader', 'journal'],
    dependencies: [],
    required: false
  });

  // Notifications overlay + unread badge (userButton flyout). Same lifecycle
  // rationale as Money/Stats; init also refreshes the pink unread dot for
  // the current page entry.
  buttonRegistry.register({
    name: 'notificationsOverlay',
    initFn: initNotificationsOverlay,
    destroyFn: destroyNotificationsOverlay,
    pages: ['home', 'user', 'reader', 'journal'],
    dependencies: [],
    required: false
  });

  // Homepage + shelf-feed view counting. Registry-managed on purpose: reading
  // telemetry covers reader pages only, and a @vite side-effect here would
  // count the first full load and never an in-SPA return. On user/journal
  // (archive) pages init is a no-op — the registry's destroy is what re-arms
  // the per-entry shelf set that recordShelfFeedView fills.
  buttonRegistry.register({
    name: 'pageViewTelemetry',
    initFn: initPageViewTelemetry,
    destroyFn: destroyPageViewTelemetry,
    pages: ['home', 'user', 'journal'],
    dependencies: [],
    required: false
  });

  buttonRegistry.register({
    name: 'fileDropTarget',
    initFn: initializeFileDropTarget,
    destroyFn: destroyFileDropTarget,
    pages: ['home', 'user', 'journal'],
    dependencies: ['newBookButton'], // Drop opens the import form via #importBook
    required: false
  });

  // ⤢ expand affordance on reader content images (opens the figureViewer).
  // One shared body-mounted button — document-delegated singleton, create-once + reset.
  buttonRegistry.register({
    name: 'imageExpand',
    initFn: initializeImageExpand,
    destroyFn: destroyImageExpand,
    pages: ['reader'],
    required: false
  });

  // Import-queue widget: corner pill + panel for multi-file/folder imports.
  // The poller is a module singleton (survives SPA navs); this init only
  // rebuilds the DOM from its state on each home/user page entry.
  buttonRegistry.register({
    name: 'importQueue',
    initFn: initImportQueue,
    destroyFn: destroyImportQueue,
    pages: ['home', 'user'],
    dependencies: [],
    required: false
  });

  buttonRegistry.register({
    name: 'homepageSearch',
    initFn: initializeHomepageSearch,
    destroyFn: destroyHomepageSearch,
    pages: ['home'],
    dependencies: [],
    required: false
  });

  // Journal pages get journal-SCOPED search (the public shelf search
  // endpoint), deliberately not the global homepageSearch.
  buttonRegistry.register({
    name: 'journalSearch',
    initFn: initializeJournalSearch,
    destroyFn: destroyJournalSearch,
    pages: ['journal'],
    dependencies: [],
    required: false
  });

  // User pages get user-SCOPED search (the /api/public/library/{username}
  // endpoint — owner sessions see their private books too), deliberately
  // not the global homepageSearch.
  buttonRegistry.register({
    name: 'userSearch',
    initFn: initializeUserSearch,
    destroyFn: destroyUserSearch,
    pages: ['user'],
    dependencies: [],
    required: false
  });

  // Hover card for the hero's hypercite-network SVG (server-rendered by
  // JournalHyperciteMap; the anchors carry data-map-node/-title/-author/-year).
  buttonRegistry.register({
    name: 'journalHyperciteMap',
    initFn: initJournalHyperciteMap,
    destroyFn: destroyJournalHyperciteMap,
    // Every page that renders the map: the journal hero, a user's public library
    // (opt-in), and the homepage (the docuverse's connected core). initFn is
    // pure document-level delegation + one singleton tooltip, so it is inert
    // where no map exists.
    pages: ['home', 'journal', 'user'],
    dependencies: [],
    required: false
  });

  // Homepage lava-lamp background + centered glass hero. Both no-op unless
  // their marker DOM exists (#lava-lamp-mount / #app-container.lava-lamp-background),
  // so they are inert everywhere but the homepage.
  buttonRegistry.register({
    name: 'lavaLampBackground',
    initFn: initLavaLampBackground,
    destroyFn: destroyLavaLampBackground,
    pages: ['home', 'journal', 'user'],
    dependencies: [],
    required: false
  });

  buttonRegistry.register({
    name: 'homepageHero',
    initFn: initHomepageHero,
    destroyFn: destroyHomepageHero,
    pages: ['home', 'journal', 'user'],
    dependencies: [],
    required: false
  });

  // The selection-free AI Archivist: on hero pages the brain button + answer
  // panel (the search boxes enter/exit archivist mode themselves; this owns
  // the guest dim state and aborts an in-flight ask on SPA nav); on 'reader'
  // it only arms the grouped-citation ↗ chooser for AI answer books. /a/
  // pages run pageType 'journal', so they're covered.
  buttonRegistry.register({
    name: 'aiArchivist',
    initFn: initAiArchivist,
    destroyFn: destroyAiArchivist,
    pages: ['home', 'journal', 'user', 'reader'],
    // After homepageDisplayUnit: its feed-tab restore stamps
    // .arranger-button.active synchronously, and a restored feed must WIN the
    // feed slot over the archivist's stored-answer restore. (Absent on
    // 'reader' pages — the registry just logs a verbose warning there.)
    dependencies: ['homepageDisplayUnit'],
    required: false
  });

  // ====================================================================
  // HOME/USER PAGE CONTENT
  // Components that manage homepage display and book actions
  // ====================================================================

  buttonRegistry.register({
    name: 'homepageDisplayUnit',
    initFn: initializeHomepageButtons,
    destroyFn: destroyHomepageDisplayUnit,
    pages: ['home', 'user', 'journal'],
    dependencies: [],
    required: false
  });

  // Code-block header buttons (copy / expand / edit-mode language picker) —
  // document-delegated, since code blocks render wherever chunk content does.
  buttonRegistry.register({
    name: 'codeBlockControls',
    initFn: initCodeBlockControls,
    destroyFn: destroyCodeBlockControls,
    pages: ['home', 'user', 'reader', 'journal'],
    dependencies: [],
    required: false
  });

  // Forwards the mouse wheel to the content wrapper when the pointer sits in a
  // dead zone (over the fixed header, or the margins beside the centered column),
  // which otherwise have no scroll target on desktop. Document-delegated singleton.
  // (Touch devices don't need it: layout.css makes the wrapper full-width under
  // `pointer: coarse`, so a finger in the margins is already over the scroller.)
  buttonRegistry.register({
    name: 'wheelScrollForwarder',
    initFn: initWheelScrollForwarder,
    destroyFn: destroyWheelScrollForwarder,
    pages: ['home', 'user', 'reader', 'journal'],
    dependencies: [],
    required: false
  });

  buttonRegistry.register({
    name: 'homepageBookActions',
    initFn: initializeHomepageBookActions,
    destroyFn: destroyHomepageListeners,
    pages: ['home', 'user', 'journal'],
    dependencies: ['homepageDisplayUnit'],
    required: false
  });

  // E2EE (docs/e2ee.md): swaps the generic "Encrypted book" card label for the
  // real title from the LOCAL plaintext library store (owner devices only).
  // Inert when no .libraryCard-encrypted exists on the page.
  buttonRegistry.register({
    name: 'lockedCardTitles',
    initFn: initLockedCardTitles,
    destroyFn: destroyLockedCardTitles,
    pages: ['home', 'user', 'journal'],
    dependencies: ['homepageDisplayUnit'],
    required: false
  });

  // ====================================================================
  // USER-ONLY COMPONENTS
  // Only needed on user profile pages
  // ====================================================================

  buttonRegistry.register({
    name: 'userProfilePage',
    initFn: initializeUserProfilePage,
    destroyFn: destroyUserProfilePage,
    pages: ['user'],
    dependencies: [],
    required: false
  });

  buttonRegistry.register({
    name: 'shelfTabs',
    initFn: initializeShelfTabs,
    destroyFn: destroyShelfTabs,
    pages: ['user'],
    dependencies: ['homepageDisplayUnit'],
    required: false
  });

  // Owner-only page customization (pencil button → edit mode: swap the
  // lockup/background images, curated css vars, editable about copy).
  // No-ops for visitors — the blade only renders #userPageEditButton for
  // the owner.
  buttonRegistry.register({
    name: 'userPageEditor',
    initFn: initUserPageEditor,
    destroyFn: destroyUserPageEditor,
    // 'journal' = the owner-minted archive page (/a/{slug} runs pageType
    // 'journal'); a no-op on /j/ pages (no data-archive-edit seed).
    pages: ['user', 'journal'],
    dependencies: [],
    required: false
  });

  verbose.init('All components registered with ButtonRegistry', '/components/utilities/registerComponents.ts');
}
