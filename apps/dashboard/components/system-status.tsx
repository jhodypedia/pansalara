"use client";

import { useCallback, useEffect, useState } from "react";
import { ApiError, apiFetch } from "@/lib/api";
import { Badge, Card, StatRow, type BadgeTone } from "@/components/ui";

interface Check {
  name: string;
  ok: boolean;
  detail: string;
}

interface ReadyPayload {
  status: "ready" | "not_ready";
  checks: Check[];
}

interface VersionPayload {
  service: string;
  version: string;
  php: string;
  laravel: string;
  environment: string;
}

type LoadState =
  | { kind: "loading" }
  | { kind: "ready"; data: ReadyPayload; version: VersionPayload }
  | { kind: "error"; error: ApiError };

/**
 * System status page.
 *
 * Reads the API's own readiness and version endpoints. It shows what the backend
 * actually reported — including failures — and never renders a green badge it
 * did not verify.
 */
export function SystemStatus() {
  const [state, setState] = useState<LoadState>({ kind: "loading" });
  const [refreshedAt, setRefreshedAt] = useState<string | null>(null);

  // No synchronous setState here: the first statement awaits, so updates land
  // after the fetch settles. That avoids cascading renders in the effect, and
  // the initial state already renders as loading.
  const load = useCallback(async () => {
    try {
      const [ready, version] = await Promise.all([
        apiFetch<ReadyPayload>("/ready"),
        apiFetch<VersionPayload>("/version"),
      ]);
      setState({ kind: "ready", data: ready.data, version: version.data });
      setRefreshedAt(new Date().toLocaleTimeString());
    } catch (error) {
      setState({
        kind: "error",
        error:
          error instanceof ApiError
            ? error
            : new ApiError(0, "INTERNAL_ERROR", "Unexpected client error.", { code: "INTERNAL_ERROR" }, null),
      });
    }
  }, []);

  // Mount fetch: state is set only from promise callbacks, never synchronously
  // in the effect body, and a late response after unmount is discarded.
  useEffect(() => {
    let cancelled = false;
    void (async () => {
      try {
        const [ready, version] = await Promise.all([
          apiFetch<ReadyPayload>("/ready"),
          apiFetch<VersionPayload>("/version"),
        ]);
        if (cancelled) return;
        setState({ kind: "ready", data: ready.data, version: version.data });
        setRefreshedAt(new Date().toLocaleTimeString());
      } catch (error) {
        if (cancelled) return;
        setState({
          kind: "error",
          error:
            error instanceof ApiError
              ? error
              : new ApiError(0, "INTERNAL_ERROR", "Unexpected client error.", { code: "INTERNAL_ERROR" }, null),
        });
      }
    })();
    return () => {
      cancelled = true;
    };
  }, []);

  // Retry is a user event: returning to loading here cannot cascade.
  const refresh = useCallback(() => {
    setState({ kind: "loading" });
    void load();
  }, [load]);

  if (state.kind === "loading") {
    return (
      <Card title="System status" description="Probing the platform API…">
        <div className="space-y-2" aria-live="polite" aria-busy="true">
          {[0, 1, 2].map((row) => (
            <div key={row} className="h-6 animate-pulse rounded-[var(--elena-radius-sm)] bg-[var(--elena-surface-muted)]" />
          ))}
        </div>
      </Card>
    );
  }

  if (state.kind === "error") {
    return (
      <Card
        title="System status"
        description="The platform API did not answer correctly."
        actions={
          <button
            type="button"
            onClick={refresh}
            className="rounded-[var(--elena-radius-md)] border border-[var(--elena-border)] px-3 py-1.5 text-xs font-medium text-[var(--elena-text)] hover:bg-[var(--elena-surface-muted)]"
          >
            Retry
          </button>
        }
      >
        <div className="space-y-2">
          <Badge tone="danger">{state.error.code}</Badge>
          <p className="text-sm text-[var(--elena-text)]">{state.error.message}</p>
          {state.error.requestId && (
            <p className="font-mono text-xs text-[var(--elena-text-muted)]">request {state.error.requestId}</p>
          )}
        </div>
      </Card>
    );
  }

  const { data, version } = state;
  const allOk = data.checks.every((check) => check.ok);

  return (
    <div className="space-y-4">
      <Card
        title="System status"
        description={refreshedAt ? `Last checked at ${refreshedAt}` : undefined}
        actions={
          <button
            type="button"
            onClick={refresh}
            className="rounded-[var(--elena-radius-md)] border border-[var(--elena-border)] px-3 py-1.5 text-xs font-medium text-[var(--elena-text)] hover:bg-[var(--elena-surface-muted)]"
          >
            Refresh
          </button>
        }
      >
        <div className="mb-3 flex items-center gap-2">
          <Badge tone={allOk ? "success" : "danger"}>{allOk ? "All systems ready" : "Degraded"}</Badge>
          <span className="text-xs text-[var(--elena-text-muted)]">
            {data.checks.filter((check) => check.ok).length} of {data.checks.length} dependencies reachable
          </span>
        </div>

        <ul className="divide-y divide-[var(--elena-border)]">
          {data.checks.map((check) => (
            <li key={check.name} className="flex items-center justify-between gap-4 py-2">
              <div>
                <p className="text-sm font-medium text-[var(--elena-text)]">{check.name}</p>
                <p className="text-xs text-[var(--elena-text-muted)]">{check.detail}</p>
              </div>
              <Badge tone={check.ok ? "success" : "danger"}>{check.ok ? "ok" : "failed"}</Badge>
            </li>
          ))}
        </ul>
      </Card>

      <Card title="Runtime" description="Reported by the running API process.">
        <div className="divide-y divide-[var(--elena-border)]">
          <StatRow label="Service" value={version.service} />
          <StatRow label="API version" value={version.version} />
          <StatRow label="Laravel" value={version.laravel} />
          <StatRow label="PHP" value={version.php} />
          <StatRow label="Environment" value={<Badge tone={version.environment === "production" ? "primary" : "neutral"}>{version.environment}</Badge>} />
        </div>
      </Card>
    </div>
  );
}

/** Tones used by this file, kept local so the mapping is explicit. */
export const statusTones: Record<string, BadgeTone> = {
  ready: "success",
  not_ready: "danger",
};
