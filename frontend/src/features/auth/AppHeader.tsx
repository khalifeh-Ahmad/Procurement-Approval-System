'use client';

import Link from 'next/link';
import { useState } from 'react';
import { useSession } from '@/lib/session/SessionProvider';

export function AppHeader() {
  const { session, logout } = useSession();
  const [error, setError] = useState<string | null>(null);

  return (
    <header className="app-header">
      <div className="app-header-inner">
        <Link href="/requests" className="brand">
          Procurement
        </Link>
        {session.status === 'authenticated' && (
          <div className="app-header-user">
            <span className="muted">{session.user.name}</span>
            <button
              type="button"
              className="button button-link"
              onClick={() => logout().catch((e: Error) => setError(e.message))}
            >
              Log out
            </button>
          </div>
        )}
      </div>
      {error && (
        <p className="notice notice-error app-header-error" role="alert">
          Logout failed: {error}
        </p>
      )}
    </header>
  );
}
