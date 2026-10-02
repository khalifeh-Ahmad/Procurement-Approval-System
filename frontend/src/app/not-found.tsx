import Link from 'next/link';

export default function NotFound() {
  return (
    <main className="container">
      <div className="notice notice-error" role="alert">
        <p className="notice-title">Not found</p>
        <p>This page does not exist.</p>
        <Link href="/requests">Go to my requests</Link>
      </div>
    </main>
  );
}
