import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  computeCanvasBackingSize,
  computePointerCanvasPoint,
  isValidSignatureMode,
  resolveInkColor,
  SIGNATURE_DEFAULT_INK,
  SIGNATURE_LOGICAL_HEIGHT,
  SIGNATURE_LOGICAL_WIDTH,
  validateSignatureSubmission,
} from '../../assets/reporting/signature-pad.ts';

describe('signature-pad pure logic', () => {
  it('validates supported signature modes fail-closed', () => {
    assert.equal(isValidSignatureMode('typed_name'), true);
    assert.equal(isValidSignatureMode('drawn_canvas'), true);
    assert.equal(isValidSignatureMode('svg'), false);
    assert.equal(isValidSignatureMode(''), false);
  });

  it('computes high-DPI canvas backing dimensions capped at 2x', () => {
    assert.deepEqual(computeCanvasBackingSize(SIGNATURE_LOGICAL_WIDTH, SIGNATURE_LOGICAL_HEIGHT, 1), {
      width: 600,
      height: 200,
      scale: 1,
    });
    assert.deepEqual(computeCanvasBackingSize(SIGNATURE_LOGICAL_WIDTH, SIGNATURE_LOGICAL_HEIGHT, 2), {
      width: 1200,
      height: 400,
      scale: 2,
    });
    assert.deepEqual(computeCanvasBackingSize(SIGNATURE_LOGICAL_WIDTH, SIGNATURE_LOGICAL_HEIGHT, 3.5), {
      width: 1200,
      height: 400,
      scale: 2,
    });
    assert.deepEqual(computeCanvasBackingSize(50, 20, Number.NaN), {
      width: 100,
      height: 40,
      scale: 1,
    });
  });

  it('maps and clamps pointer coordinates into logical canvas space', () => {
    assert.deepEqual(computePointerCanvasPoint(150, 75, 0, 25, 300, 100, 600, 200), {
      x: 300,
      y: 100,
    });
    assert.deepEqual(computePointerCanvasPoint(-50, 500, 0, 0, 300, 100, 600, 200), {
      x: 0,
      y: 200,
    });
    assert.deepEqual(computePointerCanvasPoint(10, 10, 0, 0, 0, 0, 600, 200), {
      x: 0,
      y: 0,
    });
  });

  it('resolves CSS ink token with safe default fallback', () => {
    assert.equal(resolveInkColor('  #1e293b  '), '#1e293b');
    assert.equal(resolveInkColor('   '), SIGNATURE_DEFAULT_INK);
  });

  it('validates submission requirements for typed_name and drawn_canvas modes', () => {
    assert.match(
      validateSignatureSubmission({
        confirmAccuracy: false,
        mode: 'typed_name',
        typedName: 'Erika Muster',
        hasDrawnStroke: false,
      }) ?? '',
      /Kontrollkaestchen/
    );

    assert.match(
      validateSignatureSubmission({
        confirmAccuracy: true,
        mode: 'typed_name',
        typedName: '   ',
        hasDrawnStroke: false,
      }) ?? '',
      /Namenszug/
    );

    assert.equal(
      validateSignatureSubmission({
        confirmAccuracy: true,
        mode: 'typed_name',
        typedName: 'Erika Muster',
        hasDrawnStroke: false,
      }),
      null
    );

    assert.match(
      validateSignatureSubmission({
        confirmAccuracy: true,
        mode: 'drawn_canvas',
        typedName: 'Erika Muster',
        hasDrawnStroke: false,
      }) ?? '',
      /zeichnen/
    );

    assert.equal(
      validateSignatureSubmission({
        confirmAccuracy: true,
        mode: 'drawn_canvas',
        typedName: '',
        hasDrawnStroke: true,
      }),
      null
    );
  });
});
