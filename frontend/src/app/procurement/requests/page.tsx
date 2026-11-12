import { StaffRequestList } from '@/features/staff/StaffRequestList';

// "No Manager assigned" + "Pending approval" lists the requests forwarded before Managers were
// assigned: they cannot be decided until Procurement assigns one.
export default function ProcurementRequestsPage() {
  return <StaffRequestList basePath="/procurement/requests" assignedFilters={['none']} />;
}
