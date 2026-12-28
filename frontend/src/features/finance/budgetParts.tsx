'use client';

import { useEffect, useRef, type ReactNode } from 'react';
import { groupThousands } from '@/features/staff/overviewFormat';

/** "EUR 60,000.00". The amount stays the API's decimal string, never a number. */
export const money = (currency: string, amount: string) => `${currency} ${groupThousands(amount)}`;

/** What the figures mean, in the list and on one budget. */
export function FiguresNote() {
  return (
    <p className="muted note">
      Available is allocated minus reserved and approved. Reserved is for requests awaiting approval. Approved is
      permission to buy, not money paid.
    </p>
  );
}

/**
 * For a form whose submit was refused with `problem`: the first field with an error takes the focus, or the
 * submit button. The button is disabled while saving, which loses the focus.
 */
export function useFocusAfterRefusal(problem: unknown) {
  const form = useRef<HTMLFormElement>(null);

  useEffect(() => {
    if (!problem) return;
    const target =
      form.current?.querySelector<HTMLElement>('[aria-invalid="true"]') ??
      form.current?.querySelector<HTMLElement>('[type="submit"]');
    target?.focus();
  }, [problem]);

  return form;
}

/** A notice that takes the focus when it appears: what caused it may be gone or out of view. */
export function FocusedNotice({ tone, children }: { tone: 'success' | 'warning'; children: ReactNode }) {
  const ref = useRef<HTMLDivElement>(null);

  useEffect(() => {
    ref.current?.focus();
    ref.current?.scrollIntoView?.({ block: 'nearest' });
  }, []);

  return (
    <div ref={ref} tabIndex={-1} className={`notice notice-${tone}`} role={tone === 'success' ? 'status' : 'alert'}>
      {children}
    </div>
  );
}
