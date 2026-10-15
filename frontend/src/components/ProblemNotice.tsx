'use client';

import type { ReactNode } from 'react';
import { ApiError } from '@/lib/api/client';

/**
 * One way to show a failed call. The server's message is shown as text; 409 offers a reload
 * because the request changed underneath the user, 422 lists every field problem. A screen can
 * replace the 404 text when the Employee wording ("…not yours") does not fit its role.
 */
export function ProblemNotice({
  error,
  onReload,
  notFoundMessage,
  children,
}: {
  error: unknown;
  onReload?: () => void;
  notFoundMessage?: string;
  children?: ReactNode;
}) {
  if (!error) return null;

  const described = describe(error);
  const { title } = described;
  const message =
    notFoundMessage && error instanceof ApiError && error.status === 404 ? notFoundMessage : described.message;
  const fieldErrors = error instanceof ApiError && error.status === 422 ? Object.values(error.errors).flat() : [];

  return (
    <div className={`notice ${error instanceof ApiError && error.status === 409 ? 'notice-warning' : 'notice-error'}`} role="alert">
      <p className="notice-title">{title}</p>
      {message && <p>{message}</p>}
      {fieldErrors.length > 0 && (
        <ul>
          {fieldErrors.map((text, index) => (
            <li key={index}>{text}</li>
          ))}
        </ul>
      )}
      {children}
      {error instanceof ApiError && error.status === 409 && onReload && (
        <button type="button" className="button button-secondary" onClick={onReload}>
          Reload request
        </button>
      )}
    </div>
  );
}

export function describe(error: unknown): { title: string; message?: string } {
  if (!(error instanceof ApiError)) {
    return { title: 'Something went wrong', message: error instanceof Error ? error.message : undefined };
  }

  switch (error.status) {
    case 401:
      return { title: 'Your session has ended', message: 'Please log in again.' };
    case 403:
      return { title: 'Not allowed', message: error.message };
    case 404:
      return { title: 'Not found', message: 'This request does not exist, or it is not yours.' };
    case 409:
      return { title: 'This request has changed', message: error.message };
    case 419:
      return { title: 'Your session has expired', message: 'Please log in again.' };
    case 422:
      return { title: 'Please fix the following', message: error.message };
    case 429:
      return { title: 'Too many attempts', message: error.message };
    default:
      return { title: 'Something went wrong', message: error.message };
  }
}
