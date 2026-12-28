'use client';

import { useEffect, useState, type FormEvent } from 'react';
import { FieldError, invalidProps, type FieldErrors } from '@/components/FieldError';
import { ProblemNotice } from '@/components/ProblemNotice';
import { ApiError } from '@/lib/api/client';
import { api } from '@/lib/api/endpoints';
import type { ApprovalLevel, StaffRequestDetail, UserRef } from '@/lib/api/types';
import { describeLevel } from '@/features/staff/approval';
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

/** A required Manager choice. `exclude` leaves out Managers who cannot be chosen here, by id. */
export function ManagerSelect({
  id,
  label,
  managers: state,
  value,
  onChange,
  errors,
  exclude,
}: {
  id: string;
  label: string;
  managers: ManagersState;
  value: number | null;
  onChange: (id: number | null) => void;
  errors?: string[];
  exclude: (number | null | undefined)[];
}) {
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
              .filter((manager) => !exclude.includes(manager.id))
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
 * before Managers were assigned, or a replacement. With two approval levels there is one row per
 * level; a level that has approved is read-only. `allowed_actions` says which levels may change.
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
  const first = request.assigned_manager;
  const second = request.approval?.second_manager ?? null;
  const managers = useManagers();
  const formProps = { requestId: request.id, managers, onAssigned, onStale };

  if (request.approval?.levels === 2) {
    return (
      <section className="card stack" aria-labelledby="assignment-heading">
        <h2 id="assignment-heading">Responsible Managers</h2>
        <div className="stack" role="group" aria-labelledby="assignment-level-1">
          <div>
            <h3 id="assignment-level-1">Level 1</h3>
            <p>{describeLevel(request, 1)}</p>
          </div>
          {request.allowed_actions.includes('assign_manager') && (
            <AssignmentForm key={first?.id} {...formProps} level={1} what="level 1 Manager" current={first} other={second} />
          )}
        </div>
        <div className="subform stack" role="group" aria-labelledby="assignment-level-2">
          <div>
            <h3 id="assignment-level-2">Level 2</h3>
            <p>{describeLevel(request, 2)}</p>
          </div>
          {request.allowed_actions.includes('assign_second_manager') && (
            <AssignmentForm key={second?.id} {...formProps} level={2} what="level 2 Manager" current={second} other={first} />
          )}
        </div>
      </section>
    );
  }

  return (
    <section className="card stack" aria-labelledby="assignment-heading">
      <h2 id="assignment-heading">{first ? 'Responsible Manager' : 'Assign a Manager'}</h2>
      {first ? (
        <p>
          Only <strong>{first.name}</strong> can approve or reject this request.
        </p>
      ) : (
        <p className="notice notice-warning">
          This request was forwarded before Managers were assigned. No one can approve or reject it until you assign a
          Manager.
        </p>
      )}
      <AssignmentForm key={first?.id ?? 'none'} {...formProps} level={1} what="Manager" current={first} other={null} />
    </section>
  );
}

/**
 * Changes the Manager of one level (`current`), never to the other level's (`other`). The body names
 * the Manager this screen shows: if it changed since, the API refuses (409 ASSIGNMENT_CHANGED) and the
 * latest request is loaded. The reason is internal: staff see it in the history, the requester never does.
 * Keyed by `current`, so a new Manager starts a new, closed form.
 */
function AssignmentForm({
  requestId,
  managers,
  level,
  what,
  current,
  other,
  onAssigned,
  onStale,
}: {
  requestId: number;
  managers: ManagersState;
  level: ApprovalLevel;
  what: string;
  current: UserRef | null;
  other: UserRef | null;
  onAssigned: (request: StaffRequestDetail) => void;
  onStale: (error: unknown) => void;
}) {
  // A request without a Manager cannot be decided: show the form straight away.
  const [open, setOpen] = useState(current === null);
  const [choice, setChoice] = useState<number | null>(null);
  // The other level may have been given to this Manager while the form was open.
  const managerId = choice === other?.id ? null : choice;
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
      const updated = await api.assignManager(requestId, {
        level,
        assigned_manager_id: managerId,
        expected_assigned_manager_id: current?.id ?? null,
        reason,
      });
      setOpen(false);
      setChoice(null);
      setReason('');
      onAssigned(updated);
    } catch (error) {
      if (isStale(error)) {
        // Chosen against an assignment that is no longer current: choose again.
        setChoice(null);
        onStale(error);
      } else {
        if (error instanceof ApiError && error.status === 422) setErrors(error.errors);
        setProblem(error);
      }
    } finally {
      setPending(false);
    }
  }

  if (!open) {
    return (
      <div className="actions">
        <button type="button" className="button button-secondary" onClick={() => setOpen(true)}>
          Change {what}
        </button>
      </div>
    );
  }

  const managerField = `assignment-manager-${level}`;
  const reasonField = `assignment-reason-${level}`;

  return (
    <form className="stack" onSubmit={handleSubmit} noValidate aria-label={current ? `Change the ${what}` : `Assign a ${what}`}>
      <ProblemNotice error={problem} />
      <ManagerSelect
        id={managerField}
        label={current ? 'New Manager' : 'Manager'}
        managers={managers}
        value={managerId}
        onChange={setChoice}
        errors={errors.assigned_manager_id}
        exclude={[current?.id, other?.id]}
      />
      <div className="field">
        <label htmlFor={reasonField}>Reason</label>
        <p id={`${reasonField}-hint`} className="field-hint">
          Internal: shown to staff in the history, never to the requester.
        </p>
        <textarea
          id={reasonField}
          rows={3}
          value={reason}
          onChange={(e) => setReason(e.target.value)}
          aria-invalid={Boolean(errors.reason)}
          aria-describedby={errors.reason ? `${reasonField}-hint ${reasonField}-error` : `${reasonField}-hint`}
        />
        <FieldError id={`${reasonField}-error`} messages={errors.reason} />
      </div>
      <div className="actions">
        <button type="submit" className="button" disabled={pending}>
          {pending ? 'Saving…' : current ? `Change ${what}` : `Assign ${what}`}
        </button>
        {current && (
          <button type="button" className="button button-link" disabled={pending} onClick={() => setOpen(false)}>
            Cancel
          </button>
        )}
      </div>
    </form>
  );
}
