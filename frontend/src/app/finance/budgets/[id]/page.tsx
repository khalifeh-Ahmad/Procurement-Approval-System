import { notFound } from 'next/navigation';
import { BudgetDetail } from '@/features/finance/BudgetDetail';
import { parseId } from '@/features/requests/parseId';

export default async function BudgetPage({ params }: PageProps<'/finance/budgets/[id]'>) {
  const id = parseId((await params).id);
  if (id === null) notFound();

  return <BudgetDetail id={id} />;
}
