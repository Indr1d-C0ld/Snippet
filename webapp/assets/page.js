/* snippet - gesti comuni dichiarati nella pagina con attributi data-*, al posto
   di script in linea: la Content-Security-Policy non ne ammette. Caricato nella
   testata senza defer, perche' la richiesta di conferma ci sia gia' quando il
   primo pulsante diventa premibile. */
(function () {
  'use strict';
  // <form data-confirm="Eliminare?">: chiede prima di inviare
  document.addEventListener('submit', function (ev) {
    var q = ev.target.getAttribute('data-confirm');
    if (q && !window.confirm(q)) { ev.preventDefault(); ev.stopImmediatePropagation(); }
  }, true);

  // <a data-print>: stampa la pagina
  document.addEventListener('click', function (ev) {
    if (ev.target.closest && ev.target.closest('[data-print]')) { ev.preventDefault(); window.print(); }
  });

  // <select data-year>: imposta i campi "from" e "to" sull'anno intero
  document.addEventListener('change', function (ev) {
    if (!ev.target.matches('select[data-year]')) return;
    var f = ev.target.form;
    f.elements.from.value = ev.target.value + '-01-01';
    f.elements.to.value = ev.target.value + '-12-31';
  });
})();
