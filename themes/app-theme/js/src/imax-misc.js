// Small functions.js behaviours: search icon, no-image class, go-to-top button,
// skip-link focus fix, Gutenberg full-width body class, transparent-title tweak.
import { ready, tween, fadeIn, fadeOut, reducedMotion } from './imax-util.js';

ready(function () {
  // Search icon inside every search form.
  document.querySelectorAll('.search-form').forEach(function (form) {
    var ico = document.createElement('span');
    ico.className = 'searchico genericon genericon-search';
    ico.setAttribute('aria-hidden', 'true');
    form.appendChild(ico);
  });

  // Posts without a featured image.
  document.querySelectorAll('div.entry-nothumb').forEach(function (el) {
    var parent = el.parentElement;
    if (parent && parent.classList.contains('meta-img')) parent.classList.add('no-image-meta');
  });

  // Go to top.
  var top = document.createElement('a');
  top.href = '#';
  top.className = 'go-top animated';
  top.setAttribute('aria-label', 'Back to top');
  var arrow = document.createElement('span');
  arrow.className = 'genericon genericon-collapse';
  arrow.setAttribute('aria-hidden', 'true');
  top.appendChild(arrow);
  document.body.appendChild(top);

  var shown = false;
  function checkTop() {
    if (window.pageYOffset > 200) {
      if (!shown) {
        shown = true;
        fadeIn(top, 200);
      }
      top.classList.add('bounce');
    } else if (shown) {
      shown = false;
      fadeOut(top, 600);
    }
  }
  window.addEventListener('scroll', checkTop, { passive: true });
  checkTop();

  top.addEventListener('click', function (e) {
    e.preventDefault();
    var from = window.pageYOffset;
    if (reducedMotion()) {
      window.scrollTo(0, 0);
      return;
    }
    tween(1000, function (p) { window.scrollTo(0, from * (1 - p)); });
  });

  // "Skip to content" must move focus in all browsers.
  window.addEventListener('hashchange', function () {
    var id = location.hash.substring(1);
    try { id = decodeURIComponent(id); } catch (err) { /* keep raw */ }
    var el = id ? document.getElementById(id) : null;
    if (!el) return;
    if (!/^(?:a|select|input|button|textarea)$/i.test(el.tagName)) el.tabIndex = -1;
    el.focus();
  });

  // Gutenberg full-width blocks.
  if (document.querySelector('.alignfull, .alignwide')) document.body.classList.add('gb-alignfull');

  // Transparent header title bar.
  if (document.querySelector('.nx-titlebar') && document.querySelector('.nx-fullscreen')) {
    document.querySelectorAll('.iheader').forEach(function (el) { el.style.height = '180px'; });
    document.querySelectorAll('.titlebar').forEach(function (el) { el.style.paddingTop = '88px'; });
  }
});
