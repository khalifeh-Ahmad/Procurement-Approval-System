import type { AuditEvent, EmployeeAuditEvent, RequestStatus, Role } from '@/lib/api/types';

// Display text only. Which actions are possible is never derived from these: the backend
// sends `allowed_actions`, and enforces every action itself.

export const STATUS_LABELS: Record<RequestStatus, string> = {
  DRAFT: 'Draft',
  SUBMITTED: 'Submitted',
  PENDING_APPROVAL: 'Pending approval',
  APPROVED: 'Approved',
  REJECTED: 'Rejected',
};

export const EVENT_LABELS: Record<AuditEvent | EmployeeAuditEvent, string> = {
  CREATED: 'Draft created',
  SUBMITTED: 'Submitted',
  FORWARDED: 'Forwarded for approval',
  LEVEL_1_APPROVED: 'First approval',
  APPROVED: 'Approved',
  REJECTED: 'Rejected',
  MANAGER_ASSIGNED: 'Manager assigned',
  MANAGER_REASSIGNED: 'Manager changed',
  // What the requester sees for either of the two above: no names, no reason.
  MANAGER_ASSIGNMENT_CHANGED: 'Approver changed',
  // What was recorded or reported. The system checks nothing with the supplier, so no label may claim it did.
  ORDER_ISSUED: 'Order recorded as placed',
  ORDER_CORRECTION_REQUESTED: 'Order reported as never placed',
  ORDER_CORRECTION_WITHDRAWN: 'Order correction withdrawn',
  ORDER_CORRECTION_DECLINED: 'Order correction not accepted',
  ORDER_RECORDED_IN_ERROR: 'It was confirmed that the order had been recorded by mistake',
  ORDER_CANCELLATION_REQUESTED: 'Order reported as cancelled with the supplier',
  ORDER_CANCELLATION_WITHDRAWN: 'Order cancellation withdrawn',
  ORDER_CANCELLATION_DECLINED: 'Order cancellation not accepted',
  ORDER_CANCELLED: 'Order cancelled',
  ORDER_CLOSED: 'Order closed',
};

export const ROLE_LABELS: Record<Role, string> = {
  EMPLOYEE: 'Employee',
  PROCUREMENT: 'Procurement',
  MANAGER: 'Manager',
  FINANCE: 'Finance',
};

export const STATUSES = Object.keys(STATUS_LABELS) as RequestStatus[];

export function isStatus(value: string | null): value is RequestStatus {
  return value !== null && (STATUSES as string[]).includes(value);
}

const dateTime = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' });

export function formatDateTime(iso: string): string {
  return dateTime.format(new Date(iso));
}
