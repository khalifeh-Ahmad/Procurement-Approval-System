import type { ApprovalLevel, StaffRequestDetail, StaffRequestSummary, UserRef } from '@/lib/api/types';

// Display text only: who may decide comes from `allowed_actions`, and the API enforces it.

/** The Manager of the current level; null before forwarding and on legacy requests without one. */
export function currentApprover(request: Pick<StaffRequestSummary, 'approval' | 'assigned_manager'>): UserRef | null {
  return request.approval?.current_level === 2 ? request.approval.second_manager : request.assigned_manager;
}

/** Where one level of a two-level request stands, in words. */
export function describeLevel(request: StaffRequestDetail, level: ApprovalLevel): string {
  const currentLevel = request.approval?.current_level ?? 1;
  const manager = level === 1 ? request.assigned_manager : request.approval?.second_manager;

  if (level < currentLevel) return `Approved by ${manager?.name}`;
  if (level > currentLevel) return request.status === 'PENDING_APPROVAL' ? `Next: ${manager?.name}` : 'Not reached';
  if (request.decision) {
    return `${request.decision.outcome === 'APPROVED' ? 'Approved' : 'Rejected'} by ${request.decision.decided_by.name}`;
  }
  return `Waiting for ${manager?.name}`;
}
