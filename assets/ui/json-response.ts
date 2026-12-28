export const SESSION_EXPIRED_MESSAGE =
  'Ihre Sitzung ist abgelaufen. Bitte laden Sie die Seite neu und melden Sie sich erneut an.';

export class SessionExpiredError extends Error {
  constructor(message = SESSION_EXPIRED_MESSAGE) {
    super(message);
    this.name = 'SessionExpiredError';
  }
}

export function isLoginRedirectResponse(response: Response): boolean {
  if (response.status === 401) {
    return true;
  }

  if (response.redirected) {
    try {
      const origin =
        typeof globalThis.location?.origin === 'string' && globalThis.location.origin !== 'null'
          ? globalThis.location.origin
          : 'http://localhost';
      const pathname = new URL(response.url, origin).pathname;
      if (pathname === '/login' || pathname.startsWith('/login/')) {
        return true;
      }
    } catch {
      return true;
    }

    return true;
  }

  const contentType = response.headers.get('content-type') ?? '';
  return contentType !== '' && !contentType.toLowerCase().includes('application/json');
}

export async function parseJsonResponse<T>(response: Response): Promise<T> {
  if (isLoginRedirectResponse(response)) {
    throw new SessionExpiredError();
  }

  return (await response.json()) as T;
}
