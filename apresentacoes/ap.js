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

  // Gerar PIN numérico (4 a 6 dígitos)
  document.querySelectorAll('[data-gerar-pin]').forEach(function (b) {
    b.addEventListener('click', function () {
      var r = new Uint32Array(1); crypto.getRandomValues(r);
      var pin = String(100000 + (r[0] % 900000));
      var i = document.getElementById(b.dataset.gerarPin);
      i.type = 'text'; i.value = pin; i.focus(); i.select();
    });
  });

  // Alternar campos pelo modo de acesso (PIN x e-mail+senha)
  (function () {
    var radios = document.querySelectorAll('[data-acesso-radio]');
    if (!radios.length) return;
    function aplicar() {
      var modo = 'pin';
      radios.forEach(function (r) { if (r.checked) modo = r.value; });
      document.querySelectorAll('[data-acesso-campos]').forEach(function (bloco) {
        bloco.hidden = bloco.dataset.acessoCampos !== modo;
      });
    }
    radios.forEach(function (r) { r.addEventListener('change', aplicar); });
    aplicar();
  })();

  // Código: só números
  document.querySelectorAll('.campo.codigo').forEach(function (i) {
    i.addEventListener('input', function () { i.value = i.value.replace(/\D/g, '').slice(0, 6); });
  });

  // Confirmações
  document.querySelectorAll('form[data-confirmar]').forEach(function (f) {
    f.addEventListener('submit', function (e) { if (!confirm(f.dataset.confirmar)) e.preventDefault(); });
  });

  // Envio de arquivos em partes, com barra de progresso, arrastar-e-soltar e
  // nova tentativa automática se a conexão oscilar. Assim o tamanho do arquivo
  // não depende do limite de upload do servidor.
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
      if (!window.FormData || !window.Blob || !input.files.length) return;
      e.preventDefault();
      var barra = f.querySelector('.progresso'), btn = f.querySelector('button[type=submit]'), info = f.querySelector('.progresso-txt');
      var PARTE = parseInt(f.dataset.parte, 10) || 2097152, MAX = parseFloat(f.dataset.max) || Infinity;
      var arquivos = Array.prototype.slice.call(input.files);
      var total = arquivos.reduce(function (t, x) { return t + x.size; }, 0), enviado = 0, erros = [];
      var campo = function (n) { var el = f.querySelector('[name=' + n + ']'); return el ? el.value : ''; };
      function mb(b) { return b >= 1073741824 ? (b / 1073741824).toFixed(2).replace('.', ',') + ' GB' : Math.round(b / 1048576) + ' MB'; }
      function progresso(nome) {
        var p = total ? Math.floor(enviado / total * 100) : 100;
        barra.firstElementChild.style.width = p + '%';
        btn.textContent = 'Enviando… ' + p + '%';
        info.textContent = nome + ' — ' + mb(enviado) + ' de ' + mb(total);
      }
      function idUpload() {
        var r = new Uint8Array(12), s = ''; crypto.getRandomValues(r);
        for (var i = 0; i < r.length; i++) s += ('0' + r[i].toString(16)).slice(-2);
        return s;
      }
      function enviarParte(dados, tentativa) {
        return new Promise(function (ok, falha) {
          var x = new XMLHttpRequest();
          x.open('POST', f.action || location.href);
          x.setRequestHeader('X-Envio', '1');
          x.timeout = 300000;
          x.onload = function () {
            var r = {}; try { r = JSON.parse(x.responseText); } catch (err) {}
            if (x.status === 200 && r.ok) ok(r); else falha({ r: r, status: x.status });
          };
          x.onerror = x.ontimeout = function () { falha({ rede: true }); };
          x.send(dados);
        }).catch(function (er) {
          var repetir = er.rede || (er.r && er.r.repetir) || er.status >= 500 && er.status !== 507;
          if (repetir && tentativa < 6) {
            info.textContent = 'A conexão oscilou. Tentando de novo (' + tentativa + '/5)…';
            return new Promise(function (r) { setTimeout(r, 2000 * tentativa); }).then(function () { return enviarParte(dados, tentativa + 1); });
          }
          throw er;
        });
      }
      function enviarArquivo(arq) {
        if (arq.size > MAX) { erros.push('“' + arq.name + '” passa do tamanho máximo.'); enviado += arq.size; return Promise.resolve(); }
        var up = idUpload(), base = enviado;
        function proxima(inicio) {
          var fim = Math.min(inicio + PARTE, arq.size), fd = new FormData();
          fd.append('csrf', campo('csrf')); fd.append('acao', 'parte'); fd.append('id', campo('id'));
          if (campo('token')) fd.append('token', campo('token'));
          if (campo('destino')) fd.append('destino', campo('destino'));
          fd.append('upload', up); fd.append('nome', arq.name); fd.append('tamanho', arq.size); fd.append('inicio', inicio);
          fd.append('parte', arq.slice(inicio, fim), 'parte');
          return enviarParte(fd, 1).then(function (r) {
            enviado = base + r.recebido; progresso(arq.name);
            if (r.concluido || r.recebido >= arq.size) return;
            return proxima(r.recebido);
          }, function (er) {
            if (er.status === 409 && er.r && typeof er.r.recebido === 'number') return proxima(er.r.recebido);
            erros.push((er.r && er.r.erro) || ('Falha ao enviar “' + arq.name + '”.'));
            enviado = base + arq.size;
          });
        }
        return proxima(0);
      }
      window.onbeforeunload = function () { return 'O envio ainda não terminou.'; };
      barra.hidden = false; btn.disabled = true; input.disabled = true; progresso(arquivos[0].name);
      arquivos.reduce(function (p, arq) { return p.then(function () { return enviarArquivo(arq); }); }, Promise.resolve())
        .then(function () {
          window.onbeforeunload = null;
          if (erros.length) alert(erros.join('\n'));
          var enviados = arquivos.length - erros.length;
          var u = new URL(location.href); u.hash = 'arquivos';
          if (enviados > 0) u.searchParams.set('enviados', enviados);
          if (u.href === location.href) location.reload(); else location.href = u.href;
        });
    });
  });
})();
