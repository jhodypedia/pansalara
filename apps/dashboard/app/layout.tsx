import type { Metadata } from "next";
import "./globals.css";

export const metadata: Metadata = {
  title: "Elena — WhatsApp API & Automation Platform",
  description:
    "Multi-tenant WhatsApp messaging platform: devices, campaigns, inbox, templates, webhooks, and a public API.",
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
