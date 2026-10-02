import { vi } from 'vitest';

// Stand-in for next/navigation in component tests. Use with:
//   vi.mock('next/navigation', () => navigationMock);
export const router = { push: vi.fn(), replace: vi.fn(), back: vi.fn(), refresh: vi.fn(), prefetch: vi.fn() };
export const location = { pathname: '/requests', search: '' };

export const navigationMock = {
  useRouter: () => router,
  usePathname: () => location.pathname,
  useSearchParams: () => new URLSearchParams(location.search),
  notFound: vi.fn(),
  redirect: vi.fn(),
};

export function resetNavigation(pathname = '/requests', search = '') {
  location.pathname = pathname;
  location.search = search;
  Object.values(router).forEach((fn) => fn.mockReset());
}
