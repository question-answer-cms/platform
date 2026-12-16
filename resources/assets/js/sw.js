/*
 * QuestionAnswer safe service worker (UI-006).
 *
 * Security invariant (SEC-D-04 / UI-006):
 * - Caches ONLY explicit public static assets under /assets/ and the offline fallback page.
 * - Authenticated pages, navigation HTML, API/MCP/admin/auth responses, responses carrying
 *   Set-Cookie, Vary: Cookie/Authorization, Cache-Control: private/no-store/no-cache, or
 *   non-200 / opaque responses NEVER enter Cache Storage.
 */
'use strict';

const CACHE_NAME = 'qa-static-v1';
const OFFLINE_URL = '/assets/offline.html';

const ALLOWED_STATIC_PATHS = Object.freeze([
  '/assets/app.css',
  '/assets/icon.svg',
  '/assets/manifest.webmanifest',
  '/assets/offline.html',
  '/assets/pwa-register.js',
]);

const ALLOWED_STATIC_EXTENSIONS = Object.freeze([
  '.css',
  '.js',
  '.svg',
  '.png',
  '.webp',
  '.woff2',
  '.webmanifest',
  '.html',
]);

const FORBIDDEN_PATH_PREFIXES = Object.freeze([
  '/api/',
  '/api',
  '/mcp/',
  '/mcp',
  '/admin/',
  '/admin',
  '/login',
  '/logout',
  '/register',
  '/account',
  '/settings',
  '/install',
  '/moderation',
  '/me',
]);

const FORBIDDEN_CONTENT_TYPES = Object.freeze([
  'application/json',
  'application/problem+json',
  'application/feed+json',
  'text/event-stream',
  'text/html',
]);

function isForbiddenPath(pathname) {
  const lower = String(pathname || '').toLowerCase();

  if (lower === '/assets/sw.js' || lower === '/sw.js') {
    return true;
  }

  for (let i = 0; i < FORBIDDEN_PATH_PREFIXES.length; i += 1) {
    const prefix = FORBIDDEN_PATH_PREFIXES[i];
    if (lower === prefix || lower.startsWith(prefix + '/')) {
      return true;
    }
  }

  return false;
}

function isAllowedStaticAsset(url, origin) {
  if (!url || url.origin !== origin) {
    return false;
  }

  if (url.search && url.search.length > 0) {
    return false;
  }

  const pathname = url.pathname;

  if (isForbiddenPath(pathname)) {
    return false;
  }

  if (ALLOWED_STATIC_PATHS.includes(pathname)) {
    return true;
  }

  if (!pathname.startsWith('/assets/') || pathname.includes('..')) {
    return false;
  }

  const lower = pathname.toLowerCase();
  for (let i = 0; i < ALLOWED_STATIC_EXTENSIONS.length; i += 1) {
    if (lower.endsWith(ALLOWED_STATIC_EXTENSIONS[i])) {
      return true;
    }
  }

  return false;
}

function isCacheableRequest(request, origin) {
  if (!request || request.method !== 'GET') {
    return false;
  }

  if (request.mode === 'navigate') {
    return false;
  }

  if (request.headers && typeof request.headers.has === 'function') {
    if (request.headers.has('authorization') || request.headers.has('cookie')) {
      return false;
    }
  }

  let url;
  try {
    url = new URL(request.url);
  } catch (_) {
    return false;
  }

  return isAllowedStaticAsset(url, origin);
}

function isCacheableResponse(response, pathname) {
  if (!response || response.status !== 200) {
    return false;
  }

  if (response.type && response.type !== 'basic') {
    return false;
  }

  const headers = response.headers;
  if (!headers || typeof headers.get !== 'function') {
    return false;
  }

  if (headers.get('set-cookie')) {
    return false;
  }

  const cacheControl = (headers.get('cache-control') || '').toLowerCase();
  if (
    cacheControl.includes('no-store') ||
    cacheControl.includes('private') ||
    cacheControl.includes('no-cache')
  ) {
    return false;
  }

  const vary = (headers.get('vary') || '').toLowerCase();
  if (vary.includes('cookie') || vary.includes('authorization')) {
    return false;
  }

  const contentType = (headers.get('content-type') || '').toLowerCase();
  if (pathname !== OFFLINE_URL) {
    for (let i = 0; i < FORBIDDEN_CONTENT_TYPES.length; i += 1) {
      if (contentType.includes(FORBIDDEN_CONTENT_TYPES[i])) {
        return false;
      }
    }
  }

  return true;
}

if (typeof self !== 'undefined' && typeof self.addEventListener === 'function') {
  self.addEventListener('install', function (event) {
    event.waitUntil(
      caches
        .open(CACHE_NAME)
        .then(function (cache) {
          return cache.addAll(ALLOWED_STATIC_PATHS);
        })
        .then(function () {
          return self.skipWaiting();
        })
    );
  });

  self.addEventListener('activate', function (event) {
    event.waitUntil(
      caches
        .keys()
        .then(function (keys) {
          return Promise.all(
            keys
              .filter(function (key) {
                return key !== CACHE_NAME;
              })
              .map(function (key) {
                return caches.delete(key);
              })
          );
        })
        .then(function () {
          return self.clients.claim();
        })
    );
  });

  self.addEventListener('fetch', function (event) {
    const request = event.request;

    if (request.mode === 'navigate') {
      // Never cache navigation HTML (may be authenticated or personalized).
      // Serve the pre-cached static offline page only on network failure.
      event.respondWith(
        fetch(request).catch(function () {
          return caches.match(OFFLINE_URL);
        })
      );
      return;
    }

    const origin = self.location.origin;
    if (!isCacheableRequest(request, origin)) {
      return;
    }

    const requestUrl = new URL(request.url);
    event.respondWith(
      caches.match(request).then(function (cached) {
        if (cached) {
          return cached;
        }

        return fetch(request).then(function (networkResponse) {
          if (isCacheableResponse(networkResponse, requestUrl.pathname)) {
            const copy = networkResponse.clone();
            caches.open(CACHE_NAME).then(function (cache) {
              cache.put(request, copy);
            });
          }

          return networkResponse;
        });
      })
    );
  });
}

if (typeof module !== 'undefined' && module.exports) {
  module.exports = {
    CACHE_NAME,
    OFFLINE_URL,
    ALLOWED_STATIC_PATHS,
    FORBIDDEN_PATH_PREFIXES,
    isForbiddenPath,
    isAllowedStaticAsset,
    isCacheableRequest,
    isCacheableResponse,
  };
}
