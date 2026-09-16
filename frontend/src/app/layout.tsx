import type { Metadata } from "next";
import { Instrument_Sans } from "next/font/google";
import "./globals.css";

const instrumentSans = Instrument_Sans({
  variable: "--font-instrument-sans",
  subsets: ["latin"],
});

export const metadata: Metadata = {
  // Each route segment sets its own title; this is the fallback.
  title: "ELMIS",
  description: "Electronic Logistics Management Information System",
  icons: {
    icon: "/images/doh-seal.png",
  },
};

export default function RootLayout({ children }: LayoutProps<"/">) {
  return (
    <html lang="en" className={`${instrumentSans.variable} h-full antialiased`}>
      {}
      <body className="min-h-full flex flex-col text-sm" suppressHydrationWarning>
        {children}
      </body>
    </html>
  );
}
