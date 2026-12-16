/*
 * Progressive-enhancement service worker registration (UI-006).
 * External file only (no inline scripts, CSP-safe per SEC-C-03).
 */
'use strict';

if (typeof window !== 'undefined' && 'serviceWorker' in navigator) {
  window.addEventListener('load', function () {
    navigator.serviceWorker.register('/assets/sw.js').catch(function () {
      // Silent graceful degradation when service worker registration is blocked or unsupported.
    });
  });
}
