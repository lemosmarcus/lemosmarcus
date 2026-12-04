import { staticFile } from "remotion";
import { loadFont } from "@remotion/fonts";

// Fonte embutida no projeto (remotion-public/fonts) – não depende de internet na renderização
export const fontFamily = "Montserrat";

for (const weight of ["700", "900"]) {
  for (const subset of ["latin", "latin-ext"]) {
    loadFont({
      family: fontFamily,
      url: staticFile(`fonts/montserrat-${subset}-${weight}-normal.woff2`),
      weight,
    });
  }
}
