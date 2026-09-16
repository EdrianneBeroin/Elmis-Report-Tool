import type { Metadata } from "next";

// Dashboard.tsx is a client component and cannot export metadata itself, so the segment
// layout carries the title. Without this every route inherits the root layout's.
export const metadata: Metadata = {
  title: "ELMIS Dashboard",
};

export default function DashboardLayout({ children }: LayoutProps<"/dashboard">) {
  return children;
}
