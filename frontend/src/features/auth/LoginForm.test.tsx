import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/lib/api/client';
import { api } from '@/lib/api/endpoints';
import { SessionProvider } from '@/lib/session/SessionProvider';
import { navigationMock, resetNavigation, router } from '@/test/navigation';
import { employee } from '@/test/fixtures';
import { LoginForm } from './LoginForm';

vi.mock('next/navigation', () => navigationMock);
vi.mock('@/lib/api/endpoints', () => ({ api: { me: vi.fn(), login: vi.fn(), logout: vi.fn() } }));

async function renderLogin() {
  render(
    <SessionProvider>
      <LoginForm />
    </SessionProvider>,
  );
  await waitFor(() => expect(screen.getByRole('button', { name: 'Log in' })).toBeEnabled());
}

async function logIn(email = 'employee@procurement.test', password = 'secret') {
  await userEvent.type(screen.getByLabelText('Email'), email);
  await userEvent.type(screen.getByLabelText('Password'), password);
  await userEvent.click(screen.getByRole('button', { name: 'Log in' }));
}

describe('LoginForm', () => {
  beforeEach(() => {
    resetNavigation('/login', 'next=%2Frequests%2F5');
    vi.mocked(api.me).mockRejectedValue(new ApiError(401, 'UNAUTHENTICATED', 'Unauthenticated.'));
  });

  it('logs in and continues to the remembered page', async () => {
    vi.mocked(api.login).mockResolvedValue(employee);
    await renderLogin();

    await logIn();

    expect(api.login).toHaveBeenCalledWith('employee@procurement.test', 'secret');
    await waitFor(() => expect(router.replace).toHaveBeenCalledWith('/requests/5'));
  });

  it('ignores a "next" that points to another site', async () => {
    resetNavigation('/login', 'next=%2F%2Fevil.example');
    vi.mocked(api.login).mockResolvedValue(employee);
    await renderLogin();

    await logIn();

    await waitFor(() => expect(router.replace).toHaveBeenCalledWith('/requests'));
  });

  it('shows wrong credentials (422) on the email field', async () => {
    vi.mocked(api.login).mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'The given data was invalid.', {
        email: ['These credentials do not match our records.'],
      }),
    );
    await renderLogin();

    await logIn();

    expect(await screen.findByText('These credentials do not match our records.')).toBeInTheDocument();
    expect(screen.getByLabelText('Email')).toHaveAttribute('aria-invalid', 'true');
    expect(router.replace).not.toHaveBeenCalled();
  });

  it('shows the throttle message (429)', async () => {
    vi.mocked(api.login).mockRejectedValue(
      new ApiError(429, 'TOO_MANY_ATTEMPTS', 'Too many attempts. Please wait and try again.'),
    );
    await renderLogin();

    await logIn();

    expect(await screen.findByRole('alert')).toHaveTextContent('Too many attempts. Please wait and try again.');
  });
});
