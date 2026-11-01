import { Suspense } from 'react';
import { AppHeader } from '@/features/auth/AppHeader';
import { AuthGate } from '@/features/auth/AuthGate';

// Procurement screens, client-rendered for the logged-in Procurement user. They use the staff
// response shapes and are never shown to Employees (the API refuses Procurement calls with 403).
export default function ProcurementLayout({ children }: LayoutProps<'/procurement'>) {
  return (
    <>
      <AppHeader />
      <main className="container">
        <Suspense>
          <AuthGate role="PROCUREMENT">{children}</AuthGate>
        </Suspense>
      </main>
    </>
  );
}
