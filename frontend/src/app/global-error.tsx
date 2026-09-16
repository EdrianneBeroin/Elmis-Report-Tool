"use client";

/**
 * Catches failures in the root layout itself, which error.tsx cannot reach. It replaces
 * the whole document, so it must render its own <html>/<body> and cannot rely on the
 * app's stylesheet being present.
 */
export default function GlobalError({
  error,
  reset,
}: {
  error: Error & { digest?: string };
  reset: () => void;
}) {
  return (
    <html lang="en">
      <body
        style={{
          margin: 0,
          minHeight: "100vh",
          display: "flex",
          alignItems: "center",
          justifyContent: "center",
          fontFamily: "system-ui, sans-serif",
          backgroundColor: "#f6f7fb",
          color: "#2c2f3a",
        }}
      >
        <div style={{ textAlign: "center", maxWidth: 420, padding: 24 }}>
          <h1 style={{ fontSize: 18, fontWeight: 600 }}>ELMIS could not start</h1>
          <p style={{ fontSize: 14, color: "#5c6172", lineHeight: 1.5 }}>
            The application hit an unrecoverable error while loading.
          </p>
          {error.digest && (
            <p style={{ fontSize: 12, fontFamily: "monospace", color: "#8b91a3" }}>
              Reference: {error.digest}
            </p>
          )}
          <button
            type="button"
            onClick={reset}
            style={{
              marginTop: 12,
              padding: "8px 16px",
              fontSize: 14,
              fontWeight: 600,
              color: "#fff",
              backgroundColor: "#0f766e",
              border: "none",
              borderRadius: 12,
              cursor: "pointer",
            }}
          >
            Reload
          </button>
        </div>
      </body>
    </html>
  );
}
