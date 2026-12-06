// Foliore as an app: the service worker that lets it open without a
// connection (app/views/service-worker.js, served by index.php?pwa=sw), and
// the browser's offer to install it.

import { useEffect, useState } from './lib.js';
import { noteAssets } from './version.js';

let installEvent = null;
const listeners = new Set();
const notify = () => listeners.forEach((listener) => listener());

// Chrome, Edge and Samsung Internet offer the install with this event; the
// browser's own install button stays. Safari and Firefox never send it.
window.addEventListener('beforeinstallprompt', (event) => {
  installEvent = event;
  notify();
});
window.addEventListener('appinstalled', () => {
  installEvent = null;
  notify();
});

/**
 * Registers the service worker. Browsers only allow it over HTTPS (or on this
 * computer). On the first visit the page loaded before the worker was there:
 * once it takes over, the library's lists are asked for again, through it, so
 * a copy is kept for the next time there is no connection.
 */
export function registerServiceWorker(isSignedIn = () => false) {
  if (!('serviceWorker' in navigator) || !window.isSecureContext) return;
  // A worker of a newer version says which files it keeps as it takes over: this page is then the old version's.
  navigator.serviceWorker.addEventListener('message', (event) => {
    if (event.data?.foliore === 'assets') noteAssets(event.data.stamp);
  });
  if (!navigator.serviceWorker.controller) {
    navigator.serviceWorker.addEventListener('controllerchange', () => {
      if (!isSignedIn()) return;
      setTimeout(() => {
        if (!isSignedIn()) return;
        for (const route of ['state', 'books', 'trash', 'settings']) {
          fetch(`index.php?api=${route}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } }).catch(() => {});
        }
      }, 1500);
    }, { once: true });
  }
  navigator.serviceWorker.register('index.php?pwa=sw', { scope: './' }).catch(() => {
    // Foliore works the same without it, only not offline.
  });
}

let seenInstalled = false;

/** True when this page runs as the installed app, in its own window. */
export function runsInstalled() {
  const installed = window.matchMedia('(display-mode: standalone)').matches
    || window.matchMedia('(display-mode: window-controls-overlay)').matches
    || navigator.standalone === true;
  if (installed) seenInstalled = true;
  // The reader's full screen (views/reader-fullscreen.js) reads as display-mode fullscreen while it lasts.
  return installed || (seenInstalled && Boolean(document.fullscreenElement));
}

/** iPhone and iPad install from the Share menu: Safari has no install event. */
export function isApple() {
  const iPadOs = navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1;
  return /iPhone|iPad|iPod/.test(navigator.userAgent) || iPadOs;
}

/**
 * How Foliore can be installed here: installed (it runs as the app), canPrompt
 * (the browser offers it, and install() asks) and secure (installing needs
 * HTTPS).
 */
export function useInstall() {
  const [, setVersion] = useState(0);
  useEffect(() => {
    const update = () => setVersion((value) => value + 1);
    listeners.add(update);
    const display = window.matchMedia('(display-mode: standalone)');
    display.addEventListener('change', update);
    return () => {
      listeners.delete(update);
      display.removeEventListener('change', update);
    };
  }, []);
  return {
    installed: runsInstalled(),
    canPrompt: installEvent !== null,
    secure: window.isSecureContext,
    apple: isApple(),
    async install() {
      const event = installEvent;
      if (!event) return false;
      installEvent = null;
      notify();
      await event.prompt();
      const choice = await event.userChoice.catch(() => null);
      return Boolean(choice && choice.outcome === 'accepted');
    },
  };
}
