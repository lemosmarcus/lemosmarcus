/* CRM Marcus Lemos — interações (sem dependências; Sortable/QR via cdnjs quando usados) */
(function () {
  'use strict';
  const $ = (s, el = document) => el.querySelector(s);
  const $$ = (s, el = document) => Array.from(el.querySelectorAll(s));
  const CSRF = document.body.dataset.csrf;
  const API = document.body.dataset.api;

  const norm = (s) => (s || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/\s+/g, ' ').trim();

  function toast(msg, err) {
    const t = $('#toast');
    if (!t) return alert(msg);
    t.textContent = msg;
    t.className = 'toast show' + (err ? ' err' : '');
    clearTimeout(t._h);
    t._h = setTimeout(() => (t.className = 'toast'), err ? 6000 : 2800);
  }

  // O ModSecurity da hospedagem bloqueia envios com URLs nos campos (LinkedIn, link de avaliação...).
  // Por isso os dados viajam codificados em base64 e o servidor decodifica.
  function b64(str) { return btoa(unescape(encodeURIComponent(str))); }

  async function api(action, data, timeoutMs) {
    const ctrl = window.AbortController ? new AbortController() : null;
    const timer = ctrl ? setTimeout(() => ctrl.abort(), timeoutMs || 60000) : null;
    let res;
    try {
      res = await fetch(API, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': CSRF },
        body: JSON.stringify({ _enc: b64(JSON.stringify(Object.assign({ action }, data))) }),
        credentials: 'same-origin',
        signal: ctrl ? ctrl.signal : undefined,
      });
    } catch (e) {
      throw new Error(e.name === 'AbortError' ? 'O servidor demorou demais para responder.' : 'Falha de conexão com o servidor.');
    } finally { if (timer) clearTimeout(timer); }
    let json = {};
    try { json = await res.json(); } catch (e) { json = { ok: false, error: 'Resposta inválida do servidor (' + res.status + ').' }; }
    if (!json.ok) throw new Error(json.error || 'Erro ' + res.status);
    return json;
  }

  // ---------- Geral ----------
  const menuBtn = $('[data-menu-toggle]');
  if (menuBtn) {
    menuBtn.addEventListener('click', () => {
      const nav = $('[data-menu]');
      const open = nav.classList.toggle('open');
      menuBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
  }
  $$('[data-autosubmit]').forEach((el) => el.addEventListener('change', () => {
    const f = el.form; if (!f) return;
    if (f.requestSubmit) f.requestSubmit(); else f.submit();
  }));
  document.addEventListener('submit', (e) => {
    const f = e.target;
    const msg = (e.submitter && e.submitter.dataset.confirm) || f.dataset.confirm;
    if (msg && !confirm(msg)) e.preventDefault();
  }, true);
  // Formulários POST: envia tudo codificado num único campo _enc (ver b64 acima).
  document.addEventListener('submit', (e) => {
    const f = e.target;
    if (e.defaultPrevented || !(f instanceof HTMLFormElement)) return;
    if ((f.getAttribute('method') || 'get').toLowerCase() !== 'post') return;
    if ((f.getAttribute('enctype') || '').toLowerCase() === 'multipart/form-data') return;
    let fd;
    try { fd = new FormData(f, e.submitter || undefined); } catch (err) {
      fd = new FormData(f);
      if (e.submitter && e.submitter.name) fd.append(e.submitter.name, e.submitter.value);
    }
    const params = new URLSearchParams();
    for (const [k, v] of fd.entries()) { if (typeof v === 'string') params.append(k, v); }
    e.preventDefault();
    const tmp = document.createElement('form');
    tmp.method = 'post';
    tmp.action = f.getAttribute('action') || location.href;
    const target = f.getAttribute('target');
    if (target) tmp.target = target;
    tmp.style.display = 'none';
    const add = (n, v) => { const i = document.createElement('input'); i.type = 'hidden'; i.name = n; i.value = v; tmp.appendChild(i); };
    add('_csrf', CSRF || '');
    add('_enc', b64(params.toString()));
    document.body.appendChild(tmp);
    HTMLFormElement.prototype.submit.call(tmp);
    setTimeout(() => { if (tmp.parentNode) tmp.parentNode.removeChild(tmp); }, 1000);
  });

  // ---------- Agendar follow-up ----------
  const rf = $('[data-remind-form]');
  if (rf) {
    $$('[data-days]', rf).forEach((b) => b.addEventListener('click', () => {
      const d = new Date();
      d.setDate(d.getDate() + parseInt(b.dataset.days, 10));
      const pad = (n) => String(n).padStart(2, '0');
      rf.elements.date.value = d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
      $$('[data-days]', rf).forEach((x) => x.classList.toggle('on', x === b));
    }));
    // Google Agenda: abre o evento pronto (precisa ser no clique, senão o navegador bloqueia)
    const gcal = $('[data-gcal-add]', rf);
    if (gcal) {
      try { gcal.checked = localStorage.getItem('crm_gcal') === '1'; } catch (e) { /* sem storage */ }
      gcal.addEventListener('change', () => { try { localStorage.setItem('crm_gcal', gcal.checked ? '1' : '0'); } catch (e) { /* sem storage */ } });
      rf.addEventListener('submit', () => {
        if (!gcal.checked || !rf.elements.date.value) return;
        const d = rf.elements.date.value.replace(/-/g, '');
        const t = (rf.elements.time.value || '09:00').split(':');
        const start = new Date(2000, 0, 1, +t[0], +t[1]);
        const end = new Date(start.getTime() + 15 * 60000);
        const hm = (x) => String(x.getHours()).padStart(2, '0') + String(x.getMinutes()).padStart(2, '0') + '00';
        const note = rf.elements.note.value.trim();
        const q = new URLSearchParams({
          action: 'TEMPLATE', text: rf.dataset.gcalTitle,
          dates: d + 'T' + hm(start) + '/' + d + 'T' + hm(end), ctz: 'America/Sao_Paulo',
          details: (note ? note + '\n\n' : '') + rf.dataset.gcalDetails,
        });
        window.open('https://calendar.google.com/calendar/render?' + q.toString(), '_blank', 'noopener');
      }, true);
    }
  }

  // ---------- Disparo automático ----------
  const af = $('[data-auto-form]');
  if (af) {
    const at = $('[data-when-at]', af);
    $$('[data-when]', af).forEach((r) => r.addEventListener('change', () => { at.hidden = af.elements.when.value !== 'at'; }));
    const cnt = $('[data-auto-count]', af);
    const upd = () => {
      const n = $$('[data-auto-pick]:checked', af).length;
      cnt.textContent = n;
      $('button[type=submit]', af).disabled = !n;
    };
    $$('[data-auto-pick]', af).forEach((c) => c.addEventListener('change', upd));
  }

  // ---------- Fila de envios: enquanto a página estiver aberta, vai enviando ----------
  const ob = $('[data-outbox]');
  if (ob && +ob.dataset.pending > 0) {
    const status = $('[data-outbox-status]');
    let busy = false;
    const tick = async () => {
      if (busy || document.hidden) return;
      busy = true;
      try {
        const r = await api('outbox_tick', {}, 150000);
        if (r.sent) { status.textContent = 'Enviado. Atualizando…'; setTimeout(() => location.reload(), 800); return; }
        status.textContent = r.due ? 'Aguardando o intervalo de segurança para o próximo envio…' : (r.pending ? 'Próximos envios no horário marcado.' : '');
        if (!r.pending) setTimeout(() => location.reload(), 800);
      } catch (e) { status.textContent = 'Fila: ' + e.message; }
      busy = false;
    };
    setTimeout(tick, 1500);
    setInterval(tick, 30000);
  }

  function autogrow(t) { t.style.height = 'auto'; t.style.height = Math.min(t.scrollHeight + 2, 900) + 'px'; }
  $$('textarea[data-autogrow]').forEach((t) => { autogrow(t); t.addEventListener('input', () => autogrow(t)); });

  const qr = $('#qrcode');
  if (qr && window.qrcode) {
    const q = window.qrcode(0, 'M');
    q.addData(qr.dataset.qr);
    q.make();
    qr.innerHTML = q.createSvgTag({ cellSize: 4, margin: 2, scalable: false });
  }

  // ---------- Kanban ----------
  const board = $('[data-board]');
  if (board) {
    const filter = $('[data-filter-cards]');
    if (filter) filter.addEventListener('input', () => {
      const q = norm(filter.value);
      $$('.kcard', board).forEach((c) => { c.style.display = !q || c.dataset.search.includes(q) ? '' : 'none'; });
    });
    const counts = () => $$('.col', board).forEach((col, i) => {
      const n = $$('.kcard', col).length;
      $('.count', col).textContent = n;
      const chip = $('[data-jump="' + i + '"] b');
      if (chip) chip.textContent = n;
    });
    $$('[data-jump]').forEach((b) => b.addEventListener('click', () => {
      const col = $$('.col', board)[+b.dataset.jump];
      if (col) board.scrollTo({ left: col.offsetLeft - board.offsetLeft, behavior: 'smooth' });
    }));
    board.addEventListener('click', async (e) => {
      const del = e.target.closest('[data-card-delete]');
      if (!del) return;
      e.preventDefault();
      e.stopPropagation();
      const card = del.closest('.kcard');
      const title = $('strong', card).textContent;
      if (!confirm('Excluir “' + title + '”? A linha será apagada da planilha do Google e não dá para desfazer pelo CRM (no Google Sheets, Arquivo > Histórico de versões recupera).')) return;
      card.classList.add('saving');
      try {
        await api('delete_lead', { tab: board.dataset.tab, row: +card.dataset.row, key: card.dataset.key });
        const gone = +card.dataset.row;
        card.remove();
        // as linhas de baixo sobem uma posição na planilha
        $$('.kcard', board).forEach((c) => {
          const r = +c.dataset.row;
          if (r > gone) { c.dataset.row = r - 1; c.href = c.href.replace(/row=\d+/, 'row=' + (r - 1)); }
        });
        counts();
        toast('“' + title + '” excluído da planilha.');
      } catch (err) {
        card.classList.remove('saving');
        toast(err.message, true);
      }
    });
    if (window.Sortable) {
      const isTouch = window.matchMedia('(pointer: coarse)').matches;
      $$('.col-body', board).forEach((body) => {
        new window.Sortable(body, {
          group: 'board', animation: 150, filter: '[data-card-delete]', preventOnFilter: false, delay: isTouch ? 220 : 0, delayOnTouchOnly: true,
          onEnd: async (ev) => {
            if (ev.from === ev.to) return;
            const card = ev.item;
            const status = ev.to.dataset.stage;
            card.classList.add('saving');
            counts();
            try {
              const r = await api('move', { tab: board.dataset.tab, row: +card.dataset.row, key: card.dataset.key, status });
              card.dataset.row = r.row;
              card.href = card.href.replace(/row=\d+/, 'row=' + r.row);
              toast('Status atualizado: ' + (status || 'sem status'));
            } catch (err) {
              ev.from.insertBefore(card, ev.from.children[ev.oldIndex] || null);
              counts();
              toast(err.message, true);
            } finally {
              card.classList.remove('saving');
            }
          },
        });
      });
    }
  }

  // ---------- Lista ----------
  const bulkForm = $('[data-bulk-form]');
  if (bulkForm) {
    const rows = $$('tbody tr', bulkForm);
    const q = $('[data-filter-rows]');
    const st = $('[data-filter-status]');
    const visCount = $('[data-visible-count]');
    const apply = () => {
      const t = norm(q ? q.value : '');
      const s = st ? st.value : '';
      let n = 0;
      rows.forEach((r) => {
        const show = (!t || r.dataset.search.includes(t)) && (!s || r.dataset.status === s);
        r.style.display = show ? '' : 'none';
        if (show) n++;
      });
      if (visCount) visCount.textContent = n;
    };
    q && q.addEventListener('input', apply);
    if (q && q.value) apply();
    st && st.addEventListener('change', apply);
    const bar = $('[data-bulkbar]');
    const upd = () => {
      const n = $$('tbody input[type=checkbox]:checked', bulkForm).length;
      bar.classList.toggle('idle', n === 0);
      $('[data-bulk-hint]', bar).hidden = n > 0;
      $('[data-bulk-n]', bar).hidden = n === 0;
      $$('button', bar).forEach((b) => (b.disabled = n === 0));
      $('[data-selected-count]', bar).textContent = n;
    };
    bulkForm.addEventListener('change', upd);
    const all = $('[data-check-all]');
    all && all.addEventListener('change', () => {
      rows.forEach((r) => { if (r.style.display !== 'none') $('input[type=checkbox]', r).checked = all.checked; });
      upd();
    });
  }

  // ---------- Status na ficha do lead ----------
  const stSel = $('[data-status-select]');
  if (stSel) {
    stSel.addEventListener('change', async () => {
      try {
        await api('move', { tab: stSel.dataset.tab, row: +stSel.dataset.row, key: stSel.dataset.key, status: stSel.value });
        toast('Status atualizado na planilha.');
        setTimeout(() => location.reload(), 600);
      } catch (e) { toast(e.message, true); }
    });
  }

  // ---------- WhatsApp ----------
  const waTpl = $('[data-wa-template]');
  if (waTpl) {
    const ta = $('[data-wa-text]');
    waTpl.addEventListener('change', () => { ta.value = waTpl.value; autogrow(ta); });
  }
  document.addEventListener('click', async (e) => {
    const a = e.target.closest('[data-wa-open]');
    if (!a) return;
    const scope = a.closest('[data-wa-item]') || a.closest('.wa-box') || document;
    const ta = $('[data-wa-text]', scope);
    const text = ta ? ta.value.trim() : '';
    a.href = 'https://wa.me/' + a.dataset.wa + (text ? '?text=' + encodeURIComponent(text) : '');
    let status = '';
    const stq = $('[data-wa-status]');
    if (stq) status = stq.value;
    else if (waTpl && waTpl.selectedOptions[0]) status = waTpl.selectedOptions[0].dataset.status || '';
    let tpl = a.dataset.tpl || '';
    if (!tpl && waTpl && waTpl.value) tpl = waTpl.selectedOptions[0].textContent.trim();
    const state = $('[data-state]', scope);
    try {
      await api('whatsapp', { tab: a.dataset.tab, row: +a.dataset.row, key: a.dataset.key, phone: a.dataset.wa, text, status, template: tpl });
      if (state) { state.textContent = '✔ Registrado'; state.className = 'mail-state ok'; }
      const item = a.closest('[data-wa-item]');
      if (item) item.classList.add('done');
      toast('WhatsApp aberto e registrado na planilha.');
    } catch (err) { toast('WhatsApp aberto, mas não registrou: ' + err.message, true); }
  });

  // ---------- E-mail ----------
  const compose = $('[data-compose]');
  if (compose) {
    const cfg = JSON.parse(compose.dataset.lint || '{}');
    const banned = (cfg.banned || []).map((w) => w.toLowerCase());

    function lint(mail) {
      const body = $('[data-body]', mail).value;
      const subject = $('[data-subject]', mail).value;
      const out = $('[data-lint-out]', mail);
      const sig = body.split(/\n\s*Abraço,/)[0];
      const words = (sig.match(/[\p{L}\p{N}][\p{L}\p{N}'’-]*/gu) || []).length;
      const tags = [];
      const pending = (subject + '\n' + body).match(/\[[^\]\n]{1,1500}\]/g) || [];
      if (pending.length) tags.push(['bad', pending.length + ' trecho(s) entre [colchetes] para completar']);
      if (cfg.max && words > cfg.max) tags.push(['warn', words + ' palavras (máx. ' + cfg.max + ')']);
      else if (cfg.min && mail.dataset.minWords && words < cfg.min) tags.push(['warn', words + ' palavras (mín. ' + cfg.min + ')']);
      else tags.push(['good', words + ' palavras']);
      const low = (subject + ' ' + body).toLowerCase();
      const hits = banned.filter((w) => w && low.includes(w));
      if (hits.length) tags.push(['warn', 'Evitar: ' + hits.join(', ')]);
      const ex = (body.match(/!/g) || []).length;
      if (ex > 1) tags.push(['warn', ex + ' exclamações']);
      out.innerHTML = '';
      tags.forEach(([c, t]) => { const s = document.createElement('span'); s.className = c; s.textContent = t; out.appendChild(s); });
      mail.dataset.pending = pending.length ? '1' : '';
    }
    const mails = $$('[data-mail]', compose);
    mails.forEach((m) => { lint(m); m.addEventListener('input', () => lint(m)); });

    // ---- troca do caso da seção 9 ----
    const casesEl = document.getElementById('cases-data');
    const cases = casesEl ? JSON.parse(casesEl.textContent || '{}') : {};
    compose.addEventListener('change', (e) => {
      const sel = e.target.closest('[data-case]');
      if (!sel) return;
      const mail = sel.closest('[data-mail]');
      const ta = $('[data-body]', mail);
      const old = sel.dataset.caseText || '';
      const neu = sel.value ? (cases[sel.value] || '') : '';
      let text = ta.value;
      if (old && text.includes(old)) {
        text = text.replace(old, neu);
      } else if (!old && neu) {
        // sem caso antes: entra depois da apresentação
        const parts = text.split(/\n\s*\n/);
        parts.splice(Math.min(3, parts.length - 1), 0, neu);
        text = parts.join('\n\n');
      } else if (old) {
        toast('O parágrafo do caso foi editado no texto, então não dá para trocar sozinho. Apague o parágrafo antigo e escolha de novo.', true);
        sel.value = sel.dataset.caseId || '';
        return;
      }
      ta.value = text.replace(/\n{3,}/g, '\n\n').replace(/^\n+/, '');
      sel.dataset.caseText = neu;
      sel.dataset.caseId = sel.value;
      ta.dispatchEvent(new Event('input', { bubbles: true }));
    });
    document.querySelectorAll('[data-case]').forEach((s) => { s.dataset.caseId = s.value; });

    const opts = () => ({
      status: ($('[data-opt-status]', compose) || {}).value || '',
      attachments: $$('[data-opt-att]:checked', compose).map((c) => +c.value),
      seq: [0, 1].map((i) => ({
        tpl: +(($('[data-seq-tpl="' + i + '"]', compose) || {}).value || 0),
        days: +(($('[data-seq-days="' + i + '"]', compose) || {}).value || 0),
      })).filter((s, i, all) => s.tpl && s.days && (i === 0 || all[0].tpl)),
    });
    const caseLabel = (mail) => {
      const s = $('[data-case]', mail);
      return s && s.value ? s.options[s.selectedIndex].text : '';
    };

    // ---- frases prontas ----
    compose.addEventListener('change', (e) => {
      const sel = e.target.closest('[data-snippet]');
      if (!sel || !sel.value) return;
      const mail = sel.closest('[data-mail]');
      const ta = $('[data-body]', mail);
      const text = JSON.parse(sel.dataset.snippets || '{}')[sel.value] || '';
      const slot = ta.value.match(/\[(Contexto do evento|Escreva 2 ou 3 frases|Duas ou três frases)[^\]]*\]/);
      if (slot) {
        ta.value = ta.value.replace(slot[0], text);
      } else {
        const at = ta.selectionStart != null && document.activeElement === ta ? ta.selectionStart : ta.value.search(/\n\s*\n(Anexei|Gostaria|Se fizer|Abraço)/);
        const pos = at >= 0 ? at : ta.value.length;
        ta.value = ta.value.slice(0, pos) + '\n\n' + text + ta.value.slice(pos);
        ta.value = ta.value.replace(/\n{3,}/g, '\n\n');
      }
      sel.value = '';
      ta.dispatchEvent(new Event('input', { bubbles: true }));
      toast('Frase inserida. Ajuste o que quiser.');
    });

    // ---- IA: preenche os [colchetes] ----
    const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
    async function aiFill(mail, quiet) {
      const state = $('[data-state]', mail);
      const btn = $('[data-ai-fill]', mail);
      const sendBtns = $$('[data-send]', mail);
      if (mail.dataset.aiBusy) return false;
      mail.dataset.aiBusy = '1';
      if (btn) btn.disabled = true;
      sendBtns.forEach((b) => (b.disabled = true));
      const t0 = Date.now();
      state.className = 'mail-state busy';
      let waitMsg = '';
      const tick = () => { state.textContent = (waitMsg || '✨ A IA está escrevendo…') + ' ' + Math.round((Date.now() - t0) / 1000) + ' s'; };
      tick();
      const ticker = setInterval(tick, 1000);
      let ok = false;
      for (let attempt = 0; attempt < 2 && !ok; attempt++) {
        try {
          const r = await api('ai_fill', {
            tab: mail.dataset.tab, row: +mail.dataset.row, key: mail.dataset.key, template: mail.dataset.tpl,
            subject: $('[data-subject]', mail).value, body: $('[data-body]', mail).value,
          }, 90000);
          $('[data-subject]', mail).value = r.subject;
          const ta = $('[data-body]', mail);
          ta.value = r.body;
          autogrow(ta);
          lint(mail);
          state.textContent = mail.dataset.pending ? '✨ Preenchido. Complete os [colchetes] que faltam.' : '✨ Preenchido pela IA. Revise antes de enviar.';
          state.className = 'mail-state ' + (mail.dataset.pending ? 'err' : 'ok');
          ok = true;
        } catch (err) {
          if (attempt === 0 && /Limite gratuito|sobrecarregado|demorou/.test(err.message)) {
            waitMsg = 'Gemini ocupado; tentando de novo…';
            await sleep(15000);
            waitMsg = '';
            continue;
          }
          state.textContent = 'IA indisponível agora: complete os [colchetes] à mão.';
          state.title = err.message;
          state.className = 'mail-state err';
          if (!quiet) toast('IA: ' + err.message, true);
          break;
        }
      }
      clearInterval(ticker);
      delete mail.dataset.aiBusy;
      if (btn) btn.disabled = false;
      sendBtns.forEach((b) => (b.disabled = false));
      return ok;
    }
    compose.addEventListener('click', (e) => {
      const b = e.target.closest('[data-ai-fill]');
      if (b) aiFill(b.closest('[data-mail]'), false);
    });
    if (compose.dataset.aiAuto) {
      (async () => {
        const todo = mails.filter((m) => m.dataset.pending);
        for (let i = 0; i < todo.length; i++) {
          await aiFill(todo[i], true);
          if (i < todo.length - 1) await sleep(4000);
        }
      })();
    }

    // Confere antes de pedir confirmação, para o aviso não passar despercebido.
    function precheck(mail) {
      lint(mail);
      if (!$('[data-to]', mail).value.trim()) return { msg: 'Falta o e-mail do destinatário.', field: $('[data-to]', mail) };
      if (mail.dataset.pending) {
        const body = $('[data-body]', mail);
        const subj = $('[data-subject]', mail);
        const inSubj = /\[[^\]\n]{1,1500}\]/.test(subj.value);
        const first = (inSubj ? subj.value : body.value).match(/\[[^\]\n]{1,1500}\]/);
        return {
          msg: 'Ainda há trechos entre [colchetes] para completar (' + (inSubj ? 'no assunto' : 'na mensagem') + '). Substitua cada um pelo texto final, sem os colchetes, e envie de novo.',
          field: inSubj ? subj : body, sel: first ? [first.index, first.index + first[0].length] : null,
        };
      }
      return null;
    }
    function showProblem(mail, p) {
      toast(p.msg, true);
      const state = $('[data-state]', mail);
      if (state) { state.textContent = p.msg; state.className = 'mail-state err'; }
      if (p.field) {
        p.field.scrollIntoView({ behavior: 'smooth', block: 'center' });
        p.field.focus();
        if (p.sel && p.field.setSelectionRange) p.field.setSelectionRange(p.sel[0], p.sel[1]);
      }
    }

    async function submit(mail, mode) {
      const state = $('[data-state]', mail);
      if (mail.dataset.done) return true;
      const to = $('[data-to]', mail).value.trim();
      if (!to) { state.textContent = 'Sem destinatário'; state.className = 'mail-state err'; return false; }
      if (mail.dataset.pending) { state.textContent = 'Complete os [colchetes]'; state.className = 'mail-state err'; return false; }
      state.textContent = mode === 'send' ? 'Enviando…' : 'Criando rascunho…';
      state.className = 'mail-state busy';
      const reply = $('[data-reply]', mail);
      try {
        await api('email', Object.assign({
          tab: mail.dataset.tab, row: +mail.dataset.row, key: mail.dataset.key, mode, to,
          subject: $('[data-subject]', mail).value, body: $('[data-body]', mail).value,
          reply: reply ? reply.checked : false, template: mail.dataset.tpl, case_label: caseLabel(mail),
          save_email: !!($('[data-save-email]', mail) || {}).checked,
        }, opts()));
        state.textContent = mode === 'send' ? '✔ Enviado' : '✔ Rascunho no Gmail';
        state.className = 'mail-state ok';
        mail.dataset.done = '1';
        mail.classList.add('done');
        $$('button', mail).forEach((b) => (b.disabled = true));
        return true;
      } catch (err) {
        state.textContent = err.message;
        state.className = 'mail-state err';
        return false;
      }
    }

    compose.addEventListener('click', async (e) => {
      const one = e.target.closest('[data-send]');
      if (one) {
        const mail = one.closest('[data-mail]');
        const mode = one.dataset.send;
        const problem = precheck(mail);
        if (problem) { showProblem(mail, problem); return; }
        if (mode === 'send' && !confirm('Enviar este e-mail agora para ' + $('[data-to]', mail).value.trim() + '?')) return;
        one.disabled = true;
        const ok = await submit(mail, mode);
        if (!ok) { one.disabled = false; toast('Não foi enviado: ' + $('[data-state]', mail).textContent, true); }
        else toast(mode === 'send' ? 'E-mail enviado e registrado na planilha.' : 'Rascunho salvo no Gmail.');
        return;
      }
      const all = e.target.closest('[data-send-all]');
      if (all) {
        const mode = all.dataset.sendAll;
        const ready = mails.filter((m) => !m.dataset.done);
        const blocked = ready.filter((m) => m.dataset.pending || !$('[data-to]', m).value.trim()).length;
        const n = ready.length - blocked;
        if (!n) return toast('Nenhum e-mail pronto. Complete os [colchetes] e os destinatários.', true);
        const verb = mode === 'send' ? 'Enviar' : 'Criar como rascunho';
        if (!confirm(verb + ' ' + n + ' e-mail(s)?' + (blocked ? ' (' + blocked + ' fica(m) de fora por pendência)' : ''))) return;
        $$('[data-send-all]', compose).forEach((b) => (b.disabled = true));
        const bar = $('[data-progress]', compose);
        bar.hidden = false;
        let done = 0, okN = 0;
        for (const m of ready) {
          if (m.dataset.pending || !$('[data-to]', m).value.trim()) { submit(m, mode); done++; continue; }
          m.scrollIntoView({ behavior: 'smooth', block: 'center' });
          if (await submit(m, mode)) okN++;
          done++;
          $('div', bar).style.width = Math.round((done / ready.length) * 100) + '%';
          if (mode === 'send' && done < ready.length) await new Promise((r) => setTimeout(r, 3000));
        }
        $$('[data-send-all]', compose).forEach((b) => (b.disabled = false));
        toast(okN + ' de ' + n + ' concluído(s).', okN < n);
      }
    });

    // ---- agendar envio ----
    async function schedule(mail, when, pos, batch) {
      const state = $('[data-state]', mail);
      if (mail.dataset.done) return true;
      const to = $('[data-to]', mail).value.trim();
      if (!to) { state.textContent = 'Sem destinatário'; state.className = 'mail-state err'; return false; }
      if (mail.dataset.pending) { state.textContent = 'Complete os [colchetes]'; state.className = 'mail-state err'; return false; }
      const reply = $('[data-reply]', mail);
      try {
        const r = await api('schedule_email', Object.assign({
          tab: mail.dataset.tab, row: +mail.dataset.row, key: mail.dataset.key, to, send_at: when, pos, batch,
          subject: $('[data-subject]', mail).value, body: $('[data-body]', mail).value,
          reply: reply ? reply.checked : false, template: mail.dataset.tpl, case_label: caseLabel(mail),
          save_email: !!($('[data-save-email]', mail) || {}).checked,
        }, opts()));
        state.textContent = '🕒 Agendado para ' + r.send_at;
        state.className = 'mail-state ok';
        mail.dataset.done = '1';
        mail.classList.add('done');
        $$('button', mail).forEach((b) => (b.disabled = true));
        return true;
      } catch (err) {
        state.textContent = err.message;
        state.className = 'mail-state err';
        return false;
      }
    }
    function schedWhen(scope) {
      const d = $('[data-sched-date]', scope).value;
      const t = $('[data-sched-time]', scope).value || '09:00';
      if (!d) { toast('Escolha a data do envio.', true); return null; }
      const when = new Date(d + 'T' + t);
      if (when.getTime() < Date.now() - 60000) { toast('Escolha um horário no futuro.', true); return null; }
      return d + ' ' + t;
    }
    compose.addEventListener('click', async (e) => {
      const tog = e.target.closest('[data-schedule-toggle]');
      if (tog) {
        const row = $('[data-schedule-row]', tog.closest('[data-mail], .sticky-bulk'));
        row.hidden = !row.hidden;
        if (!row.hidden) $('[data-sched-date]', row).focus();
        return;
      }
      const one = e.target.closest('[data-schedule-confirm]');
      if (one) {
        const mail = one.closest('[data-mail]');
        const problem = precheck(mail);
        if (problem) { showProblem(mail, problem); return; }
        const when = schedWhen(one.closest('[data-schedule-row]'));
        if (!when) return;
        one.disabled = true;
        if (await schedule(mail, when, 0, '')) {
          toast('E-mail agendado. Ele aparece em Envios até sair.');
          $('[data-schedule-row]', mail).hidden = true;
        } else { one.disabled = false; toast('Não foi agendado: ' + $('[data-state]', mail).textContent, true); }
        return;
      }
      const all = e.target.closest('[data-schedule-all]');
      if (all) {
        const when = schedWhen(all.closest('[data-schedule-row]'));
        if (!when) return;
        const ready = mails.filter((m) => !m.dataset.done && !m.dataset.pending && $('[data-to]', m).value.trim());
        const blocked = mails.filter((m) => !m.dataset.done).length - ready.length;
        if (!ready.length) return toast('Nenhum e-mail pronto. Complete os [colchetes] e os destinatários.', true);
        if (!confirm('Agendar ' + ready.length + ' e-mail(s) a partir de ' + when.split(' ')[0].split('-').reverse().join('/') + ' ' + when.split(' ')[1] + '?' + (blocked ? ' (' + blocked + ' fica(m) de fora por pendência)' : ''))) return;
        all.disabled = true;
        const batch = 'b' + Date.now();
        let okN = 0;
        for (let i = 0; i < ready.length; i++) { if (await schedule(ready[i], when, i, batch)) okN++; }
        all.disabled = false;
        toast(okN + ' de ' + ready.length + ' agendado(s). Acompanhe em Envios.', okN < ready.length);
      }
    });
  }

  // ---------- Convite no LinkedIn (nota pronta + perfil em um clique) ----------
  async function copyText(text, area) {
    try { await navigator.clipboard.writeText(text); return true; } catch (e) { /* sem permissão: tenta o modo antigo */ }
    try { area.focus(); area.select(); return document.execCommand('copy'); } catch (e) { return false; }
  }
  document.addEventListener('click', (ev) => {
    const btn = ev.target.closest('[data-li-invite]');
    if (!btn) return;
    const li = btn.closest('li');
    let box = li.querySelector('.li-invite');
    if (box) { box.remove(); return; }
    const LIMIT = 200;
    box = document.createElement('div');
    box.className = 'li-invite stack';
    box.innerHTML = '<textarea rows="6"></textarea>'
      + '<p class="small muted"><span data-li-count></span> · Limite do LinkedIn na conta gratuita: ' + LIMIT + ' caracteres.</p>'
      + '<div class="row-actions"><button type="button" class="btn btn-primary btn-sm" data-li-go>Copiar nota e abrir o perfil</button>'
      + '<button type="button" class="btn btn-sm" data-li-done>Registrar convite enviado</button></div>'
      + '<p class="small muted">No LinkedIn: Conectar → Adicionar nota → Ctrl+V → Enviar. Confira se é a pessoa certa (cargo e empresa) antes de enviar.</p>';
    li.appendChild(box);
    const area = $('textarea', box);
    const count = $('[data-li-count]', box);
    area.value = btn.dataset.note || '';
    const upd = () => {
      const n = area.value.length;
      count.textContent = n + ' caractere(s)';
      count.className = n > LIMIT ? 'warn-text' : '';
    };
    area.addEventListener('input', upd);
    upd();
    $('[data-li-go]', box).addEventListener('click', async () => {
      const ok = await copyText(area.value, area);
      window.open(btn.dataset.url, '_blank', 'noopener');
      toast(ok ? 'Nota copiada. No LinkedIn, cole em "Adicionar nota".' : 'Não consegui copiar sozinho: selecione o texto e copie.', !ok);
    });
    $('[data-li-done]', box).addEventListener('click', async (e) => {
      const b = e.currentTarget;
      b.disabled = true;
      try {
        await api('linkedin', { tab: btn.dataset.tab, row: +btn.dataset.row, key: btn.dataset.key, name: btn.dataset.name, text: area.value });
        toast('Convite registrado no histórico do lead.');
        btn.textContent = '✓ Convidado';
        box.remove();
      } catch (err) { b.disabled = false; toast(err.message, true); }
    });
  });

  // ---------- Edição de modelo ----------
  const ch = $('[data-channel]');
  if (ch) {
    const upd = () => $$('[data-email-only]').forEach((el) => (el.style.display = ch.value === 'email' ? '' : 'none'));
    ch.addEventListener('change', upd);
    upd();
  }
})();
