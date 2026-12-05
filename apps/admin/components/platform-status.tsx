"use client";

import { useCallback, useEffect, useState } from "react";
import { ApiError, apiFetch } from "@/lib/api";
import { Badge, Card, StatRow } from "@/components/ui";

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
  | { kind: "ready"; ready: ReadyPayload; version: VersionPayload }
  | { kind: "error"; error: ApiError };

/**
 * Service health for platform operators.
 *
 * Shows exactly what the API reported. There is no synthetic "all green" panel:
 * if the API cannot be reached, that is what the operator sees.
 */
export function PlatformStatus() {
  const [state, setState] = useState<LoadState>({ kind: "loading" });

  // Every state update lands inside a promise callback, never synchronously in
  // the effect body, so no render is cascaded from a render. The initial state
  // is already `loading`, so nothing needs resetting on mount.
  const load = useCallback(async () => {
    try {
      const [ready, version] = await Promise.all([
        apiFetch<ReadyPayload>("/ready"),
        apiFetch<VersionPayload>("/version"),
      ]);
      setState({ kind: "ready", ready: ready.data, version: version.data });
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

  useEffect(() => {
    let cancelled = false;
    void (async () => {
      try {
        const [ready, version] = await Promise.all([
          apiFetch<ReadyPayload>("/ready"),
          apiFetch<VersionPayload>("/version"),
        ]);
        if (cancelled) return;
        setState({ kind: "ready", ready: ready.data, version: version.data });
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

  // An explicit retry is a user event, so returning to the loading state here is
  // correct and cannot cascade.
  const refresh = useCallback(() => {
    setState({ kind: "loading" });
    void load();
  }, [load]);

  const retry = (
    <button
      type="button"
      onClick={refresh}
      className="rounded-[var(--elena-radius-md)] border border-[var(--elena-border)] px-3 py-1.5 text-xs font-medium text-[var(--elena-text)] hover:bg-[var(--elena-surface-muted)]"
    >
      Refresh
    </button>
  );

  if (state.kind === "loading") {
    return (
      <Card title="Platform services" description="Querying the control plane…" actions={undefined}>
        <div className="h-24 animate-pulse rounded-[var(--elena-radius-md)] bg-[var(--elena-surface-muted)]" aria-busy="true" />
      </Card>
    );
  }

  if (state.kind === "error") {
    return (
      <Card title="Platform services" description="The control plane did not answer." actions={retry}>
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

  const allOk = state.ready.checks.every((check) => check.ok);

  return (
    <div className="space-y-4">
      <Card title="Platform services" description="Dependency probes reported by the control plane." actions={retry}>
        <div className="mb-3">
          <Badge tone={allOk ? "success" : "danger"}>{allOk ? "Operational" : "Incident"}</Badge>
        </div>
        <ul className="divide-y divide-[var(--elena-border)]">
          {state.ready.checks.map((check) => (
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

      <Card title="Deployment" description="Runtime reported by the API process.">
        <div className="divide-y divide-[var(--elena-border)]">
          <StatRow label="API version" value={state.version.version} />
          <StatRow label="Laravel" value={state.version.laravel} />
          <StatRow label="PHP" value={state.version.php} />
          <StatRow label="Environment" value={state.version.environment} />
        </div>
      </Card>
    </div>
  );
}
