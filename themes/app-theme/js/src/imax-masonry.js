// Reproduces jquery-masonry (v2, default options) on #footer-widgets (and
// #blog-cols if present): column width = first item's outer width incl. margins,
// columns = floor(container width / column width), each item absolutely placed
// in the shortest column (leftmost on ties), container height set to the tallest.
import { ready } from './imax-util.js';

function layout(container) {
  var items = Array.prototype.filter.call(container.children, function (el) {
    return getComputedStyle(el).display !== 'none';
  });
  container.style.position = 'relative';
  if (!items.length) return;

  function margins(cs, a, b) { return (parseFloat(cs[a]) || 0) + (parseFloat(cs[b]) || 0); }

  var firstCs = getComputedStyle(items[0]);
  var colW = items[0].getBoundingClientRect().width + margins(firstCs, 'marginLeft', 'marginRight');
  var cw = container.clientWidth;
  // +1px tolerance so 4 x 25% never rounds down to 3 columns.
  var cols = colW > 0 ? Math.max(Math.floor((cw + 1) / colW), 1) : 1;

  var ys = [];
  for (var i = 0; i < cols; i++) ys.push(0);

  items.forEach(function (el) {
    var cs = getComputedStyle(el);
    var h = el.getBoundingClientRect().height + margins(cs, 'marginTop', 'marginBottom');
    var col = 0;
    for (var c = 1; c < cols; c++) {
      if (ys[c] < ys[col]) col = c;
    }
    el.style.position = 'absolute';
    el.style.left = col * colW + 'px';
    el.style.top = ys[col] + 'px';
    ys[col] += h;
  });

  container.style.height = Math.max.apply(null, ys) + 'px';
}

ready(function () {
  var containers = Array.prototype.slice.call(document.querySelectorAll('#footer-widgets, #blog-cols'));
  if (!containers.length) return;

  function all() { containers.forEach(layout); }
  var timer = 0;
  function later() {
    clearTimeout(timer);
    timer = setTimeout(all, 100);
  }

  all();
  window.addEventListener('resize', later);
  window.addEventListener('load', all);
  if (document.fonts && document.fonts.ready) document.fonts.ready.then(all);
});
