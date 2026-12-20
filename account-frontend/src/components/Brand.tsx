"use client";

import { useEffect } from "react";
import { Button, Input } from "@/components/ui";

export type BrandFont = { key: string; label: string };

/** The brand kit products read (GET product/brand) — also used for the live previews here. */
export type BrandPreview = {
  context: "org" | "personal";
  name: string;
  tagline: string | null;
  colors: { primary: string | null; secondary: string | null };
  font: BrandFont | null;
  logo: { url: string; path: string | null } | null;
  photo: { url: string; path: string | null } | null;
  contact: { phone: string | null; email: string | null; website: string | null };
  license: { type: string; label: string; number: string; expires_on?: string | null } | null;
  /** Personal brand only: what the person does, and their social handle (without @). */
  profession?: { key: string; label: string } | null;
  handle?: string | null;
  /** The person's own details (My details), the same in every place. */
  person?: {
    name: string;
    photo: { url: string; path: string | null } | null;
    phone: string | null;
    email: string | null;
    website: string | null;
    handle: string | null;
    profession: { key: string; label: string } | null;
    license: { type: string; label: string; number: string; expires_on: string | null } | null;
  } | null;
};

export const HEX = /^#[0-9A-Fa-f]{6}$/;
/** What the preview (and products) use when a colour is not set. */
export const DEFAULT_PRIMARY = "#1F2937";
export const DEFAULT_SECONDARY = "#10B981";

/** Colour picker + hex input + Clear (empty = not set). */
export function ColorField({
  id,
  value,
  onChange,
  disabled,
  label,
  fallback,
}: {
  id: string;
  /** Shown in the swatch and as placeholder while empty (the default the preview uses). */
  fallback: string;
  value: string;
  onChange: (v: string) => void;
  disabled?: boolean;
  label: string;
}) {
  const valid = HEX.test(value);
  return (
    <div className="flex items-center gap-3">
      <input
        type="color"
        aria-label={`Pick ${label.toLowerCase()}`}
        disabled={disabled}
        value={valid ? value : fallback}
        onChange={(e) => onChange(e.target.value.toUpperCase())}
        className="h-10 w-12 shrink-0 cursor-pointer rounded-lg border border-border bg-surface p-1 disabled:cursor-not-allowed"
      />
      <Input id={id} value={value} disabled={disabled} onChange={(e) => onChange(e.target.value)} placeholder={fallback} maxLength={7} className="max-w-[9rem] font-mono" />
      {!disabled && value && (
        <Button type="button" variant="ghost" onClick={() => onChange("")}>
          Clear
        </Button>
      )}
    </div>
  );
}

/** Loads the chosen font from Google Fonts for the preview only (products use their own files). */
function useFontPreview(font: BrandFont | null) {
  useEffect(() => {
    if (!font) return;
    const id = `brand-font-${font.key}`;
    if (document.getElementById(id)) return;
    const family = font.label.replace(/\s*\(.*\)\s*$/, "").trim().replace(/ /g, "+");
    const link = document.createElement("link");
    link.id = id;
    link.rel = "stylesheet";
    link.href = `https://fonts.googleapis.com/css2?family=${family}:wght@400;600;700&display=swap`;
    document.head.appendChild(link);
  }, [font]);
}

/** How the brand looks on a product card (e.g. a Studio video end card). */
export function BrandCard({ brand }: { brand: BrandPreview }) {
  useFontPreview(brand.font);
  const primary = brand.colors.primary && HEX.test(brand.colors.primary) ? brand.colors.primary : DEFAULT_PRIMARY;
  const secondary = brand.colors.secondary && HEX.test(brand.colors.secondary) ? brand.colors.secondary : DEFAULT_SECONDARY;
  const family = brand.font ? `"${brand.font.label.replace(/\s*\(.*\)\s*$/, "")}", system-ui, sans-serif` : "inherit";
  const contact = [brand.contact.phone, brand.contact.email, brand.contact.website?.replace(/^https?:\/\//, ""), brand.handle ? `@${brand.handle}` : null].filter(Boolean);
  const mark = brand.logo?.url ?? brand.photo?.url ?? null;

  return (
    <figure className="w-full max-w-sm">
      <div className="relative aspect-[4/5] overflow-hidden rounded-2xl text-white shadow-lg" style={{ background: primary, fontFamily: family }}>
        <div className="absolute inset-x-0 top-0 h-1.5" style={{ background: secondary }} />
        <div className="flex h-full flex-col justify-between p-6">
          <div className="flex items-center gap-3">
            {mark ? (
              // eslint-disable-next-line @next/next/no-img-element
              <img src={mark} alt="" className={`h-12 w-12 object-cover ${brand.logo ? "rounded-lg bg-white/90 p-1" : "rounded-full"}`} />
            ) : (
              <span className="grid h-12 w-12 place-items-center rounded-lg text-lg font-bold" style={{ background: secondary }}>
                {brand.name.slice(0, 1).toUpperCase()}
              </span>
            )}
            <span className="min-w-0 truncate text-sm font-semibold opacity-90">{brand.name}</span>
          </div>
          <div>
            <p className="text-xs font-semibold uppercase tracking-wide" style={{ color: secondary }}>
              Dubai Marina · last 12 months
            </p>
            <p className="mt-2 text-4xl font-bold leading-tight tabular-nums">AED 1,980</p>
            <p className="text-sm opacity-80">median price per sq ft</p>
          </div>
          <div className="space-y-1.5">
            {brand.tagline && <p className="text-base font-semibold">{brand.tagline}</p>}
            {contact.length > 0 && <p className="truncate text-xs opacity-80">{contact.join("  ·  ")}</p>}
            {brand.license && (
              <span className="inline-block rounded-full px-2.5 py-0.5 text-[11px] font-semibold" style={{ background: secondary }}>
                {brand.license.label} {brand.license.number}
              </span>
            )}
          </div>
        </div>
      </div>
      <figcaption className="mt-2 text-xs text-muted">
        Preview of an end card. Products use these colours, font, logo and contact details; sample figures.
      </figcaption>
    </figure>
  );
}
