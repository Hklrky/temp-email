(function () {
  'use strict';
  var KEY = 'tempemail_theme';
  function stored() {
    try { return localStorage.getItem(KEY); } catch (e) { return null; }
  }
  function systemTheme() {
    try {
      return window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
    } catch (e) { return 'light'; }
  }
  function apply(theme, save) {
    var value = theme === 'dark' ? 'dark' : 'light';
    document.documentElement.setAttribute('data-theme', value);
    document.documentElement.style.colorScheme = value;
    if (save) {
      try { localStorage.setItem(KEY, value); } catch (e) { /* abaikan */ }
    }
    var buttons = document.querySelectorAll('[data-theme-toggle]');
    for (var i = 0; i < buttons.length; i++) {
      buttons[i].setAttribute('aria-label', value === 'dark' ? 'Aktifkan mode terang' : 'Aktifkan mode malam');
      buttons[i].setAttribute('aria-pressed', value === 'dark' ? 'true' : 'false');
    }
    return value;
  }
  function toggle() {
    var current = document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
    return apply(current === 'dark' ? 'light' : 'dark', true);
  }
  apply(stored() || systemTheme(), false);
  window.TempMailTheme = {
    toggle: toggle,
    set: function (theme) { return apply(theme, true); },
    get: function () { return document.documentElement.getAttribute('data-theme') || 'light'; }
  };
  window.toggleTheme = toggle;
  document.addEventListener('DOMContentLoaded', function () {
    apply(document.documentElement.getAttribute('data-theme') || systemTheme(), false);
    var buttons = document.querySelectorAll('[data-theme-toggle]');
    for (var i = 0; i < buttons.length; i++) {
      buttons[i].addEventListener('click', toggle);
    }
  });
  try {
    var media = window.matchMedia('(prefers-color-scheme: dark)');
    var onChange = function (event) {
      if (!stored()) apply(event.matches ? 'dark' : 'light', false);
    };
    if (media.addEventListener) media.addEventListener('change', onChange);
    else if (media.addListener) media.addListener(onChange);
  } catch (e) { /* abaikan */ }
})();
