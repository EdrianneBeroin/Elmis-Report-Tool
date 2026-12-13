import type { NextConfig } from "next";

// Production builds for the ELMIS site set these (see .env.production):
//   NEXT_PUBLIC_BASE_PATH=/report-tool   served under https://elmis.doh.gov.ph/report-tool/
//   NEXT_OUTPUT=export                   plain static files for IIS, no Node server
// Without them (npm run dev) the app runs at the root as before.
const basePath = process.env.NEXT_PUBLIC_BASE_PATH || undefined;
const staticExport = process.env.NEXT_OUTPUT === "export";

const nextConfig: NextConfig = {
  basePath,
  ...(staticExport
    ? {
        output: "export",
        // /report-tool/login/ -> login/index.html, which IIS serves as a default document
        trailingSlash: true,
        // next/image's optimizer needs a Node server; a static export serves the files as-is
        images: { unoptimized: true },
      }
    : {}),
};

export default nextConfig;
