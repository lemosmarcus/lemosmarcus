export type Point = { x: number; y: number };

export type SlideTransition = "fade" | "slide" | "none";

export type SlideChange = {
  /** Segundo da gravação bruta em que este slide aparece. */
  at: number;
  /** Arquivo em public/slides/. */
  file: string;
  /** Sobrescreve a transição padrão para a entrada deste slide. */
  transition?: SlideTransition;
};

export type VideoClip = {
  /** Segundo da gravação bruta em que o vídeo entra em tela cheia. */
  at: number;
  /** Arquivo em public/videos/. */
  file: string;
  /** Duração do vídeo em segundos (se omitido, usa trimTo - trimFrom ou "duration" abaixo). */
  duration: number;
  /** Começa a tocar o vídeo a partir deste segundo (opcional). */
  trimFrom?: number;
  /** Volume do vídeo (0 a 1). */
  volume?: number;
  /** Mantém o áudio do palestrante junto? (padrão: false = silencia o palestrante) */
  keepSpeakerAudio?: boolean;
};

export type TvLayout =
  | {
      /** Moldura de TV desenhada pelo Remotion, em posição fixa (px, sobre 1920x1080). */
      mode: "overlay";
      x: number;
      y: number;
      width: number;
      bezel?: number;
    }
  | {
      /** Slide encaixado em perspectiva sobre a TV que aparece na gravação.
       *  Os 4 cantos da tela da TV, em px (no quadro 1920x1080), na ordem:
       *  topo-esquerda, topo-direita, base-direita, base-esquerda. */
      mode: "corner-pin";
      corners: [Point, Point, Point, Point];
    };

export type Timeline = {
  fps: number;
  width: number;
  height: number;
  /** Duração total do vídeo final, em segundos. */
  durationSeconds: number;
  speaker: {
    /** Arquivo em public/. */
    file: string;
    /** Corta o início da gravação bruta (segundos). */
    trimFrom?: number;
  };
  tv: TvLayout;
  slideTransition: {
    type: SlideTransition;
    /** Duração da transição em segundos. */
    seconds: number;
  };
  slides: SlideChange[];
  videos: VideoClip[];
};
