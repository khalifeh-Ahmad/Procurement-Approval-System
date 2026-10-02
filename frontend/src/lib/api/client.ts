// The only place the browser talks to the Laravel API.
//
// Auth is Sanctum's SPA cookie session (API contract §6): the browser holds the HttpOnly
// session cookie, which this code can never read, and every call goes out with
// `credentials: 'include'`. No bearer or other authentication token is used or stored.
// The one thing JavaScript does read is the non-HttpOnly XSRF-TOKEN cookie: mutations echo
// its value back as the X-XSRF-TOKEN header for CSRF protection.

export const API_URL = (process.env.NEXT_PUBLIC_API_URL ?? 'http://localhost:8000').replace(/\/+$/, '');

const XSRF_COOKIE = 'XSRF-TOKEN';

/** An error response in the contract's envelope (§4). Callers branch on `status` and `code`. */
export class ApiError extends Error {
  constructor(
    readonly status: number,
    readonly code: string,
    message: string,
    /** Field → messages, 422 only. Keys like `title` or `items.0.quantity`. */
    readonly errors: Record<string, string[]> = {},
    /** 409 only, e.g. `{ current_status: 'SUBMITTED' }`. */
    readonly details: Record<string, unknown> = {},
  ) {
    super(message);
    this.name = 'ApiError';
  }
}

/** The request never reached the API (offline, server down, CORS refused). */
export class NetworkError extends Error {
  constructor() {
    super('Cannot reach the server. Check your connection and try again.');
    this.name = 'NetworkError';
  }
}

type SessionLostListener = () => void;

let sessionLostListener: SessionLostListener | null = null;

/**
 * Called on any 401, and on a 419 that survives one CSRF refresh (§4: treat as expired).
 * The session provider registers itself here so every screen reacts the same way.
 */
export function onSessionLost(listener: SessionLostListener): () => void {
  sessionLostListener = listener;

  return () => {
    if (sessionLostListener === listener) sessionLostListener = null;
  };
}

function readCookie(name: string): string | null {
  if (typeof document === 'undefined') return null;

  for (const part of document.cookie.split(';')) {
    const [key, ...rest] = part.trim().split('=');
    // Laravel URL-encodes the cookie value; the header must carry the decoded token.
    if (key === name) return decodeURIComponent(rest.join('='));
  }

  return null;
}

async function send(path: string, method: string, body: unknown): Promise<Response> {
  const headers: Record<string, string> = { Accept: 'application/json' };

  if (body !== undefined) headers['Content-Type'] = 'application/json';

  if (method !== 'GET') {
    const token = readCookie(XSRF_COOKIE);
    if (token) headers['X-XSRF-TOKEN'] = token;
  }

  try {
    return await fetch(`${API_URL}${path}`, {
      method,
      headers,
      credentials: 'include',
      cache: 'no-store',
      body: body === undefined ? undefined : JSON.stringify(body),
    });
  } catch {
    throw new NetworkError();
  }
}

/** GET /sanctum/csrf-cookie: Laravel answers 204 and sets a fresh XSRF-TOKEN cookie. */
async function refreshCsrfCookie(): Promise<void> {
  const response = await send('/sanctum/csrf-cookie', 'GET', undefined);

  if (!response.ok) throw await toApiError(response);
}

async function toApiError(response: Response): Promise<ApiError> {
  let body: { code?: unknown; message?: unknown; errors?: unknown; details?: unknown } = {};

  try {
    body = await response.json();
  } catch {
    // Not our JSON envelope (e.g. a 500 HTML page); fall through to a generic message.
  }

  if (typeof body.code === 'string' && typeof body.message === 'string') {
    return new ApiError(
      response.status,
      body.code,
      body.message,
      (body.errors as Record<string, string[]>) ?? {},
      (body.details as Record<string, unknown>) ?? {},
    );
  }

  return new ApiError(response.status, 'SERVER_ERROR', 'Something went wrong on the server. Please try again.');
}

export async function apiRequest<T>(path: string, options: { method?: string; body?: unknown } = {}): Promise<T> {
  const method = options.method ?? 'GET';
  const mutating = method !== 'GET';

  if (mutating && !readCookie(XSRF_COOKIE)) await refreshCsrfCookie();

  let response = await send(path, method, options.body);

  // 419: the CSRF token is missing or stale. Fetch a fresh one and retry exactly once (§4).
  if (response.status === 419 && mutating) {
    await refreshCsrfCookie();
    response = await send(path, method, options.body);
  }

  if (!response.ok) {
    const error = await toApiError(response);

    if (response.status === 401 || response.status === 419) sessionLostListener?.();

    throw error;
  }

  if (response.status === 204) return undefined as T;

  return (await response.json()) as T;
}
