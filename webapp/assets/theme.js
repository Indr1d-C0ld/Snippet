/* snippet - tema chiaro o scuro. Caricato prima del foglio di stile, senza
   defer: la pagina nasce gia' del colore scelto. La scelta resta sul
   dispositivo; "auto" segue il sistema. */
(function () {
  'use strict';
  var root = document.documentElement;
  var dark = window.matchMedia('(prefers-color-scheme: dark)');

  function get() {
    try { var t = localStorage.getItem('snippet-theme'); return t === 'light' || t === 'dark' ? t : 'auto'; }
    catch (e) { return 'auto'; }
  }
  function apply() {
    var t = get();
    if (t === 'auto') root.removeAttribute('data-theme'); else root.setAttribute('data-theme', t);
    var m = document.querySelector('meta[name="theme-color"]');
    if (m) m.content = t === 'dark' || (t === 'auto' && dark.matches) ? '#12162a' : '#fbfcfd';
    window.dispatchEvent(new Event('snippet:theme'));
  }
  apply();
  dark.addEventListener('change', apply);
  window.addEventListener('storage', apply);

  document.addEventListener('DOMContentLoaded', function () {
    var radios = document.querySelectorAll('[data-theme-picker] input');
    function show() { radios.forEach(function (r) { r.checked = r.value === get(); }); }
    radios.forEach(function (r) {
      r.addEventListener('change', function () {
        try { localStorage.setItem('snippet-theme', r.value); } catch (e) { /* storage negato */ }
        apply(); show();
      });
    });
    show();
  });
})();
