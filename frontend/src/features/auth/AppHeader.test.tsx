import { render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { api } from '@/lib/api/endpoints';
import type { User } from '@/lib/api/types';
import { SessionProvider } from '@/lib/session/SessionProvider';
import { employee, financeUser, managerUser, procurementUser } from '@/test/fixtures';
import { navigationMock, resetNavigation } from '@/test/navigation';
import { AppHeader } from './AppHeader';

vi.mock('next/navigation', () => navigationMock);
vi.mock('@/lib/api/endpoints', () => ({ api: { me: vi.fn(), logout: vi.fn() } }));

async function renderHeader(user: User, pathname: string) {
  vi.mocked(api.me).mockResolvedValue(user);
  resetNavigation(pathname);
  render(
    <SessionProvider>
      <AppHeader />
    </SessionProvider>,
  );
  await screen.findByText(user.name);
}

const links = () => within(screen.getByRole('navigation', { name: 'Main' })).getAllByRole('link');

describe('AppHeader', () => {
  it.each([
    ['/procurement', 'Overview', procurementUser],
    ['/procurement/requests', 'Requests', procurementUser],
    ['/procurement/requests/5', 'Requests', procurementUser],
    ['/procurement/suppliers', 'Suppliers', procurementUser],
    ['/manager', 'Overview', managerUser],
    ['/manager/requests/5', 'Requests', managerUser],
  ])('at %s, marks only %s as current', async (pathname, current, user) => {
    await renderHeader(user, pathname);

    expect(links().filter((link) => link.hasAttribute('aria-current')).map((link) => link.textContent)).toEqual([current]);
    expect(screen.getByRole('link', { name: current })).toHaveAttribute('aria-current', 'page');
  });

  it.each([
    [procurementUser, '/procurement', ['Overview', '/procurement', 'Requests', '/procurement/requests', 'Suppliers', '/procurement/suppliers']],
    [managerUser, '/manager', ['Overview', '/manager', 'Requests', '/manager/requests']],
  ])('gives $role its own screens, and the brand leads to its Overview', async (user, home, expected) => {
    await renderHeader(user, home);

    expect(links().flatMap((link) => [link.textContent, link.getAttribute('href')])).toEqual(expected);
    expect(screen.getByRole('link', { name: 'Procurement' })).toHaveAttribute('href', home);
  });

  it.each([
    [employee, '/requests'],
    [financeUser, '/finance'],
  ])('gives $role no navigation, and the brand leads to its start screen', async (user, home) => {
    await renderHeader(user, home);

    expect(screen.queryByRole('navigation')).not.toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Procurement' })).toHaveAttribute('href', home);
  });
});
