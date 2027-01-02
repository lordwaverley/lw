/* Header behaviour. Longer languages and narrower windows get closer spacing. Up to 820px
   wide, or where the links still cannot fit on one row, one "Menu" button replaces them. Styles are in header.css. Loaded after i18n.js.
   Without JavaScript the links simply stay visible. */
(function () {
  'use strict';
  var html = document.documentElement;
  var small = window.matchMedia('(max-width:820px)');
  html.classList.add('lw-js');
  html.classList.toggle('lw-compact', small.matches);

  function build() {
    var bar = document.querySelector('.lw-header-bar');
    var nav = bar && bar.querySelector('.lw-nav');
    if (!nav) return;
    var t = window.LW ? window.LW.t : function (s) { return s; };
    var button = document.createElement('button');
    button.type = 'button';
    button.className = 'lw-menu-btn';
    button.setAttribute('aria-controls', nav.id);
    function set(open) {
      nav.classList.toggle('is-open', open);
      button.setAttribute('aria-expanded', String(open));
      button.textContent = t(open ? 'Close' : 'Menu');
    }
    set(false);
    nav.parentNode.insertBefore(button, nav);
    button.addEventListener('click', function () { set(!nav.classList.contains('is-open')); });
    nav.addEventListener('click', function (e) { if (e.target.closest('a')) set(false); });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && nav.classList.contains('is-open')) { set(false); button.focus(); }
    });

    function tooWide() {
      var css = getComputedStyle(bar);
      var room = bar.clientWidth - parseFloat(css.paddingLeft) - parseFloat(css.paddingRight);
      return bar.firstElementChild.offsetWidth + nav.offsetWidth + (parseFloat(css.columnGap) || 0) > room;
    }
    function fit() {
      var steps = ['lw-tight', 'lw-tighter', 'lw-compact'];
      html.classList.remove.apply(html.classList, steps);
      var compact = small.matches;
      if (!compact) {
        for (var i = 0; i < 2 && tooWide(); i++) html.classList.add(steps[i]);
        compact = tooWide();
      }
      if (compact) {
        html.classList.remove('lw-tight', 'lw-tighter');
        html.classList.add('lw-compact');
      }
      if (!compact && nav.classList.contains('is-open')) set(false);
    }
    fit();
    var width = window.innerWidth;
    window.addEventListener('resize', function () {
      if (window.innerWidth !== width) { width = window.innerWidth; fit(); }
    });
    if (document.fonts && document.fonts.ready) document.fonts.ready.then(fit);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', build);
  else build();
})();
