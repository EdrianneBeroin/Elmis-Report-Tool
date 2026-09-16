import type { Metadata } from "next";



export const metadata: Metadata = {
  title: "ELMIS Dashboard",
};

export default function DashboardLayout({ children }: LayoutProps<"/dashboard">) {
  return children;
}
