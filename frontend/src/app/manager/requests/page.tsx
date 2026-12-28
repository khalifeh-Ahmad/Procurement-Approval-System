import { StaffRequestList } from '@/features/staff/StaffRequestList';

// Starts on the requests awaiting this Manager's decision now, at either level; the filters show
// the rest (every Manager can read every submitted request, but decides only their own).
export default function ManagerRequestsPage() {
  return (
    <StaffRequestList
      basePath="/manager/requests"
      defaultStatus="PENDING_APPROVAL"
      assignedFilters={['actionable', 'approver', 'me', 'none']}
      defaultAssigned="me"
    />
  );
}
