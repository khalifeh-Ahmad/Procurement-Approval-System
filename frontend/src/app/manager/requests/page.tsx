import { StaffRequestList } from '@/features/staff/StaffRequestList';

// Starts on the requests assigned to this Manager and awaiting their decision; the filters show
// the rest (every Manager can read every submitted request, but decides only their own).
export default function ManagerRequestsPage() {
  return (
    <StaffRequestList
      basePath="/manager/requests"
      defaultStatus="PENDING_APPROVAL"
      assignedFilters={['me', 'none']}
      defaultAssigned="me"
    />
  );
}
