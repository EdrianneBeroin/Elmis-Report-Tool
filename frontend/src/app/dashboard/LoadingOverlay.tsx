export function Spinner({ size = 14 }: { size?: number }) {
    return (
        <svg width={size} height={size} viewBox="0 0 24 24" fill="none" aria-hidden="true">
            <circle cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="3" opacity="0.25" />
            <path d="M22 12a10 10 0 0 0-10-10" stroke="currentColor" strokeWidth="3" strokeLinecap="round">
                <animateTransform attributeName="transform" type="rotate" from="0 12 12" to="360 12 12" dur="0.8s" repeatCount="indefinite" />
            </path>
        </svg>
    );
}

export function LoadingOverlay({ show, label = "Loading report…" }: { show: boolean; label?: string }) {
    if (!show) return null;
    return (
        <div
            className="absolute inset-0 z-10 rounded-xl text-sm font-semibold"
            style={{
                color: "var(--series-1)",
                backgroundColor: "color-mix(in srgb, var(--surface-1, #ffffff) 70%, transparent)",
                backdropFilter: "blur(1px)",
            }}
            role="status"
            aria-live="polite"
        >
            <div className="sticky flex flex-col items-center gap-2.5 py-10" style={{ top: "35vh" }}>
                <Spinner size={34} />
                {label}
            </div>
        </div>
    );
}
