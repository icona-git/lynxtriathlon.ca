// Replaces owl.carousel 1.3 on #da-slider (single item, autoplay, prev/next,
// pagination, swipe) and builds the same DOM/classes the old CSS styles:
//   .owl-carousel.owl-theme1 > .owl-wrapper-outer.autoHeight > .owl-wrapper > .owl-item(.active)
//   .owl-controls.clickable > .owl-pagination > .owl-page(.active) > span
//   .owl-controls > .owl-buttons > .owl-prev / .owl-next
// Also ports the "Banner Parallax Effect" block (slide height + parallax).
import { ready, reducedMotion } from './imax-util.js';

function el(tag, cls) {
  var n = document.createElement(tag);
  if (cls) n.className = cls;
  return n;
}

function arrow(kind) {
  var s = el('span', 'genericon genericon-' + kind);
  s.setAttribute('aria-hidden', 'true');
  return s;
}

function button(node, label, fn) {
  node.setAttribute('role', 'button');
  node.setAttribute('tabindex', '0');
  node.setAttribute('aria-label', label);
  node.addEventListener('click', function (e) { e.preventDefault(); fn(); });
  node.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' || e.key === ' ') {
      e.preventDefault();
      fn();
    }
  });
}

function initSlider(root) {
  var slides = Array.prototype.slice.call(root.children);
  var count = slides.length;
  if (!count) return;

  var speed = parseInt(root.getAttribute('data-slider-speed'), 10) || 0;
  var heightPct = parseFloat(root.getAttribute('data-slider-height'));
  var reduct = parseFloat(root.getAttribute('data-slider-reduct')) || 0;
  var parallax = parseInt(root.getAttribute('data-slider-parallax'), 10) === 1;

  // --- DOM (owl wrapItems / baseClass) ---
  var outer = el('div', 'owl-wrapper-outer');
  var wrapper = el('div', 'owl-wrapper');
  var items = slides.map(function (s, i) {
    var item = el('div', 'owl-item');
    item.setAttribute('role', 'group');
    item.setAttribute('aria-roledescription', 'slide');
    item.setAttribute('aria-label', (i + 1) + ' of ' + count);
    item.appendChild(s);
    wrapper.appendChild(item);
    return item;
  });
  outer.appendChild(wrapper);
  root.appendChild(outer);
  root.classList.add('owl-carousel', 'owl-theme1');
  if (!root.getAttribute('role')) root.setAttribute('role', 'region');
  if (!root.getAttribute('aria-label')) root.setAttribute('aria-label', 'Featured slides');
  root.setAttribute('aria-roledescription', 'carousel');
  root.style.display = 'block';
  wrapper.style.display = 'block';

  // --- controls (owl buildControls / buildPagination / buildButtons) ---
  var controls = el('div', 'owl-controls' + ('ontouchstart' in window ? '' : ' clickable'));
  var pagination = el('div', 'owl-pagination');
  var pages = items.map(function (_, i) {
    var page = el('div', 'owl-page');
    page.appendChild(el('span'));
    button(page, 'Go to slide ' + (i + 1), function () { if (i !== current) go(i, 600); });
    pagination.appendChild(page);
    return page;
  });
  var buttons = el('div', 'owl-buttons');
  var prevBtn = el('div', 'owl-prev');
  var nextBtn = el('div', 'owl-next');
  prevBtn.appendChild(arrow('leftarrow'));
  nextBtn.appendChild(arrow('rightarrow'));
  button(prevBtn, 'Previous slide', prev);
  button(nextBtn, 'Next slide', next);
  buttons.appendChild(prevBtn);
  buttons.appendChild(nextBtn);
  controls.appendChild(pagination);
  controls.appendChild(buttons);
  root.appendChild(controls);

  // --- state ---
  var current = 0;
  var itemW = 0;
  var timer = 0;
  var paused = false;

  function move(ms) {
    wrapper.style.transition = 'all ' + (reducedMotion() ? 0 : ms) + 'ms ease';
    wrapper.style.transform = 'translate3d(' + (-current * itemW) + 'px, 0px, 0px)';
  }

  function mark() {
    items.forEach(function (it, i) {
      var on = i === current;
      it.classList.toggle('active', on);
      it.inert = !on;
    });
    pages.forEach(function (p, i) {
      p.classList.toggle('active', i === current);
      if (i === current) p.setAttribute('aria-current', 'true'); else p.removeAttribute('aria-current');
    });
  }

  function schedule() {
    clearTimeout(timer);
    if (speed > 0 && !paused && !reducedMotion() && count > 1) {
      timer = setTimeout(next, speed);
    }
  }

  function go(i, ms) {
    current = i;
    move(ms);
    mark();
    schedule();
  }

  function next() { go(current >= count - 1 ? 0 : current + 1, current >= count - 1 ? 1000 : 600); }
  function prev() { go(current <= 0 ? count - 1 : current - 1, 600); }

  function layout() {
    itemW = root.offsetWidth;
    wrapper.style.width = (count * itemW * 2) + 'px';
    wrapper.style.left = '0px';
    items.forEach(function (it) { it.style.width = itemW + 'px'; });
    move(0);
  }

  // Banner height (functions.js "Banner Parallax Effect").
  function applyHeight() {
    if (isNaN(heightPct)) return;
    var h = (window.innerHeight / 100) * heightPct - reduct;
    root.querySelectorAll('.da-img').forEach(function (d) { d.style.height = h + 'px'; });
    outer.style.height = h + 'px';
  }

  // --- pause on hover (mouse only) and while focus is inside ---
  root.addEventListener('pointerenter', function (e) {
    if (e.pointerType !== 'mouse') return;
    paused = true;
    clearTimeout(timer);
  });
  root.addEventListener('pointerleave', function (e) {
    if (e.pointerType !== 'mouse') return;
    paused = false;
    schedule();
  });
  root.addEventListener('focusin', function () {
    paused = true;
    clearTimeout(timer);
  });
  root.addEventListener('focusout', function (e) {
    if (e.relatedTarget && root.contains(e.relatedTarget)) return;
    paused = false;
    schedule();
  });

  // --- touch swipe ---
  var sx = 0;
  var sy = 0;
  root.addEventListener('touchstart', function (e) {
    sx = e.touches[0].clientX;
    sy = e.touches[0].clientY;
  }, { passive: true });
  root.addEventListener('touchend', function (e) {
    var t = e.changedTouches[0];
    var dx = t.clientX - sx;
    var dy = t.clientY - sy;
    if (Math.abs(dx) > 50 && Math.abs(dx) > Math.abs(dy)) {
      if (dx < 0) next(); else prev();
    }
  }, { passive: true });

  // --- init ---
  applyHeight();
  layout();
  mark();
  root.style.opacity = '1';
  setTimeout(function () { outer.classList.add('autoHeight'); }, 0);
  schedule();

  var raf = 0;
  window.addEventListener('resize', function () {
    cancelAnimationFrame(raf);
    raf = requestAnimationFrame(function () {
      applyHeight();
      layout();
    });
  });

  // --- parallax (desktop only, decided at load) ---
  var banner = root.closest('.ibanner');
  if (parallax && banner && window.innerWidth > 999 && !reducedMotion()) {
    var slideTop = parseInt(banner.getBoundingClientRect().top + window.pageYOffset, 10);
    var imgs = root.querySelectorAll('.da-img');
    var ticking = false;
    var paint = function () {
      ticking = false;
      var y = window.pageYOffset;
      var pos = y > slideTop ? 'center ' + (Math.trunc(y * 0.70) - 100) + 'px' : 'center 0px';
      imgs.forEach(function (d) { d.style.backgroundPosition = pos; });
    };
    window.addEventListener('scroll', function () {
      if (!ticking) {
        ticking = true;
        requestAnimationFrame(paint);
      }
    }, { passive: true });
  }
}

ready(function () {
  var root = document.getElementById('da-slider');
  if (root) initSlider(root);
});
