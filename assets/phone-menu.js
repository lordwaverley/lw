/* Phone menu: on screens up to 820px wide, one "Menu" button replaces the rows of header links.
   Loaded by every page after i18n.js. Without JavaScript the links simply stay visible. */
(function () {
  'use strict';
  document.documentElement.classList.add('lw-js');
  var style = document.createElement('style');
  style.textContent =
    '.lw-menu-btn{display:none;font:600 15px Inter,system-ui,sans-serif;min-height:44px;padding:0 16px;border:1px solid #DCCBA4;border-radius:2px;background:transparent;color:#DCCBA4;cursor:pointer}' +
    '.lw-menu-btn:focus-visible{outline:2px solid #FFFFFF;outline-offset:2px}' +
    '@media (max-width:820px){' +
    '.lw-js header>div:has(>nav){padding:14px 20px!important;gap:0 12px!important}' +
    '.lw-js header>div:has(>nav)>a:first-child{flex:1 1 0;min-width:0}' +
    '.lw-js header>div:has(>nav)>a:first-child>:first-child{font-size:22px!important}' +
    '.lw-js header>div:has(>nav)>a:first-child img{width:30px!important;height:30px!important}' +
    '.lw-js header>div:has(>nav)>a:first-child>:last-child{font-size:10px!important;letter-spacing:.06em!important;line-height:1.4}' +
    '.lw-menu-btn{display:block}' +
    '.lw-js header nav[aria-label]{display:none!important;flex-basis:100%}' +
    '.lw-js header nav[aria-label].is-open{display:flex!important;flex-direction:column;align-items:stretch!important;gap:0!important;margin-top:14px;font-size:17px!important}' +
    '.lw-js header nav.is-open>a{padding:13px 0!important;border-top:1px solid #2C3D58;border-bottom:0}' +
    '.lw-js header nav.is-open>a[href$="#contact"]{margin:10px 0 6px;padding:13px 20px!important;text-align:center;border-top:0}' +
    '.lw-js header nav.is-open .lw-lang{border-top:1px solid #2C3D58;font-size:17px}' +
    '.lw-js header nav.is-open .lw-lang summary{padding:13px 0}' +
    '.lw-js header nav.is-open .lw-lang ul{position:static;transform:none!important;margin:0 0 12px;max-height:50vh;box-shadow:none}' +
    '.lw-js header nav.is-open .lw-lang li a{padding:12px 18px}}' +
    '@media (max-width:420px){.lw-js header>div:has(>nav)>a:first-child>:first-child{font-size:20px!important}.lw-menu-btn{font-size:14px;padding:0 12px}}' +
    '@media (max-width:370px){.lw-js header>div:has(>nav){gap:0 8px!important}.lw-js header>div:has(>nav)>a:first-child>:first-child{font-size:17px!important;letter-spacing:.04em!important}.lw-js header>div:has(>nav)>a:first-child img{width:26px!important;height:26px!important;margin-inline-start:4px!important}.lw-menu-btn{font-size:13px;padding:0 9px}}';
  document.head.appendChild(style);

  function build() {
    var nav = document.querySelector('header nav[aria-label]');
    if (!nav) return;
    var t = window.LW ? window.LW.t : function (s) { return s; };
    var button = document.createElement('button');
    button.type = 'button';
    button.className = 'lw-menu-btn';
    if (!nav.id) nav.id = 'main-nav';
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
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', build);
  else build();
})();
