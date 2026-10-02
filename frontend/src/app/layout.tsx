import type { Metadata } from 'next';
import { SessionProvider } from '@/lib/session/SessionProvider';
import './globals.css';

export const metadata: Metadata = {
  title: 'Procurement & Approval',
  description: 'Purchase requests and approvals',
};

export default function RootLayout({ children }: LayoutProps<'/'>) {
  return (
    <html lang="en">
      <body>
        <SessionProvider>{children}</SessionProvider>
      </body>
    </html>
  );
}
