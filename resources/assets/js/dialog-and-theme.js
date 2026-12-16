/*
 * Accessible native <dialog> / bottom-sheet helpers and zero-reload theme switcher (UI-005).
 *
 * External script only (zero inline JS, CSP-safe per SEC-C-03).
 * - Relies on native <dialog>.showModal() for inert background, focus containment, Esc dismissal,
 *   and focus return to the invoker.
 * - Provides progressive fallbacks for closedby="any" light-dismiss and command="show-modal".
 * - Applies System / Light / Dark theme overrides immediately without reloading or varying cached HTML.
 */
'use strict';

const THEME_STORAGE_KEY = 'qa-theme';
const VALID_THEMES = Object.freeze(['system', 'light', 'dark']);

function normalizeTheme(value) {
  return VALID_THEMES.includes(value) ? value : 'system';
}

function colorSchemeForTheme(theme) {
  const normalized = normalizeTheme(theme);
  return normalized === 'system' ? 'light dark' : normalized;
}

function readStoredTheme(storage) {
  const store = storage || (typeof localStorage !== 'undefined' ? localStorage : null);
  if (!store || typeof store.getItem !== 'function') {
    return 'system';
  }
  try {
    return normalizeTheme(store.getItem(THEME_STORAGE_KEY));
  } catch (_) {
    return 'system';
  }
}

function persistTheme(theme, storage) {
  const normalized = normalizeTheme(theme);
  const store = storage || (typeof localStorage !== 'undefined' ? localStorage : null);
  if (!store) {
    return normalized;
  }
  try {
    if (normalized === 'system') {
      if (typeof store.removeItem === 'function') {
        store.removeItem(THEME_STORAGE_KEY);
      }
    } else if (typeof store.setItem === 'function') {
      store.setItem(THEME_STORAGE_KEY, normalized);
    }
  } catch (_) {
    // Graceful degradation when storage is blocked: theme still applies to the active document.
  }
  return normalized;
}

function applyTheme(theme, doc) {
  const normalized = normalizeTheme(theme);
  const targetDoc = doc || (typeof document !== 'undefined' ? document : null);
  if (!targetDoc) {
    return normalized;
  }

  if (targetDoc.documentElement && typeof targetDoc.documentElement.setAttribute === 'function') {
    targetDoc.documentElement.setAttribute('data-theme', normalized);
  }

  if (typeof targetDoc.querySelector === 'function') {
    const meta = targetDoc.querySelector('meta[name="color-scheme"]');
    if (meta) {
      meta.setAttribute('content', colorSchemeForTheme(normalized));
    }
  }

  if (typeof targetDoc.querySelectorAll === 'function') {
    targetDoc.querySelectorAll('[data-theme-choice]').forEach(function (button) {
      const isSelected = button.getAttribute('data-theme-choice') === normalized;
      button.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
    });
  }

  return normalized;
}

function isPointerOutsideDialog(event, rect) {
  if (!event || !rect) {
    return false;
  }
  return (
    event.clientX < rect.left ||
    event.clientX > rect.right ||
    event.clientY < rect.top ||
    event.clientY > rect.bottom
  );
}

function consumeDialogReturnValue(dialog) {
  if (!dialog) {
    return '';
  }
  const value = typeof dialog.returnValue === 'string' ? dialog.returnValue : '';
  dialog.returnValue = '';
  return value;
}

function initDialogsAndThemes(root, win, storage) {
  const doc = root || (typeof document !== 'undefined' ? document : null);
  const targetWin = win || (typeof window !== 'undefined' ? window : null);
  if (!doc) {
    return;
  }

  // Apply stored theme immediately without reload.
  applyTheme(readStoredTheme(storage), doc);

  if (typeof doc.querySelectorAll === 'function') {
    doc.querySelectorAll('[data-theme-choice]').forEach(function (button) {
      button.addEventListener('click', function () {
        const chosen = normalizeTheme(button.getAttribute('data-theme-choice'));
        persistTheme(chosen, storage);
        applyTheme(chosen, doc);
      });
    });
  }

  if (targetWin && typeof targetWin.addEventListener === 'function') {
    targetWin.addEventListener('storage', function (event) {
      if (event && event.key === THEME_STORAGE_KEY) {
        applyTheme(normalizeTheme(event.newValue), doc);
      }
    });
  }

  // Progressive fallback for command="show-modal" / command="close" where Invoker Commands are absent.
  const hasInvokerCommands =
    typeof HTMLButtonElement !== 'undefined' && 'commandForElement' in HTMLButtonElement.prototype;

  if (!hasInvokerCommands && typeof doc.querySelectorAll === 'function') {
    doc.querySelectorAll('button[command][commandfor]').forEach(function (button) {
      button.addEventListener('click', function () {
        const targetId = button.getAttribute('commandfor');
        const command = button.getAttribute('command');
        const dialog = targetId && doc.getElementById ? doc.getElementById(targetId) : null;
        if (!dialog) {
          return;
        }
        if (command === 'show-modal' && typeof dialog.showModal === 'function' && !dialog.open) {
          dialog.showModal();
        } else if (command === 'close' && typeof dialog.close === 'function' && dialog.open) {
          dialog.close();
        }
      });
    });
  }

  // Progressive fallback for closedby="any" light-dismiss where native closedBy is absent.
  const hasClosedBy =
    typeof HTMLDialogElement !== 'undefined' && 'closedBy' in HTMLDialogElement.prototype;

  if (!hasClosedBy && typeof doc.querySelectorAll === 'function') {
    doc.querySelectorAll('dialog[closedby="any"]').forEach(function (dialog) {
      let pressedOutside = false;
      dialog.addEventListener('pointerdown', function (event) {
        pressedOutside = isPointerOutsideDialog(event, dialog.getBoundingClientRect());
      });
      dialog.addEventListener('pointerup', function (event) {
        if (pressedOutside && isPointerOutsideDialog(event, dialog.getBoundingClientRect())) {
          dialog.close();
        }
        pressedOutside = false;
      });
    });
  }

  // Always reset returnValue on close so Esc dismissal never leaks a stale value.
  if (typeof doc.querySelectorAll === 'function') {
    doc.querySelectorAll('dialog.qa-dialog').forEach(function (dialog) {
      dialog.addEventListener('close', function () {
        consumeDialogReturnValue(dialog);
      });
    });
  }
}

if (typeof document !== 'undefined') {
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () {
      initDialogsAndThemes(document, window);
    });
  } else {
    initDialogsAndThemes(document, window);
  }
}

if (typeof module !== 'undefined' && module.exports) {
  module.exports = {
    THEME_STORAGE_KEY,
    VALID_THEMES,
    normalizeTheme,
    colorSchemeForTheme,
    readStoredTheme,
    persistTheme,
    applyTheme,
    isPointerOutsideDialog,
    consumeDialogReturnValue,
    initDialogsAndThemes,
  };
}
