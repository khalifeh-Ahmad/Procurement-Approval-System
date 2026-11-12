'use client';

import Link from 'next/link';
import { useState } from 'react';
import { useSession } from '@/lib/session/SessionProvider';
import { ROLE_HOMES } from './homes';

export function AppHeader() {
  const { session, logout } = useSession();
  const [error, setError] = useState<string | null>(null);
  const role = session.status === 'authenticated' ? session.user.role : null;

  return (
    <header className="app-header">
      <div className="app-header-inner">
        <div className="app-header-nav">
          <Link href={(role && ROLE_HOMES[role]) ?? '/requests'} className="brand">
            Procurement
          </Link>
          {role === 'PROCUREMENT' && (
            <nav aria-label="Main">
              <Link href="/procurement/requests">Requests</Link>
              <Link href="/procurement/suppliers">Suppliers</Link>
            </nav>
          )}
          {role === 'MANAGER' && (
            <nav aria-label="Main">
              <Link href="/manager/requests">Requests</Link>
            </nav>
          )}
        </div>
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
