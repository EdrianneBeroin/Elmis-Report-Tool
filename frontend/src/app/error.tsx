"use client";

import { useEffect } from "react";

/**
 * Last line of defence: any render-time throw inside a route segment lands here instead
 * of blanking the page. `reset()` re-mounts the segment, so a transient failure costs a
 * click rather than a reload and a lost session.
 */
export default function RouteError({
  error,
  reset,
}: {
  error: Error & { digest?: string };
  reset: () => void;
}) {
  useEffect(() => {
    console.error("Unhandled UI error:", error);
  }, [error]);

  return (
    <div
      className="min-h-screen flex items-center justify-center p-6"
      style={{ backgroundColor: "var(--surface-page)" }}
    >
      <div className="flex flex-col items-center gap-4 max-w-md text-center">
        <h1 className="text-lg font-semibold" style={{ color: "var(--text-primary)" }}>
          Something went wrong on this page
        </h1>
        <p className="text-sm" style={{ color: "var(--text-secondary)" }}>
          You are still signed in. Try again — if it keeps happening, reload the page.
        </p>
        {error.digest && (
          <p className="text-xs font-mono" style={{ color: "var(--text-muted)" }}>
            Reference: {error.digest}
          </p>
        )}
        <button
          type="button"
          onClick={reset}
          className="rounded-xl px-4 py-2 text-sm font-semibold text-white shadow-sm hover:opacity-90"
          style={{ backgroundColor: "var(--series-1)" }}
        >
          Try again
        </button>
      </div>
    </div>
  );
}
