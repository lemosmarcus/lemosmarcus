# 🎬 Clip Studio

Ferramenta web **privada** (protegida por senha) que transforma vídeos longos em **cortes verticais** para Reels, Shorts e TikTok:

1. Você envia um vídeo ou cola um link do YouTube.
2. O **whisper.cpp** transcreve todas as falas, palavra por palavra, no seu próprio servidor.
3. O **Claude** lê a transcrição e escolhe os melhores trechos, com título, gancho, transições, clima de música, legenda para o post e hashtags.
4. Você revisa e ajusta tudo na tela (trechos, transições, legenda, layout, música).
5. O **Remotion** renderiza o vídeo 9:16 (1080×1920) com legendas animadas, transições, música e efeitos sonoros.
6. Você baixa o MP4 ou publica direto no YouTube Shorts, no Instagram Reels ou no TikTok.

## O que é o Remotion?

O [Remotion](https://www.remotion.dev) é uma biblioteca para **criar vídeos com código** usando React (JavaScript/TypeScript, não Python). Cada quadro do vídeo é uma página web desenhada por um Chrome invisível, e o resultado vira um MP4. Isso permite legendas animadas palavra a palavra, transições e sobreposições, tudo controlado por dados (no nosso caso, pelas decisões do Claude). A composição está em `src/remotion/`.

> ⚖️ **Licença do Remotion:** é gratuito para pessoas físicas e empresas com até 3 funcionários. Empresas maiores precisam de uma [licença paga](https://www.remotion.pro). Se for usar pela Embraer ou por outra empresa grande, verifique isso antes.

## Instalação no Windows (no seu computador, sem hospedagem)

A ferramenta roda no seu próprio PC e abre no navegador. Ninguém de fora consegue acessá-la, e não tem mensalidade: o único custo é a API do Claude, alguns centavos por vídeo.

**Requisitos:** Windows 10 ou 11, 8 GB de RAM (16 GB é melhor), cerca de 5 GB livres e internet na primeira execução.

1. **Baixe o projeto:** [clique aqui para baixar o ZIP](https://github.com/lemosmarcus/lemosmarcus/archive/refs/heads/claude/loving-wright-7fcbi0.zip) e extraia (botão direito → *Extrair tudo…*). Coloque a pasta num lugar fixo, por exemplo `Documentos`.
2. **Abra a pasta `clip-studio`** e dê dois cliques em **`Iniciar Clip Studio.bat`**.
   - Se o Windows mostrar "O Windows protegeu o computador", clique em *Mais informações → Executar assim mesmo*.
   - Se o Node.js não estiver instalado, o atalho instala sozinho. Depois disso, **feche a janela e dê dois cliques no atalho de novo**.
   - Na primeira vez ele instala os componentes; isso leva alguns minutos.
3. O navegador abre em `http://localhost:3000`. Vá em **Configurações** e cole sua **chave da API do Claude** (veja abaixo como criar).
4. Pronto! Crie um projeto enviando um vídeo ou colando um link do YouTube.
   - No primeiro projeto, a ferramenta baixa sozinha o transcritor (Whisper) e o programa que baixa vídeos do YouTube (yt-dlp).
   - No primeiro vídeo gerado, ela também baixa um Chrome invisível que o Remotion usa para desenhar os quadros.

**No dia a dia:** dê dois cliques no atalho, use pelo navegador e, quando terminar, feche a janela preta para encerrar. Os projetos ficam salvos na pasta `clip-studio\data`.

**Velocidade num notebook comum:** transcrever 30 minutos de vídeo leva de 10 a 20 min com o modelo `small` (padrão). Gerar um corte de 60 s leva de 3 a 8 min. Se a transcrição errar muitas palavras, troque para `medium` em Configurações, que é mais lento e mais preciso.

**Atualizar para uma versão nova:** baixe o ZIP de novo e copie a sua pasta `data` (projetos, músicas e configurações) para dentro da nova pasta `clip-studio`.

## Instalação num servidor (VPS), para acessar de qualquer lugar

Opcional: só vale a pena se você quiser usar a ferramenta pelo celular ou longe do seu computador. Não roda em hospedagem compartilhada (cPanel, WordPress); precisa de uma VPS.

| | Mínimo | Recomendado |
|---|---|---|
| CPU | 4 vCPU | 8 vCPU |
| RAM | 8 GB | 16 GB |
| Disco | 40 GB | 100 GB ou mais (vídeos ocupam espaço) |
| Sistema | Ubuntu 22.04/24.04 com Docker | |

Numa VPS de 4 vCPU, transcrever 1 h de vídeo com o modelo `large-v3-turbo` leva de 20 a 40 min, e renderizar um corte de 60 s leva de 3 a 6 min.

### Com Docker

```bash
git clone https://github.com/lemosmarcus/lemosmarcus.git
cd lemosmarcus/clip-studio
cp .env.example .env
nano .env        # preencha APP_PASSWORD, SESSION_SECRET e ANTHROPIC_API_KEY
docker compose up -d --build
docker compose logs -f
```

A ferramenta fica em `http://127.0.0.1:3000`, acessível **só a partir do próprio servidor**. Para acessar pela internet com HTTPS, coloque um proxy na frente. Com o [Caddy](https://caddyserver.com), que emite o certificado sozinho:

```
# /etc/caddy/Caddyfile
clips.seudominio.com.br {
    request_body {
        max_size 5GB
    }
    reverse_proxy 127.0.0.1:3000
}
```

Depois aponte o DNS de `clips.seudominio.com.br` para o IP da VPS e defina `PUBLIC_BASE_URL=https://clips.seudominio.com.br` no `.env`.

### Sem Docker (Linux/Mac)

Precisa de Node 22+ e, no Linux, de git, make, cmake e g++ (para compilar o whisper.cpp). O ffmpeg e o yt-dlp a ferramenta baixa sozinha.

```bash
npm ci
npm start        # abre em http://localhost:3000; configure a chave em Configurações
```

## Chave do Claude

Crie a chave em [console.anthropic.com](https://console.anthropic.com) → **API Keys** e adicione alguns dólares de crédito em **Billing** (US$ 5 rendem de 10 a 25 análises de vídeos de 1 hora; vídeos curtos custam bem menos). Cole a chave na tela **Configurações** ou, no servidor, em `ANTHROPIC_API_KEY` no `.env`. O modelo padrão é o `claude-opus-5-5`. Cada análise envia a transcrição inteira: um vídeo de 1 hora (~15 mil palavras) custa em torno de US$ 0,20 a US$ 0,50 por análise. A transcrição (whisper) e a renderização (Remotion) rodam na sua máquina, sem custo por minuto.

## Segurança e acesso restrito

**No seu computador (Windows):** a ferramenta só aceita conexões do próprio PC (`127.0.0.1`). Por isso ela não pede senha: ninguém da rede ou da internet consegue abri-la.

**No servidor:**

- Login com uma senha única (`APP_PASSWORD`), sessão em cookie assinado `httpOnly` e bloqueio de 10 minutos após 5 tentativas erradas.
- A porta 3000 só aceita conexões locais; o acesso externo passa pelo HTTPS do proxy.
- Os vídeos ficam na pasta `data/`, que não é pública. O renderizador lê os arquivos por uma chave interna aleatória, aceita apenas de `127.0.0.1`.
- A única exceção é o link temporário de 2 horas, assinado, que o Instagram usa para baixar o corte na hora de publicar.
- A página tem `noindex`, então não aparece no Google.

Para restringir ainda mais, libere o domínio só para o seu IP no Caddy ou no firewall, ou coloque a ferramenta atrás do Cloudflare Access.

## Como usar

1. **Biblioteca de áudio** (opcional): envie músicas de fundo com um *mood* (ex.: `inspirador`, `energetico`, `calmo`) e um efeito sonoro de transição (*whoosh*). O Claude escolhe o mood de cada corte conforme o tom da fala. Use só áudios que você tem direito de usar, como os da Biblioteca de Áudio do YouTube ou de bancos livres de royalties.
2. **Novo projeto**: envie o arquivo ou cole o link do YouTube. Escolha o idioma, a quantidade e a duração dos cortes, o layout e o estilo de legenda. Se quiser, escreva instruções para o Claude ("foque nas falas sobre carreira").
3. Acompanhe o progresso: preparo do vídeo → transcrição → análise do Claude.
4. **Revise os cortes:**
   - Edite título, gancho e os trechos (início e fim). O botão ▶ toca o trecho no vídeo original.
   - Um corte pode juntar vários trechos, e você escolhe a transição entre eles (corte seco, fade, deslizar, wipe, flip, relógio).
   - Ajuste legenda (karaokê, caixa alta ou discreta, cor de destaque, palavras em destaque), layout, enquadramento, música e volume.
   - Na transcrição, clique numa frase para ir até ela; com Shift+clique você seleciona um intervalo e cria um corte manual.
   - **✨ Pedir novos cortes** refaz a análise com novas instruções e mantém os cortes já renderizados.
5. **Renderizar**, depois **⬇ Baixar MP4** ou publique direto.
6. Baixe a transcrição completa em `.txt` (com tempos) ou `.srt` (legenda para o vídeo original).

## Publicação direta nas redes (opcional)

Sem configurar nada, você baixa o MP4 e posta pelo celular. Para publicar direto da ferramenta, cada rede exige um "app de desenvolvedor":

### YouTube Shorts
1. No [Google Cloud Console](https://console.cloud.google.com), crie um projeto e ative a **YouTube Data API v3**.
2. Crie credenciais **OAuth 2.0** do tipo "Aplicativo da Web" e adicione `https://developers.google.com/oauthplayground` como URI de redirecionamento.
3. No [OAuth Playground](https://developers.google.com/oauthplayground), clique na engrenagem, marque "Use your own OAuth credentials", autorize o escopo `https://www.googleapis.com/auth/youtube.upload` com a conta do canal e troque o código pelo **refresh token**.
4. Preencha `YOUTUBE_CLIENT_ID`, `YOUTUBE_CLIENT_SECRET` e `YOUTUBE_REFRESH_TOKEN`. Vídeos verticais com menos de 3 minutos viram Shorts automaticamente.
5. Atenção: enquanto o app do Google não passa pela auditoria, os vídeos enviados pela API ficam **privados**. Por isso o padrão é `YOUTUBE_PRIVACY=private`: publique pelo YouTube Studio depois de revisar.

### Instagram Reels
> Só funciona na instalação em servidor: o Instagram precisa baixar o vídeo de um endereço público. No computador, baixe o MP4 e poste pelo celular.

1. A conta do Instagram precisa ser **Profissional** (Criador ou Empresa).
2. Crie um app em [developers.facebook.com](https://developers.facebook.com) com o produto **Instagram** (API com login do Instagram) e a permissão `instagram_business_content_publish`.
3. Gere um **token de longa duração** e copie o ID da conta. Preencha `INSTAGRAM_USER_ID` e `INSTAGRAM_ACCESS_TOKEN`.
4. `PUBLIC_BASE_URL` precisa estar configurado com HTTPS, porque o Instagram baixa o vídeo do seu servidor.
5. O token de longa duração vale 60 dias: renove antes de vencer.

### TikTok
1. Crie um app em [developers.tiktok.com](https://developers.tiktok.com) com **Login Kit** e **Content Posting API** (Direct Post), escopo `video.publish`.
2. Faça o fluxo OAuth com a sua conta e guarde o **refresh token**. Preencha `TIKTOK_CLIENT_KEY`, `TIKTOK_CLIENT_SECRET` e `TIKTOK_REFRESH_TOKEN`. A ferramenta renova e guarda o token novo sozinha.
3. Enquanto o app não for auditado pelo TikTok, os posts só podem ser **privados** (`TIKTOK_PRIVACY=SELF_ONLY`).

## Problemas comuns

| Sintoma | Solução |
|---|---|
| "Sign in to confirm you're not a bot" ao baixar do YouTube | O YouTube bloqueia IPs de datacenter. Exporte os cookies do seu navegador (extensão "Get cookies.txt LOCALLY"), salve em `data/youtube-cookies.txt` e defina `YTDLP_COOKIES=/app/data/youtube-cookies.txt`. Atualize o yt-dlp com `docker compose build --no-cache`. Se continuar bloqueando, baixe o vídeo no seu computador e envie o arquivo. |
| Transcrição muito lenta | Escolha um modelo menor (`small` ou `base`) em Configurações. |
| Janela do atalho fecha ou mostra erro na instalação | Verifique a internet e rode de novo. Se persistir, instale o Node.js LTS manualmente em nodejs.org. |
| "Falha ao preparar o Whisper" | Na primeira vez ele baixa o modelo da internet (de 150 MB a 1,6 GB). Verifique a conexão e clique em *Tentar novamente* no projeto. |
| Renderização falha por falta de memória | Defina `RENDER_CONCURRENCY=2` e aumente o `shm_size` no `docker-compose.yml`. |
| Legenda com palavra errada | Edite o arquivo `data/jobs/<id>/transcript.json` ou use um modelo maior do Whisper. |

> Use a ferramenta apenas com vídeos que você tem direito de recortar e republicar (conteúdo próprio ou com autorização).

## Estrutura do projeto

```
clip-studio/
├── src/remotion/        # composição Remotion (vídeo vertical, legendas, transições)
│   ├── VerticalClip.tsx
│   ├── Captions.tsx
│   └── types.ts
├── server/              # backend Node (Express)
│   ├── index.ts         # rotas, login, API
│   ├── pipeline.ts      # fila: download → transcrição → Claude → render
│   ├── media.ts         # ffmpeg e yt-dlp
│   ├── transcribe.ts    # whisper.cpp (via @remotion/install-whisper-cpp)
│   ├── claude.ts        # análise da transcrição e escolha dos cortes
│   ├── render.ts        # renderização com @remotion/renderer
│   └── social.ts        # YouTube, Instagram e TikTok
├── public/              # interface web (HTML/CSS/JS)
├── remotion-public/     # fonte Montserrat (licença OFL) usada nas legendas
├── Dockerfile
└── docker-compose.yml
```

Para ajustar o visual dos vídeos com pré-visualização ao vivo, rode `npm run studio` (abre o Remotion Studio).
