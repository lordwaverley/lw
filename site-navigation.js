(function () {
  var mobile = window.matchMedia('(max-width: 767.98px)');

  document.querySelectorAll('.lw-site-menu').forEach(function (menu) {
    var panel = menu.querySelector('.navbar-collapse');
    var trigger = menu.querySelector('.navbar-toggler');
    if (!panel || !trigger || !window.bootstrap) return;
    var collapse = bootstrap.Collapse.getOrCreateInstance(panel, { toggle: false });

    function closeSubmenus() {
      menu.querySelectorAll('.lw-site-menu-media[open]').forEach(function (submenu) {
        submenu.open = false;
      });
    }

    panel.addEventListener('hidden.bs.collapse', closeSubmenus);
    mobile.addEventListener('change', function () {
      closeSubmenus();
      collapse.hide();
    });

    document.addEventListener('click', function (event) {
      if (!menu.contains(event.target)) {
        closeSubmenus();
        if (mobile.matches) collapse.hide();
      } else if (event.target.closest('a')) {
        closeSubmenus();
        if (mobile.matches) collapse.hide();
      } else {
        menu.querySelectorAll('.lw-site-menu-media[open]').forEach(function (submenu) {
          if (!submenu.contains(event.target)) submenu.open = false;
        });
      }
    });

    menu.addEventListener('keydown', function (event) {
      if (event.key !== 'Escape') return;
      var submenu = menu.querySelector('.lw-site-menu-media[open]');
      closeSubmenus();
      if (mobile.matches && panel.classList.contains('show')) {
        collapse.hide();
        trigger.focus();
      } else if (submenu) {
        submenu.querySelector('summary').focus();
      }
    });
  });
})();
