// Reproduces functions.js "customizing the drop down menu": a .colorbar span in
// each top-level link, and ~200ms slide open/close of ul.children / ul.sub-menu
// on hover (jQuery slideDown/slideUp "fast"). Adds keyboard focus open and Escape.
import { ready, slideDown, slideUp } from './imax-util.js';

var SUB = 'ul.children, ul.sub-menu';

function subMenus(li) {
  return Array.prototype.filter.call(li.children, function (c) { return c.matches(SUB); });
}

ready(function () {
  document.querySelectorAll('div.nav-container > ul > li > a').forEach(function (a) {
    var bar = document.createElement('span');
    bar.className = 'colorbar';
    a.appendChild(bar);
  });

  document.querySelectorAll('div.nav-container ul > li').forEach(function (li) {
    var subs = subMenus(li);
    if (!subs.length) return;

    function open() { subs.forEach(function (u) { slideDown(u, 200); }); }
    function close() { subs.forEach(function (u) { slideUp(u, 200); }); }

    li.addEventListener('mouseenter', open);
    li.addEventListener('mouseleave', close);
    li.addEventListener('focusin', open);
    li.addEventListener('focusout', function (e) {
      if (!e.relatedTarget || !li.contains(e.relatedTarget)) close();
    });
    li.addEventListener('keydown', function (e) {
      if (e.key !== 'Escape') return;
      var active = document.activeElement;
      var inside = subs.some(function (u) { return u.contains(active); });
      if (!inside) return;
      e.stopPropagation();
      close();
      var link = li.querySelector(':scope > a');
      if (link) link.focus();
    });
  });
});
