import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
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

const wrongCredentials = new ApiError(422, 'VALIDATION_FAILED', 'The given data was invalid.', {
  email: ['These credentials do not match our records.'],
});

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
    vi.mocked(api.login).mockRejectedValue(wrongCredentials);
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
    expect(screen.getByLabelText('Password')).toHaveValue('secret');
  });

  it('empties the password after wrong credentials, ready to type again', async () => {
    vi.mocked(api.login).mockRejectedValue(wrongCredentials);
    await renderLogin();

    await logIn();

    const password = screen.getByLabelText('Password');
    await waitFor(() => expect(password).toHaveValue(''));
    expect(password).toHaveFocus();
    expect(password).toHaveAccessibleDescription('These credentials do not match our records.');
    expect(screen.getByLabelText('Email')).toHaveValue('employee@procurement.test');

    await userEvent.type(password, 'n');
    expect(screen.queryByText('These credentials do not match our records.')).not.toBeInTheDocument();
  });

  it('keeps the password when only the email is malformed', async () => {
    vi.mocked(api.login).mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'The given data was invalid.', {
        email: ['The email field must be a valid email address.'],
      }),
    );
    await renderLogin();

    await logIn('not-an-email');

    expect(await screen.findByText('The email field must be a valid email address.')).toBeInTheDocument();
    expect(screen.getByLabelText('Password')).toHaveValue('secret');
    expect(screen.getByLabelText('Password')).toHaveAttribute('aria-invalid', 'false');
  });

  it('shows the password on request and hides it again when submitting', async () => {
    vi.mocked(api.login).mockRejectedValue(wrongCredentials);
    await renderLogin();

    await userEvent.type(screen.getByLabelText('Password'), 'secret');
    await userEvent.click(screen.getByRole('button', { name: 'Show password' }));
    expect(screen.getByLabelText('Password')).toHaveAttribute('type', 'text');

    await userEvent.click(screen.getByRole('button', { name: 'Log in' }));
    expect(screen.getByLabelText('Password')).toHaveAttribute('type', 'password');
  });

  // jsdom has no matchMedia, which counts as reduced motion: the tests above run without the dots.
  describe('with motion', () => {
    beforeEach(() => {
      vi.stubGlobal('matchMedia', () => ({ matches: false }));
      vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue(null);
      vi.spyOn(HTMLElement.prototype, 'clientWidth', 'get').mockReturnValue(320);
      Element.prototype.animate = vi.fn(() => ({ finished: new Promise(() => {}) }) as unknown as Animation);
    });

    afterEach(() => {
      vi.unstubAllGlobals();
      vi.restoreAllMocks();
      delete (Element.prototype as Partial<Element>).animate;
    });

    it('drops one hidden dot per character after wrong credentials', async () => {
      vi.mocked(api.login).mockRejectedValue(wrongCredentials);
      await renderLogin();

      await logIn();

      await waitFor(() => expect(document.querySelectorAll('.login-dots span')).toHaveLength('secret'.length));
      expect(document.querySelector('.login-dots')).toHaveAttribute('aria-hidden', 'true');
      expect(router.replace).not.toHaveBeenCalled();
    });

    it('shows the check mark before opening the app', async () => {
      vi.mocked(api.login).mockResolvedValue(employee);
      await renderLogin();

      await logIn();

      expect(await screen.findByRole('button', { name: 'Welcome back' })).toBeDisabled();
      expect(document.querySelector('.login-check')).toBeInTheDocument();
      expect(router.replace).not.toHaveBeenCalled();
      await waitFor(() => expect(router.replace).toHaveBeenCalledWith('/requests/5'), { timeout: 2000 });
    });

    it('does not make an already logged-in user wait', async () => {
      vi.mocked(api.me).mockResolvedValue(employee);
      render(
        <SessionProvider>
          <LoginForm />
        </SessionProvider>,
      );

      await waitFor(() => expect(router.replace).toHaveBeenCalledWith('/requests/5'), { timeout: 400 });
    });
  });
});
