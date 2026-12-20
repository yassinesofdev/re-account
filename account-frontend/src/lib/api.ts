export const API_URL = process.env.NEXT_PUBLIC_API_URL ?? "http://account-api.re.localsite:8338/api";
const API_ROOT = API_URL.replace(/\/api\/?$/, "");

export class ApiError extends Error {
  status: number;
  errors: Record<string, string[]>;
  /** Machine-readable error code (billing errors), e.g. "seats_over_limit". */
  code?: string;
  /** The full error payload, for extra fields like `seats_used`. */
  data: Record<string, unknown>;

  constructor(
    status: number,
    message: string,
    errors: Record<string, string[]> = {},
    code?: string,
    data: Record<string, unknown> = {},
  ) {
    super(message);
    this.status = status;
    this.errors = errors;
    this.code = code;
    this.data = data;
  }

  fieldError(field: string): string | undefined {
    return this.errors[field]?.[0];
  }
}

function readCookie(name: string): string | null {
  if (typeof document === "undefined") return null;
  const match = document.cookie.match(new RegExp(`(?:^|; )${name}=([^;]*)`));
  return match ? decodeURIComponent(match[1]) : null;
}

let csrfReady: Promise<void> | null = null;

async function ensureCsrfCookie(): Promise<void> {
  if (!csrfReady) {
    csrfReady = fetch(`${API_ROOT}/sanctum/csrf-cookie`, {
      credentials: "include",
    }).then(() => undefined);
  }
  return csrfReady;
}

/** Pages a signed-out visitor uses; a session-ended 401 there never redirects. */
const GUEST_PAGES = ["/login", "/register", "/auth", "/forgot-password", "/reset-password", "/verify-email", "/invites"];

/** 401 codes from account-backend's login.session check (.project/plans/single-session.md). */
export type SessionEndReason = "session_replaced" | "session_ended";

export function sessionEndReason(code: unknown): SessionEndReason | null {
  return code === "session_replaced" || code === "session_ended" ? code : null;
}

/** The /login message for `?reason=`. */
export function sessionEndMessage(reason: string | null): string | null {
  if (reason === "session_replaced") return "You were signed out because your account was used on another device.";
  if (reason === "session_ended") return "Your session has ended. Please sign in again.";
  return null;
}

type ApiOptions = Omit<RequestInit, "body"> & { body?: unknown; skipAuthRedirect?: boolean };

export async function apiFetch<T>(path: string, options: ApiOptions = {}): Promise<T> {
  const method = (options.method ?? "GET").toUpperCase();

  if (method !== "GET" && method !== "HEAD") {
    await ensureCsrfCookie();
  }

  const headers: Record<string, string> = {
    Accept: "application/json",
    ...(options.headers as Record<string, string> | undefined),
  };

  let body: BodyInit | undefined;

  if (options.body instanceof FormData) {
    body = options.body;
  } else if (options.body !== undefined) {
    headers["Content-Type"] = "application/json";
    body = JSON.stringify(options.body);
  }

  if (method !== "GET" && method !== "HEAD") {
    const xsrf = readCookie("XSRF-TOKEN");
    if (xsrf) headers["X-XSRF-TOKEN"] = xsrf;
  }

  const res = await fetch(`${API_URL}${path}`, {
    ...options,
    method,
    body,
    headers,
    credentials: "include",
  });

  const isJson = res.headers.get("content-type")?.includes("application/json");
  const payload = isJson ? await res.json() : undefined;

  if (res.status === 401 && typeof window !== "undefined") {
    // One account, one sign-in: the server signed this browser out (another device signed in,
    // logout elsewhere, password reset). Say why on /login, even for skipAuthRedirect calls,
    // except on the guest pages (e.g. the product handoff /auth, where the user is signing in).
    const reason = sessionEndReason(payload?.code);
    const onGuestPage = GUEST_PAGES.some((p) => window.location.pathname === p || window.location.pathname.startsWith(`${p}/`));
    if (!options.skipAuthRedirect || (reason && !onGuestPage)) {
      const next = window.location.pathname + window.location.search;
      window.location.href = `/login?${reason ? `reason=${reason}&` : ""}next=${encodeURIComponent(next)}`;
      return new Promise<T>(() => {});
    }
  }

  if (!res.ok) {
    throw new ApiError(
      res.status,
      payload?.message ?? res.statusText,
      payload?.errors ?? {},
      typeof payload?.code === "string" ? payload.code : undefined,
      payload && typeof payload === "object" ? payload : {},
    );
  }

  return payload as T;
}

export const api = {
  get: <T>(path: string, options?: ApiOptions) => apiFetch<T>(path, { ...options, method: "GET" }),
  post: <T>(path: string, body?: unknown, options?: ApiOptions) =>
    apiFetch<T>(path, { ...options, method: "POST", body }),
  put: <T>(path: string, body?: unknown, options?: ApiOptions) =>
    apiFetch<T>(path, { ...options, method: "PUT", body }),
  delete: <T>(path: string, options?: ApiOptions) => apiFetch<T>(path, { ...options, method: "DELETE" }),
};
