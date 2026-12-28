'use client';

import { useEffect, useRef, useState, type FormEvent } from 'react';
import { useRouter, useSearchParams } from 'next/navigation';
import { ApiError } from '@/lib/api/client';
import { safeNextPath, useSession } from '@/lib/session/SessionProvider';
import { dropDots, gatherDots, motionAllowed } from './passwordDots';

/** Long enough to see the dots become a check mark, then on to the app. */
const WELCOME_MS = 850;

/**
 * Refused credentials empty the password field: its dots fall out of it and the user types again.
 * Accepted ones gather into a check mark before the app opens. With reduced motion neither plays
 * and nothing waits.
 */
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
  // The API does not say which of the two was wrong, so this marks both fields.
  const [refused, setRefused] = useState<string | null>(null);
  const [visible, setVisible] = useState(false);
  const [submitted, setSubmitted] = useState(false);
  const cardRef = useRef<HTMLFormElement>(null);
  const emailRef = useRef<HTMLInputElement>(null);
  const passwordRef = useRef<HTMLInputElement>(null);
  const buttonRef = useRef<HTMLButtonElement>(null);
  const done = submitted && session.status === 'authenticated';

  // Already logged in (restored session, or just logged in): go where the user was heading.
  useEffect(() => {
    if (session.status !== 'authenticated') return;
    if (!submitted || !motionAllowed()) {
      router.replace(next);
      return;
    }
    const timer = setTimeout(() => router.replace(next), WELCOME_MS);
    return () => clearTimeout(timer);
  }, [session, submitted, next, router]);

  async function handleSubmit(event: FormEvent) {
    event.preventDefault();
    setPending(true);
    setFieldErrors({});
    setFormError(null);
    setRefused(null);
    setVisible(false);
    setSubmitted(true);

    const card = cardRef.current!;
    const field = passwordRef.current!;

    try {
      await login(email, password);
      if (motionAllowed()) gatherDots(card, field);
      setPassword('');
    } catch (error) {
      setSubmitted(false);
      // Wrong credentials arrive on `email`, like a missing or malformed address does. Only the
      // first means the password has to be typed again.
      const complete = password !== '' && email !== '' && emailRef.current!.validity.valid;
      if (error instanceof ApiError && error.status === 422 && error.errors.email && complete) {
        if (motionAllowed()) dropDots(card, field, buttonRef.current!);
        setPassword('');
        setRefused(error.errors.email.join(' '));
        field.focus();
      } else if (error instanceof ApiError && error.status === 422) setFieldErrors(error.errors);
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

  const passwordError = refused ?? fieldErrors.password?.join(' ');

  return (
    <form ref={cardRef} className="card login-card" onSubmit={handleSubmit} noValidate>
      <div className="login-head">
        <span className="login-mark" aria-hidden="true">
          <svg viewBox="0 0 24 24">
            <path d="M6 3.5h8.5L18.5 8v12.5H6ZM14 3.5V8.5h4.5M9 14.2l2.2 2.2 4-4.4" />
          </svg>
        </span>
        <div>
          <h1>Log in to Procurement</h1>
          <p className="muted">Purchase requests and approvals</p>
        </div>
      </div>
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
          ref={emailRef}
          id="email"
          type="email"
          autoComplete="username"
          value={email}
          onChange={(e) => setEmail(e.target.value)}
          aria-invalid={Boolean(refused || fieldErrors.email)}
          aria-describedby={refused ? 'password-error' : fieldErrors.email ? 'email-error' : undefined}
        />
        {fieldErrors.email && (
          <p id="email-error" className="field-error">
            {fieldErrors.email.join(' ')}
          </p>
        )}
      </div>

      <div className="field login-password" data-done={done || undefined}>
        <label htmlFor="password">Password</label>
        <div className="login-password-box">
          <input
            ref={passwordRef}
            id="password"
            type={visible ? 'text' : 'password'}
            autoComplete="current-password"
            autoCapitalize="none"
            spellCheck={false}
            value={password}
            readOnly={pending || done}
            onChange={(e) => {
              setPassword(e.target.value);
              setRefused(null);
            }}
            aria-invalid={Boolean(passwordError)}
            aria-describedby={passwordError ? 'password-error' : undefined}
          />
          {done ? (
            <span className="login-check" aria-hidden="true">
              <svg viewBox="0 0 24 24">
                <path d="m7 12.5 3.4 3.4L17 8.8" />
              </svg>
            </span>
          ) : (
            <button type="button" className="login-reveal" onClick={() => setVisible((shown) => !shown)}>
              <svg viewBox="0 0 24 24" aria-hidden="true">
                <path d="M2.8 12S6 5.8 12 5.8 21.2 12 21.2 12 18 18.2 12 18.2 2.8 12 2.8 12Z" />
                <circle cx="12" cy="12" r="2.8" />
                {!visible && <path d="M4.5 19.5l15-15" />}
              </svg>
              {/* Text, not aria-label, so only the field itself is labelled "Password". */}
              <span className="visually-hidden">{visible ? 'Hide password' : 'Show password'}</span>
            </button>
          )}
        </div>
        {/* Its line is kept free, so the button does not move while the dots land on it. */}
        <p id="password-error" className="field-error login-error">
          {passwordError}
        </p>
      </div>

      <button
        ref={buttonRef}
        type="submit"
        className="button"
        data-busy={pending || done || undefined}
        disabled={pending || done || session.status === 'loading'}
      >
        {pending && !done && <span className="login-spinner" aria-hidden="true" />}
        {done ? 'Welcome back' : pending ? 'Logging in…' : 'Log in'}
      </button>
    </form>
  );
}
