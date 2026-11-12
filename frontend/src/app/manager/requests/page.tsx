import { StaffRequestList } from '@/features/staff/StaffRequestList';

// Starts on the requests awaiting a decision; the filter shows the rest.
export default function ManagerRequestsPage() {
  return <StaffRequestList basePath="/manager/requests" defaultStatus="PENDING_APPROVAL" />;
}
