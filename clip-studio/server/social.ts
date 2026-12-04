/**
 * Publicação direta nas redes. Cada rede exige um "app de desenvolvedor"
 * próprio e tokens configurados no .env – veja o README.
 */
import fs from "node:fs";
import path from "node:path";
import { config, DATA_DIR } from "./config";

export type Platform = "youtube" | "instagram" | "tiktok";
export type PostInput = { file: string; title: string; caption: string; hashtags: string[]; publicUrl?: string };

export const platformStatus = () => ({
  youtube: !!(config.youtube.clientId && config.youtube.clientSecret && config.youtube.refreshToken),
  instagram: !!(config.instagram.userId && config.instagram.accessToken && config.publicBaseUrl),
  tiktok: !!(config.tiktok.clientKey && config.tiktok.clientSecret && (config.tiktok.refreshToken || readTokens().tiktokRefresh)),
});

const tokenFile = path.join(DATA_DIR, "tokens.json");
const readTokens = (): Record<string, string> => {
  try {
    return JSON.parse(fs.readFileSync(tokenFile, "utf8"));
  } catch {
    return {};
  }
};
const writeTokens = (t: Record<string, string>) => fs.writeFileSync(tokenFile, JSON.stringify(t, null, 2), { mode: 0o600 });

const ensureOk = async (res: Response, what: string) => {
  if (!res.ok) throw new Error(`${what}: HTTP ${res.status} ${(await res.text()).slice(0, 500)}`);
  return res;
};

// ---------------- YouTube Shorts ----------------

const youtubeAccessToken = async () => {
  const res = await fetch("https://oauth2.googleapis.com/token", {
    method: "POST",
    body: new URLSearchParams({
      client_id: config.youtube.clientId,
      client_secret: config.youtube.clientSecret,
      refresh_token: config.youtube.refreshToken,
      grant_type: "refresh_token",
    }),
  });
  await ensureOk(res, "Google OAuth");
  return ((await res.json()) as { access_token: string }).access_token;
};

const publishYoutube = async (p: PostInput) => {
  const token = await youtubeAccessToken();
  const size = fs.statSync(p.file).size;
  const description = `${p.caption}\n\n${p.hashtags.join(" ")} #Shorts`.trim();
  const init = await fetch(
    "https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&part=snippet,status",
    {
      method: "POST",
      headers: {
        Authorization: `Bearer ${token}`,
        "Content-Type": "application/json; charset=UTF-8",
        "X-Upload-Content-Type": "video/mp4",
        "X-Upload-Content-Length": String(size),
      },
      body: JSON.stringify({
        snippet: {
          title: p.title.slice(0, 100),
          description: description.slice(0, 4900),
          tags: p.hashtags.map((h) => h.replace(/^#/, "")).slice(0, 15),
          categoryId: "22",
        },
        status: { privacyStatus: config.youtube.privacy, selfDeclaredMadeForKids: false },
      }),
    },
  );
  await ensureOk(init, "YouTube (início do upload)");
  const uploadUrl = init.headers.get("location");
  if (!uploadUrl) throw new Error("YouTube não retornou a URL de upload");
  const up = await fetch(uploadUrl, {
    method: "PUT",
    headers: { "Content-Type": "video/mp4", "Content-Length": String(size) },
    body: fs.readFileSync(p.file),
  });
  await ensureOk(up, "YouTube (envio do vídeo)");
  const { id } = (await up.json()) as { id: string };
  return `https://youtube.com/shorts/${id}`;
};

// ---------------- Instagram Reels ----------------

const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));

const publishInstagram = async (p: PostInput) => {
  if (!p.publicUrl) throw new Error("Defina PUBLIC_BASE_URL: o Instagram baixa o vídeo de uma URL pública.");
  const { userId, accessToken, graphVersion } = config.instagram;
  const base = `https://graph.facebook.com/${graphVersion}`;
  const caption = `${p.caption}\n\n${p.hashtags.join(" ")}`.trim().slice(0, 2200);

  const create = await fetch(`${base}/${userId}/media`, {
    method: "POST",
    body: new URLSearchParams({ media_type: "REELS", video_url: p.publicUrl, caption, access_token: accessToken }),
  });
  await ensureOk(create, "Instagram (criar contêiner)");
  const { id: containerId } = (await create.json()) as { id: string };

  // O Instagram processa o vídeo de forma assíncrona
  for (let i = 0; i < 60; i++) {
    await sleep(10_000);
    const st = await fetch(`${base}/${containerId}?fields=status_code,status&access_token=${encodeURIComponent(accessToken)}`);
    await ensureOk(st, "Instagram (status)");
    const s = (await st.json()) as { status_code: string; status?: string };
    if (s.status_code === "FINISHED") break;
    if (s.status_code === "ERROR" || s.status_code === "EXPIRED") throw new Error(`Instagram recusou o vídeo: ${s.status ?? s.status_code}`);
    if (i === 59) throw new Error("Instagram demorou demais para processar o vídeo");
  }

  const pub = await fetch(`${base}/${userId}/media_publish`, {
    method: "POST",
    body: new URLSearchParams({ creation_id: containerId, access_token: accessToken }),
  });
  await ensureOk(pub, "Instagram (publicar)");
  const { id } = (await pub.json()) as { id: string };
  const link = await fetch(`${base}/${id}?fields=permalink&access_token=${encodeURIComponent(accessToken)}`);
  return link.ok ? ((await link.json()) as { permalink?: string }).permalink ?? "" : "";
};

// ---------------- TikTok ----------------

const tiktokAccessToken = async () => {
  const stored = readTokens();
  const refresh = stored.tiktokRefresh || config.tiktok.refreshToken;
  const res = await fetch("https://open.tiktokapis.com/v2/oauth/token/", {
    method: "POST",
    headers: { "Content-Type": "application/x-www-form-urlencoded" },
    body: new URLSearchParams({
      client_key: config.tiktok.clientKey,
      client_secret: config.tiktok.clientSecret,
      grant_type: "refresh_token",
      refresh_token: refresh,
    }),
  });
  await ensureOk(res, "TikTok OAuth");
  const data = (await res.json()) as { access_token?: string; refresh_token?: string; error_description?: string };
  if (!data.access_token) throw new Error(`TikTok OAuth: ${data.error_description ?? "sem access_token"}`);
  // O TikTok troca o refresh token periodicamente: guardamos o novo
  if (data.refresh_token) writeTokens({ ...stored, tiktokRefresh: data.refresh_token });
  return data.access_token;
};

const publishTiktok = async (p: PostInput) => {
  const token = await tiktokAccessToken();
  const size = fs.statSync(p.file).size;
  const CHUNK = 10 * 1024 * 1024;
  const chunkSize = size <= CHUNK ? size : CHUNK;
  const chunks = size <= CHUNK ? 1 : Math.floor(size / CHUNK);

  const init = await fetch("https://open.tiktokapis.com/v2/post/publish/video/init/", {
    method: "POST",
    headers: { Authorization: `Bearer ${token}`, "Content-Type": "application/json; charset=UTF-8" },
    body: JSON.stringify({
      post_info: {
        title: `${p.caption} ${p.hashtags.join(" ")}`.trim().slice(0, 2200),
        privacy_level: config.tiktok.privacy,
        disable_comment: false,
        disable_duet: false,
        disable_stitch: false,
      },
      source_info: { source: "FILE_UPLOAD", video_size: size, chunk_size: chunkSize, total_chunk_count: chunks },
    }),
  });
  await ensureOk(init, "TikTok (início)");
  const initData = (await init.json()) as { data: { publish_id: string; upload_url: string }; error?: { code: string; message: string } };
  if (initData.error && initData.error.code !== "ok") throw new Error(`TikTok: ${initData.error.message}`);

  const buf = fs.readFileSync(p.file);
  for (let i = 0; i < chunks; i++) {
    const start = i * chunkSize;
    const end = i === chunks - 1 ? size - 1 : start + chunkSize - 1; // último pedaço leva o resto
    const up = await fetch(initData.data.upload_url, {
      method: "PUT",
      headers: {
        "Content-Type": "video/mp4",
        "Content-Length": String(end - start + 1),
        "Content-Range": `bytes ${start}-${end}/${size}`,
      },
      body: buf.subarray(start, end + 1),
    });
    await ensureOk(up, `TikTok (envio ${i + 1}/${chunks})`);
  }
  return `publish_id: ${initData.data.publish_id} (o TikTok processa e publica em alguns minutos)`;
};

export const publish = (platform: Platform, input: PostInput) => {
  switch (platform) {
    case "youtube":
      return publishYoutube(input);
    case "instagram":
      return publishInstagram(input);
    case "tiktok":
      return publishTiktok(input);
  }
};
