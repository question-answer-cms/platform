/*
 * Progressive enhancement for nested threads and composer (UI-003).
 *
 * External script only (zero inline JS, CSP-safe per SEC-C-03).
 * The server-rendered thread and POST composer work completely without this script;
 * when loaded, it adds:
 * - Keyboard-safe collapse/expand toggles on thread branches without moving focus.
 * - Reply link shortcut focusing the composer and updating parent_id.
 * - IME-safe Ctrl/Cmd+Enter submission and live character counter on the composer.
 */
'use strict';

const MAX_VISUAL_DEPTH = 3;

function computeVisualDepth(depth) {
  const numeric = Number(depth);
  if (!Number.isFinite(numeric) || numeric < 0) {
    return 0;
  }
  return Math.min(Math.floor(numeric), MAX_VISUAL_DEPTH);
}

function shouldShowContinueThread(depth, hiddenChildrenCount) {
  return Number(depth) >= MAX_VISUAL_DEPTH && Number(hiddenChildrenCount) > 0;
}

function shouldSubmitOnKeydown(event) {
  if (!event || event.isComposing || event.keyCode === 229) {
    return false;
  }
  return event.key === 'Enter' && Boolean(event.ctrlKey || event.metaKey);
}

function toggleThreadBranch(button, branchElement, liveRegion) {
  if (!button || !branchElement) {
    return false;
  }

  const currentlyExpanded = button.getAttribute('aria-expanded') === 'true';
  const nextExpanded = !currentlyExpanded;

  button.setAttribute('aria-expanded', nextExpanded ? 'true' : 'false');
  branchElement.hidden = !nextExpanded;

  const collapseLabel = button.getAttribute('data-collapse-label') || 'Hide replies';
  const hiddenLabel = button.getAttribute('data-hidden-label') || 'Replies hidden';
  button.textContent = nextExpanded ? collapseLabel : hiddenLabel;

  if (liveRegion) {
    liveRegion.textContent = nextExpanded ? collapseLabel : hiddenLabel;
  }

  return nextExpanded;
}

function initThreadAndComposer(root) {
  const scope = root || (typeof document !== 'undefined' ? document : null);
  if (!scope || typeof scope.querySelectorAll !== 'function') {
    return;
  }

  const liveRegion = scope.querySelector('.qa-thread-live');

  scope.querySelectorAll('.qa-thread-toggle').forEach(function (button) {
    button.addEventListener('click', function () {
      const targetId = button.getAttribute('aria-controls');
      if (!targetId) {
        return;
      }
      const branch = scope.getElementById ? scope.getElementById(targetId) : scope.querySelector('#' + targetId);
      toggleThreadBranch(button, branch, liveRegion);
    });
  });

  const composerForm = scope.querySelector('form[data-qa-composer="true"]');
  if (!composerForm) {
    return;
  }

  const textarea = composerForm.querySelector('#qa-composer-body');
  const parentInput = composerForm.querySelector('input[data-composer-parent="true"]');
  const targetBanner = composerForm.querySelector('[data-composer-target="true"]');
  const counter = composerForm.querySelector('[data-composer-counter="true"]');

  if (textarea && counter) {
    const maxLen = Number(textarea.getAttribute('maxlength') || 20000);
    const updateCounter = function () {
      counter.textContent = textarea.value.length + ' / ' + maxLen;
    };
    updateCounter();
    textarea.addEventListener('input', updateCounter);
  }

  if (textarea) {
    textarea.addEventListener('keydown', function (event) {
      if (shouldSubmitOnKeydown(event)) {
        event.preventDefault();
        if (typeof composerForm.requestSubmit === 'function') {
          composerForm.requestSubmit();
        } else {
          composerForm.submit();
        }
      }
    });
  }

  scope.querySelectorAll('.qa-thread-reply-link').forEach(function (link) {
    link.addEventListener('click', function (event) {
      const parentId = link.getAttribute('data-reply-parent');
      if (!parentId || !parentInput || !textarea) {
        return;
      }
      event.preventDefault();
      parentInput.value = parentId;
      if (targetBanner) {
        const author = link.getAttribute('data-reply-author') || '';
        targetBanner.textContent = author ? 'Replying to ' + author : 'Replying to selected entry';
      }
      textarea.focus();
    });
  });
}

if (typeof document !== 'undefined') {
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () {
      initThreadAndComposer(document);
    });
  } else {
    initThreadAndComposer(document);
  }
}

if (typeof module !== 'undefined' && module.exports) {
  module.exports = {
    MAX_VISUAL_DEPTH,
    computeVisualDepth,
    shouldShowContinueThread,
    shouldSubmitOnKeydown,
    toggleThreadBranch,
    initThreadAndComposer,
  };
}
