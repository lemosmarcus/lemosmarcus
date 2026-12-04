// Clip Studio – interface (JS puro, sem build)

const $ = (sel, root = document) => root.querySelector(sel);
const $$ = (sel, root = document) => [...root.querySelectorAll(sel)];
const esc = (s) =>
  String(s ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[c]);

const STATUS = {
  queued: ["Na fila", "busy"],
  downloading: ["Preparando vídeo", "busy"],
  transcribing: ["Transcrevendo", "busy"],
  analyzing: ["Claude analisando", "busy"],
  ready: ["Pronto", "ready"],
  error: ["Erro", "error"],
};
const TRANSITIONS = [
  ["cut", "Corte seco"],
  ["fade", "Fade"],
  ["slide", "Deslizar"],
  ["wipe", "Wipe"],
  ["flip", "Flip"],
  ["clock-wipe", "Relógio"],
];
const PLATFORMS = [
  ["youtube", "YouTube Shorts"],
  ["instagram", "Instagram Reels"],
  ["tiktok", "TikTok"],
];

const fmtTime = (ms) => {
  const s = Math.max(0, ms / 1000);
  const m = Math.floor(s / 60);
  return `${m}:${(s % 60).toFixed(1).padStart(4, "0")}`;
};
const parseTime = (str) => {
  const parts = String(str).trim().split(":").map(Number);
  if (parts.some(isNaN)) return NaN;
  return Math.round(parts.reduce((acc, p) => acc * 60 + p, 0) * 1000);
};
const clipDuration = (c) => c.segments.reduce((a, s) => a + (s.endMs - s.startMs), 0);

async function api(path, opts = {}) {
  const res = await fetch(`/api${path}`, {
    ...opts,
    headers: opts.body && !(opts.body instanceof FormData) ? { "Content-Type": "application/json" } : undefined,
    body: opts.body && !(opts.body instanceof FormData) ? JSON.stringify(opts.body) : opts.body,
  });
  if (res.status === 401 && path !== "/me") {
    showLogin();
    throw new Error("Sessão expirada");
  }
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(data.error || `Erro ${res.status}`);
  return data;
}

let me = null;
let pollTimer = null;
const stopPolling = () => clearTimeout(pollTimer);

// ---------------- Login ----------------

function showLogin() {
  stopPolling();
  $("#app").classList.add("hidden");
  $("#login").classList.remove("hidden");
  $("#password").focus();
}

$("#loginForm").addEventListener("submit", async (e) => {
  e.preventDefault();
  $("#loginError").textContent = "";
  try {
    const res = await fetch("/api/login", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ password: $("#password").value }),
    });
    const data = await res.json();
    if (!res.ok) throw new Error(data.error);
    $("#password").value = "";
    boot();
  } catch (err) {
    $("#loginError").textContent = err.message;
  }
});

$("#logout").addEventListener("click", async () => {
  await fetch("/api/logout", { method: "POST" });
  showLogin();
});

async function boot() {
  try {
    me = await api("/me");
  } catch {
    return showLogin();
  }
  $("#login").classList.add("hidden");
  $("#app").classList.remove("hidden");
  $("#logout").classList.toggle("hidden", !!me.localMode);
  updateKeyBanner();
  route();
}

function updateKeyBanner() {
  $("#keyBanner").classList.toggle("hidden", !!me?.hasApiKey || location.hash === "#/settings");
}

// ---------------- Rotas ----------------

window.addEventListener("hashchange", route);
function route() {
  stopPolling();
  const hash = location.hash.slice(1) || "/";
  const m = hash.match(/^\/job\/([a-z0-9]+)/);
  if (m) return renderJob(m[1]);
  updateKeyBanner();
  if (hash === "/library") return renderLibrary();
  if (hash === "/settings") return renderSettings();
  renderHome();
}

// ---------------- Início ----------------

function renderHome() {
  const view = $("#view");
  view.replaceChildren($("#tpl-home").content.cloneNode(true));
  const form = $("#newJob");
  const drop = $("#drop");
  const fileInput = $('input[name="file"]', form);

  const setFile = (f) => {
    const dt = new DataTransfer();
    if (f) dt.items.add(f);
    fileInput.files = dt.files;
    $("#dropText").textContent = f ? `📹 ${f.name} (${(f.size / 1e6).toFixed(0)} MB)` : "Arraste um vídeo aqui ou clique para escolher";
  };
  fileInput.addEventListener("change", () => setFile(fileInput.files[0]));
  drop.addEventListener("dragover", (e) => (e.preventDefault(), drop.classList.add("over")));
  drop.addEventListener("dragleave", () => drop.classList.remove("over"));
  drop.addEventListener("drop", (e) => {
    e.preventDefault();
    drop.classList.remove("over");
    setFile(e.dataTransfer.files[0]);
  });

  form.addEventListener("submit", (e) => {
    e.preventDefault();
    $("#newJobError").textContent = "";
    const fd = new FormData(form);
    fd.set("showCaptions", form.showCaptions.checked ? "true" : "false");
    if (!fileInput.files.length) fd.delete("file");
    if (!fd.get("file") && !fd.get("url")) return ($("#newJobError").textContent = "Escolha um vídeo ou cole um link do YouTube.");

    // XHR para mostrar o progresso do upload
    const xhr = new XMLHttpRequest();
    const bar = $("#uploadProgress");
    bar.classList.remove("hidden");
    xhr.upload.onprogress = (ev) => ev.lengthComputable && ($("div", bar).style.width = `${(ev.loaded / ev.total) * 100}%`);
    xhr.onload = () => {
      bar.classList.add("hidden");
      const data = JSON.parse(xhr.responseText || "{}");
      if (xhr.status >= 400) return ($("#newJobError").textContent = data.error || "Falha no envio");
      location.hash = `#/job/${data.id}`;
    };
    xhr.onerror = () => ($("#newJobError").textContent = "Falha de rede no envio");
    xhr.open("POST", "/api/jobs");
    xhr.send(fd);
  });

  const loadList = async () => {
    const jobs = await api("/jobs");
    const list = $("#jobList");
    if (!list) return;
    list.innerHTML = jobs.length
      ? jobs
          .map((j) => {
            const [label, cls] = STATUS[j.status] ?? [j.status, ""];
            const pct = ["ready", "error"].includes(j.status) ? "" : ` ${Math.round(j.progress * 100)}%`;
            return `<a class="job" href="#/job/${j.id}">
              <div><div class="title">${esc(j.title || j.source.url || "Sem título")}</div>
              <div class="muted small">${new Date(j.createdAt).toLocaleString("pt-BR")} · ${j.clipCount} cortes · ${j.rendered} prontos</div></div>
              <span class="badge ${cls}">${label}${pct}</span></a>`;
          })
          .join("")
      : '<p class="muted">Nenhum projeto ainda.</p>';
    if (jobs.some((j) => !["ready", "error"].includes(j.status))) pollTimer = setTimeout(loadList, 3000);
  };
  loadList();
}

// ---------------- Biblioteca ----------------

async function renderLibrary() {
  const view = $("#view");
  view.replaceChildren($("#tpl-library").content.cloneNode(true));
  const draw = (tracks) => {
    $("#trackList").innerHTML = tracks.length
      ? tracks
          .map(
            (t) => `<div class="track"><div><b>${esc(t.name)}</b><div class="muted small">${t.kind === "sfx" ? "Efeito" : "Música"} · ${esc(t.mood)}</div></div>
            <audio controls preload="none" src="/api/library/${t.id}/file"></audio>
            <button class="small danger" data-del="${t.id}">Remover</button></div>`,
          )
          .join("")
      : '<p class="muted">Nenhum áudio cadastrado. Sem músicas, os cortes saem só com o áudio original.</p>';
  };
  draw(await api("/library"));
  $("#trackList").addEventListener("click", async (e) => {
    const id = e.target.dataset.del;
    if (!id || !confirm("Remover este áudio?")) return;
    await api(`/library/${id}`, { method: "DELETE" });
    draw(await api("/library"));
  });
  $("#trackForm").addEventListener("submit", async (e) => {
    e.preventDefault();
    const tracks = await api("/library", { method: "POST", body: new FormData(e.target) });
    e.target.reset();
    draw(tracks);
  });
}

// ---------------- Configurações ----------------

async function renderSettings() {
  me = await api("/me");
  $("#view").replaceChildren($("#tpl-settings").content.cloneNode(true));
  const form = $("#settingsForm");
  form.whisperModel.innerHTML = me.whisperModels
    .map((m) => `<option value="${m}" ${m === me.whisperModel ? "selected" : ""}>${m}</option>`)
    .join("");
  $("#keyStatus").textContent = me.apiKeyFromEnv
    ? "✅ Chave definida no arquivo .env."
    : me.hasApiKey
      ? "✅ Chave já configurada. Para trocar, cole uma nova."
      : "⚠️ Nenhuma chave configurada ainda.";
  form.addEventListener("submit", async (e) => {
    e.preventDefault();
    $("#settingsMsg").textContent = "";
    try {
      await api("/settings", {
        method: "POST",
        body: { anthropicApiKey: form.anthropicApiKey.value, whisperModel: form.whisperModel.value },
      });
      form.anthropicApiKey.value = "";
      me = await api("/me");
      $("#settingsMsg").textContent = "Salvo! ✅";
      $("#keyStatus").textContent = me.hasApiKey ? "✅ Chave configurada." : "⚠️ Nenhuma chave configurada ainda.";
    } catch (err) {
      $("#settingsMsg").textContent = err.message;
    }
  });
}

// ---------------- Projeto ----------------

let state = { job: null, lines: [], tracks: [], selection: null, dirty: new Set() };

async function renderJob(id) {
  const view = $("#view");
  view.innerHTML = '<p class="muted">Carregando…</p>';
  state = { job: null, lines: [], tracks: await api("/library"), selection: null, dirty: new Set() };
  await refreshJob(id, true);
}

async function refreshJob(id, full = false) {
  if (!location.hash.startsWith(`#/job/${id}`)) return;
  let job;
  try {
    job = await api(`/jobs/${id}`);
  } catch (e) {
    $("#view").innerHTML = `<p class="error">${esc(e.message)}</p>`;
    return;
  }
  const prev = state.job;
  state.job = job;
  if (!state.lines.length && ["analyzing", "ready"].includes(job.status)) {
    state.lines = await api(`/jobs/${id}/transcript`);
    full = true;
  }
  const clipIdsChanged = !prev || prev.clips.map((c) => c.id).join() !== job.clips.map((c) => c.id).join();
  if (full || !prev || prev.status !== job.status || (clipIdsChanged && !state.dirty.size)) drawJob();
  else {
    drawHead();
    job.clips.forEach(drawClipStatus);
  }
  const busy = !["ready", "error"].includes(job.status) ||
    job.clips.some((c) => ["queued", "rendering"].includes(c.render.status) || Object.values(c.publish).some((p) => p.status === "publishing"));
  if (busy) pollTimer = setTimeout(() => refreshJob(id), 2500);
}

function drawJob() {
  const { job } = state;
  $("#view").innerHTML = `
    <div class="job-head" id="jobHead"></div>
    <div class="project">
      <div class="left">
        <div class="card">
          ${job.videoFile ? `<video id="source" controls preload="metadata" src="/api/jobs/${job.id}/source"></video>` : '<p class="muted">O vídeo aparece aqui depois de preparado.</p>'}
        </div>
        <div class="card">
          <div class="actions" style="justify-content:space-between;margin-bottom:8px">
            <h3 style="margin:0">Transcrição</h3>
            <div class="actions">
              <a class="small" href="/api/jobs/${job.id}/transcript/txt">.txt</a>
              <a class="small" href="/api/jobs/${job.id}/transcript/srt">.srt</a>
            </div>
          </div>
          <p class="muted small">Clique numa frase para ir até ela. Shift+clique seleciona um intervalo para criar um corte manual.</p>
          <div class="transcript" id="transcript">
            ${state.lines.length ? state.lines.map((l, i) => `<div class="line" data-i="${i}"><span class="t">${fmtTime(l.startMs)}</span><span>${esc(l.text)}</span></div>`).join("") : '<p class="muted">Aguardando a transcrição…</p>'}
          </div>
          <div class="actions hidden" id="selActions" style="margin-top:8px">
            <span class="muted small" id="selInfo"></span>
            <button class="small primary" id="makeClip">Criar corte com a seleção</button>
            <button class="small ghost" id="clearSel">Limpar</button>
          </div>
        </div>
      </div>
      <div>
        <div class="clips" id="clips"></div>
      </div>
    </div>`;
  drawHead();
  drawClips();
  bindTranscript();
}

function drawHead() {
  const { job } = state;
  const [label, cls] = STATUS[job.status] ?? [job.status, ""];
  const busy = !["ready", "error"].includes(job.status);
  $("#jobHead").innerHTML = `
    <div style="flex:1;min-width:280px">
      <h2>${esc(job.title || job.source.url || "Projeto")}</h2>
      <div class="actions"><span class="badge ${cls}">${label}</span><span class="muted small">${esc(job.message || "")}</span></div>
      ${busy ? `<div class="progress" style="margin-top:8px;max-width:420px"><div style="width:${Math.round(job.progress * 100)}%"></div></div>` : ""}
      ${job.error ? `<p class="error">${esc(job.error)}</p>` : ""}
      ${job.summary ? `<p class="muted" style="max-width:800px">${esc(job.summary)}</p>` : ""}
    </div>
    <div class="actions">
      ${job.status === "error" ? '<button id="retry">Tentar novamente</button>' : ""}
      <button id="reanalyze" ${job.status !== "ready" ? "disabled" : ""}>✨ Pedir novos cortes</button>
      <button id="renderAll" class="primary" ${!job.clips.length ? "disabled" : ""}>Renderizar todos</button>
      <button id="delJob" class="ghost danger">Excluir projeto</button>
    </div>`;
  $("#retry")?.addEventListener("click", async () => {
    await api(`/jobs/${job.id}/retry`, { method: "POST" });
    refreshJob(job.id, true);
  });
  $("#reanalyze").addEventListener("click", async () => {
    const instructions = prompt(
      "Instruções para o Claude (opcional). Os cortes já renderizados são mantidos; as demais sugestões são substituídas.",
      job.options.instructions || "",
    );
    if (instructions === null) return;
    await api(`/jobs/${job.id}/reanalyze`, { method: "POST", body: { instructions } });
    refreshJob(job.id, true);
  });
  $("#renderAll").addEventListener("click", async () => {
    await api(`/jobs/${job.id}/render-all`, { method: "POST" });
    refreshJob(job.id);
  });
  $("#delJob").addEventListener("click", async () => {
    if (!confirm("Excluir o projeto, o vídeo e todos os cortes?")) return;
    await api(`/jobs/${job.id}`, { method: "DELETE" });
    location.hash = "#/";
  });
}

// ----- transcrição / seleção -----

function bindTranscript() {
  const box = $("#transcript");
  const video = $("#source");
  if (!box) return;
  let anchor = null;
  box.addEventListener("click", (e) => {
    const el = e.target.closest(".line");
    if (!el) return;
    const i = Number(el.dataset.i);
    if (e.shiftKey && anchor !== null) {
      state.selection = [Math.min(anchor, i), Math.max(anchor, i)];
    } else {
      anchor = i;
      state.selection = [i, i];
      if (video) {
        video.currentTime = state.lines[i].startMs / 1000;
        video.play().catch(() => {});
      }
    }
    drawSelection();
  });
  $("#clearSel").addEventListener("click", () => {
    state.selection = null;
    drawSelection();
  });
  $("#makeClip").addEventListener("click", async () => {
    const [a, b] = state.selection;
    const seg = { startMs: Math.max(0, state.lines[a].startMs - 150), endMs: state.lines[b].endMs + 300 };
    await api(`/jobs/${state.job.id}/clips`, { method: "POST", body: { segments: [seg], title: state.lines[a].text.slice(0, 80) } });
    state.selection = null;
    refreshJob(state.job.id, true);
  });
  if (video) {
    video.addEventListener("timeupdate", () => {
      const ms = video.currentTime * 1000;
      const idx = state.lines.findIndex((l) => ms >= l.startMs && ms < l.endMs);
      $$(".line.now", box).forEach((x) => x.classList.remove("now"));
      if (idx >= 0) $(`.line[data-i="${idx}"]`, box)?.classList.add("now");
      if (segmentStop !== null && ms >= segmentStop) {
        video.pause();
        segmentStop = null;
      }
    });
  }
}

function drawSelection() {
  $$("#transcript .line").forEach((el) => {
    const i = Number(el.dataset.i);
    el.classList.toggle("sel", !!state.selection && i >= state.selection[0] && i <= state.selection[1]);
  });
  const box = $("#selActions");
  if (!state.selection) return box.classList.add("hidden");
  const [a, b] = state.selection;
  box.classList.remove("hidden");
  $("#selInfo").textContent = `${b - a + 1} frase(s) · ${((state.lines[b].endMs - state.lines[a].startMs) / 1000).toFixed(1)} s`;
}

let segmentStop = null;
function previewSegment(seg) {
  const video = $("#source");
  if (!video) return;
  video.currentTime = seg.startMs / 1000;
  segmentStop = seg.endMs;
  video.play().catch(() => {});
  video.scrollIntoView({ behavior: "smooth", block: "center" });
}

// ----- cortes -----

function drawClips() {
  const { job } = state;
  const box = $("#clips");
  if (!job.clips.length) {
    box.innerHTML = `<div class="card muted">${job.status === "ready" ? "Nenhum corte. Selecione frases na transcrição ou peça novos cortes ao Claude." : "Os cortes sugeridos pelo Claude aparecem aqui."}</div>`;
    return;
  }
  box.innerHTML = "";
  job.clips.forEach((c) => box.appendChild(clipCard(c)));
}

function trackOptions(kind, selected) {
  const opts = state.tracks.filter((t) => t.kind === kind);
  return `<option value="">Nenhum</option>${opts.map((t) => `<option value="${t.id}" ${t.id === selected ? "selected" : ""}>${esc(t.name)} (${esc(t.mood)})</option>`).join("")}`;
}

function clipCard(clip) {
  const el = document.createElement("div");
  el.className = "card clip";
  el.dataset.clip = clip.id;
  const s = clip.settings;
  el.innerHTML = `
    <div class="fields">
      <div class="actions" style="justify-content:space-between">
        <div class="actions">${clip.score ? `<span class="score">${clip.score}/10</span>` : ""}<span class="muted small" data-dur></span></div>
        <button class="small ghost danger" data-act="delete">Excluir</button>
      </div>
      <input class="clip-title" data-f="title" value="${esc(clip.title)}" />
      ${clip.reason ? `<p class="muted small" style="margin:0">💡 ${esc(clip.reason)}</p>` : ""}
      <label>Gancho (texto nos 3 primeiros segundos)<input data-f="hook" value="${esc(clip.hook)}" placeholder="Sem gancho" /></label>
      <div><div class="muted small" style="margin-bottom:6px">Trechos (início → fim no vídeo original)</div><div class="segs" data-segs></div>
        <button class="small" data-act="addseg" style="margin-top:6px">+ Trecho</button></div>
      <details>
        <summary>Visual, legenda e áudio</summary>
        <div>
          <div class="row">
            <label class="check"><input type="checkbox" data-s="showCaptions" ${s.showCaptions ? "checked" : ""}/> Legendas</label>
            <label>Estilo<select data-s="captionStyle">
              ${[["karaoke", "Karaokê"], ["bold", "Caixa alta"], ["minimal", "Discreta"]].map(([v, l]) => `<option value="${v}" ${s.captionStyle === v ? "selected" : ""}>${l}</option>`).join("")}
            </select></label>
            <label>Cor de destaque<input type="color" data-s="highlightColor" value="${s.highlightColor}" /></label>
          </div>
          <label>Palavras em destaque (separadas por vírgula)<input data-f="emphasisWords" value="${esc(clip.emphasisWords.join(", "))}" /></label>
          <div class="row">
            <label>Layout<select data-s="layout">
              <option value="blur" ${s.layout === "blur" ? "selected" : ""}>Inteiro + fundo desfocado</option>
              <option value="fill" ${s.layout === "fill" ? "selected" : ""}>Preencher a tela</option>
            </select></label>
            <label>Enquadramento (modo preencher)<input type="range" min="0" max="1" step="0.05" data-s="focusX" value="${s.focusX}" /></label>
          </div>
          <div class="row">
            <label>Música de fundo${clip.musicMood && clip.musicMood !== "none" ? ` · sugestão: ${esc(clip.musicMood)}` : ""}<select data-s="musicTrackId">${trackOptions("music", s.musicTrackId)}</select></label>
            <label>Volume da música<input type="range" min="0" max="0.5" step="0.01" data-s="musicVolume" value="${s.musicVolume}" /></label>
          </div>
          <div class="row">
            <label>Efeito nas transições<select data-s="sfxTrackId">${trackOptions("sfx", s.sfxTrackId)}</select></label>
            <label>Duração da transição (quadros)<input type="number" min="4" max="30" data-s="transitionFrames" value="${s.transitionFrames}" /></label>
          </div>
        </div>
      </details>
      <details>
        <summary>Texto para as redes sociais</summary>
        <div>
          <textarea rows="3" data-f="socialCaption">${esc(clip.socialCaption)}</textarea>
          <input data-f="hashtags" value="${esc(clip.hashtags.join(" "))}" placeholder="#hashtags" />
        </div>
      </details>
      <div class="actions">
        <button data-act="save" disabled>Salvar alterações</button>
        <button class="primary" data-act="render">Renderizar</button>
        <span class="error small" data-err></span>
      </div>
    </div>
    <div class="preview">
      <div class="phone" data-phone></div>
      <div class="progress hidden" data-rprog><div></div></div>
      <div class="actions" data-dl></div>
      <div class="pub" data-pub></div>
    </div>`;

  const local = structuredClone(clip);
  const markDirty = () => {
    state.dirty.add(clip.id);
    $('[data-act="save"]', el).disabled = false;
  };

  const drawSegs = () => {
    const box = $("[data-segs]", el);
    box.innerHTML = local.segments
      .map(
        (sg, i) => `${i > 0 ? `<div class="trans">↳ transição <select data-tr="${i - 1}">${TRANSITIONS.map(([v, l]) => `<option value="${v}" ${local.transitions[i - 1] === v ? "selected" : ""}>${l}</option>`).join("")}</select></div>` : ""}
        <div class="seg"><span class="muted">${i + 1}</span>
          <input data-seg="${i}" data-k="startMs" value="${fmtTime(sg.startMs)}" />
          <input data-seg="${i}" data-k="endMs" value="${fmtTime(sg.endMs)}" />
          <button class="small" data-play="${i}" title="Ouvir este trecho">▶</button>
          <button class="small ghost" data-rmseg="${i}" ${local.segments.length < 2 ? "disabled" : ""} title="Remover trecho">✕</button></div>`,
      )
      .join("");
    $("[data-dur]", el).textContent = `${(clipDuration(local) / 1000).toFixed(1)} s`;
  };
  drawSegs();

  el.addEventListener("input", (e) => {
    const t = e.target;
    if (t.dataset.f) {
      const v = t.value;
      local[t.dataset.f] =
        t.dataset.f === "emphasisWords" ? v.split(",").map((x) => x.trim()).filter(Boolean)
        : t.dataset.f === "hashtags" ? v.split(/\s+/).filter(Boolean)
        : v;
    } else if (t.dataset.s) {
      const k = t.dataset.s;
      local.settings[k] =
        t.type === "checkbox" ? t.checked
        : t.type === "range" || t.type === "number" ? Number(t.value)
        : k.endsWith("TrackId") ? t.value || null
        : t.value;
    } else if (t.dataset.tr) {
      local.transitions[Number(t.dataset.tr)] = t.value;
    } else if (t.dataset.seg) {
      const ms = parseTime(t.value);
      if (!isNaN(ms)) local.segments[Number(t.dataset.seg)][t.dataset.k] = ms;
      $("[data-dur]", el).textContent = `${(clipDuration(local) / 1000).toFixed(1)} s`;
    } else return;
    markDirty();
  });

  const save = async () => {
    $("[data-err]", el).textContent = "";
    const body = {
      title: local.title,
      hook: local.hook,
      socialCaption: local.socialCaption,
      hashtags: local.hashtags,
      emphasisWords: local.emphasisWords,
      segments: local.segments,
      transitions: local.transitions,
      settings: local.settings,
    };
    const updated = await api(`/jobs/${state.job.id}/clips/${clip.id}`, { method: "PATCH", body });
    Object.assign(clip, updated);
    state.dirty.delete(clip.id);
    $('[data-act="save"]', el).disabled = true;
    drawClipStatus(clip);
  };

  el.addEventListener("click", async (e) => {
    const t = e.target.closest("button");
    if (!t) return;
    try {
      if (t.dataset.play) return previewSegment(local.segments[Number(t.dataset.play)]);
      if (t.dataset.rmseg) {
        const i = Number(t.dataset.rmseg);
        local.segments.splice(i, 1);
        local.transitions.splice(Math.max(0, i - 1), 1);
        drawSegs();
        return markDirty();
      }
      switch (t.dataset.act) {
        case "addseg": {
          const last = local.segments[local.segments.length - 1];
          local.segments.push({ startMs: last.endMs + 1000, endMs: last.endMs + 6000 });
          local.transitions.push("fade");
          drawSegs();
          return markDirty();
        }
        case "save":
          return await save();
        case "render":
          if (state.dirty.has(clip.id)) await save();
          await api(`/jobs/${state.job.id}/clips/${clip.id}/render`, { method: "POST" });
          clip.render = { status: "queued", progress: 0 };
          drawClipStatus(clip);
          stopPolling();
          return refreshJob(state.job.id);
        case "delete":
          if (!confirm("Excluir este corte?")) return;
          await api(`/jobs/${state.job.id}/clips/${clip.id}`, { method: "DELETE" });
          state.dirty.delete(clip.id);
          return refreshJob(state.job.id, true);
        case "publish": {
          const p = t.dataset.platform;
          if (!confirm(`Publicar "${clip.title}" no ${p}?`)) return;
          await api(`/jobs/${state.job.id}/clips/${clip.id}/publish`, { method: "POST", body: { platform: p } });
          stopPolling();
          return refreshJob(state.job.id);
        }
      }
    } catch (err) {
      $("[data-err]", el).textContent = err.message;
    }
  });

  queueMicrotask(() => drawClipStatus(clip));
  return el;
}

/** Atualiza só a área de status/preview do card (não perde edições em andamento) */
function drawClipStatus(clip) {
  const el = $(`[data-clip="${clip.id}"]`);
  if (!el) return;
  const r = clip.render;
  const phone = $("[data-phone]", el);
  const prog = $("[data-rprog]", el);
  const dl = $("[data-dl]", el);
  const renderBtn = $('[data-act="render"]', el);
  renderBtn.disabled = ["queued", "rendering"].includes(r.status);
  renderBtn.textContent = r.status === "done" ? "Renderizar de novo" : "Renderizar";

  const src = `/api/jobs/${state.job.id}/clips/${clip.id}/video?v=${encodeURIComponent(r.renderedAt || "")}`;
  if (r.status === "done") {
    if ($("video", phone)?.getAttribute("src") !== src) phone.innerHTML = `<video controls playsinline preload="metadata" src="${src}"></video>`;
  } else {
    phone.textContent =
      r.status === "queued" ? "Na fila para renderizar…"
      : r.status === "rendering" ? `Renderizando… ${Math.round(r.progress * 100)}%`
      : r.status === "error" ? "Falha ao renderizar"
      : "Ainda não renderizado";
  }
  prog.classList.toggle("hidden", r.status !== "rendering");
  $("div", prog).style.width = `${Math.round(r.progress * 100)}%`;
  if (r.status === "error") $("[data-err]", el).textContent = r.error || "";

  dl.innerHTML =
    r.status === "done"
      ? `<a href="/api/jobs/${state.job.id}/clips/${clip.id}/video?download=1"><button class="small primary">⬇ Baixar MP4</button></a>` +
        PLATFORMS.map(
          ([p, label]) =>
            `<button class="small" data-act="publish" data-platform="${p}" ${!me?.platforms?.[p] || clip.publish[p]?.status === "publishing" ? "disabled" : ""} title="${me?.platforms?.[p] ? "" : "Não configurado – veja o README"}">${label}</button>`,
        ).join("")
      : "";

  $("[data-pub]", el).innerHTML = Object.entries(clip.publish || {})
    .map(([p, st]) => {
      const name = PLATFORMS.find((x) => x[0] === p)?.[1] ?? p;
      if (st.status === "publishing") return `<span class="badge busy">${name}: publicando…</span>`;
      if (st.status === "error") return `<span class="error">${name}: ${esc(st.error)}</span>`;
      return `<span>✅ ${name}: ${/^https?:/.test(st.url || "") ? `<a href="${esc(st.url)}" target="_blank" rel="noopener">${esc(st.url)}</a>` : esc(st.url || "publicado")}</span>`;
    })
    .join("");
}

boot();
