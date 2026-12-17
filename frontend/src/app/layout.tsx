import type { Metadata } from 'next';
import { Urbanist } from 'next/font/google';
import { SessionProvider } from '@/lib/session/SessionProvider';
import './globals.css';

// Downloaded at build time and served by this app: the browser never calls Google.
const urbanist = Urbanist({
  subsets: ['latin', 'latin-ext'],
  variable: '--font-sans',
  fallback: ['system-ui', 'sans-serif'],
});

export const metadata: Metadata = {
  title: 'Procurement & Approval',
  description: 'Purchase requests and approvals',
};

export default function RootLayout({ children }: LayoutProps<'/'>) {
  return (
    <html lang="en" className={urbanist.variable}>
      <body>
        <SessionProvider>{children}</SessionProvider>
      </body>
    </html>
  );
}
