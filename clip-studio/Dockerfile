FROM node:22-bookworm-slim

# ffmpeg (vídeo), python3 (yt-dlp), ferramentas de compilação (whisper.cpp)
# e bibliotecas que o Chrome headless do Remotion precisa
RUN apt-get update && apt-get install -y --no-install-recommends \
      ffmpeg python3 ca-certificates curl git make cmake g++ \
      libnss3 libdbus-1-3 libatk1.0-0 libgbm-dev libasound2 libxrandr2 libxkbcommon-dev \
      libxfixes3 libxcomposite1 libxdamage1 libatk-bridge2.0-0 libpango-1.0-0 libcairo2 libcups2 \
    && rm -rf /var/lib/apt/lists/* \
    && curl -fsSL https://github.com/yt-dlp/yt-dlp/releases/latest/download/yt-dlp -o /usr/local/bin/yt-dlp \
    && chmod +x /usr/local/bin/yt-dlp

WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund

COPY . .
# baixa o Chrome headless usado pelo Remotion para dentro da imagem
RUN npx remotion browser ensure

ENV NODE_ENV=production \
    PORT=3000 \
    HOST=0.0.0.0 \
    DATA_DIR=/app/data \
    WHISPER_DIR=/app/data/whisper

EXPOSE 3000
CMD ["npx", "tsx", "server/index.ts"]
