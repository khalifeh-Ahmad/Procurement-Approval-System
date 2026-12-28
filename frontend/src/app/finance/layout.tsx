import { Suspense } from 'react';
import { AppHeader } from '@/features/auth/AppHeader';
import { AuthGate } from '@/features/auth/AuthGate';

// Finance screens, client-rendered for the logged-in Finance user. The API refuses budgets to every
// other role, and requests to Finance (403), whatever this layout shows.
export default function FinanceLayout({ children }: LayoutProps<'/finance'>) {
  return (
    <>
      <AppHeader />
      <main className="container">
        <Suspense>
          <AuthGate role="FINANCE">{children}</AuthGate>
        </Suspense>
      </main>
    </>
  );
}
