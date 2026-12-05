import type { Metadata } from "next";
import "./globals.css";

export const metadata: Metadata = {
  title: "Elena Admin — Platform operations",
  description: "Platform administration for Elena: tenants, plans, usage, and service health.",
};

export default function RootLayout({
  children,
}: Readonly<{
  children: React.ReactNode;
}>) {
  return (
    <html lang="en" suppressHydrationWarning>
      <body className="min-h-screen antialiased">{children}</body>
    </html>
  );
}
