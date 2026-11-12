import { Suspense } from 'react';
import { AppHeader } from '@/features/auth/AppHeader';
import { AuthGate } from '@/features/auth/AuthGate';

// Manager screens, client-rendered for the logged-in Manager. They use the staff response shapes;
// the API refuses approve/reject to every other role (403) whatever this layout shows.
export default function ManagerLayout({ children }: LayoutProps<'/manager'>) {
  return (
    <>
      <AppHeader />
      <main className="container">
        <Suspense>
          <AuthGate role="MANAGER">{children}</AuthGate>
        </Suspense>
      </main>
    </>
  );
}
