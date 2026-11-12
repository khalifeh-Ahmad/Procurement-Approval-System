import { notFound } from 'next/navigation';
import { ManagerRequestDetail } from '@/features/manager/ManagerRequestDetail';
import { parseId } from '@/features/requests/parseId';

export default async function ManagerRequestPage({ params }: PageProps<'/manager/requests/[id]'>) {
  const id = parseId((await params).id);
  if (id === null) notFound();

  return <ManagerRequestDetail id={id} />;
}
