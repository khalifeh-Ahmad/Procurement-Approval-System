import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError, NetworkError, apiRequest, onSessionLost } from './client';

const json = (status: number, body: unknown) =>
  new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });

/** Simulates Laravel issuing a (URL-encoded) XSRF-TOKEN cookie from /sanctum/csrf-cookie. */
function issueToken(token: string) {
  document.cookie = `XSRF-TOKEN=${encodeURIComponent(token)}; path=/`;
}

type Call = { url: string; init: RequestInit };

function mockFetch(handler: (url: string, init: RequestInit, n: number) => Response) {
  const calls: Call[] = [];
  vi.stubGlobal(
    'fetch',
    vi.fn(async (url: string, init: RequestInit) => {
      calls.push({ url, init });
      return handler(url, init, calls.length);
    }),
  );
  return calls;
}

const header = (call: Call, name: string) => (call.init.headers as Record<string, string>)[name];

describe('apiRequest', () => {
  beforeEach(() => vi.unstubAllGlobals());
  afterEach(() => vi.unstubAllGlobals());

  it('sends cookies and JSON headers, and no CSRF header on a GET', async () => {
    issueToken('abc');
    const calls = mockFetch(() => json(200, { data: { id: 1 } }));

    await expect(apiRequest('/api/me')).resolves.toEqual({ data: { id: 1 } });

    expect(calls).toHaveLength(1);
    expect(calls[0].url).toBe('http://localhost:8000/api/me');
    expect(calls[0].init.credentials).toBe('include');
    expect(header(calls[0], 'Accept')).toBe('application/json');
    expect(header(calls[0], 'X-XSRF-TOKEN')).toBeUndefined();
    expect(header(calls[0], 'Authorization')).toBeUndefined();
  });

  it('fetches the CSRF cookie before the first mutation and sends the decoded token', async () => {
    const calls = mockFetch((url) => {
      if (url.endsWith('/sanctum/csrf-cookie')) {
        issueToken('tok/en+=');
        return new Response(null, { status: 204 });
      }
      return json(201, { data: { id: 7 } });
    });

    await apiRequest('/api/requests', { method: 'POST', body: { title: null } });

    expect(calls.map((c) => c.url)).toEqual([
      'http://localhost:8000/sanctum/csrf-cookie',
      'http://localhost:8000/api/requests',
    ]);
    expect(header(calls[1], 'X-XSRF-TOKEN')).toBe('tok/en+=');
    expect(header(calls[1], 'Content-Type')).toBe('application/json');
    expect(calls[1].init.body).toBe('{"title":null}');
  });

  it('on 419 refreshes the CSRF cookie and retries the mutation once', async () => {
    issueToken('stale');
    const calls = mockFetch((url, init) => {
      if (url.endsWith('/sanctum/csrf-cookie')) {
        issueToken('fresh');
        return new Response(null, { status: 204 });
      }
      return header({ url, init }, 'X-XSRF-TOKEN') === 'fresh'
        ? json(200, { data: { id: 7 } })
        : json(419, { code: 'CSRF_TOKEN_MISMATCH', message: 'CSRF token mismatch.' });
    });

    await expect(apiRequest('/api/requests/7/submit', { method: 'POST' })).resolves.toEqual({ data: { id: 7 } });
    expect(calls.map((c) => c.url.replace('http://localhost:8000', ''))).toEqual([
      '/api/requests/7/submit',
      '/sanctum/csrf-cookie',
      '/api/requests/7/submit',
    ]);
  });

  it('treats a 419 that survives the retry as a lost session', async () => {
    issueToken('stale');
    const lost = vi.fn();
    const stop = onSessionLost(lost);
    const calls = mockFetch((url) =>
      url.endsWith('/sanctum/csrf-cookie')
        ? new Response(null, { status: 204 })
        : json(419, { code: 'CSRF_TOKEN_MISMATCH', message: 'CSRF token mismatch.' }),
    );

    const error = (await apiRequest('/api/logout', { method: 'POST' }).catch((e: unknown) => e)) as ApiError;

    expect(error).toBeInstanceOf(ApiError);
    expect(error.status).toBe(419);
    expect(calls).toHaveLength(3); // request, refresh, one retry — never a loop
    expect(lost).toHaveBeenCalledOnce();
    stop();
  });

  it('reports a 401 to the session listener', async () => {
    const lost = vi.fn();
    const stop = onSessionLost(lost);
    mockFetch(() => json(401, { code: 'UNAUTHENTICATED', message: 'Unauthenticated.' }));

    await expect(apiRequest('/api/requests')).rejects.toMatchObject({ status: 401, code: 'UNAUTHENTICATED' });
    expect(lost).toHaveBeenCalledOnce();
    stop();
  });

  it('parses the error envelope: 422 errors and 409 details', async () => {
    issueToken('t');
    mockFetch((url) =>
      url.endsWith('/submit')
        ? json(422, {
            code: 'SUBMISSION_INCOMPLETE',
            message: 'The request is incomplete and cannot be submitted.',
            errors: { title: ['A title is required.'] },
          })
        : json(409, {
            code: 'REQUEST_NOT_DRAFT',
            message: 'Request has already been submitted.',
            details: { current_status: 'SUBMITTED' },
          }),
    );

    await expect(apiRequest('/api/requests/1/submit', { method: 'POST' })).rejects.toMatchObject({
      status: 422,
      code: 'SUBMISSION_INCOMPLETE',
      errors: { title: ['A title is required.'] },
    });
    await expect(apiRequest('/api/requests/1', { method: 'PUT', body: {} })).rejects.toMatchObject({
      status: 409,
      code: 'REQUEST_NOT_DRAFT',
      details: { current_status: 'SUBMITTED' },
    });
  });

  it('never shows a non-envelope body (e.g. a 500 page) to the user', async () => {
    mockFetch(() => new Response('<html>Stack trace…</html>', { status: 500 }));

    await expect(apiRequest('/api/requests')).rejects.toMatchObject({
      status: 500,
      code: 'SERVER_ERROR',
      message: 'Something went wrong on the server. Please try again.',
    });
  });

  it('turns a failed connection into a NetworkError', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('Failed to fetch')));

    await expect(apiRequest('/api/me')).rejects.toBeInstanceOf(NetworkError);
  });
});
