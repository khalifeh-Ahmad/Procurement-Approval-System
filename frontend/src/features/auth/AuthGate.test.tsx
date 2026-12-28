import { act, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError, apiRequest } from '@/lib/api/client';
import { api } from '@/lib/api/endpoints';
import { SessionProvider } from '@/lib/session/SessionProvider';
import { navigationMock, resetNavigation, router } from '@/test/navigation';
import { employee, financeUser, managerUser, procurementUser } from '@/test/fixtures';
import { AuthGate } from './AuthGate';

vi.mock('next/navigation', () => navigationMock);
vi.mock('@/lib/api/endpoints', () => ({ api: { me: vi.fn(), logout: vi.fn() } }));

const renderGate = () =>
  render(
    <SessionProvider>
      <AuthGate role="EMPLOYEE">
        <p>Employee screen</p>
      </AuthGate>
    </SessionProvider>,
  );

describe('AuthGate (session restoration through /api/me)', () => {
  beforeEach(() => resetNavigation('/requests/42', 'tab=x'));

  it('shows a loading state, then the screen for a restored Employee session', async () => {
    let resolve!: (u: typeof employee) => void;
    vi.mocked(api.me).mockReturnValue(new Promise((r) => (resolve = r)));

    renderGate();
    expect(screen.getByRole('status')).toHaveTextContent('Loading');

    await act(async () => resolve(employee));
    expect(screen.getByText('Employee screen')).toBeInTheDocument();
    expect(router.replace).not.toHaveBeenCalled();
  });

  it('sends a visitor without a session to login, remembering where they were', async () => {
    vi.mocked(api.me).mockRejectedValue(new ApiError(401, 'UNAUTHENTICATED', 'Unauthenticated.'));

    renderGate();

    await waitFor(() => expect(router.replace).toHaveBeenCalledWith('/login?next=%2Frequests%2F42%3Ftab%3Dx'));
    expect(screen.queryByText('Employee screen')).not.toBeInTheDocument();
  });

  it('sends a Manager to the Manager screens instead of the Employee screens', async () => {
    vi.mocked(api.me).mockResolvedValue(managerUser);

    renderGate();

    await waitFor(() => expect(router.replace).toHaveBeenCalledWith('/manager'));
    expect(screen.queryByText('Employee screen')).not.toBeInTheDocument();
  });

  it.each([
    ['an Employee', employee, '/requests'],
    ['Procurement', procurementUser, '/procurement'],
    ['Finance', financeUser, '/finance'],
  ])('sends %s away from the Manager screens', async (_label, user, home) => {
    vi.mocked(api.me).mockResolvedValue(user);

    render(
      <SessionProvider>
        <AuthGate role="MANAGER">
          <p>Manager screen</p>
        </AuthGate>
      </SessionProvider>,
    );

    await waitFor(() => expect(router.replace).toHaveBeenCalledWith(home));
    expect(screen.queryByText('Manager screen')).not.toBeInTheDocument();
  });

  it('shows the Manager screens to a Manager', async () => {
    vi.mocked(api.me).mockResolvedValue(managerUser);

    render(
      <SessionProvider>
        <AuthGate role="MANAGER">
          <p>Manager screen</p>
        </AuthGate>
      </SessionProvider>,
    );

    expect(await screen.findByText('Manager screen')).toBeInTheDocument();
    expect(router.replace).not.toHaveBeenCalled();
  });

  it('sends Finance to its own screens instead of the Employee screens', async () => {
    vi.mocked(api.me).mockResolvedValue(financeUser);

    renderGate();

    await waitFor(() => expect(router.replace).toHaveBeenCalledWith('/finance'));
    expect(screen.queryByText('Employee screen')).not.toBeInTheDocument();
  });

  it.each([
    ['an Employee', employee, '/requests'],
    ['Procurement', procurementUser, '/procurement'],
    ['a Manager', managerUser, '/manager'],
    ['Finance', financeUser, null],
  ])('shows the Finance screens only to Finance: %s', async (_label, user, home) => {
    vi.mocked(api.me).mockResolvedValue(user);

    render(
      <SessionProvider>
        <AuthGate role="FINANCE">
          <p>Finance screen</p>
        </AuthGate>
      </SessionProvider>,
    );

    if (home === null) {
      expect(await screen.findByText('Finance screen')).toBeInTheDocument();
      expect(router.replace).not.toHaveBeenCalled();
    } else {
      await waitFor(() => expect(router.replace).toHaveBeenCalledWith(home));
      expect(screen.queryByText('Finance screen')).not.toBeInTheDocument();
    }
  });

  it('sends Procurement to its own screens instead of the Employee screens', async () => {
    vi.mocked(api.me).mockResolvedValue(procurementUser);

    renderGate();

    await waitFor(() => expect(router.replace).toHaveBeenCalledWith('/procurement'));
    expect(screen.queryByText('Employee screen')).not.toBeInTheDocument();
  });

  it('sends an Employee away from the Procurement screens', async () => {
    vi.mocked(api.me).mockResolvedValue(employee);

    render(
      <SessionProvider>
        <AuthGate role="PROCUREMENT">
          <p>Procurement screen</p>
        </AuthGate>
      </SessionProvider>,
    );

    await waitFor(() => expect(router.replace).toHaveBeenCalledWith('/requests'));
    expect(screen.queryByText('Procurement screen')).not.toBeInTheDocument();
  });

  it('offers a retry when the API cannot be reached', async () => {
    vi.mocked(api.me).mockRejectedValueOnce(new Error('Cannot reach the server.')).mockResolvedValueOnce(employee);

    renderGate();
    (await screen.findByRole('button', { name: 'Try again' })).click();

    expect(await screen.findByText('Employee screen')).toBeInTheDocument();
  });

  it('returns to login when any later call answers 401 (session expired)', async () => {
    vi.mocked(api.me).mockResolvedValue(employee);
    renderGate();
    expect(await screen.findByText('Employee screen')).toBeInTheDocument();

    vi.stubGlobal(
      'fetch',
      vi.fn(async () => new Response(JSON.stringify({ code: 'UNAUTHENTICATED', message: 'Unauthenticated.' }), { status: 401 })),
    );
    await act(() => apiRequest('/api/requests').catch(() => undefined));

    expect(router.replace).toHaveBeenCalledWith('/login?next=%2Frequests%2F42%3Ftab%3Dx');
    expect(screen.queryByText('Employee screen')).not.toBeInTheDocument();
    vi.unstubAllGlobals();
  });
});
