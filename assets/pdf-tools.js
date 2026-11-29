import {getDocument,GlobalWorkerOptions} from '../vendor/pdfjs/pdf.js';
const root = new URL('../vendor/pdfjs/', import.meta.url);
GlobalWorkerOptions.workerSrc = new URL('pdf.worker.js',root).href;
export function loadPdf(source) {
  return getDocument({...source, cMapUrl:root+'cmaps/', cMapPacked:true,
    standardFontDataUrl:root+'standard_fonts/', wasmUrl:root+'wasm/',
    iccUrl:root+'iccs/', isEvalSupported:false});
}
export async function pageImage(doc,number,limit=1250) {
  const page=await doc.getPage(number), base=page.getViewport({scale:1});
  const viewport=page.getViewport({scale:limit/Math.max(base.width,base.height)});
  const canvas=document.createElement('canvas');
  canvas.width=Math.ceil(viewport.width); canvas.height=Math.ceil(viewport.height);
  await page.render({canvasContext:canvas.getContext('2d'),viewport}).promise;
  return canvas;
}
