// Reproduces jquery.sidr (name "sidr-left", side left, source ".nav-container")
// as wired in functions.js. Builds <div id="sidr-left" class="sidr left"> with a
// prefixed clone of the nav on first use, slides it in 260px over 200ms while the
// body is displaced, and animates .menu-toggle margin-left like onOpen/onClose.
import { ready, tween, reducedMotion } from './imax-util.js';

var WIDTH = 260;
var SPEED = 200;
var BODY_CLASSES = ['sidr-open', 'sidr-left-open'];

ready(function () {
  var toggle = document.querySelector('.menu-toggle');
  var nav = document.querySelector('.nav-container');
  if (!toggle) return;

  // functions.js: hide the button when the menu is missing or empty.
  if (!nav || !nav.children.length) {
    toggle.style.display = 'none';
    return;
  }

  var body = document.body;
  var html = document.documentElement;
  var panel = null;
  var opened = false;
  var moving = false;

  // sidr addPrefix: every class token -> sidr-class-*, every id token -> sidr-id-*,
  // style attributes dropped.
  function prefix(el) {
    var id = el.getAttribute('id');
    var cls = el.getAttribute('class');
    if (id) el.setAttribute('id', id.replace(/([A-Za-z0-9_.\-]+)/g, 'sidr-id-$1'));
    if (cls && cls !== 'sidr-inner') {
      el.setAttribute('class', cls.replace(/([A-Za-z0-9_.\-]+)/g, 'sidr-class-$1'));
    }
    el.removeAttribute('style');
  }

  function build() {
    panel = document.createElement('div');
    panel.id = 'sidr-left';
    panel.className = 'sidr left';
    var inner = document.createElement('div');
    inner.className = 'sidr-inner';
    Array.prototype.forEach.call(nav.childNodes, function (n) {
      inner.appendChild(n.cloneNode(true));
    });
    inner.querySelectorAll('*').forEach(prefix);
    panel.appendChild(inner);
    body.appendChild(panel);
  }

  function ms() { return reducedMotion() ? 0 : SPEED; }

  function toggleMargin(to) {
    var from = parseFloat(getComputedStyle(toggle).marginLeft) || 0;
    tween(ms(), function (e) {
      toggle.style.marginLeft = from + (to - from) * e + 'px';
    });
  }

  function open() {
    if (opened || moving) return;
    if (!panel) build();
    moving = true;
    toggle.setAttribute('aria-expanded', 'true');

    var st = html.scrollTop;
    html.style.overflowX = 'hidden';
    html.scrollTop = st;

    var w = getComputedStyle(body).width;
    body.classList.add('sidr-animating');
    body.style.width = w;
    body.style.position = 'absolute';
    tween(ms(), function (e) {
      body.style.left = WIDTH * e + 'px';
    }, function () {
      BODY_CLASSES.forEach(function (c) { body.classList.add(c); });
    });

    panel.style.display = 'block';
    tween(ms(), function (e) {
      panel.style.left = -WIDTH * (1 - e) + 'px';
    }, function () {
      moving = false;
      opened = true;
      body.classList.remove('sidr-animating');
    });

    toggleMargin(WIDTH);
  }

  function close() {
    if (!opened || moving) return;
    moving = true;
    toggle.setAttribute('aria-expanded', 'false');

    var st = html.scrollTop;
    html.removeAttribute('style');
    html.scrollTop = st;

    body.classList.add('sidr-animating');
    BODY_CLASSES.forEach(function (c) { body.classList.remove(c); });
    tween(ms(), function (e) {
      body.style.left = WIDTH * (1 - e) + 'px';
    });
    tween(ms(), function (e) {
      panel.style.left = -WIDTH * e + 'px';
    }, function () {
      panel.removeAttribute('style');
      body.removeAttribute('style');
      html.removeAttribute('style');
      moving = false;
      opened = false;
      body.classList.remove('sidr-animating');
    });

    toggleMargin(0);
  }

  toggle.addEventListener('click', function (e) {
    e.preventDefault();
    if (opened) close(); else open();
  });
  toggle.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' || e.key === ' ') {
      e.preventDefault();
      if (opened) close(); else open();
    }
  });

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && opened) {
      var hadFocus = panel && panel.contains(document.activeElement);
      close();
      if (hadFocus) toggle.focus();
    }
  });

  window.addEventListener('resize', function () {
    if (window.innerWidth > 1070) close();
  });
});
