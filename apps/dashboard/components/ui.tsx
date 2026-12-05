import type { ReactNode } from "react";

/**
 * Minimal, dependency-free UI primitives.
 *
 * They exist so every page renders the same card, badge, and empty state. Each
 * one is plain markup with token classes — no component library, no gradient.
 */

export function Card({
  title,
  description,
  actions,
  children,
  className = "",
}: {
  title?: string;
  description?: string;
  actions?: ReactNode;
  children: ReactNode;
  className?: string;
}) {
  return (
    <section
      className={`rounded-[var(--elena-radius-lg)] border border-[var(--elena-border)] bg-[var(--elena-surface)] ${className}`}
    >
      {(title || actions) && (
        <header className="flex flex-wrap items-start justify-between gap-3 border-b border-[var(--elena-border)] px-4 py-3">
          <div>
            {title && <h2 className="text-sm font-semibold text-[var(--elena-text)]">{title}</h2>}
            {description && (
              <p className="mt-0.5 text-xs text-[var(--elena-text-muted)]">{description}</p>
            )}
          </div>
          {actions}
        </header>
      )}
      <div className="px-4 py-4">{children}</div>
    </section>
  );
}

export type BadgeTone = "neutral" | "primary" | "success" | "warning" | "danger";

const badgeClasses: Record<BadgeTone, string> = {
  neutral: "bg-[var(--elena-surface-muted)] text-[var(--elena-text-muted)] border-[var(--elena-border)]",
  primary: "bg-[var(--elena-surface-muted)] text-[var(--elena-primary)] border-[var(--elena-primary)]",
  success: "bg-[var(--elena-surface-muted)] text-[var(--elena-success)] border-[var(--elena-success)]",
  warning: "bg-[var(--elena-surface-muted)] text-[var(--elena-warning)] border-[var(--elena-warning)]",
  danger: "bg-[var(--elena-surface-muted)] text-[var(--elena-danger)] border-[var(--elena-danger)]",
};

export function Badge({ tone = "neutral", children }: { tone?: BadgeTone; children: ReactNode }) {
  return (
    <span
      className={`inline-flex items-center rounded-full border px-2 py-0.5 text-xs font-medium ${badgeClasses[tone]}`}
    >
      {children}
    </span>
  );
}

export function EmptyState({ title, description }: { title: string; description: string }) {
  return (
    <div className="rounded-[var(--elena-radius-md)] border border-dashed border-[var(--elena-border)] px-4 py-8 text-center">
      <p className="text-sm font-medium text-[var(--elena-text)]">{title}</p>
      <p className="mx-auto mt-1 max-w-md text-xs text-[var(--elena-text-muted)]">{description}</p>
    </div>
  );
}

export function StatRow({
  label,
  value,
  hint,
}: {
  label: string;
  value: ReactNode;
  hint?: string;
}) {
  return (
    <div className="flex items-baseline justify-between gap-4 py-1.5">
      <span className="text-xs text-[var(--elena-text-muted)]">{label}</span>
      <span className="text-right text-sm font-medium text-[var(--elena-text)]">
        {value}
        {hint && <span className="ml-1 text-xs font-normal text-[var(--elena-text-muted)]">{hint}</span>}
      </span>
    </div>
  );
}
