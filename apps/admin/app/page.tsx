import { PlatformStatus } from "@/components/platform-status";

/**
 * Platform operations landing page.
 *
 * Admin surfaces are a separate deployment with a separate auth audience
 * (platform staff, not tenant users). Phase 1 shows the real service health
 * read from the API; tenant management arrives with its own phase.
 */
export default function AdminHomePage() {
  return (
    <main className="mx-auto w-full max-w-5xl px-4 py-10 sm:px-6 lg:py-14">
      <header className="mb-8">
        <div className="mb-2 inline-flex items-center gap-2 rounded-full border border-[var(--elena-border)] bg-[var(--elena-surface)] px-3 py-1">
          <span className="h-1.5 w-1.5 rounded-full bg-[var(--elena-warning)]" aria-hidden="true" />
          <span className="text-xs font-medium text-[var(--elena-text-muted)]">Platform administration</span>
        </div>
        <h1 className="text-2xl font-semibold tracking-tight text-[var(--elena-text)] sm:text-3xl">
          Elena Admin
        </h1>
        <p className="mt-2 max-w-2xl text-sm text-[var(--elena-text-muted)]">
          Service health, deployment state, and platform-level controls. Tenant data is only readable
          through audited endpoints.
        </p>
      </header>

      <PlatformStatus />
    </main>
  );
}
