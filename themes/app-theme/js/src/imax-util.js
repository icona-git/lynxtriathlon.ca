// Shared helpers for the i-max behaviour ports (no dependencies).
// Reproduces the bits of jQuery the old theme leaned on: ready(), animate()
// with "swing" easing, slideDown/slideUp, fadeIn/fadeOut.

export function ready(fn) {
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', fn, { once: true });
  } else {
    fn();
  }
}

export function reducedMotion() {
  return typeof matchMedia === 'function' && matchMedia('(prefers-reduced-motion: reduce)').matches;
}

// jQuery's default "swing" easing.
function swing(p) {
  return 0.5 - Math.cos(p * Math.PI) / 2;
}

// Run step(eased 0..1) over `duration` ms. Returns { finish(), cancel() }.
// finish() jumps to the end state (like jQuery stop(true, true)).
export function tween(duration, step, done) {
  if (!(duration > 0)) {
    step(1);
    if (done) done();
    return { finish: function () {}, cancel: function () {} };
  }
  var start = null;
  var raf = 0;
  var over = false;
  function end() {
    if (over) return;
    over = true;
    cancelAnimationFrame(raf);
    if (done) done();
  }
  function frame(t) {
    if (over) return;
    if (start === null) start = t;
    var p = Math.min(1, (t - start) / duration);
    step(swing(p));
    if (p < 1) {
      raf = requestAnimationFrame(frame);
    } else {
      end();
    }
  }
  raf = requestAnimationFrame(frame);
  return {
    finish: function () {
      if (over) return;
      step(1);
      end();
    },
    cancel: function () {
      over = true;
      cancelAnimationFrame(raf);
    }
  };
}

var running = new WeakMap();

function settle(el) {
  var a = running.get(el);
  if (a) {
    running.delete(el);
    a.finish();
  }
}

function isHidden(el) {
  return getComputedStyle(el).display === 'none';
}

var SLIDE_PROPS = ['height', 'paddingTop', 'paddingBottom', 'marginTop', 'marginBottom'];

export function slideDown(el, ms) {
  settle(el);
  if (!isHidden(el)) return;
  el.style.display = 'block';
  var cs = getComputedStyle(el);
  var target = SLIDE_PROPS.map(function (p) { return parseFloat(cs[p]) || 0; });
  el.style.overflow = 'hidden';
  SLIDE_PROPS.forEach(function (p) { el.style[p] = '0px'; });
  var a = tween(reducedMotion() ? 0 : ms, function (e) {
    SLIDE_PROPS.forEach(function (p, i) { el.style[p] = target[i] * e + 'px'; });
  }, function () {
    running.delete(el);
    SLIDE_PROPS.forEach(function (p) { el.style[p] = ''; });
    el.style.overflow = '';
  });
  running.set(el, a);
}

export function slideUp(el, ms) {
  settle(el);
  if (isHidden(el)) return;
  var cs = getComputedStyle(el);
  var from = SLIDE_PROPS.map(function (p) { return parseFloat(cs[p]) || 0; });
  el.style.overflow = 'hidden';
  var a = tween(reducedMotion() ? 0 : ms, function (e) {
    SLIDE_PROPS.forEach(function (p, i) { el.style[p] = from[i] * (1 - e) + 'px'; });
  }, function () {
    running.delete(el);
    el.style.display = 'none';
    SLIDE_PROPS.forEach(function (p) { el.style[p] = ''; });
    el.style.overflow = '';
  });
  running.set(el, a);
}

export function fadeIn(el, ms) {
  settle(el);
  if (!isHidden(el)) return;
  el.style.opacity = '0';
  el.style.display = 'block';
  var a = tween(reducedMotion() ? 0 : ms, function (e) {
    el.style.opacity = String(e);
  }, function () {
    running.delete(el);
    el.style.opacity = '';
  });
  running.set(el, a);
}

export function fadeOut(el, ms) {
  settle(el);
  if (isHidden(el)) return;
  var a = tween(reducedMotion() ? 0 : ms, function (e) {
    el.style.opacity = String(1 - e);
  }, function () {
    running.delete(el);
    el.style.display = 'none';
    el.style.opacity = '';
  });
  running.set(el, a);
}
