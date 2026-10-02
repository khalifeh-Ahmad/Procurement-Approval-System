import { Suspense } from 'react';
import { LoginForm } from '@/features/auth/LoginForm';

export default function LoginPage() {
  return (
    <main className="container container-narrow">
      <Suspense>
        <LoginForm />
      </Suspense>
    </main>
  );
}
