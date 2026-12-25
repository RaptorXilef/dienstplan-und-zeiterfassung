import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  clamp,
  clampCropOffsets,
  computeBaseCoverScale,
  computeZoomUpdate,
  formatByteSize,
  type IcoDibHeader,
  type IcoDirectoryEntry,
  isIcoMagic,
  isPngSignature,
  isSafeSvgColor,
  looksLikeSvgHeader,
  MAX_RAW_INPUT_BYTES,
  MAX_ZOOM_PERCENT,
  MIN_ZOOM_PERCENT,
  parseIcoDibHeader,
  parseSvgNumber,
  parseSvgPoints,
  readInt32Le,
  readUint16Le,
  readUint32Le,
  STAGE_CSS_SIZE,
  selectBestIcoEntry,
} from '../../assets/avatar-cropper.ts';

function writeUint16Le(buf: Uint8Array, offset: number, value: number): void {
  buf[offset] = value & 0xff;
  buf[offset + 1] = (value >>> 8) & 0xff;
}

function writeUint32Le(buf: Uint8Array, offset: number, value: number): void {
  buf[offset] = value & 0xff;
  buf[offset + 1] = (value >>> 8) & 0xff;
  buf[offset + 2] = (value >>> 16) & 0xff;
  buf[offset + 3] = (value >>> 24) & 0xff;
}

function writeInt32Le(buf: Uint8Array, offset: number, value: number): void {
  writeUint32Le(buf, offset, value >>> 0);
}

interface MockIcoSpec {
  rawWidth: number;
  rawHeight: number;
  bitCount: number;
  payload: Uint8Array;
  overrideOffset?: number;
  overrideLength?: number;
}

function buildIcoBuffer(entries: ReadonlyArray<MockIcoSpec>): Uint8Array {
  const dirSize = 6 + entries.length * 16;
  let totalPayloadSize = 0;
  for (const entry of entries) {
    totalPayloadSize += entry.payload.length;
  }

  const out = new Uint8Array(dirSize + totalPayloadSize);
  // ICONDIR header: reserved=0, type=1 (ICO), count=entries.length
  writeUint16Le(out, 0, 0);
  writeUint16Le(out, 2, 1);
  writeUint16Le(out, 4, entries.length);

  let payloadCursor = dirSize;
  entries.forEach((entry, index) => {
    const dirOffset = 6 + index * 16;
    out[dirOffset] = entry.rawWidth & 0xff;
    out[dirOffset + 1] = entry.rawHeight & 0xff;
    writeUint16Le(out, dirOffset + 4, 1);
    writeUint16Le(out, dirOffset + 6, entry.bitCount);
    writeUint32Le(out, dirOffset + 8, entry.overrideLength ?? entry.payload.length);
    writeUint32Le(out, dirOffset + 12, entry.overrideOffset ?? payloadCursor);
    out.set(entry.payload, payloadCursor);
    payloadCursor += entry.payload.length;
  });

  return out;
}

function buildDibFrame(options: {
  headerSize?: number;
  width: number;
  rawHeight: number;
  planes?: number;
  bitCount: number;
  compression?: number;
  pixelBytesLength?: number;
}): Uint8Array {
  const headerSize = options.headerSize ?? 40;
  const height = Math.floor(Math.abs(options.rawHeight) / 2);
  const xorRowStride = Math.floor((Math.max(0, options.width) * options.bitCount + 31) / 32) * 4;
  const defaultPixelBytes = xorRowStride * height;
  const pixelBytesLength = options.pixelBytesLength ?? defaultPixelBytes;
  const frame = new Uint8Array(Math.max(40, headerSize + pixelBytesLength));

  writeUint32Le(frame, 0, headerSize);
  writeInt32Le(frame, 4, options.width);
  writeInt32Le(frame, 8, options.rawHeight);
  writeUint16Le(frame, 12, options.planes ?? 1);
  writeUint16Le(frame, 14, options.bitCount);
  writeUint32Le(frame, 16, options.compression ?? 0);
  return frame;
}

describe('avatar-cropper pure logic', () => {
  describe('constants, clamp, and formatByteSize', () => {
    it('exports expected stage and zoom constants', () => {
      assert.equal(STAGE_CSS_SIZE, 320);
      assert.equal(MIN_ZOOM_PERCENT, 100);
      assert.equal(MAX_ZOOM_PERCENT, 400);
      assert.equal(MAX_RAW_INPUT_BYTES, 20 * 1024 * 1024);
    });

    it('clamps values cleanly and formats byte sizes with German MB decimal comma', () => {
      assert.equal(clamp(50, 100, 400), 100);
      assert.equal(clamp(250, 100, 400), 250);
      assert.equal(clamp(500, 100, 400), 400);

      assert.equal(formatByteSize(0), '0 B');
      assert.equal(formatByteSize(512), '512 B');
      assert.equal(formatByteSize(1024), '1 KB');
      assert.equal(formatByteSize(1024 * 1024), '1,00 MB');
      assert.equal(formatByteSize(Math.round(1.5 * 1024 * 1024)), '1,50 MB');
    });
  });

  describe('binary readers and signatures', () => {
    it('reads little-endian unsigned 16/32 and signed 32 integers accurately', () => {
      const bytes = new Uint8Array([0x34, 0x12, 0x01, 0x00, 0x00, 0x80, 0xc0, 0xff, 0xff, 0xff]);
      assert.equal(readUint16Le(bytes, 0), 0x1234);
      assert.equal(readUint32Le(bytes, 2), 0x80000001);
      assert.equal(readInt32Le(bytes, 6), -64);
    });

    it('detects PNG signatures and ICO magic bytes fail-closed', () => {
      const pngBytes = new Uint8Array([0x00, 0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a, 0x00]);
      assert.equal(isPngSignature(pngBytes, 1), true);
      assert.equal(isPngSignature(pngBytes, 0), false);
      assert.equal(isPngSignature(pngBytes.subarray(1, 7), 0), false);

      assert.equal(isIcoMagic(new Uint8Array([0, 0, 1, 0, 1, 0])), true);
      assert.equal(isIcoMagic(new Uint8Array([0, 0, 2, 0, 1, 0])), false);
      assert.equal(isIcoMagic(new Uint8Array([0, 0, 1, 0])), false);
    });

    it('identifies SVG headers by MIME, file extension, or XML/SVG prefix', () => {
      const encoder = new TextEncoder();
      const empty = new Uint8Array(0);

      assert.equal(looksLikeSvgHeader('image/svg+xml', 'avatar.bin', empty), true);
      assert.equal(looksLikeSvgHeader('application/octet-stream', 'LOGO.SVG', empty), true);
      assert.equal(looksLikeSvgHeader('', 'pic.bin', encoder.encode('  \n<svg viewBox="0 0 10 10"></svg>')), true);
      assert.equal(
        looksLikeSvgHeader('', 'pic.bin', encoder.encode('<?xml version="1.0"?><svg width="10"></svg>')),
        true
      );
      assert.equal(
        looksLikeSvgHeader('image/png', 'avatar.png', new Uint8Array([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a])),
        false
      );
    });
  });

  describe('selectBestIcoEntry', () => {
    const pngPayload = new Uint8Array([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a, 0x00, 0x00]);
    const dibPayload = buildDibFrame({ width: 16, rawHeight: 32, bitCount: 32 });

    it('decodes single-entry ICO and detects PNG vs DIB payload', () => {
      const pngIco = buildIcoBuffer([{ rawWidth: 64, rawHeight: 64, bitCount: 32, payload: pngPayload }]);
      const pngEntry: IcoDirectoryEntry = selectBestIcoEntry(pngIco);
      assert.deepEqual(pngEntry, {
        offset: 22,
        length: pngPayload.length,
        width: 64,
        height: 64,
        bitCount: 32,
      });
      assert.equal(isPngSignature(pngIco.subarray(pngEntry.offset, pngEntry.offset + pngEntry.length), 0), true);

      const dibIco = buildIcoBuffer([{ rawWidth: 16, rawHeight: 16, bitCount: 32, payload: dibPayload }]);
      const dibEntry = selectBestIcoEntry(dibIco);
      assert.equal(dibEntry.width, 16);
      assert.equal(isPngSignature(dibIco.subarray(dibEntry.offset, dibEntry.offset + dibEntry.length), 0), false);
    });

    it('selects largest entry (treating 0x0 as 256x256) and tie-breaks by bitCount', () => {
      const multiSize = buildIcoBuffer([
        { rawWidth: 16, rawHeight: 16, bitCount: 32, payload: dibPayload },
        { rawWidth: 0, rawHeight: 0, bitCount: 32, payload: pngPayload },
        { rawWidth: 48, rawHeight: 48, bitCount: 32, payload: dibPayload },
      ]);
      const largest = selectBestIcoEntry(multiSize);
      assert.equal(largest.width, 256);
      assert.equal(largest.height, 256);
      assert.equal(largest.length, pngPayload.length);

      const tieBreak = buildIcoBuffer([
        { rawWidth: 32, rawHeight: 32, bitCount: 8, payload: dibPayload },
        { rawWidth: 32, rawHeight: 32, bitCount: 32, payload: pngPayload },
      ]);
      const winner = selectBestIcoEntry(tieBreak);
      assert.equal(winner.bitCount, 32);
      assert.equal(winner.length, pngPayload.length);
    });

    it('skips corrupt or out-of-bounds directory entries and falls back to valid entry', () => {
      const mixed = buildIcoBuffer([
        { rawWidth: 0, rawHeight: 0, bitCount: 32, payload: pngPayload, overrideOffset: 999_999 },
        { rawWidth: 128, rawHeight: 128, bitCount: 32, payload: pngPayload, overrideLength: 4 },
        { rawWidth: 64, rawHeight: 64, bitCount: 32, payload: pngPayload, overrideOffset: 6 },
        { rawWidth: 32, rawHeight: 32, bitCount: 32, payload: pngPayload },
      ]);
      const best = selectBestIcoEntry(mixed);
      assert.equal(best.width, 32);
      assert.equal(best.height, 32);
    });

    it('fails closed on invalid magic, truncated headers, invalid count, or all-corrupt entries', () => {
      assert.throws(() => selectBestIcoEntry(new Uint8Array(10)), /beschaedigt oder unvollstaendig/);
      assert.throws(() => selectBestIcoEntry(new Uint8Array(30)), /beschaedigt oder unvollstaendig/);

      const zeroCount = new Uint8Array(22);
      zeroCount[2] = 1;
      assert.throws(() => selectBestIcoEntry(zeroCount), /keine gueltigen Einzelbilder/);

      const tooManyCount = new Uint8Array(22);
      tooManyCount[2] = 1;
      writeUint16Le(tooManyCount, 4, 65);
      assert.throws(() => selectBestIcoEntry(tooManyCount), /keine gueltigen Einzelbilder/);

      const truncatedDir = new Uint8Array(22);
      truncatedDir[2] = 1;
      writeUint16Le(truncatedDir, 4, 2);
      assert.throws(() => selectBestIcoEntry(truncatedDir), /beschaedigt/);

      const allCorrupt = buildIcoBuffer([
        { rawWidth: 32, rawHeight: 32, bitCount: 32, payload: pngPayload, overrideOffset: 5000 },
      ]);
      assert.throws(() => selectBestIcoEntry(allCorrupt), /kein lesbares Bild/);
    });
  });

  describe('parseIcoDibHeader', () => {
    it('parses valid 32-bit bottom-up, 32-bit top-down, and padded 24-bit DIB frames', () => {
      const bottomUp = buildDibFrame({ width: 16, rawHeight: 32, bitCount: 32 });
      const parsedBottomUp: IcoDibHeader = parseIcoDibHeader(bottomUp);
      assert.deepEqual(parsedBottomUp, {
        headerSize: 40,
        width: 16,
        height: 16,
        topDown: false,
        bitCount: 32,
        xorRowStride: 64,
        pixelOffset: 40,
      });

      const topDown = buildDibFrame({ width: 16, rawHeight: -32, bitCount: 32 });
      const parsedTopDown = parseIcoDibHeader(topDown);
      assert.equal(parsedTopDown.topDown, true);
      assert.equal(parsedTopDown.height, 16);

      // 3 px * 24 bpp = 72 bits -> padded to 96 bits = 12 bytes/row
      const dib24 = buildDibFrame({ width: 3, rawHeight: 6, bitCount: 24 });
      const parsed24 = parseIcoDibHeader(dib24);
      assert.equal(parsed24.bitCount, 24);
      assert.equal(parsed24.xorRowStride, 12);
      assert.equal(parsed24.height, 3);
    });

    it('rejects truncated, unsupported, or oversized DIB segments fail-closed', () => {
      assert.throws(() => parseIcoDibHeader(new Uint8Array(39)), /beschaedigt/);
      assert.throws(
        () => parseIcoDibHeader(buildDibFrame({ headerSize: 32, width: 16, rawHeight: 32, bitCount: 32 })),
        /nicht unterstuetzt/
      );
      assert.throws(
        () => parseIcoDibHeader(buildDibFrame({ width: 16, rawHeight: 32, planes: 2, bitCount: 32 })),
        /nicht unterstuetzt/
      );
      assert.throws(
        () => parseIcoDibHeader(buildDibFrame({ width: 16, rawHeight: 32, compression: 3, bitCount: 32 })),
        /nicht unterstuetzt/
      );
      assert.throws(
        () => parseIcoDibHeader(buildDibFrame({ width: 0, rawHeight: 32, bitCount: 32, pixelBytesLength: 64 })),
        /nicht unterstuetzt/
      );
      assert.throws(
        () => parseIcoDibHeader(buildDibFrame({ width: 4097, rawHeight: 32, bitCount: 32, pixelBytesLength: 64 })),
        /nicht unterstuetzt/
      );
      assert.throws(
        () => parseIcoDibHeader(buildDibFrame({ width: 16, rawHeight: 32, bitCount: 8, pixelBytesLength: 256 })),
        /nicht unterstuetzt/
      );
      assert.throws(
        () => parseIcoDibHeader(buildDibFrame({ width: 16, rawHeight: 32, bitCount: 32, pixelBytesLength: 16 })),
        /Pixeldaten sind unvollstaendig/
      );
    });
  });

  describe('crop geometry and zoom bounds', () => {
    it('computes cover scale for landscape, portrait, square, and small images', () => {
      assert.equal(computeBaseCoverScale(640, 320, 320), 1);
      assert.equal(computeBaseCoverScale(320, 640, 320), 1);
      assert.equal(computeBaseCoverScale(640, 640, 320), 0.5);
      assert.equal(computeBaseCoverScale(160, 80, 320), 4);
    });

    it('clamps pan offsets symmetrically within drawn cover bounds', () => {
      // 640x320 image at baseScale=1, zoom=100% -> drawW=640, drawH=320 -> maxOffsetX=160, maxOffsetY=0
      assert.deepEqual(clampCropOffsets(500, 50, 640, 320, 1, 100, 320), { offsetX: 160, offsetY: 0 });
      assert.deepEqual(clampCropOffsets(-500, -50, 640, 320, 1, 100, 320), { offsetX: -160, offsetY: 0 });

      // Square exact fit at 100% cannot drift
      assert.deepEqual(clampCropOffsets(25, -25, 320, 320, 1, 100, 320), { offsetX: 0, offsetY: 0 });
    });

    it('clamps zoom to 100..400, scales offsets proportionally, and clamps resulting offsets', () => {
      // Square 320x320, baseScale=1: zoom 200% -> draw=640 -> maxOffset=160.
      // Moving from 200% (offset 40, -60) to 400% scales offsets by 2 -> (80, -120), within maxOffset=480.
      assert.deepEqual(computeZoomUpdate(40, -60, 200, 450, 320, 320, 1, 320), {
        zoomPercent: 400,
        offsetX: 80,
        offsetY: -120,
      });

      // Zooming out below 100% clamps zoom to 100% and resets offsets to 0 for square cover
      assert.deepEqual(computeZoomUpdate(120, -120, 200, 50, 320, 320, 1, 320), {
        zoomPercent: 100,
        offsetX: 0,
        offsetY: 0,
      });

      // Fractional zoom rounds to nearest integer percent
      const rounded = computeZoomUpdate(0, 0, 100, 149.6, 320, 320, 1, 320);
      assert.equal(rounded.zoomPercent, 150);
    });
  });

  describe('SVG pure helpers', () => {
    it('parses SVG numbers with fallback', () => {
      assert.equal(parseSvgNumber('42.5', 0), 42.5);
      assert.equal(parseSvgNumber('-10', 0), -10);
      assert.equal(parseSvgNumber(null, 512), 512);
      assert.equal(parseSvgNumber('auto', 512), 512);
    });

    it('parses SVG point lists and ignores incomplete trailing coordinate', () => {
      assert.deepEqual(parseSvgPoints('0,0 10,20 1e2,-5.5'), [
        [0, 0],
        [10, 20],
        [100, -5.5],
      ]);
      assert.deepEqual(parseSvgPoints('1 2 3'), [[1, 2]]);
      assert.deepEqual(parseSvgPoints('42'), []);
      assert.deepEqual(parseSvgPoints(null), []);
    });

    it('accepts solid colors and rejects empty, none, transparent, and url() paints', () => {
      assert.equal(isSafeSvgColor('#0f172a'), true);
      assert.equal(isSafeSvgColor('rgb(15, 23, 42)'), true);
      assert.equal(isSafeSvgColor(''), false);
      assert.equal(isSafeSvgColor('  none  '), false);
      assert.equal(isSafeSvgColor('transparent'), false);
      assert.equal(isSafeSvgColor('url(#grad)'), false);
    });
  });
});
