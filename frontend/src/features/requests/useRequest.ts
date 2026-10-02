'use client';

import { useCallback, useEffect, useState } from 'react';
import { api } from '@/lib/api/endpoints';
import type { EmployeeRequestDetail } from '@/lib/api/types';

export type LoadState =
  | { status: 'loading' }
  | { status: 'error'; error: unknown }
  | { status: 'ready'; request: EmployeeRequestDetail };

/** Loads one request; `reload` re-fetches it (after a 409), `replace` takes a mutation's response. */
export function useRequest(id: number) {
  const [state, setState] = useState<LoadState>({ status: 'loading' });
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    let active = true;

    api
      .getRequest(id)
      .then((request) => active && setState({ status: 'ready', request }))
      .catch((error: unknown) => active && setState({ status: 'error', error }));

    return () => {
      active = false;
    };
  }, [id, attempt]);

  const reload = useCallback(() => {
    setState({ status: 'loading' });
    setAttempt((n) => n + 1);
  }, []);

  const replace = useCallback((request: EmployeeRequestDetail) => setState({ status: 'ready', request }), []);

  return { state, reload, replace };
}
