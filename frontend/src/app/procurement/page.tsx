import { redirect } from 'next/navigation';

export default function ProcurementHome() {
  redirect('/procurement/requests');
}
