'use client';

import Link from 'next/link';
import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { usePathname } from 'next/navigation';
import type { Role } from '@/lib/api/types';
import { useSession } from '@/lib/session/SessionProvider';
import { ROLE_HOMES } from './homes';

type NavItem = { href: string; label: string };

// Employees and Finance have a single screen area, so no navigation.
const NAV: Partial<Record<Role, NavItem[]>> = {
  PROCUREMENT: [
    { href: '/procurement', label: 'Overview' },
    { href: '/procurement/requests', label: 'Requests' },
    { href: '/procurement/suppliers', label: 'Suppliers' },
  ],
  MANAGER: [
    { href: '/manager', label: 'Overview' },
    { href: '/manager/requests', label: 'Requests' },
  ],
};

export function AppHeader() {
  const { session, logout } = useSession();
  const [error, setError] = useState<string | null>(null);
  const role = session.status === 'authenticated' ? session.user.role : null;
  const items = role ? NAV[role] : undefined;

  return (
    <header className="app-header">
      <div className="app-header-inner">
        <Link href={(role && ROLE_HOMES[role]) ?? '/requests'} className="brand">
          Procurement
        </Link>
        {role && items && <MainNav items={items} home={ROLE_HOMES[role]} />}
        {session.status === 'authenticated' && (
          <div className="app-header-user">
            <span className="muted app-header-name">{session.user.name}</span>
            <button
              type="button"
              className="button button-secondary"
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

/**
 * The role's screens, with one pill that slides behind the current link. The pill is decoration:
 * until it is measured (or without layout, as in tests) the current link is styled directly.
 */
function MainNav({ items, home }: { items: NavItem[]; home: string }) {
  const pathname = usePathname();
  const navRef = useRef<HTMLElement>(null);
  const pillRef = useRef<HTMLSpanElement>(null);

  // The Overview lives at the root of the role's screens, so it is current only on its exact path.
  const isCurrent = ({ href }: NavItem) => pathname === href || (href !== home && pathname.startsWith(`${href}/`));

  useLayoutEffect(() => placePill(navRef.current, pillRef.current, true), [pathname]);

  useEffect(() => {
    if (!navRef.current || typeof ResizeObserver === 'undefined') return;
    const observer = new ResizeObserver(() => placePill(navRef.current, pillRef.current, false));
    observer.observe(navRef.current);
    return () => observer.disconnect();
  }, []);

  return (
    <nav aria-label="Main" className="main-nav" ref={navRef}>
      <span className="nav-pill" aria-hidden="true" ref={pillRef} />
      {items.map((item) => (
        <Link key={item.href} href={item.href} aria-current={isCurrent(item) ? 'page' : undefined}>
          {item.label}
        </Link>
      ))}
    </nav>
  );
}

/** Puts the pill behind the current link. `data-move` picks which edge leads (see globals.css). */
function placePill(nav: HTMLElement | null, pill: HTMLElement | null, animate: boolean) {
  const link = nav?.querySelector<HTMLElement>('[aria-current]');
  if (!nav || !pill) return;
  if (!link || link.offsetWidth === 0) {
    delete nav.dataset.measured;
    return;
  }

  const left = link.offsetLeft;
  const previous = nav.dataset.measured === undefined ? null : parseFloat(pill.style.left);
  pill.dataset.move = !animate || previous === null ? 'none' : left > previous ? 'right' : 'left';
  pill.style.left = `${left}px`;
  pill.style.right = `${nav.clientWidth - left - link.offsetWidth}px`;
  nav.dataset.measured = '';
}
