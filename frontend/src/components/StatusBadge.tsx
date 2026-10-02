import type { RequestStatus } from '@/lib/api/types';
import { STATUS_LABELS } from '@/lib/labels';

export function StatusBadge({ status }: { status: RequestStatus }) {
  return <span className={`badge badge-${status.toLowerCase()}`}>{STATUS_LABELS[status]}</span>;
}
