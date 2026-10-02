import { notFound } from 'next/navigation';
import { RequestDetail } from '@/features/requests/RequestDetail';
import { parseId } from '@/features/requests/parseId';

export default async function RequestPage({ params }: PageProps<'/requests/[id]'>) {
  const id = parseId((await params).id);
  if (id === null) notFound();

  return <RequestDetail id={id} />;
}
