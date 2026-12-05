import { SystemStatus } from "@/components/system-status";

/**
 * Landing page.
 *
 * Phase 1 has no product data yet, so the first screen is the honest one: what
 * the platform is, and whether its dependencies are actually reachable. It is
 * not a marketing placeholder — every value comes from the API.
 */
export default function HomePage() {
  return (
    <main className="mx-auto w-full max-w-4xl px-4 py-10 sm:px-6 lg:py-16">
      <header className="mb-8">
        <div className="mb-2 inline-flex items-center gap-2 rounded-full border border-[var(--elena-border)] bg-[var(--elena-surface)] px-3 py-1">
          <span className="h-1.5 w-1.5 rounded-full bg-[var(--elena-primary)]" aria-hidden="true" />
          <span className="text-xs font-medium text-[var(--elena-text-muted)]">Phase 1 · Foundation</span>
        </div>
        <h1 className="text-2xl font-semibold tracking-tight text-[var(--elena-text)] sm:text-3xl">
          Elena
        </h1>
        <p className="mt-2 max-w-2xl text-sm text-[var(--elena-text-muted)]">
          Multi-tenant WhatsApp messaging platform. Devices, campaigns with per-device sending cadence,
          inbox, templates, webhooks, and a public API.
        </p>
      </header>

      <SystemStatus />

      <footer className="mt-8 border-t border-[var(--elena-border)] pt-4">
        <p className="text-xs text-[var(--elena-text-muted)]">
          Unofficial WhatsApp Web integration. Bulk messaging through unofficial clients is outside
          WhatsApp&apos;s Terms of Service; the platform surfaces account-health limits as hard stops rather
          than working around them.
        </p>
      </footer>
    </main>
  );
}
