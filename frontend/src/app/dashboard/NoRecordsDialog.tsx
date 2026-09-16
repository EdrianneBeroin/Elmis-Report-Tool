"use client";

import { useEffect, useRef } from "react";

/**
 * The original shows a modal when a report renders no rows (reportfilters.js:2815) rather
 * than leaving an empty grid on screen. Title and wording match what eLMIS displays —
 * including "Report Preview", which is the original's own dialog-variable slip.
 */
export function NoRecordsDialog({ open, onClose }: { open: boolean; onClose: () => void }) {
  const okRef = useRef<HTMLButtonElement>(null);

  useEffect(() => {
    if (!open) return;

    okRef.current?.focus();

    const onKeyDown = (e: KeyboardEvent) => {
      if (e.key === "Escape") onClose();
    };
    document.addEventListener("keydown", onKeyDown);
    return () => document.removeEventListener("keydown", onKeyDown);
  }, [open, onClose]);

  if (!open) return null;

  return (
    <div
      className="print:hidden fixed inset-0 z-50 flex items-center justify-center p-4"
      style={{ backgroundColor: "rgba(15, 20, 40, 0.45)" }}
      onClick={onClose}
    >
      <div
        role="dialog"
        aria-modal="true"
        aria-labelledby="no-records-title"
        className="w-full max-w-sm rounded-lg shadow-2xl overflow-hidden"
        style={{ backgroundColor: "var(--surface-1)" }}
        onClick={(e) => e.stopPropagation()}
      >
        <div
          className="flex items-center justify-between px-4 py-3 border-b"
          style={{ borderColor: "var(--border-hairline)" }}
        >
          <h2
            id="no-records-title"
            className="text-sm font-bold"
            style={{ color: "var(--text-primary)" }}
          >
            Report Preview
          </h2>
          <button
            type="button"
            onClick={onClose}
            aria-label="Close"
            className="text-lg leading-none px-1 hover:opacity-60"
            style={{ color: "var(--text-muted)" }}
          >
            ×
          </button>
        </div>

        <div className="px-4 py-6">
          <p className="text-sm" style={{ color: "var(--text-secondary)" }}>
            No records for selected filter criteria...!
          </p>
        </div>

        <div
          className="flex justify-end px-4 py-3 border-t"
          style={{ borderColor: "var(--border-hairline)" }}
        >
          <button
            ref={okRef}
            type="button"
            onClick={onClose}
            className="rounded-md px-5 py-1.5 text-sm font-medium border focus:outline-none focus:ring-2"
            style={{
              borderColor: "var(--border-hairline)",
              color: "var(--text-primary)",
              backgroundColor: "var(--surface-page)",
              ["--tw-ring-color" as string]: "color-mix(in oklab, var(--series-1) 35%, transparent)",
            }}
          >
            OK
          </button>
        </div>
      </div>
    </div>
  );
}
