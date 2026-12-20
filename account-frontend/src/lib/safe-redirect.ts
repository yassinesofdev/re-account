// Where the login page may send people after signing in (`?next=`), so it can't be used as an
// open redirect (auth audit 2026-12-03):
//   - a relative path on this site: starts with "/" but not "//" or "/\" (protocol-relative);
//   - an absolute URL on one of our products' origins: GET /auth/redirect-origins (the active
//     products' callback origins + tenant templates `http://{tenant}.<domain>:port`), never a
//     hardcoded host.
// Anything else → null (the caller uses its default page).

export type RedirectOrigins = { origins: string[]; tenant_templates: string[] };

export function isSafeRelativePath(next: string): boolean {
  return next.startsWith("/") && !next.startsWith("//") && !next.startsWith("/\\") && !/[\u0000-\u001f]/.test(next);
}

/** True when `url` is http(s) and its origin is a product origin or matches a tenant template. */
export function isAllowedProductUrl(url: string, allowed: RedirectOrigins): boolean {
  let u: URL;
  try {
    u = new URL(url);
  } catch {
    return false;
  }
  if (u.protocol !== "http:" && u.protocol !== "https:") return false;
  if (allowed.origins.includes(u.origin)) return true;
  return allowed.tenant_templates.some((t) => {
    const [before, after] = t.split("{tenant}");
    if (after === undefined || !u.origin.startsWith(before) || !u.origin.endsWith(after)) return false;
    const label = u.origin.slice(before.length, u.origin.length - after.length);
    return /^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/.test(label);
  });
}
