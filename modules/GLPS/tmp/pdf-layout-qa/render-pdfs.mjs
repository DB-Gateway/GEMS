import { readFile, writeFile } from 'node:fs/promises';
import { resolve } from 'node:path';
import { createCanvas, DOMMatrix, ImageData, Path2D } from '@napi-rs/canvas';

Object.assign(globalThis, { DOMMatrix, ImageData, Path2D });
const { getDocument } = await import('pdfjs-dist/legacy/build/pdf.mjs');
for (const name of ['without-plate-request', 'with-plate-request']) {
    const loadingTask = getDocument({ data: new Uint8Array(await readFile(resolve('tmp/pdfs', `${name}.pdf`))), useSystemFonts: true });
    const document = await loadingTask.promise;
    const page = await document.getPage(2);
    const viewport = page.getViewport({ scale: 1.8 });
    const canvas = createCanvas(Math.ceil(viewport.width), Math.ceil(viewport.height));
    await page.render({ canvasContext: canvas.getContext('2d'), canvas, viewport }).promise;
    await writeFile(resolve('tmp/pdfs', `${name}.png`), canvas.toBuffer('image/png'));
    console.log(`${name}: ${document.numPages} pages; rendered schedule`);
    await loadingTask.destroy();
}
