import type { NextConfig } from "next";

const nextConfig: NextConfig = {
  basePath: process.env.BASEPATH ?? '',
  reactStrictMode: true,
  allowedDevOrigins: ['127.0.0.1', 'localhost'],
  pageExtensions: ['js', 'jsx', 'ts', 'tsx'],
  rewrites: async () => [{
    source: '/api/:path*',
    destination: `${process.env.BACKEND_URL ?? 'http://127.0.0.1:19000'}/api/:path*`,
  }],
  redirects: async () => {
    return [
      {
        source: '/',
        destination: '/dashboard/sales',
        permanent: true
      },
      {
        source: '/apps/users',
        destination: '/apps/users/list',
        permanent: true
      }
    ]
  }
};

export default nextConfig;
