// ARCO · ligação do site e da admin à API do próprio alojamento (api/index.php).
(function () {
  'use strict';
  var BASE = new URL('api/index.php', document.currentScript.src).href;
  function ler(p) {
    return p.then(function (r) {
      return r.text().then(function (t) {
        var j = null; try { j = JSON.parse(t); } catch (e) {}
        if (j && r.ok && 'data' in j) return j.data;
        var e = new Error(j && j.error ? j.error : r.status === 413 ? 'Ficheiro demasiado grande para o alojamento.' : 'Sem resposta do servidor. Tente de novo.');
        e.tipo = j && j.error ? j.tipo : 'servidor'; e.status = r.status;
        throw e;
      });
    }, function () { var e = new Error('Sem ligação. Tente de novo.'); e.tipo = 'servidor'; throw e; });
  }
  window.ARCO = {
    publico: function () { return ler(fetch(BASE + '?a=publico')); },
    call: function (a, body) {
      return ler(fetch(BASE + '?a=' + a, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-Arco': '1' }, body: JSON.stringify(body || {}) }));
    },
    enviar: function (file, pasta) {
      var f = new FormData(); f.append('pasta', pasta); f.append('ficheiro', file);
      return ler(fetch(BASE + '?a=enviar', { method: 'POST', credentials: 'same-origin', headers: { 'X-Arco': '1' }, body: f }));
    }
  };
})();
