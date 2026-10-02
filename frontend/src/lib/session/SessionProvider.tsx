'use client';

import { createContext, useCallback, useContext, useEffect, useMemo, useState, type ReactNode } from 'react';
import { ApiError, onSessionLost } from '@/lib/api/client';
import { api } from '@/lib/api/endpoints';
import type { User } from '@/lib/api/types';

// Who is logged in, as last confirmed by the API. The session itself lives in Laravel's
// HttpOnly cookie; this only mirrors /api/me so screens can render. Nothing is persisted
// in localStorage, and a reload always asks the API again.

export type SessionState =
  | { status: 'loading' }
  | { status: 'unavailable'; message: string }
  | { status: 'anonymous'; reason?: 'expired' | 'logged_out' }
  | { status: 'authenticated'; user: User };

interface SessionContextValue {
  session: SessionState;
  login: (email: string, password: string) => Promise<User>;
  logout: () => Promise<void>;
  retry: () => void;
}

const SessionContext = createContext<SessionContextValue | null>(null);

export function SessionProvider({ children }: { children: ReactNode }) {
  const [session, setSession] = useState<SessionState>({ status: 'loading' });
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    let active = true;

    api
      .me()
      .then((user) => active && setSession({ status: 'authenticated', user }))
      .catch((error: unknown) => {
        if (!active) return;
        if (error instanceof ApiError && error.status === 401) setSession({ status: 'anonymous' });
        else setSession({ status: 'unavailable', message: (error as Error).message });
      });

    return () => {
      active = false;
    };
  }, [attempt]);

  // Any 401 (or unrecoverable 419) from any screen ends the session in the UI.
  useEffect(
    () =>
      onSessionLost(() =>
        setSession((current) =>
          current.status === 'authenticated' ? { status: 'anonymous', reason: 'expired' } : current,
        ),
      ),
    [],
  );

  const login = useCallback(async (email: string, password: string) => {
    const user = await api.login(email, password);
    setSession({ status: 'authenticated', user });
    return user;
  }, []);

  const logout = useCallback(async () => {
    try {
      await api.logout();
    } catch (error) {
      // Already logged out on the server (401/419): the outcome the user asked for.
      if (!(error instanceof ApiError && (error.status === 401 || error.status === 419))) throw error;
    }
    setSession({ status: 'anonymous', reason: 'logged_out' });
  }, []);

  const retry = useCallback(() => {
    setSession({ status: 'loading' });
    setAttempt((n) => n + 1);
  }, []);

  const value = useMemo(() => ({ session, login, logout, retry }), [session, login, logout, retry]);

  return <SessionContext.Provider value={value}>{children}</SessionContext.Provider>;
}

export function useSession(): SessionContextValue {
  const value = useContext(SessionContext);
  if (!value) throw new Error('useSession must be used inside <SessionProvider>.');
  return value;
}

/** Only same-app paths are accepted as a post-login destination (no open redirect). */
export function safeNextPath(next: string | null): string {
  return next && next.startsWith('/') && !next.startsWith('//') && !next.startsWith('/\\') ? next : '/requests';
}
