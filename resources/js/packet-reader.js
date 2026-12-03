// Vendor packet reader: one scan holding the invoice, the ACF and other pages.
// Everything happens in the browser (the server has no PDF tools): pdf.js reads
// each page's text and draws a thumbnail, simple text cues sort the page, and
// pdf-lib rebuilds the invoice PDF and the ACF PDF from the pages the user
// confirms. Those two files then go through the existing upload pipeline.

let pdfjsPromise = null;

function pdfjs() {
    pdfjsPromise ??= Promise.all([
        import('pdfjs-dist'),
        import('pdfjs-dist/build/pdf.worker.min.mjs?url'),
    ]).then(([lib, worker]) => {
        lib.GlobalWorkerOptions.workerSrc = worker.default;

        return lib;
    });

    return pdfjsPromise;
}

const MAX_PAGES = 40;
const THUMB_WIDTH = 150;
const AI_WIDTH = 1000;

const ACF_CUES = [/attestation\s+de\s+conformit[ée]\s+fiscale/i, /harmony\s*2/i];
const INVOICE_CUES = [/\bfacture\b/i, /total\s*t\.?\s?t\.?\s?c/i, /net\s+[àa]\s+payer/i, /montant\s+h\.?\s?t/i, /\binvoice\b/i];
const NIU = /[PM]\d{12}[A-Z]/g;

/** Sort one page from its text. `sure` false means the user must confirm it. */
export function sortText(text, previousType = null) {
    if (ACF_CUES.some((re) => re.test(text))) {
        return { type: 'acf', sure: true };
    }

    const hits = INVOICE_CUES.filter((re) => re.test(text)).length;
    if (hits >= 2) {
        return { type: 'invoice', sure: true };
    }
    if (hits === 1) {
        return { type: 'invoice', sure: false };
    }

    // Text but no cue: most often an invoice continuation page.
    return { type: previousType === 'invoice' ? 'invoice' : 'other', sure: false };
}

export function findNius(text, ownNiu = null) {
    const upper = (text || '').toUpperCase();
    const found = new Set([...(upper.match(NIU) || []), ...(upper.replace(/\s+/g, '').match(NIU) || [])]);
    if (ownNiu) {
        found.delete(ownNiu.toUpperCase());
    }

    return [...found];
}

function canvasFor(width, height) {
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(width));
    canvas.height = Math.max(1, Math.round(height));

    return canvas;
}

async function renderPdfPage(page, width) {
    const base = page.getViewport({ scale: 1 });
    const viewport = page.getViewport({ scale: width / base.width });
    const canvas = canvasFor(viewport.width, viewport.height);
    const ctx = canvas.getContext('2d');
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    await page.render({ canvasContext: ctx, canvas, viewport }).promise;

    return canvas;
}

function loadImage(file) {
    return new Promise((resolve, reject) => {
        const url = URL.createObjectURL(file);
        const img = new Image();
        img.onload = () => resolve(img);
        img.onerror = () => reject(new Error('image'));
        img.src = url;
    });
}

function scaleImage(img, width) {
    const w = Math.min(width, img.naturalWidth);
    const canvas = canvasFor(w, (img.naturalHeight * w) / img.naturalWidth);
    const ctx = canvas.getContext('2d');
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.drawImage(img, 0, 0, canvas.width, canvas.height);

    return canvas;
}

/**
 * Read the dropped files into a flat list of pages.
 * `classify(dataUrl)` is called for a page with no text layer (a scan) and
 * resolves to {type, niu} or null.
 */
export async function readPacket(files, { ownNiu = null, classify = null, onProgress = null } = {}) {
    const sources = [];
    const pages = [];

    for (const file of files) {
        const bytes = new Uint8Array(await file.arrayBuffer());
        const isPdf = file.type === 'application/pdf' || /\.pdf$/i.test(file.name);
        const source = { name: file.name, mime: isPdf ? 'application/pdf' : file.type, bytes };
        sources.push(source);
        const sourceIndex = sources.length - 1;

        if (isPdf) {
            const lib = await pdfjs();
            const doc = await lib.getDocument({ data: bytes.slice() }).promise;
            for (let n = 1; n <= doc.numPages && pages.length < MAX_PAGES; n++) {
                const page = await doc.getPage(n);
                const content = await page.getTextContent();
                const text = content.items.map((item) => item.str || '').join(' ').replace(/\s+/g, ' ').trim();
                const thumb = (await renderPdfPage(page, THUMB_WIDTH)).toDataURL('image/jpeg', 0.75);
                pages.push({ source: sourceIndex, kind: 'pdf', pageNo: n, text, thumb, pdfPage: page });
                onProgress?.(pages.length);
            }
        } else {
            const img = await loadImage(file);
            pages.push({ source: sourceIndex, kind: 'image', pageNo: 1, text: '', thumb: scaleImage(img, THUMB_WIDTH).toDataURL('image/jpeg', 0.75), img });
            onProgress?.(pages.length);
        }
    }

    let previous = null;
    for (const [i, page] of pages.entries()) {
        page.id = i + 1;
        page.nius = findNius(page.text, ownNiu);

        if (page.text.length >= 40) {
            Object.assign(page, sortText(page.text, previous));
        } else {
            // A scan: ask the server, which asks Claude. Only a hint.
            page.type = null;
            page.sure = false;
            if (classify) {
                const big = page.kind === 'pdf' ? await renderPdfPage(page.pdfPage, AI_WIDTH) : scaleImage(page.img, AI_WIDTH);
                const answer = await classify(big.toDataURL('image/jpeg', 0.6)).catch(() => null);
                if (answer && ['invoice', 'acf', 'other'].includes(answer.type)) {
                    page.type = answer.type;
                    page.sure = answer.type === 'acf' || answer.type === 'invoice';
                }
                if (answer?.niu && answer.niu !== ownNiu) {
                    page.nius = [answer.niu];
                }
            }
        }
        previous = page.type;
        delete page.pdfPage;
        delete page.img;
    }

    return { sources, pages };
}

/** Rebuild one PDF from the chosen pages, in packet order. */
export async function buildPdf(sources, pages, fileName) {
    const { PDFDocument } = await import('pdf-lib');
    const out = await PDFDocument.create();
    const loaded = new Map();

    for (const page of pages) {
        const source = sources[page.source];
        if (page.kind === 'pdf') {
            if (!loaded.has(page.source)) {
                loaded.set(page.source, await PDFDocument.load(source.bytes, { ignoreEncryption: true }));
            }
            const [copy] = await out.copyPages(loaded.get(page.source), [page.pageNo - 1]);
            out.addPage(copy);
        } else {
            const image = source.mime === 'image/png' ? await out.embedPng(source.bytes) : await out.embedJpg(source.bytes);
            const sheet = out.addPage([image.width, image.height]);
            sheet.drawImage(image, { x: 0, y: 0, width: image.width, height: image.height });
        }
    }

    return new File([await out.save()], fileName, { type: 'application/pdf' });
}

window.EacePacket = { readPacket, buildPdf, sortText, findNius };
window.dispatchEvent(new Event('eace-packet-ready'));
