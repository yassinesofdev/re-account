"use client";

import { useEffect, useRef, useState, type FormEvent, type ReactNode } from "react";
import { BrandCard, ColorField, DEFAULT_PRIMARY, DEFAULT_SECONDARY, type BrandFont, type BrandPreview } from "@/components/Brand";
import { Banner, Button, Card, Field, Input } from "@/components/ui";
import { ApiError, api } from "@/lib/api";

type BrandForm = {
  display_name: string;
  phone: string;
  email: string;
  website: string;
  brn: string;
  brn_expires_on: string;
  profession: string;
  handle: string;
  primary_color: string;
  secondary_color: string;
  font: string;
  tagline: string;
};
type Profession = { key: string; label: string };
type Payload = { brand: Record<keyof BrandForm | "logo_url", string | null>; preview: BrandPreview; fonts: BrandFont[]; professions: Profession[] };

/** Only brokers have a BRN (backend config `brand.licensed_profession`). */
const LICENSED = "broker";

/** My details: the person, the same in every place (products read them as `person`). */
const DETAIL_KEYS: (keyof BrandForm)[] = ["profession", "brn", "brn_expires_on", "display_name", "handle", "phone", "email", "website"];
/** My brand: the look of what products make for you when you work on your own. */
const LOOK_KEYS: (keyof BrandForm)[] = ["primary_color", "secondary_color", "font", "tagline"];
const toForm = (b: Payload["brand"]): BrandForm => Object.fromEntries([...DETAIL_KEYS, ...LOOK_KEYS].map((k) => [k, b[k] ?? ""])) as BrandForm;

type Section = "details" | "look";

/**
 * Profile → My details + My brand (owner 2026-12-03, split 2026-12-08). My details = who you are
 * (what you do, BRN for brokers, name, handle, contact); every user edits them, org member or not,
 * and products show them wherever you work. My brand = colours, font, tagline, logo for what you
 * make on your own (in an organization the org's brand is used). Both save to PUT /profile/brand.
 */
export function MyBrandCard() {
  const [data, setData] = useState<Payload | null>(null);
  const [form, setForm] = useState<BrandForm | null>(null);
  const [error, setError] = useState<{ section: Section; err: ApiError } | null>(null);
  const [saving, setSaving] = useState<Section | null>(null);
  const [saved, setSaved] = useState<Section | null>(null);
  const fileRef = useRef<HTMLInputElement>(null);

  function apply(p: Payload) {
    setData(p);
    setForm(toForm(p.brand));
  }
  useEffect(() => {
    // Ignore a stale load (e.g. React's dev double effect) so it can't reset edits made meanwhile.
    let alive = true;
    api
      .get<Payload>("/profile/brand")
      .then((p) => alive && apply(p))
      .catch(() => alive && setData(null));
    return () => {
      alive = false;
    };
  }, []);

  if (!data || !form) return null;
  const set = (k: keyof BrandForm, v: string) => {
    setForm((f) => (f ? { ...f, [k]: v } : f));
    setSaved(null);
  };
  const isBroker = form.profession === LICENSED;

  async function save(section: Section, e: FormEvent) {
    e.preventDefault();
    if (!form) return;
    let keys = section === "details" ? DETAIL_KEYS : LOOK_KEYS;
    // The BRN is only sent for brokers; switching away keeps the stored number untouched.
    if (section === "details" && !isBroker) keys = keys.filter((k) => k !== "brn" && k !== "brn_expires_on");
    setSaving(section);
    setError(null);
    try {
      // Only this section's fields; the other section keeps its unsaved edits.
      const next = await api.put<Payload>("/profile/brand", Object.fromEntries(keys.map((k) => [k, form[k]])));
      setData(next);
      setForm((f) => ({ ...(f ?? toForm(next.brand)), ...Object.fromEntries(keys.map((k) => [k, next.brand[k] ?? ""])) }));
      setSaved(section);
    } catch (err) {
      if (err instanceof ApiError) setError({ section, err });
    } finally {
      setSaving(null);
    }
  }

  async function upload(file: File) {
    const body = new FormData();
    body.append("logo", file);
    setError(null);
    try {
      const next = await api.post<Payload>("/profile/brand/logo", body);
      setData(next);
    } catch (err) {
      if (err instanceof ApiError) setError({ section: "look", err });
    }
  }

  const fe = (k: string) => error?.err.fieldError(k);
  const handle = form.handle.trim().replace(/^@/, "");
  const website = form.website.trim();
  const preview: BrandPreview = {
    ...data.preview,
    name: form.display_name || data.preview.name,
    tagline: form.tagline || null,
    colors: { primary: form.primary_color || null, secondary: form.secondary_color || null },
    font: data.fonts.find((f) => f.key === form.font) ?? null,
    contact: { phone: form.phone || null, email: form.email || data.preview.contact.email, website: website || null },
    license: isBroker && form.brn ? { type: "brn", label: "BRN", number: form.brn } : null,
    profession: data.professions.find((p) => p.key === form.profession) ?? null,
    handle: handle || null,
  };

  const footer = (section: Section, label: string) => (
    <div className="flex items-center gap-3">
      <Button type="submit" loading={saving === section}>
        {label}
      </Button>
      {saved === section && <span className="text-sm text-muted">Saved.</span>}
      {error?.section === section && Object.keys(error.err.errors).length > 0 && <span className="text-sm text-danger">Check the highlighted fields.</span>}
    </div>
  );
  const topError = (section: Section): ReactNode =>
    error?.section === section && !Object.keys(error.err.errors).length ? (
      <div className="mb-4">
        <Banner>{error.err.message}</Banner>
      </div>
    ) : null;

  return (
    <>
      <Card>
        <h2 className="text-base font-semibold text-foreground">My details</h2>
        <p className="mb-5 mt-1 text-sm text-muted">
          Who you are on what products make: videos, reports and cards. Used wherever you work, on your own or in an organization. Your photo is your avatar above.
        </p>
        {topError("details")}
        <form onSubmit={(e) => save("details", e)} className="space-y-6">
          <fieldset>
            <legend className="mb-1.5 text-sm font-medium text-foreground">What you do</legend>
            <div role="radiogroup" aria-label="What you do" className="flex flex-wrap gap-2">
              {data.professions.map((p) => {
                const on = form.profession === p.key;
                return (
                  <button
                    key={p.key}
                    type="button"
                    role="radio"
                    aria-checked={on}
                    onClick={() => set("profession", p.key)}
                    className={`h-9 rounded-full border px-4 text-sm font-medium transition-[background-color,border-color,color,transform] duration-200 ease-[cubic-bezier(0.2,0,0,1)] active:scale-[0.97] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-foreground ${
                      on ? "border-foreground bg-foreground text-background" : "border-border bg-surface text-foreground hover:border-foreground"
                    }`}
                  >
                    {p.label}
                  </button>
                );
              })}
            </div>
            {fe("profession") && <p className="mt-1 text-xs text-danger">{fe("profession")}</p>}
            <p className="mt-1.5 text-xs text-muted">Products use it to pick what to show, e.g. your broker card only if you are a broker.</p>
          </fieldset>
          {isBroker && (
            <div className="grid gap-4 rounded-xl border border-border p-4 sm:grid-cols-2">
              <Field label="BRN (broker card number)" htmlFor="b-brn" error={fe("brn")}>
                <Input id="b-brn" inputMode="numeric" value={form.brn} onChange={(e) => set("brn", e.target.value)} placeholder="e.g. 45678" />
              </Field>
              <Field label="Card expiry (optional)" htmlFor="b-brn-exp" error={fe("brn_expires_on")}>
                <Input id="b-brn-exp" type="date" value={form.brn_expires_on} onChange={(e) => set("brn_expires_on", e.target.value)} />
              </Field>
              <p className="text-xs text-muted sm:col-span-2">Shown on your videos and cards, e.g. next to your contact details and on DLD permit cards.</p>
            </div>
          )}
          <div className="grid gap-4 sm:grid-cols-2">
            <Field label="Name" htmlFor="b-name" error={fe("display_name")}>
              <Input id="b-name" value={form.display_name} onChange={(e) => set("display_name", e.target.value)} placeholder={data.preview.name} />
            </Field>
            <Field label="Social handle (optional)" htmlFor="b-handle" error={fe("handle")}>
              <div className="relative">
                <span className="pointer-events-none absolute inset-y-0 left-3 flex items-center text-sm text-muted">@</span>
                <Input id="b-handle" className="pl-7" maxLength={31} autoCapitalize="none" spellCheck={false} value={form.handle} onChange={(e) => set("handle", e.target.value.replace(/^@/, ""))} placeholder="yourname" />
              </div>
            </Field>
            <Field label="Phone" htmlFor="b-phone" error={fe("phone")}>
              <Input id="b-phone" type="tel" value={form.phone} onChange={(e) => set("phone", e.target.value)} placeholder="+971 50 123 4567" />
            </Field>
            <Field label="Email" htmlFor="b-email" error={fe("email")}>
              <Input id="b-email" type="email" value={form.email} onChange={(e) => set("email", e.target.value)} placeholder={data.preview.person?.email ?? data.preview.contact.email ?? ""} />
            </Field>
            <Field label="Website (optional)" htmlFor="b-website" error={fe("website")}>
              <Input id="b-website" inputMode="url" autoCapitalize="none" spellCheck={false} value={form.website} onChange={(e) => set("website", e.target.value)} placeholder="yourname.ae" />
            </Field>
          </div>
          {footer("details", "Save details")}
        </form>
      </Card>

      <Card>
        <h2 className="text-base font-semibold text-foreground">My brand</h2>
        <p className="mb-5 mt-1 text-sm text-muted">
          The look of what products make for you when you use them on your own (not in an organization, which uses its own brand). Empty fields use the product default.
        </p>
        {topError("look")}
        <form onSubmit={(e) => save("look", e)} className="space-y-6">
          <div className="flex justify-center">
            <BrandCard brand={preview} />
          </div>
          <div className="grid gap-4 sm:grid-cols-2">
            <Field label="Main colour" htmlFor="b-primary" error={fe("primary_color")}>
              <ColorField id="b-primary" label="Main colour" fallback={DEFAULT_PRIMARY} value={form.primary_color} onChange={(v) => set("primary_color", v)} />
            </Field>
            <Field label="Accent colour" htmlFor="b-secondary" error={fe("secondary_color")}>
              <ColorField id="b-secondary" label="Accent colour" fallback={DEFAULT_SECONDARY} value={form.secondary_color} onChange={(v) => set("secondary_color", v)} />
            </Field>
            <Field label="Font" htmlFor="b-font" error={fe("font")}>
              <select
                id="b-font"
                value={form.font}
                onChange={(e) => set("font", e.target.value)}
                className="w-full rounded-lg border border-border bg-surface px-3 py-2 text-sm text-foreground focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent"
              >
                <option value="">Product default</option>
                {data.fonts.map((f) => (
                  <option key={f.key} value={f.key}>
                    {f.label}
                  </option>
                ))}
              </select>
            </Field>
            <Field label="Tagline" htmlFor="b-tagline" error={fe("tagline")}>
              <Input id="b-tagline" maxLength={120} value={form.tagline} onChange={(e) => set("tagline", e.target.value)} placeholder="e.g. Marina specialist" />
            </Field>
          </div>
          <div>
            <p className="mb-1.5 text-sm font-medium text-foreground">Logo (optional)</p>
            <div className="flex flex-wrap items-center gap-3">
              {data.brand.logo_url && (
                // eslint-disable-next-line @next/next/no-img-element
                <img src={data.brand.logo_url} alt="Your logo" className="h-12 w-12 rounded-lg border border-border object-contain" />
              )}
              <input ref={fileRef} type="file" accept="image/png,image/jpeg,image/webp" className="hidden" onChange={(e) => e.target.files?.[0] && upload(e.target.files[0])} />
              <Button type="button" variant="secondary" onClick={() => fileRef.current?.click()}>
                {data.brand.logo_url ? "Replace logo" : "Upload logo"}
              </Button>
              {data.brand.logo_url && (
                <Button type="button" variant="ghost" onClick={async () => setData(await api.delete<Payload>("/profile/brand/logo"))}>
                  Remove
                </Button>
              )}
            </div>
            <p className="mt-1.5 text-xs text-muted">PNG, JPG or WebP, up to 2 MB. Without a logo, products use your profile photo.</p>
            {fe("logo") && <p className="mt-1 text-xs text-danger">{fe("logo")}</p>}
          </div>
          {footer("look", "Save brand")}
        </form>
      </Card>
    </>
  );
}
