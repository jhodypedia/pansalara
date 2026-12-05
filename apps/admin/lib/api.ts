"use client";

/**
 * Typed API client.
 *
 * The dashboard never talks to Postgres or to the engine: it calls the Laravel
 * API. This module is the single place that knows how to do that, so the
 * envelope, the error shape, and the request-id propagation cannot drift between
 * pages.
 */

export interface ApiMeta {
  request_id: string | null;
  [key: string]: unknown;
}

export interface ApiSuccess<T> {
  success: true;
  message: string | null;
  data: T;
  meta: ApiMeta;
}

export interface ApiErrorBody {
  success: false;
  message: string;
  error: {
    code: string;
    capability?: string;
    limitation_ref?: string;
    fields?: Record<string, string[]>;
    [key: string]: unknown;
  };
  meta: ApiMeta;
}

export class ApiError extends Error {
  constructor(
    public readonly status: number,
    public readonly code: string,
    message: string,
    public readonly details: ApiErrorBody["error"],
    public readonly requestId: string | null,
  ) {
    super(message);
    this.name = "ApiError";
  }

  /** True when the platform knows why it cannot do something. */
  get isUnsupportedCapability(): boolean {
    return this.code === "UNSUPPORTED_CAPABILITY";
  }

  /** Per-field validation messages, when the server supplied them. */
  get fieldErrors(): Record<string, string[]> {
    return this.details.fields ?? {};
  }
}

export interface RequestOptions {
  method?: "GET" | "POST" | "PATCH" | "PUT" | "DELETE";
  body?: unknown;
  signal?: AbortSignal;
  correlationId?: string;
  /** Bearer token for the public API; the SPA uses the Sanctum cookie instead. */
  token?: string;
}

/**
 * The base URL is resolved on the client from a public env var so the browser
 * never needs a proxy rewrite in development.
 */
function baseUrl(): string {
  const configured = process.env.NEXT_PUBLIC_API_URL;
  if (configured && configured.length > 0) return configured.replace(/\/$/, "");
  return "http://localhost:8000/api/v1";
}

function newRequestId(): string {
  // Not cryptographic: it only needs to be unique enough to correlate a log.
  return `web_${Date.now().toString(36)}_${Math.random().toString(36).slice(2, 10)}`;
}

export async function apiFetch<T>(path: string, options: RequestOptions = {}): Promise<ApiSuccess<T>> {
  const requestId = newRequestId();
  const headers: Record<string, string> = {
    Accept: "application/json",
    "X-Request-Id": requestId,
  };

  if (options.body !== undefined) {
    headers["Content-Type"] = "application/json";
  }

  if (options.correlationId) {
    headers["X-Correlation-Id"] = options.correlationId;
  }

  if (options.token) {
    headers.Authorization = `Bearer ${options.token}`;
  }

  let response: Response;
  try {
    response = await fetch(`${baseUrl()}${path}`, {
      method: options.method ?? "GET",
      headers,
      credentials: "include",
      ...(options.body !== undefined ? { body: JSON.stringify(options.body) } : {}),
      ...(options.signal ? { signal: options.signal } : {}),
    });
  } catch {
    // A network failure is not an API error: it has no status and no envelope.
    // The underlying cause is intentionally not surfaced to the UI — it is a
    // transport detail (DNS, TLS, offline) that would only confuse an operator.
    throw new ApiError(
      0,
      "NETWORK_ERROR",
      "Could not reach the API. Check your connection and try again.",
      { code: "NETWORK_ERROR" },
      requestId,
    );
  }

  const text = await response.text();
  const payload = text.length > 0 ? (JSON.parse(text) as ApiSuccess<T> | ApiErrorBody) : null;

  if (!response.ok) {
    const body = payload as ApiErrorBody | null;
    throw new ApiError(
      response.status,
      body?.error?.code ?? "INTERNAL_ERROR",
      body?.message ?? `Request failed with status ${response.status}.`,
      body?.error ?? { code: "INTERNAL_ERROR" },
      body?.meta?.request_id ?? response.headers.get("X-Request-Id"),
    );
  }

  if (payload === null) {
    throw new ApiError(
      response.status,
      "INTERNAL_ERROR",
      "The API returned an empty body.",
      { code: "INTERNAL_ERROR" },
      response.headers.get("X-Request-Id"),
    );
  }

  return payload as ApiSuccess<T>;
}
