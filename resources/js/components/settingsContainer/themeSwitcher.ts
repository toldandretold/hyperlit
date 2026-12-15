/**
 * Theme Switcher Utility
 * Handles theme switching via body class instead of CSS imports
 */

import { savePreference } from '../../utilities/preferences';

const THEME_STORAGE_KEY = 'hyperlit_theme_preference';
const THEMES = {
  DARK: 'dark',
  LIGHT: 'light',
  SEPIA: 'sepia',
  VIBE: 'vibe'
};

// Single source of truth for current theme (sepia is the first-landing default;
// kept in sync with the pre-paint stamp in layout.blade.php + the standalone views)
let currentTheme = THEMES.SEPIA;

/**
 * Get the current active theme
 * @returns {string} Current theme name
 */
export function getCurrentTheme() {
  return currentTheme;
}

/**
 * Apply theme by setting body class
 * @param {string} themeName - Theme name ('dark', 'light', or 'sepia')
 */
function applyThemeClass(themeName: any) {
  const body = document.body;

  // Remove all theme classes
  body.classList.remove('theme-dark', 'theme-light', 'theme-sepia', 'theme-vibe');

  // Add the new theme class
  body.classList.add(`theme-${themeName}`);
}

/**
 * Switch to a specific theme
 * @param {string} theme - Theme to switch to ('dark', 'light', or 'sepia')
 */
export function switchTheme(theme: any) {
  // Validate theme
  if (!Object.values(THEMES).includes(theme)) {
    console.warn(`Unknown theme: ${theme}`);
    return;
  }

  // Update state
  currentTheme = theme;

  // Apply theme class to body
  applyThemeClass(theme);

  // Handle vibe CSS overrides
  if (theme === THEMES.VIBE) {
    import('./vibeCSS/index').then(m => m.applyVibeCSS());
  } else {
    import('./vibeCSS/index').then(m => m.removeVibeCSS());
  }

  // Save preference to localStorage and backend
  localStorage.setItem(THEME_STORAGE_KEY, theme);
  savePreference('theme', theme);

  // Dispatch custom event so other components can react
  window.dispatchEvent(new CustomEvent('themechange', { detail: { theme } }));
}

/**
 * Apply a theme chosen in ANOTHER document — another /mega column (each is its own framed
 * reader) or another tab — without saving it again (that document already did). The `storage`
 * event fires in every other same-origin document when the shared preference changes, so the
 * theme is one setting however many readers are open.
 */
let followingOtherDocuments = false;
function followThemeAcrossDocuments() {
  if (followingOtherDocuments) return;
  followingOtherDocuments = true;
  window.addEventListener('storage', (e) => {
    if (e.key !== THEME_STORAGE_KEY || !e.newValue || e.newValue === currentTheme) return;
    if (!Object.values(THEMES).includes(e.newValue)) return;
    currentTheme = e.newValue;
    applyThemeClass(e.newValue);
    if (e.newValue === THEMES.VIBE) import('./vibeCSS/index').then(m => m.applyVibeCSS());
    else import('./vibeCSS/index').then(m => m.removeVibeCSS());
    window.dispatchEvent(new CustomEvent('themechange', { detail: { theme: e.newValue } }));
  });
}

/**
 * Initialize theme from localStorage on page load
 */
export function initializeTheme() {
  followThemeAcrossDocuments();
  const savedTheme = localStorage.getItem(THEME_STORAGE_KEY);

  if (savedTheme && Object.values(THEMES).includes(savedTheme)) {
    currentTheme = savedTheme;
    applyThemeClass(savedTheme);
    if (savedTheme === THEMES.VIBE) {
      import('./vibeCSS/index').then(m => m.applyVibeCSS());
    }
  } else {
    currentTheme = THEMES.SEPIA;
    applyThemeClass(THEMES.SEPIA);
  }

  return currentTheme;
}

export { THEMES };
