/* Área de Apresentações — pequenos comportamentos de interface */
(function () {
  // Mostrar/ocultar senha
  document.querySelectorAll('[data-ver]').forEach(function (b) {
    b.addEventListener('click', function () {
      var i = document.getElementById(b.dataset.ver);
      var mostrar = i.type === 'password';
      i.type = mostrar ? 'text' : 'password';
      b.textContent = mostrar ? 'Ocultar' : 'Mostrar';
      b.setAttribute('aria-label', mostrar ? 'Ocultar senha' : 'Mostrar senha');
    });
  });

  // Gerar senha fácil de ditar (sem caracteres ambíguos)
  document.querySelectorAll('[data-gerar]').forEach(function (b) {
    b.addEventListener('click', function () {
      var c = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789', s = '', r = new Uint32Array(12);
      crypto.getRandomValues(r);
      for (var k = 0; k < 12; k++) { s += c[r[k] % c.length]; if (k === 3 || k === 7) s += '-'; }
      var i = document.getElementById(b.dataset.gerar);
      i.value = s; i.focus(); i.select();
    });
  });

  // Código: só números
  document.querySelectorAll('.campo.codigo').forEach(function (i) {
    i.addEventListener('input', function () { i.value = i.value.replace(/\D/g, '').slice(0, 6); });
  });

  // Confirmações
  document.querySelectorAll('form[data-confirmar]').forEach(function (f) {
    f.addEventListener('submit', function (e) { if (!confirm(f.dataset.confirmar)) e.preventDefault(); });
  });

  // Copiar textos
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-copiar],[data-copiar-de]');
    if (!b) return;
    var el = b.dataset.copiarDe && document.getElementById(b.dataset.copiarDe);
    var t = el ? el.innerText : b.dataset.copiar;
    var o = b.dataset.rotulo || (b.dataset.rotulo = b.textContent);
    function fim(m) { b.textContent = m; clearTimeout(b._t); b._t = setTimeout(function () { b.textContent = o; }, 2500); }
    function velho() {
      var a = document.createElement('textarea'); a.value = t; document.body.appendChild(a); a.select();
      var k = false; try { k = document.execCommand('copy'); } catch (x) {} a.remove(); fim(k ? 'Copiado' : 'Selecione e copie');
    }
    if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(t).then(function () { fim('Copiado'); }, velho); else velho();
  });

  // Envio de arquivos com barra de progresso e arrastar-e-soltar
  document.querySelectorAll('form[data-upload]').forEach(function (f) {
    var zona = f.querySelector('.soltar'), input = f.querySelector('input[type=file]'), txt = zona.querySelector('span');
    var original = txt.innerHTML;
    ['dragenter', 'dragover'].forEach(function (ev) { zona.addEventListener(ev, function () { zona.classList.add('sobre'); }); });
    ['dragleave', 'drop'].forEach(function (ev) { zona.addEventListener(ev, function () { zona.classList.remove('sobre'); }); });
    input.addEventListener('change', function () {
      var n = input.files.length;
      if (!n) { txt.innerHTML = original; return; }
      var nomes = Array.prototype.map.call(input.files, function (x) { return x.name; });
      txt.textContent = n === 1 ? nomes[0] : n + ' arquivos: ' + nomes.join(', ');
    });
    f.addEventListener('submit', function (e) {
      if (!window.FormData || !input.files.length) return;
      e.preventDefault();
      var barra = f.querySelector('.progresso'), btn = f.querySelector('button[type=submit]');
      barra.hidden = false; btn.disabled = true; btn.textContent = 'Enviando…';
      var x = new XMLHttpRequest();
      x.open('POST', f.action || location.href);
      x.upload.onprogress = function (ev) {
        if (ev.lengthComputable) { var p = Math.round(ev.loaded / ev.total * 100); barra.firstElementChild.style.width = p + '%'; btn.textContent = 'Enviando… ' + p + '%'; }
      };
      x.setRequestHeader('X-Envio', '1');
      x.onload = function () {
        var d = (x.responseText || '').trim();
        if (d.charAt(0) !== '?') { location.reload(); return; }
        var u = new URL(d, location.href);
        if (u.href.split('#')[0] === location.href.split('#')[0]) { location.hash = u.hash; location.reload(); }
        else location.href = u.href;
      };
      x.onerror = function () { alert('A conexão caiu durante o envio. Tente de novo.'); btn.disabled = false; btn.textContent = 'Enviar arquivos'; };
      x.send(new FormData(f));
    });
  });
})();
