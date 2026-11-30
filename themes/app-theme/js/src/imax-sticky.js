// Reproduces the "acrolling header" block of functions.js (jQuery Waypoints).
// Desktop only (width > 999 at load): once scrolled past .headerwrap top +
// header height + 60px, .headerwrap gets a fixed height and .site-header gets
// .fixeddiv (the CSS keyframe does the drop). Scrolling back reverses it.
// Also adds .noutility to .headerwrap when there is no .utilitybar.
import { ready } from './imax-util.js';

var OFFSET = 60;

ready(function () {
  var wrap = document.querySelector('.headerwrap');
  var header = document.querySelector('.site-header');
  if (!wrap) return;

  if (!document.querySelector('.utilitybar')) wrap.classList.add('noutility');

  if (!header || window.innerWidth <= 999) return;

  var fixed = false;
  var threshold = 0;
  var ticking = false;

  // Measured only while unfixed so the shrunken fixed header cannot move it.
  function measure() {
    if (fixed) return;
    var top = wrap.getBoundingClientRect().top + window.pageYOffset;
    threshold = top + header.offsetHeight + OFFSET;
  }

  function update() {
    ticking = false;
    var past = window.pageYOffset >= threshold;
    if (past && !fixed) {
      wrap.style.height = header.offsetHeight + 'px';
      header.classList.add('fixeddiv');
      header.style.top = '0px';
      fixed = true;
    } else if (!past && fixed) {
      wrap.style.height = 'auto';
      header.classList.remove('fixeddiv');
      header.style.top = '';
      fixed = false;
      measure();
    }
  }

  function onScroll() {
    if (!ticking) {
      ticking = true;
      requestAnimationFrame(update);
    }
  }

  measure();
  update();
  window.addEventListener('scroll', onScroll, { passive: true });
  window.addEventListener('resize', function () { measure(); onScroll(); });
  window.addEventListener('load', function () { measure(); onScroll(); });
});
