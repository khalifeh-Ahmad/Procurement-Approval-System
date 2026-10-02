import type { NextConfig } from 'next';

const nextConfig: NextConfig = {
  // The browser-test build uses its own output folder so it never clashes with `next dev`.
  distDir: process.env.NEXT_DIST_DIR || '.next',
};

export default nextConfig;
