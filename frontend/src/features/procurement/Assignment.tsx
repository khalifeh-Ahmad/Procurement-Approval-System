'use client';

import { useEffect, useState, type FormEvent } from 'react';
import { FieldError, invalidProps, type FieldErrors } from '@/components/FieldError';
import { ProblemNotice } from '@/components/ProblemNotice';
import { ApiError } from '@/lib/api/client';
import { api } from '@/lib/api/endpoints';
import type { StaffRequestDetail, UserRef } from '@/lib/api/types';
import { isStale } from './Quotations';

type ManagersState = { status: 'loading' } | { status: 'error'; error: unknown } | { status: 'ready'; managers: UserRef[] };

/** Every user with the MANAGER role (Procurement only). */
export function useManagers(): ManagersState {
  const [state, setState] = useState<ManagersState>({ status: 'loading' });

  useEffect(() => {
    let active = true;
    api
      .listManagers()
      .then((managers) => active && setState({ status: 'ready', managers }))
      .catch((error: unknown) => active && setState({ status: 'error', error }));
    return () => {
      active = false;
    };
  }, []);

  return state;
}

/** A required Manager choice. `exclude` leaves out the current Manager when changing it. */
export function ManagerSelect({
  id,
  label,
  value,
  onChange,
  errors,
  exclude,
}: {
  id: string;
  label: string;
  value: number | null;
  onChange: (id: number | null) => void;
  errors?: string[];
  exclude?: number;
}) {
  const state = useManagers();

  return (
    <div className="field">
      <label htmlFor={id}>{label}</label>
      {state.status === 'error' ? (
        <ProblemNotice error={state.error} />
      ) : (
        <select
          id={id}
          value={value ?? ''}
          disabled={state.status === 'loading'}
          onChange={(e) => onChange(e.target.value === '' ? null : Number(e.target.value))}
          {...invalidProps(errors, `${id}-error`)}
        >
          <option value="">{state.status === 'loading' ? 'Loading Managers…' : 'Choose a Manager'}</option>
          {state.status === 'ready' &&
            state.managers
              .filter((manager) => manager.id !== exclude)
              .map((manager) => (
                <option key={manager.id} value={manager.id}>
                  {manager.name}
                </option>
              ))}
        </select>
      )}
      <FieldError id={`${id}-error`} messages={errors} />
    </div>
  );
}

/**
 * Procurement assigns the Manager of a PENDING_APPROVAL request: the first one of a request forwarded
 * before Managers were assigned, or a replacement. The body names the Manager this screen shows: if
 * it changed since, the API refuses (409 ASSIGNMENT_CHANGED) and the latest request is loaded. The
 * reason is internal: staff see it in the history, the requester never does.
 */
export function AssignmentPanel({
  request,
  onAssigned,
  onStale,
}: {
  request: StaffRequestDetail;
  onAssigned: (request: StaffRequestDetail) => void;
  onStale: (error: unknown) => void;
}) {
  const current = request.assigned_manager;
  // A request without a Manager cannot be decided: show the form straight away.
  const [open, setOpen] = useState(current === null);
  const [managerId, setManagerId] = useState<number | null>(null);
  const [reason, setReason] = useState('');
  const [errors, setErrors] = useState<FieldErrors>({});
  const [problem, setProblem] = useState<unknown>(null);
  const [pending, setPending] = useState(false);

  async function handleSubmit(event: FormEvent) {
    event.preventDefault();
    setPending(true);
    setErrors({});
    setProblem(null);

    try {
      const updated = await api.assignManager(request.id, {
        assigned_manager_id: managerId,
        expected_assigned_manager_id: current?.id ?? null,
        reason,
      });
      setOpen(false);
      setManagerId(null);
      setReason('');
      onAssigned(updated);
    } catch (error) {
      if (isStale(error)) {
        // Chosen against an assignment that is no longer current: choose again.
        setManagerId(null);
        onStale(error);
      } else {
        if (error instanceof ApiError && error.status === 422) setErrors(error.errors);
        setProblem(error);
      }
    } finally {
      setPending(false);
    }
  }

  return (
    <section className="card stack" aria-labelledby="assignment-heading">
      <h2 id="assignment-heading">{current ? 'Responsible Manager' : 'Assign a Manager'}</h2>
      {current ? (
        <p>
          Only <strong>{current.name}</strong> can approve or reject this request.
        </p>
      ) : (
        <p className="notice notice-warning">
          This request was forwarded before Managers were assigned. No one can approve or reject it until you assign a
          Manager.
        </p>
      )}

      {!open ? (
        <div className="actions">
          <button type="button" className="button button-secondary" onClick={() => setOpen(true)}>
            Change Manager
          </button>
        </div>
      ) : (
        <form className="stack" onSubmit={handleSubmit} noValidate aria-label={current ? 'Change the Manager' : 'Assign a Manager'}>
          <ProblemNotice error={problem} />
          <ManagerSelect
            id="assignment-manager"
            label={current ? 'New Manager' : 'Manager'}
            value={managerId}
            onChange={setManagerId}
            errors={errors.assigned_manager_id}
            exclude={current?.id}
          />
          <div className="field">
            <label htmlFor="assignment-reason">Reason</label>
            <p id="assignment-reason-hint" className="field-hint">
              Internal: shown to staff in the history, never to the requester.
            </p>
            <textarea
              id="assignment-reason"
              rows={3}
              value={reason}
              onChange={(e) => setReason(e.target.value)}
              aria-invalid={Boolean(errors.reason)}
              aria-describedby={errors.reason ? 'assignment-reason-hint assignment-reason-error' : 'assignment-reason-hint'}
            />
            <FieldError id="assignment-reason-error" messages={errors.reason} />
          </div>
          <div className="actions">
            <button type="submit" className="button" disabled={pending}>
              {pending ? 'Saving…' : current ? 'Change Manager' : 'Assign Manager'}
            </button>
            {current && (
              <button type="button" className="button button-link" disabled={pending} onClick={() => setOpen(false)}>
                Cancel
              </button>
            )}
          </div>
        </form>
      )}
    </section>
  );
}
