'use client';

import { useCallback, useEffect, useState } from 'react';
import { api } from '@/lib/api/endpoints';
import type { StaffRequestDetail } from '@/lib/api/types';

export type StaffLoadState =
  | { status: 'loading' }
  | { status: 'error'; error: unknown }
  | { status: 'ready'; request: StaffRequestDetail };

/**
 * Loads one request in the staff shape. `reload` shows the loading state again; `refresh`
 * fetches the latest copy behind the current screen (after a conflict), so forms and notices
 * stay. `replace` takes a mutation's response, which is always the full updated detail.
 */
export function useStaffRequest(id: number) {
  const [state, setState] = useState<StaffLoadState>({ status: 'loading' });
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    let active = true;

    api
      .getStaffRequest(id)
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

  const refresh = useCallback(() => setAttempt((n) => n + 1), []);

  const replace = useCallback((request: StaffRequestDetail) => setState({ status: 'ready', request }), []);

  return { state, reload, refresh, replace };
}
