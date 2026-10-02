'use client';

import { useEffect, useState, type FormEvent } from 'react';
import { useRouter, useSearchParams } from 'next/navigation';
import { ApiError } from '@/lib/api/client';
import { safeNextPath, useSession } from '@/lib/session/SessionProvider';

export function LoginForm() {
  const { session, login } = useSession();
  const router = useRouter();
  const searchParams = useSearchParams();
  const next = safeNextPath(searchParams.get('next'));

  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [pending, setPending] = useState(false);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string[]>>({});
  const [formError, setFormError] = useState<string | null>(null);

  // Already logged in (restored session, or just logged in): go where the user was heading.
  useEffect(() => {
    if (session.status === 'authenticated') router.replace(next);
  }, [session, next, router]);

  async function handleSubmit(event: FormEvent) {
    event.preventDefault();
    setPending(true);
    setFieldErrors({});
    setFormError(null);

    try {
      await login(email, password);
    } catch (error) {
      if (error instanceof ApiError && error.status === 422) setFieldErrors(error.errors);
      else if (error instanceof ApiError && error.code === 'STATEFUL_ORIGIN_REQUIRED')
        setFormError('Login is only possible from the configured frontend address. Contact your administrator.');
      else setFormError((error as Error).message);
    } finally {
      setPending(false);
    }
  }

  const notice =
    session.status === 'anonymous' && session.reason === 'expired'
      ? 'Your session has expired. Please log in again.'
      : session.status === 'anonymous' && session.reason === 'logged_out'
        ? 'You have been logged out.'
        : null;

  return (
    <form className="card login-card" onSubmit={handleSubmit} noValidate>
      <h1>Log in</h1>
      {notice && (
        <p className="notice notice-info" role="status">
          {notice}
        </p>
      )}
      {session.status === 'unavailable' && (
        <p className="notice notice-error" role="alert">
          {session.message}
        </p>
      )}
      {formError && (
        <p className="notice notice-error" role="alert">
          {formError}
        </p>
      )}

      <div className="field">
        <label htmlFor="email">Email</label>
        <input
          id="email"
          type="email"
          autoComplete="username"
          value={email}
          onChange={(e) => setEmail(e.target.value)}
          aria-invalid={Boolean(fieldErrors.email)}
          aria-describedby={fieldErrors.email ? 'email-error' : undefined}
        />
        {fieldErrors.email && (
          <p id="email-error" className="field-error">
            {fieldErrors.email.join(' ')}
          </p>
        )}
      </div>

      <div className="field">
        <label htmlFor="password">Password</label>
        <input
          id="password"
          type="password"
          autoComplete="current-password"
          value={password}
          onChange={(e) => setPassword(e.target.value)}
          aria-invalid={Boolean(fieldErrors.password)}
          aria-describedby={fieldErrors.password ? 'password-error' : undefined}
        />
        {fieldErrors.password && (
          <p id="password-error" className="field-error">
            {fieldErrors.password.join(' ')}
          </p>
        )}
      </div>

      <button type="submit" className="button" disabled={pending || session.status === 'loading'}>
        {pending ? 'Logging in…' : 'Log in'}
      </button>
    </form>
  );
}
