export const STAGE_CSS_SIZE = 320;
const EXPORT_DIMENSION_STEPS = [512, 384, 256] as const;
const WEBP_QUALITY_STEPS = [0.86, 0.76, 0.66, 0.56] as const;
const MAX_OUTPUT_BYTES = 2 * 1024 * 1024;
export const MAX_RAW_INPUT_BYTES = 20 * 1024 * 1024;
export const MIN_ZOOM_PERCENT = 100;
export const MAX_ZOOM_PERCENT = 400;

interface WidgetElements {
  widget: HTMLElement;
  input: HTMLInputElement;
  previewCanvas: HTMLCanvasElement | null;
  existingImg: HTMLElement | null;
  initials: HTMLElement | null;
  statusEl: HTMLElement | null;
  recropBtn: HTMLButtonElement | null;
}

interface CropState {
  widget: WidgetElements;
  sourceFile: File;
  bitmap: ImageBitmap;
  baseScale: number;
  zoomPercent: number;
  offsetX: number;
  offsetY: number;
  isRecrop: boolean;
  confirmed: boolean;
  dragging: boolean;
  activePointerId: number | null;
  dragStartX: number;
  dragStartY: number;
  dragOriginOffsetX: number;
  dragOriginOffsetY: number;
}

interface SvgStyleState {
  fill: string;
  stroke: string;
  strokeWidth: number;
  opacity: number;
}

export interface IcoDirectoryEntry {
  offset: number;
  length: number;
  width: number;
  height: number;
  bitCount: number;
}

export interface IcoDibHeader {
  headerSize: number;
  width: number;
  height: number;
  topDown: boolean;
  bitCount: 24 | 32;
  xorRowStride: number;
  pixelOffset: number;
}

export function clamp(value: number, min: number, max: number): number {
  return Math.min(max, Math.max(min, value));
}

export function formatByteSize(bytes: number): string {
  if (bytes < 1024) {
    return `${bytes} B`;
  }
  const kb = bytes / 1024;
  if (kb < 1024) {
    return `${Math.max(1, Math.round(kb))} KB`;
  }
  return `${(kb / 1024).toFixed(2).replace('.', ',')} MB`;
}

export function readUint16Le(bytes: Uint8Array, offset: number): number {
  const b0 = bytes[offset] ?? 0;
  const b1 = bytes[offset + 1] ?? 0;
  return b0 | (b1 << 8);
}

export function readUint32Le(bytes: Uint8Array, offset: number): number {
  const b0 = bytes[offset] ?? 0;
  const b1 = bytes[offset + 1] ?? 0;
  const b2 = bytes[offset + 2] ?? 0;
  const b3 = bytes[offset + 3] ?? 0;
  return (b0 | (b1 << 8) | (b2 << 16) | (b3 << 24)) >>> 0;
}

export function readInt32Le(bytes: Uint8Array, offset: number): number {
  const unsigned = readUint32Le(bytes, offset);
  return unsigned >= 0x80000000 ? unsigned - 0x100000000 : unsigned;
}

export function isPngSignature(bytes: Uint8Array, offset: number): boolean {
  return (
    bytes.length >= offset + 8 &&
    bytes[offset] === 0x89 &&
    bytes[offset + 1] === 0x50 &&
    bytes[offset + 2] === 0x4e &&
    bytes[offset + 3] === 0x47 &&
    bytes[offset + 4] === 0x0d &&
    bytes[offset + 5] === 0x0a &&
    bytes[offset + 6] === 0x1a &&
    bytes[offset + 7] === 0x0a
  );
}

export function isIcoMagic(bytes: Uint8Array): boolean {
  return bytes.length >= 6 && bytes[0] === 0 && bytes[1] === 0 && bytes[2] === 1 && bytes[3] === 0;
}

export function looksLikeSvgHeader(mime: string, fileName: string, headerBytes: Uint8Array): boolean {
  const normalizedMime = mime.toLowerCase();
  const normalizedName = fileName.toLowerCase();
  if (normalizedMime === 'image/svg+xml' || normalizedName.endsWith('.svg')) {
    return true;
  }

  const text = new TextDecoder('utf-8', { fatal: false }).decode(headerBytes).trimStart().toLowerCase();
  return text.startsWith('<svg') || (text.startsWith('<?xml') && text.includes('<svg'));
}

function looksLikeSvg(file: File, headerBytes: Uint8Array): boolean {
  return looksLikeSvgHeader(file.type, file.name, headerBytes);
}

export function selectBestIcoEntry(bytes: Uint8Array): IcoDirectoryEntry {
  if (!isIcoMagic(bytes) || bytes.length < 22) {
    throw new Error('Die ICO-Datei ist beschaedigt oder unvollstaendig.');
  }

  const count = readUint16Le(bytes, 4);
  if (count < 1 || count > 64) {
    throw new Error('Die ICO-Datei enthaelt keine gueltigen Einzelbilder.');
  }

  const directoryEnd = 6 + count * 16;
  if (directoryEnd > bytes.length) {
    throw new Error('Die ICO-Datei ist beschaedigt.');
  }

  let bestEntry: IcoDirectoryEntry | null = null;
  let bestScore = -1;

  for (let i = 0; i < count; i += 1) {
    const entryOffset = 6 + i * 16;
    const rawW = bytes[entryOffset] ?? 0;
    const rawH = bytes[entryOffset + 1] ?? 0;
    const width = rawW === 0 ? 256 : rawW;
    const height = rawH === 0 ? 256 : rawH;
    const bitCount = readUint16Le(bytes, entryOffset + 6);
    const bytesInRes = readUint32Le(bytes, entryOffset + 8);
    const imageOffset = readUint32Le(bytes, entryOffset + 12);

    if (bytesInRes < 8 || imageOffset < directoryEnd || imageOffset + bytesInRes > bytes.length) {
      continue;
    }

    const score = width * height * 64 + bitCount;
    if (score > bestScore) {
      bestScore = score;
      bestEntry = {
        offset: imageOffset,
        length: bytesInRes,
        width,
        height,
        bitCount,
      };
    }
  }

  if (bestEntry === null) {
    throw new Error('Die ICO-Datei enthaelt kein lesbares Bild.');
  }

  return bestEntry;
}

async function decodeIcoToBitmap(file: File): Promise<ImageBitmap> {
  const buffer = await file.arrayBuffer();
  const bytes = new Uint8Array(buffer);
  const best = selectBestIcoEntry(bytes);

  const frame = bytes.subarray(best.offset, best.offset + best.length);
  if (isPngSignature(frame, 0)) {
    const pngCopy = new Uint8Array(frame.byteLength);
    pngCopy.set(frame);
    return createImageBitmap(new Blob([pngCopy], { type: 'image/png' }));
  }

  return decodeIcoDibToBitmap(frame);
}

export function parseIcoDibHeader(frame: Uint8Array): IcoDibHeader {
  if (frame.length < 40) {
    throw new Error('Das ICO-Bitmap-Segment ist beschaedigt.');
  }

  const headerSize = readUint32Le(frame, 0);
  const width = readInt32Le(frame, 4);
  const rawHeight = readInt32Le(frame, 8);
  const planes = readUint16Le(frame, 12);
  const bitCount = readUint16Le(frame, 14);
  const compression = readUint32Le(frame, 16);

  const topDown = rawHeight < 0;
  const height = Math.floor(Math.abs(rawHeight) / 2);

  if (
    headerSize < 40 ||
    headerSize >= frame.length ||
    planes !== 1 ||
    compression !== 0 ||
    width < 1 ||
    height < 1 ||
    width > 4096 ||
    height > 4096 ||
    (bitCount !== 32 && bitCount !== 24)
  ) {
    throw new Error('Dieses ICO-Unterformat wird im Browser nicht unterstuetzt.');
  }

  const xorRowStride = Math.floor((width * bitCount + 31) / 32) * 4;
  const xorSize = xorRowStride * height;
  const pixelOffset = headerSize;

  if (pixelOffset + xorSize > frame.length) {
    throw new Error('Die ICO-Pixeldaten sind unvollstaendig.');
  }

  return {
    headerSize,
    width,
    height,
    topDown,
    bitCount,
    xorRowStride,
    pixelOffset,
  };
}

async function decodeIcoDibToBitmap(frame: Uint8Array): Promise<ImageBitmap> {
  const { width, height, topDown, bitCount, xorRowStride, pixelOffset } = parseIcoDibHeader(frame);
  const bytesPerPixel = bitCount / 8;
  const xorSize = xorRowStride * height;

  const andOffset = pixelOffset + xorSize;
  const andRowStride = Math.floor((width + 31) / 32) * 4;
  const hasAndMask = andOffset + andRowStride * height <= frame.length;

  let hasExplicitAlpha = false;
  if (bitCount === 32) {
    for (let y = 0; y < height && !hasExplicitAlpha; y += 1) {
      const rowStart = pixelOffset + y * xorRowStride;
      for (let x = 0; x < width; x += 1) {
        if ((frame[rowStart + x * 4 + 3] ?? 0) > 0) {
          hasExplicitAlpha = true;
          break;
        }
      }
    }
  }

  const rgba = new Uint8ClampedArray(width * height * 4);
  for (let y = 0; y < height; y += 1) {
    const srcRow = topDown ? y : height - 1 - y;
    const rowStart = pixelOffset + srcRow * xorRowStride;
    const andRowStart = andOffset + srcRow * andRowStride;

    for (let x = 0; x < width; x += 1) {
      const srcIdx = rowStart + x * bytesPerPixel;
      const dstIdx = (y * width + x) * 4;
      const blue = frame[srcIdx] ?? 0;
      const green = frame[srcIdx + 1] ?? 0;
      const red = frame[srcIdx + 2] ?? 0;

      let alpha = 255;
      if (bitCount === 32 && hasExplicitAlpha) {
        alpha = frame[srcIdx + 3] ?? 255;
      } else if (hasAndMask) {
        const maskByte = frame[andRowStart + Math.floor(x / 8)] ?? 0;
        const maskBit = (maskByte >> (7 - (x % 8))) & 1;
        alpha = maskBit === 1 ? 0 : 255;
      }

      rgba[dstIdx] = red;
      rgba[dstIdx + 1] = green;
      rgba[dstIdx + 2] = blue;
      rgba[dstIdx + 3] = alpha;
    }
  }

  return createImageBitmap(new ImageData(rgba, width, height));
}

export function parseSvgNumber(value: string | null, fallback: number): number {
  if (!value) {
    return fallback;
  }
  const parsed = Number.parseFloat(value);
  return Number.isFinite(parsed) ? parsed : fallback;
}

export function parseSvgPoints(raw: string | null): Array<[number, number]> {
  if (!raw) {
    return [];
  }
  const matches = raw.match(/-?\d*\.?\d+(?:e[-+]?\d+)?/gi);
  if (!matches || matches.length < 2) {
    return [];
  }
  const points: Array<[number, number]> = [];
  for (let i = 0; i + 1 < matches.length; i += 2) {
    const x = Number.parseFloat(matches[i] ?? '0');
    const y = Number.parseFloat(matches[i + 1] ?? '0');
    if (Number.isFinite(x) && Number.isFinite(y)) {
      points.push([x, y]);
    }
  }
  return points;
}

function applySvgTransform(ctx: CanvasRenderingContext2D, transformAttr: string | null): void {
  if (!transformAttr) {
    return;
  }

  const commandPattern = /(translate|scale|rotate|matrix)\s*\(([^)]+)\)/gi;
  let match = commandPattern.exec(transformAttr);
  while (match !== null) {
    const fnName = (match[1] ?? '').toLowerCase();
    const args = (match[2] ?? '')
      .trim()
      .split(/[\s,]+/)
      .map((part) => Number.parseFloat(part))
      .filter((num) => Number.isFinite(num));

    if (fnName === 'translate' && args.length >= 1) {
      ctx.translate(args[0] ?? 0, args[1] ?? 0);
    } else if (fnName === 'scale' && args.length >= 1) {
      const sx = args[0] ?? 1;
      const sy = args[1] ?? sx;
      ctx.scale(sx, sy);
    } else if (fnName === 'rotate' && args.length >= 1) {
      const radians = ((args[0] ?? 0) * Math.PI) / 180;
      if (args.length >= 3) {
        const cx = args[1] ?? 0;
        const cy = args[2] ?? 0;
        ctx.translate(cx, cy);
        ctx.rotate(radians);
        ctx.translate(-cx, -cy);
      } else {
        ctx.rotate(radians);
      }
    } else if (fnName === 'matrix' && args.length === 6) {
      ctx.transform(args[0] ?? 1, args[1] ?? 0, args[2] ?? 0, args[3] ?? 1, args[4] ?? 0, args[5] ?? 0);
    }

    match = commandPattern.exec(transformAttr);
  }
}

export function isSafeSvgColor(value: string): boolean {
  const trimmed = value.trim().toLowerCase();
  if (trimmed === '' || trimmed === 'none' || trimmed === 'transparent' || trimmed.startsWith('url(')) {
    return false;
  }
  return true;
}

function renderSvgElementTree(ctx: CanvasRenderingContext2D, element: Element, inherited: SvgStyleState): boolean {
  const tag = element.localName.toLowerCase();
  if (tag === 'script' || tag === 'foreignobject' || tag === 'image' || tag === 'defs' || tag === 'style') {
    return false;
  }

  const fillAttr = element.getAttribute('fill');
  const strokeAttr = element.getAttribute('stroke');
  const strokeWidthAttr = element.getAttribute('stroke-width');
  const opacityAttr = element.getAttribute('opacity');

  const style: SvgStyleState = {
    fill: fillAttr !== null ? fillAttr.trim() : inherited.fill,
    stroke: strokeAttr !== null ? strokeAttr.trim() : inherited.stroke,
    strokeWidth:
      strokeWidthAttr !== null
        ? Math.max(0, parseSvgNumber(strokeWidthAttr, inherited.strokeWidth))
        : inherited.strokeWidth,
    opacity: opacityAttr !== null ? clamp(parseSvgNumber(opacityAttr, 1), 0, 1) * inherited.opacity : inherited.opacity,
  };

  ctx.save();
  ctx.globalAlpha = style.opacity;
  applySvgTransform(ctx, element.getAttribute('transform'));

  let drewAnything = false;

  const paintPath = (path: Path2D): void => {
    if (isSafeSvgColor(style.fill)) {
      ctx.fillStyle = style.fill;
      ctx.fill(path);
      drewAnything = true;
    }
    if (isSafeSvgColor(style.stroke) && style.strokeWidth > 0) {
      ctx.strokeStyle = style.stroke;
      ctx.lineWidth = style.strokeWidth;
      ctx.stroke(path);
      drewAnything = true;
    }
  };

  if (tag === 'path') {
    const d = element.getAttribute('d');
    if (d) {
      paintPath(new Path2D(d));
    }
  } else if (tag === 'rect') {
    const x = parseSvgNumber(element.getAttribute('x'), 0);
    const y = parseSvgNumber(element.getAttribute('y'), 0);
    const w = parseSvgNumber(element.getAttribute('width'), 0);
    const h = parseSvgNumber(element.getAttribute('height'), 0);
    const rx = Math.max(0, parseSvgNumber(element.getAttribute('rx'), 0));
    if (w > 0 && h > 0) {
      const path = new Path2D();
      if (rx > 0) {
        const radius = Math.min(rx, w / 2, h / 2);
        path.roundRect(x, y, w, h, radius);
      } else {
        path.rect(x, y, w, h);
      }
      paintPath(path);
    }
  } else if (tag === 'circle') {
    const cx = parseSvgNumber(element.getAttribute('cx'), 0);
    const cy = parseSvgNumber(element.getAttribute('cy'), 0);
    const r = parseSvgNumber(element.getAttribute('r'), 0);
    if (r > 0) {
      const path = new Path2D();
      path.arc(cx, cy, r, 0, Math.PI * 2);
      paintPath(path);
    }
  } else if (tag === 'ellipse') {
    const cx = parseSvgNumber(element.getAttribute('cx'), 0);
    const cy = parseSvgNumber(element.getAttribute('cy'), 0);
    const rx = parseSvgNumber(element.getAttribute('rx'), 0);
    const ry = parseSvgNumber(element.getAttribute('ry'), 0);
    if (rx > 0 && ry > 0) {
      const path = new Path2D();
      path.ellipse(cx, cy, rx, ry, 0, 0, Math.PI * 2);
      paintPath(path);
    }
  } else if (tag === 'line') {
    const x1 = parseSvgNumber(element.getAttribute('x1'), 0);
    const y1 = parseSvgNumber(element.getAttribute('y1'), 0);
    const x2 = parseSvgNumber(element.getAttribute('x2'), 0);
    const y2 = parseSvgNumber(element.getAttribute('y2'), 0);
    const path = new Path2D();
    path.moveTo(x1, y1);
    path.lineTo(x2, y2);
    paintPath(path);
  } else if (tag === 'polygon' || tag === 'polyline') {
    const points = parseSvgPoints(element.getAttribute('points'));
    const first = points[0];
    if (first && points.length >= 2) {
      const path = new Path2D();
      path.moveTo(first[0], first[1]);
      for (let i = 1; i < points.length; i += 1) {
        const pt = points[i];
        if (pt) {
          path.lineTo(pt[0], pt[1]);
        }
      }
      if (tag === 'polygon') {
        path.closePath();
      }
      paintPath(path);
    }
  }

  for (const child of Array.from(element.children)) {
    if (renderSvgElementTree(ctx, child, style)) {
      drewAnything = true;
    }
  }

  ctx.restore();
  return drewAnything;
}

/**
 * Safely rasterizes a local SVG file into an ImageBitmap without DOM injection,
 * without blob:/data: img URLs, and strictly honoring CSP img-src 'self'.
 */
async function rasterizeSvgToBitmap(file: File): Promise<ImageBitmap> {
  try {
    return await createImageBitmap(file);
  } catch {
    // Chromium does not support createImageBitmap on SVG; fall back to detached XML + Canvas 2D Path2D rendering.
  }

  const svgText = await file.text();
  const parser = new DOMParser();
  const xmlDoc = parser.parseFromString(svgText, 'image/svg+xml');
  const root = xmlDoc.documentElement;

  if (root?.localName.toLowerCase() !== 'svg' || xmlDoc.querySelector('parsererror') !== null) {
    throw new Error('Die SVG-Datei ist ungueltig oder beschaedigt.');
  }

  let vbX = 0;
  let vbY = 0;
  let vbW = parseSvgNumber(root.getAttribute('width'), 512);
  let vbH = parseSvgNumber(root.getAttribute('height'), 512);

  const viewBoxRaw = root.getAttribute('viewBox');
  if (viewBoxRaw) {
    const parts = viewBoxRaw
      .trim()
      .split(/[\s,]+/)
      .map((part) => Number.parseFloat(part));
    if (parts.length === 4 && parts.every((num) => Number.isFinite(num))) {
      vbX = parts[0] ?? 0;
      vbY = parts[1] ?? 0;
      vbW = Math.max(1, parts[2] ?? 512);
      vbH = Math.max(1, parts[3] ?? 512);
    }
  }

  vbW = Math.max(1, vbW);
  vbH = Math.max(1, vbH);

  const targetSize = 512;
  const aspect = vbW / vbH;
  const canvasW = aspect >= 1 ? targetSize : Math.max(64, Math.round(targetSize * aspect));
  const canvasH = aspect >= 1 ? Math.max(64, Math.round(targetSize / aspect)) : targetSize;

  const offscreen = document.createElement('canvas');
  offscreen.width = canvasW;
  offscreen.height = canvasH;
  const ctx = offscreen.getContext('2d');
  if (!ctx) {
    throw new Error('Canvas-Rendering ist in diesem Browser nicht verfuegbar.');
  }

  ctx.clearRect(0, 0, canvasW, canvasH);
  ctx.scale(canvasW / vbW, canvasH / vbH);
  ctx.translate(-vbX, -vbY);

  const drew = renderSvgElementTree(ctx, root, {
    fill: '#0f172a',
    stroke: 'none',
    strokeWidth: 1,
    opacity: 1,
  });

  if (!drew) {
    throw new Error(
      'Diese SVG-Datei enthaelt nicht unterstuetzte Elemente und konnte im Browser nicht gerastert werden. Bitte nutzen Sie JPEG, PNG, WebP oder ein einfaches Vektor-SVG.'
    );
  }

  return createImageBitmap(offscreen);
}

async function decodeFileToBitmap(file: File): Promise<ImageBitmap> {
  if (file.size <= 0) {
    throw new Error('Die ausgewaehlte Bilddatei ist leer.');
  }

  if (file.size > MAX_RAW_INPUT_BYTES) {
    throw new Error('Die Bilddatei ist zu gross (maximal 20 MB im Browser-Zuschnitt).');
  }

  const headerBuffer = await file.slice(0, 128).arrayBuffer();
  const headerBytes = new Uint8Array(headerBuffer);

  if (isIcoMagic(headerBytes) || file.name.toLowerCase().endsWith('.ico')) {
    return decodeIcoToBitmap(file);
  }

  if (looksLikeSvg(file, headerBytes)) {
    return rasterizeSvgToBitmap(file);
  }

  try {
    return await createImageBitmap(file);
  } catch {
    throw new Error(
      'Die ausgewaehlte Datei konnte nicht als Bild gelesen werden. Unterstuetzt werden JPEG, PNG, GIF, WebP, BMP, AVIF, ICO und SVG.'
    );
  }
}

function canvasToBlob(canvas: HTMLCanvasElement, mimeType: string, quality: number): Promise<Blob | null> {
  return new Promise((resolve) => {
    canvas.toBlob((blob) => resolve(blob), mimeType, quality);
  });
}

async function exportCroppedFile(state: CropState): Promise<{ file: File; previewCanvas: HTMLCanvasElement }> {
  const zoomFactor = state.zoomPercent / 100;
  let lastPreviewCanvas: HTMLCanvasElement | null = null;

  for (const dim of EXPORT_DIMENSION_STEPS) {
    const outCanvas = document.createElement('canvas');
    outCanvas.width = dim;
    outCanvas.height = dim;
    const ctx = outCanvas.getContext('2d');
    if (!ctx) {
      throw new Error('Canvas-Export ist in diesem Browser nicht verfuegbar.');
    }

    ctx.clearRect(0, 0, dim, dim);
    ctx.imageSmoothingEnabled = true;
    ctx.imageSmoothingQuality = 'high';

    const scaleRatio = dim / STAGE_CSS_SIZE;
    const drawW = state.bitmap.width * state.baseScale * zoomFactor * scaleRatio;
    const drawH = state.bitmap.height * state.baseScale * zoomFactor * scaleRatio;
    const drawX = (dim - drawW) / 2 + state.offsetX * scaleRatio;
    const drawY = (dim - drawH) / 2 + state.offsetY * scaleRatio;

    ctx.drawImage(state.bitmap, drawX, drawY, drawW, drawH);
    lastPreviewCanvas = outCanvas;

    for (const quality of WEBP_QUALITY_STEPS) {
      const webpBlob = await canvasToBlob(outCanvas, 'image/webp', quality);
      if (webpBlob && webpBlob.type === 'image/webp' && webpBlob.size > 0 && webpBlob.size <= MAX_OUTPUT_BYTES) {
        return {
          file: new File([webpBlob], 'avatar.webp', { type: 'image/webp' }),
          previewCanvas: outCanvas,
        };
      }
      if (webpBlob?.type !== 'image/webp') {
        break;
      }
    }
  }

  // Fallback for browsers without native WebP canvas export (server converts PNG to WebP transparently).
  if (lastPreviewCanvas) {
    const pngBlob = await canvasToBlob(lastPreviewCanvas, 'image/png', 0.92);
    if (pngBlob && pngBlob.size > 0) {
      return {
        file: new File([pngBlob], 'avatar.png', { type: 'image/png' }),
        previewCanvas: lastPreviewCanvas,
      };
    }
  }

  throw new Error('Das zugeschnittene Profilbild konnte nicht erzeugt werden.');
}

export function computeBaseCoverScale(bitmapWidth: number, bitmapHeight: number, stageSize = STAGE_CSS_SIZE): number {
  return Math.max(stageSize / bitmapWidth, stageSize / bitmapHeight);
}

export function clampCropOffsets(
  offsetX: number,
  offsetY: number,
  bitmapWidth: number,
  bitmapHeight: number,
  baseScale: number,
  zoomPercent: number,
  stageSize = STAGE_CSS_SIZE
): { offsetX: number; offsetY: number } {
  const zoomFactor = zoomPercent / 100;
  const drawW = bitmapWidth * baseScale * zoomFactor;
  const drawH = bitmapHeight * baseScale * zoomFactor;
  const maxOffsetX = Math.max(0, (drawW - stageSize) / 2);
  const maxOffsetY = Math.max(0, (drawH - stageSize) / 2);

  const clampedX = clamp(offsetX, -maxOffsetX, maxOffsetX);
  const clampedY = clamp(offsetY, -maxOffsetY, maxOffsetY);

  return {
    offsetX: clampedX === 0 ? 0 : clampedX,
    offsetY: clampedY === 0 ? 0 : clampedY,
  };
}

export function computeZoomUpdate(
  offsetX: number,
  offsetY: number,
  currentZoomPercent: number,
  nextZoomPercent: number,
  bitmapWidth: number,
  bitmapHeight: number,
  baseScale: number,
  stageSize = STAGE_CSS_SIZE
): { zoomPercent: number; offsetX: number; offsetY: number } {
  const clamped = clamp(Math.round(nextZoomPercent), MIN_ZOOM_PERCENT, MAX_ZOOM_PERCENT);
  const oldZoom = currentZoomPercent / 100;
  const newZoom = clamped / 100;
  let scaledOffsetX = offsetX;
  let scaledOffsetY = offsetY;

  if (oldZoom > 0) {
    const ratio = newZoom / oldZoom;
    scaledOffsetX *= ratio;
    scaledOffsetY *= ratio;
  }

  const clampedOffsets = clampCropOffsets(
    scaledOffsetX,
    scaledOffsetY,
    bitmapWidth,
    bitmapHeight,
    baseScale,
    clamped,
    stageSize
  );

  return {
    zoomPercent: clamped,
    offsetX: clampedOffsets.offsetX,
    offsetY: clampedOffsets.offsetY,
  };
}

function clampStateOffsets(state: CropState): void {
  const clamped = clampCropOffsets(
    state.offsetX,
    state.offsetY,
    state.bitmap.width,
    state.bitmap.height,
    state.baseScale,
    state.zoomPercent,
    STAGE_CSS_SIZE
  );
  state.offsetX = clamped.offsetX;
  state.offsetY = clamped.offsetY;
}

function drawStage(canvas: HTMLCanvasElement, state: CropState): void {
  const dpr = Math.min(window.devicePixelRatio || 1, 2);
  const targetPixelSize = Math.round(STAGE_CSS_SIZE * dpr);
  if (canvas.width !== targetPixelSize || canvas.height !== targetPixelSize) {
    canvas.width = targetPixelSize;
    canvas.height = targetPixelSize;
  }

  const ctx = canvas.getContext('2d');
  if (!ctx) {
    return;
  }

  ctx.save();
  ctx.scale(dpr, dpr);
  ctx.clearRect(0, 0, STAGE_CSS_SIZE, STAGE_CSS_SIZE);

  // Subtle checkerboard for transparent PNG / WebP / ICO / SVG previews.
  const tile = 16;
  for (let y = 0; y < STAGE_CSS_SIZE; y += tile) {
    for (let x = 0; x < STAGE_CSS_SIZE; x += tile) {
      ctx.fillStyle = ((x / tile + y / tile) & 1) === 0 ? '#f1f5f9' : '#e2e8f0';
      ctx.fillRect(x, y, tile, tile);
    }
  }

  const zoomFactor = state.zoomPercent / 100;
  const drawW = state.bitmap.width * state.baseScale * zoomFactor;
  const drawH = state.bitmap.height * state.baseScale * zoomFactor;
  const drawX = (STAGE_CSS_SIZE - drawW) / 2 + state.offsetX;
  const drawY = (STAGE_CSS_SIZE - drawH) / 2 + state.offsetY;

  ctx.imageSmoothingEnabled = true;
  ctx.imageSmoothingQuality = 'high';
  ctx.drawImage(state.bitmap, drawX, drawY, drawW, drawH);

  // Circular overlay guide matching Kiosk cards & profile avatar frames.
  const center = STAGE_CSS_SIZE / 2;
  const radius = STAGE_CSS_SIZE / 2 - 4;
  ctx.save();
  ctx.beginPath();
  ctx.rect(0, 0, STAGE_CSS_SIZE, STAGE_CSS_SIZE);
  ctx.arc(center, center, radius, 0, Math.PI * 2, true);
  ctx.fillStyle = 'rgba(15, 23, 42, 0.34)';
  ctx.fill('evenodd');

  ctx.beginPath();
  ctx.arc(center, center, radius, 0, Math.PI * 2);
  ctx.strokeStyle = 'rgba(255, 255, 255, 0.92)';
  ctx.lineWidth = 2;
  ctx.stroke();
  ctx.restore();

  ctx.restore();
}

function showWidgetError(widget: WidgetElements, message: string): void {
  if (!widget.statusEl) {
    return;
  }
  widget.statusEl.textContent = message;
  widget.statusEl.classList.add('avatar-crop-status-error');
  widget.statusEl.hidden = false;
}

function clearWidgetPreview(widget: WidgetElements): void {
  widget.input.value = '';
  if (widget.previewCanvas) {
    widget.previewCanvas.hidden = true;
  }
  if (widget.existingImg) {
    widget.existingImg.hidden = false;
  }
  if (widget.initials) {
    widget.initials.hidden = false;
  }
  if (widget.recropBtn) {
    widget.recropBtn.hidden = true;
  }
  if (widget.statusEl) {
    widget.statusEl.hidden = true;
    widget.statusEl.textContent = '';
    widget.statusEl.classList.remove('avatar-crop-status-error');
  }
}

export function initAvatarCropper(): void {
  const dialog = document.querySelector<HTMLDialogElement>('[data-avatar-crop-dialog]');
  const inputs = document.querySelectorAll<HTMLInputElement>('[data-avatar-crop-input]');
  if (!dialog || inputs.length === 0) {
    return;
  }

  const canvas = dialog.querySelector<HTMLCanvasElement>('[data-avatar-crop-canvas]');
  const zoomRange = dialog.querySelector<HTMLInputElement>('[data-avatar-crop-zoom]');
  const zoomValueEl = dialog.querySelector<HTMLElement>('[data-avatar-crop-zoom-value]');
  const zoomInBtn = dialog.querySelector<HTMLButtonElement>('[data-avatar-crop-zoom-in]');
  const zoomOutBtn = dialog.querySelector<HTMLButtonElement>('[data-avatar-crop-zoom-out]');
  const resetBtn = dialog.querySelector<HTMLButtonElement>('[data-avatar-crop-reset]');
  const cancelBtn = dialog.querySelector<HTMLButtonElement>('[data-avatar-crop-cancel]');
  const confirmBtn = dialog.querySelector<HTMLButtonElement>('[data-avatar-crop-confirm]');
  const errorBanner = dialog.querySelector<HTMLElement>('[data-avatar-crop-error]');

  if (!canvas || !zoomRange || !zoomValueEl || !confirmBtn || !cancelBtn) {
    return;
  }

  const lastSourceFileByInput = new WeakMap<HTMLInputElement, File>();
  let activeState: CropState | null = null;
  let rafPending = false;

  const scheduleDraw = (): void => {
    if (rafPending) {
      return;
    }
    rafPending = true;
    window.requestAnimationFrame(() => {
      rafPending = false;
      if (activeState) {
        drawStage(canvas, activeState);
      }
    });
  };

  const setDialogError = (message: string | null): void => {
    if (!errorBanner) {
      return;
    }
    if (message === null || message === '') {
      errorBanner.hidden = true;
      errorBanner.textContent = '';
    } else {
      errorBanner.textContent = message;
      errorBanner.hidden = false;
    }
  };

  const syncZoomControls = (zoomPercent: number): void => {
    zoomRange.value = String(zoomPercent);
    zoomValueEl.textContent = `${zoomPercent} %`;
  };

  const setZoom = (nextPercent: number): void => {
    if (!activeState) {
      return;
    }
    const updated = computeZoomUpdate(
      activeState.offsetX,
      activeState.offsetY,
      activeState.zoomPercent,
      nextPercent,
      activeState.bitmap.width,
      activeState.bitmap.height,
      activeState.baseScale,
      STAGE_CSS_SIZE
    );
    activeState.zoomPercent = updated.zoomPercent;
    activeState.offsetX = updated.offsetX;
    activeState.offsetY = updated.offsetY;
    syncZoomControls(updated.zoomPercent);
    scheduleDraw();
  };

  const closeAndCleanup = (): void => {
    if (!activeState) {
      return;
    }

    const finishingState = activeState;
    activeState = null;
    finishingState.bitmap.close();

    if (!finishingState.confirmed && !finishingState.isRecrop) {
      clearWidgetPreview(finishingState.widget);
      lastSourceFileByInput.delete(finishingState.widget.input);
    }
  };

  const openCropper = async (widget: WidgetElements, file: File, isRecrop: boolean): Promise<void> => {
    setDialogError(null);

    try {
      const bitmap = await decodeFileToBitmap(file);
      const baseScale = computeBaseCoverScale(bitmap.width, bitmap.height, STAGE_CSS_SIZE);

      if (activeState) {
        activeState.bitmap.close();
      }

      activeState = {
        widget,
        sourceFile: file,
        bitmap,
        baseScale,
        zoomPercent: MIN_ZOOM_PERCENT,
        offsetX: 0,
        offsetY: 0,
        isRecrop,
        confirmed: false,
        dragging: false,
        activePointerId: null,
        dragStartX: 0,
        dragStartY: 0,
        dragOriginOffsetX: 0,
        dragOriginOffsetY: 0,
      };

      syncZoomControls(MIN_ZOOM_PERCENT);
      confirmBtn.disabled = false;
      if (!dialog.open) {
        dialog.showModal();
      }
      drawStage(canvas, activeState);
    } catch (error: unknown) {
      const message =
        error instanceof Error ? error.message : 'Die ausgewaehlte Bilddatei konnte nicht geoeffnet werden.';
      if (!isRecrop) {
        clearWidgetPreview(widget);
        lastSourceFileByInput.delete(widget.input);
      }
      showWidgetError(widget, message);
    }
  };

  canvas.addEventListener('pointerdown', (event: PointerEvent) => {
    if (!activeState) {
      return;
    }
    event.preventDefault();
    activeState.dragging = true;
    activeState.activePointerId = event.pointerId;
    activeState.dragStartX = event.clientX;
    activeState.dragStartY = event.clientY;
    activeState.dragOriginOffsetX = activeState.offsetX;
    activeState.dragOriginOffsetY = activeState.offsetY;
    canvas.setPointerCapture(event.pointerId);
  });

  canvas.addEventListener('pointermove', (event: PointerEvent) => {
    if (!activeState?.dragging || activeState.activePointerId !== event.pointerId) {
      return;
    }
    const rect = canvas.getBoundingClientRect();
    const cssScale = rect.width > 0 ? STAGE_CSS_SIZE / rect.width : 1;
    const dx = (event.clientX - activeState.dragStartX) * cssScale;
    const dy = (event.clientY - activeState.dragStartY) * cssScale;
    activeState.offsetX = activeState.dragOriginOffsetX + dx;
    activeState.offsetY = activeState.dragOriginOffsetY + dy;
    clampStateOffsets(activeState);
    scheduleDraw();
  });

  const endPointerDrag = (event: PointerEvent): void => {
    if (!activeState || activeState.activePointerId !== event.pointerId) {
      return;
    }
    activeState.dragging = false;
    activeState.activePointerId = null;
    if (canvas.hasPointerCapture(event.pointerId)) {
      canvas.releasePointerCapture(event.pointerId);
    }
  };

  canvas.addEventListener('pointerup', endPointerDrag);
  canvas.addEventListener('pointercancel', endPointerDrag);

  canvas.addEventListener(
    'wheel',
    (event: WheelEvent) => {
      if (!activeState) {
        return;
      }
      event.preventDefault();
      const delta = event.deltaY < 0 ? 10 : -10;
      setZoom(activeState.zoomPercent + delta);
    },
    { passive: false }
  );

  canvas.addEventListener('keydown', (event: KeyboardEvent) => {
    if (!activeState) {
      return;
    }
    const step = event.shiftKey ? 24 : 8;
    if (event.key === 'ArrowLeft') {
      event.preventDefault();
      activeState.offsetX -= step;
      clampStateOffsets(activeState);
      scheduleDraw();
    } else if (event.key === 'ArrowRight') {
      event.preventDefault();
      activeState.offsetX += step;
      clampStateOffsets(activeState);
      scheduleDraw();
    } else if (event.key === 'ArrowUp') {
      event.preventDefault();
      activeState.offsetY -= step;
      clampStateOffsets(activeState);
      scheduleDraw();
    } else if (event.key === 'ArrowDown') {
      event.preventDefault();
      activeState.offsetY += step;
      clampStateOffsets(activeState);
      scheduleDraw();
    } else if (event.key === '+' || event.key === '=') {
      event.preventDefault();
      setZoom(activeState.zoomPercent + 15);
    } else if (event.key === '-') {
      event.preventDefault();
      setZoom(activeState.zoomPercent - 15);
    } else if (event.key === '0') {
      event.preventDefault();
      activeState.offsetX = 0;
      activeState.offsetY = 0;
      setZoom(MIN_ZOOM_PERCENT);
    }
  });

  zoomRange.addEventListener('input', () => {
    const parsed = Number.parseInt(zoomRange.value, 10);
    if (Number.isFinite(parsed)) {
      setZoom(parsed);
    }
  });

  zoomInBtn?.addEventListener('click', () => {
    if (activeState) {
      setZoom(activeState.zoomPercent + 15);
    }
  });

  zoomOutBtn?.addEventListener('click', () => {
    if (activeState) {
      setZoom(activeState.zoomPercent - 15);
    }
  });

  resetBtn?.addEventListener('click', () => {
    if (!activeState) {
      return;
    }
    activeState.offsetX = 0;
    activeState.offsetY = 0;
    setZoom(MIN_ZOOM_PERCENT);
  });

  cancelBtn.addEventListener('click', () => {
    if (dialog.open) {
      dialog.close();
    }
  });

  dialog.addEventListener('close', () => {
    closeAndCleanup();
  });

  confirmBtn.addEventListener('click', async () => {
    if (!activeState) {
      return;
    }

    const currentState = activeState;
    confirmBtn.disabled = true;
    setDialogError(null);

    try {
      const { file: croppedFile, previewCanvas: exportedCanvas } = await exportCroppedFile(currentState);
      const transfer = new DataTransfer();
      transfer.items.add(croppedFile);
      currentState.widget.input.files = transfer.files;

      lastSourceFileByInput.set(currentState.widget.input, currentState.sourceFile);

      if (currentState.widget.previewCanvas) {
        const previewCtx = currentState.widget.previewCanvas.getContext('2d');
        if (previewCtx) {
          const pw = currentState.widget.previewCanvas.width;
          const ph = currentState.widget.previewCanvas.height;
          previewCtx.clearRect(0, 0, pw, ph);
          previewCtx.drawImage(exportedCanvas, 0, 0, pw, ph);
        }
        currentState.widget.previewCanvas.hidden = false;
      }

      if (currentState.widget.existingImg) {
        currentState.widget.existingImg.hidden = true;
      }
      if (currentState.widget.initials) {
        currentState.widget.initials.hidden = true;
      }
      if (currentState.widget.recropBtn) {
        currentState.widget.recropBtn.hidden = false;
      }
      if (currentState.widget.statusEl) {
        const formatLabel = croppedFile.type === 'image/webp' ? 'WebP' : 'PNG';
        currentState.widget.statusEl.textContent = `Zuschnitt bereit (${formatLabel}, ${formatByteSize(croppedFile.size)}) - bitte "Profilbild speichern" klicken.`;
        currentState.widget.statusEl.classList.remove('avatar-crop-status-error');
        currentState.widget.statusEl.hidden = false;
      }

      currentState.confirmed = true;
      if (dialog.open) {
        dialog.close();
      }
    } catch (error: unknown) {
      const message = error instanceof Error ? error.message : 'Der Bildzuschnitt konnte nicht uebernommen werden.';
      setDialogError(message);
    } finally {
      confirmBtn.disabled = false;
    }
  });

  for (const input of inputs) {
    const widgetEl = input.closest<HTMLElement>('[data-avatar-upload-widget]') ?? input.parentElement;
    if (!widgetEl) {
      continue;
    }

    const widget: WidgetElements = {
      widget: widgetEl,
      input,
      previewCanvas: widgetEl.querySelector<HTMLCanvasElement>('[data-avatar-preview-canvas]'),
      existingImg: widgetEl.querySelector<HTMLElement>('[data-avatar-existing-img]'),
      initials: widgetEl.querySelector<HTMLElement>('[data-avatar-initials]'),
      statusEl: widgetEl.querySelector<HTMLElement>('[data-avatar-crop-status]'),
      recropBtn: widgetEl.querySelector<HTMLButtonElement>('[data-avatar-recrop-btn]'),
    };

    input.addEventListener('change', () => {
      const selectedFile = input.files?.[0];
      if (!selectedFile) {
        clearWidgetPreview(widget);
        lastSourceFileByInput.delete(input);
        return;
      }
      void openCropper(widget, selectedFile, false);
    });

    widget.recropBtn?.addEventListener('click', () => {
      const storedSource = lastSourceFileByInput.get(input);
      if (storedSource) {
        void openCropper(widget, storedSource, true);
      }
    });
  }
}
