/* Installable app: register the service worker and offer an "Install as an app" button where the browser allows it. */
(function () {
  'use strict';
  if ('serviceWorker' in navigator && window.isSecureContext) {
    window.addEventListener('load', function () {
      navigator.serviceWorker.register('sw.js').catch(function () { /* the site still works without it */ });
    });
  }

  var btn = document.getElementById('installBtn');
  var hint = document.getElementById('installHint');
  var standalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
  if (standalone) return;

  var deferred = null;
  window.addEventListener('beforeinstallprompt', function (e) {
    e.preventDefault();
    deferred = e;
    if (btn) btn.hidden = false;
    if (hint) hint.hidden = true;
  });
  window.addEventListener('appinstalled', function () {
    if (btn) btn.hidden = true;
    deferred = null;
  });
  if (btn) {
    btn.addEventListener('click', function () {
      if (!deferred) return;
      deferred.prompt();
      deferred.userChoice.finally(function () { deferred = null; btn.hidden = true; });
    });
  }
  // iPhone and iPad have no install button; show how to add it from Safari's Share menu.
  var ios = /iphone|ipad|ipod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  if (hint && ios && window.isSecureContext) hint.hidden = false;
})();
