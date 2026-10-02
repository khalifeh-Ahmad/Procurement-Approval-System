import { notFound } from 'next/navigation';
import { EditDraft } from '@/features/requests/DraftEditor';
import { parseId } from '@/features/requests/parseId';

export default async function EditRequestPage({ params, searchParams }: PageProps<'/requests/[id]/edit'>) {
  const id = parseId((await params).id);
  if (id === null) notFound();

  return <EditDraft id={id} justSaved={(await searchParams).saved === '1'} />;
}
