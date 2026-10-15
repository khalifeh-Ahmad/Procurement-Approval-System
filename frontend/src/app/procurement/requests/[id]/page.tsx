import { notFound } from 'next/navigation';
import { ProcurementRequestDetail } from '@/features/procurement/ProcurementRequestDetail';
import { parseId } from '@/features/requests/parseId';

export default async function ProcurementRequestPage({ params }: PageProps<'/procurement/requests/[id]'>) {
  const id = parseId((await params).id);
  if (id === null) notFound();

  return <ProcurementRequestDetail id={id} />;
}
