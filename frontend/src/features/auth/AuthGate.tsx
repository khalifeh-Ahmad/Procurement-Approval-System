'use client';

import { useEffect, type ReactNode } from 'react';
import { usePathname, useRouter, useSearchParams } from 'next/navigation';
import type { Role } from '@/lib/api/types';
import { useSession } from '@/lib/session/SessionProvider';
import { ROLE_LABELS } from '@/lib/labels';
import { ROLE_HOMES } from './homes';

/**
 * Renders a role's screens only for a confirmed session with that role; anyone else goes to
 * their own role's screens. This is navigation, not security: the API still answers
 * 401/403/404 on its own for every call, and shapes every response by the caller's role.
 */
export function AuthGate({ role, children }: { role: Role; children: ReactNode }) {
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

  const otherHome = session.status === 'authenticated' && session.user.role !== role ? ROLE_HOMES[session.user.role] : undefined;

  useEffect(() => {
    if (otherHome) router.replace(otherHome);
  }, [otherHome, router]);

  if (session.status === 'loading' || session.status === 'anonymous' || otherHome) {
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

  if (session.user.role !== role) {
    return (
      <div className="notice notice-info" role="alert">
        <p className="notice-title">Not available yet</p>
        <p>
          You are signed in as {session.user.name} ({ROLE_LABELS[session.user.role]}). This version of the app has no
          screens for your role yet.
        </p>
        <button type="button" className="button button-secondary" onClick={() => void logout()}>
          Log out
        </button>
      </div>
    );
  }

  return <>{children}</>;
}
