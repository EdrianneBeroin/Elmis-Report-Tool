/**
 * Sub-path the app is served under, e.g. "/report-tool" when hosted inside the ELMIS site.
 * Empty in local development. Next.js adds it to routes and its own assets automatically,
 * but not to plain strings such as <img src>, fetch() URLs or metadata icons, so use these.
 */
export const BASE_PATH = process.env.NEXT_PUBLIC_BASE_PATH ?? "";

export const DOH_SEAL_SRC = `${BASE_PATH}/images/doh-seal.png`;
