import { Suspense } from 'react';
import { AppHeader } from '@/features/auth/AppHeader';
import { AuthGate } from '@/features/auth/AuthGate';

// Every screen in this group is client-rendered for the logged-in Employee. Next.js never
// calls the API on the server: the session cookie belongs to the browser and the API.
export default function EmployeeLayout({ children }: LayoutProps<'/'>) {
  return (
    <>
      <AppHeader />
      <main className="container">
        <Suspense>
          <AuthGate role="EMPLOYEE">{children}</AuthGate>
        </Suspense>
      </main>
    </>
  );
}
