import type { NextConfig } from "next";

const api = process.env.API_ORIGIN ?? "http://localhost:8000";

const nextConfig: NextConfig = {
  output: "standalone",
  poweredByHeader: false,
  // The panel and the API share one origin, so the session cookie never leaves it.
  // In production the web server in front (deploy/Caddyfile) sends these paths straight to Laravel.
  async rewrites() {
    return [{ source: "/oauth/:step(token|revoke)", destination: `${api}/oauth/:step` }, ...["panel", "public", "files", "v1", "hooks"].map((p) => ({ source: `/${p}/:path*`, destination: `${api}/${p}/:path*` }))];
  },
  async headers() {
    return [{
      source: "/:path*",
      headers: [
        { key: "X-Frame-Options", value: "DENY" },
        { key: "X-Content-Type-Options", value: "nosniff" },
        { key: "Referrer-Policy", value: "strict-origin-when-cross-origin" },
        { key: "Permissions-Policy", value: "geolocation=(), microphone=(), payment=()" },
        { key: "Content-Security-Policy", value: `default-src 'self'; script-src 'self' 'unsafe-inline'${process.env.NODE_ENV === "development" ? " 'unsafe-eval'" : ""}; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self'; connect-src 'self'${process.env.NODE_ENV === "development" ? " ws:" : ""}; frame-ancestors 'none'; base-uri 'self'; form-action 'self'` },
      ],
    }, {
      // Only this page may load the payment window of Razorpay. The panel opens it with a full page load, so these rules apply.
      source: "/pay/:path*",
      headers: [
        { key: "Permissions-Policy", value: "geolocation=(), microphone=(), payment=(self \"https://api.razorpay.com\" \"https://checkout.razorpay.com\")" },
        { key: "Content-Security-Policy", value: `default-src 'self'; script-src 'self' 'unsafe-inline' https://checkout.razorpay.com https://cdn.razorpay.com${process.env.NODE_ENV === "development" ? " 'unsafe-eval'" : ""}; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: https://*.razorpay.com; font-src 'self'; connect-src 'self' https://*.razorpay.com${process.env.NODE_ENV === "development" ? " ws:" : ""}; frame-src https://api.razorpay.com https://checkout.razorpay.com; frame-ancestors 'none'; base-uri 'self'; form-action 'self' https://api.razorpay.com` },
      ],
    }, {
      // The address holds a one-time code from the provider. It must not travel on to another page.
      source: "/connect/callback",
      headers: [{ key: "Referrer-Policy", value: "no-referrer" }],
    }];
  },
};

export default nextConfig;
