'use client';

import { useEffect, type ReactNode } from 'react';
import { usePathname, useRouter, useSearchParams } from 'next/navigation';
import { useSession } from '@/lib/session/SessionProvider';
import { ROLE_LABELS } from '@/lib/labels';

/**
 * Renders Employee screens only for a confirmed Employee session. This is navigation, not
 * security: the API still answers 401/403/404 on its own for every call.
 */
export function AuthGate({ children }: { children: ReactNode }) {
  const { session, logout, retry } = useSession();
  const router = useRouter();
  const pathname = usePathname();
  const searchParams = useSearchParams();

  useEffect(() => {
    if (session.status !== 'anonymous') return;

    const query = searchParams.toString();
    const next = encodeURIComponent(`${pathname}${query ? `?${query}` : ''}`);
    router.replace(session.reason === 'logged_out' ? '/login' : `/login?next=${next}`);
  }, [session, pathname, searchParams, router]);

  if (session.status === 'loading' || session.status === 'anonymous') {
    return <p className="page-status" role="status">Loading…</p>;
  }

  if (session.status === 'unavailable') {
    return (
      <div className="notice notice-error" role="alert">
        <p className="notice-title">Cannot check your session</p>
        <p>{session.message}</p>
        <button type="button" className="button button-secondary" onClick={retry}>
          Try again
        </button>
      </div>
    );
  }

  if (session.user.role !== 'EMPLOYEE') {
    return (
      <div className="notice notice-info" role="alert">
        <p className="notice-title">Not available yet</p>
        <p>
          You are signed in as {session.user.name} ({ROLE_LABELS[session.user.role]}). This version of the app only
          has the Employee screens.
        </p>
        <button type="button" className="button button-secondary" onClick={() => void logout()}>
          Log out
        </button>
      </div>
    );
  }

  return <>{children}</>;
}
