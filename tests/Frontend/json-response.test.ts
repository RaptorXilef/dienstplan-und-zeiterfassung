import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  isLoginRedirectResponse,
  parseJsonResponse,
  SESSION_EXPIRED_MESSAGE,
  SessionExpiredError,
} from '../../assets/ui/json-response.ts';

function createRedirectedResponse(url: string, body: string, contentType: string): Response {
  const response = new Response(body, {
    status: 200,
    headers: { 'content-type': contentType },
  });
  Object.defineProperty(response, 'redirected', { value: true });
  Object.defineProperty(response, 'url', { value: url });
  return response;
}

describe('json-response session expiry guard (L-02)', () => {
  it('throws SessionExpiredError with clear German message on 302 -> /login HTML redirect', async () => {
    const response = createRedirectedResponse(
      'https://app.example.test/login',
      '<!DOCTYPE html><html><body>Login</body></html>',
      'text/html; charset=UTF-8'
    );

    assert.equal(isLoginRedirectResponse(response), true);
    await assert.rejects(
      () => parseJsonResponse<{ ok: boolean }>(response),
      (err: unknown) => {
        assert.ok(err instanceof SessionExpiredError);
        assert.equal(err.message, SESSION_EXPIRED_MESSAGE);
        return true;
      }
    );
  });

  it('throws SessionExpiredError on non-JSON HTML response without redirect flag', async () => {
    const response = new Response('<html><body>Anmeldung</body></html>', {
      status: 200,
      headers: { 'content-type': 'text/html; charset=utf-8' },
    });

    assert.equal(isLoginRedirectResponse(response), true);
    await assert.rejects(() => parseJsonResponse(response), SessionExpiredError);
  });

  it('throws SessionExpiredError on HTTP 401 Unauthorized', async () => {
    const response = new Response(JSON.stringify({ error: 'Unauthorized' }), {
      status: 401,
      headers: { 'content-type': 'application/json' },
    });

    assert.equal(isLoginRedirectResponse(response), true);
    await assert.rejects(() => parseJsonResponse(response), SessionExpiredError);
  });

  it('parses valid application/json responses cleanly (including 409 Conflict JSON)', async () => {
    const okResponse = new Response(JSON.stringify({ ok: true, saved: true }), {
      status: 200,
      headers: { 'content-type': 'application/json; charset=utf-8' },
    });
    assert.equal(isLoginRedirectResponse(okResponse), false);
    const parsedOk = await parseJsonResponse<{ ok: boolean; saved: boolean }>(okResponse);
    assert.deepEqual(parsedOk, { ok: true, saved: true });

    const conflictResponse = new Response(JSON.stringify({ error: 'Konflikt', code: 'schedule_conflict' }), {
      status: 409,
      headers: { 'content-type': 'application/json' },
    });
    assert.equal(isLoginRedirectResponse(conflictResponse), false);
    const parsedConflict = await parseJsonResponse<{ error: string; code: string }>(conflictResponse);
    assert.deepEqual(parsedConflict, { error: 'Konflikt', code: 'schedule_conflict' });
  });
});
