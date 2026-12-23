import type { NextConfig } from "next";

// Local dev (compose): the browser calls the API on this app's own host (/api, /sanctum),
// proxied to account-backend. Phones (iOS WebKit) treat account. and account-api.re.localsite
// as different sites and drop the Sanctum cookies. Unset in prod (separate API host).
const apiProxy = process.env.ACCOUNT_API_PROXY;

const nextConfig: NextConfig = {
  output: "standalone",
  // Dev only: the local stack is served on *.re.localsite (hosts file), not localhost.
  allowedDevOrigins: ["*.re.localsite"],
  async rewrites() {
    if (!apiProxy) return [];
    return [
      { source: "/api/:path*", destination: `${apiProxy}/api/:path*` },
      { source: "/sanctum/:path*", destination: `${apiProxy}/sanctum/:path*` },
    ];
  },
};

export default nextConfig;
