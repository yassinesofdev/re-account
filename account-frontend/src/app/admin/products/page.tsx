"use client";

import Link from "next/link";
import { useCallback, useEffect, useState, type FormEvent } from "react";
import { StripeSummaryBadge } from "@/components/StripeSync";
import { Banner, Button, Card, Field, Input } from "@/components/ui";
import { api, ApiError } from "@/lib/api";
import type { Product } from "@/lib/types";

function slugify(value: string) {
  return value
    .toLowerCase()
    .trim()
    .replace(/[^a-z0-9]+/g, "-")
    .replace(/(^-|-$)/g, "");
}

type FormState = {
  name: string;
  slug: string;
  description: string;
  redirect_url: string;
  /** Org sub-domain callback template, e.g. https://{tenant}.example.com/auth/callback ("" = none). */
  tenant_redirect_url: string;
  super_admin_only: boolean;
};

const emptyForm: FormState = { name: "", slug: "", description: "", redirect_url: "", tenant_redirect_url: "", super_admin_only: false };

function ProductForm({
  initial,
  submitLabel,
  onCancel,
  onSubmit,
}: {
  initial: FormState;
  submitLabel: string;
  onCancel: () => void;
  onSubmit: (form: FormState) => Promise<void>;
}) {
  const [form, setForm] = useState(initial);
  const [slugEdited, setSlugEdited] = useState(Boolean(initial.slug));
  const [error, setError] = useState<ApiError | null>(null);
  const [submitting, setSubmitting] = useState(false);

  async function handleSubmit(e: FormEvent) {
    e.preventDefault();
    setError(null);
    setSubmitting(true);

    try {
      await onSubmit(form);
    } catch (err) {
      if (err instanceof ApiError) setError(err);
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <Card>
      <form className="space-y-4" onSubmit={handleSubmit}>
        {error && !Object.keys(error.errors).length && <Banner>{error.message}</Banner>}

        <Field label="Product name" htmlFor="p-name" error={error?.fieldError("name")}>
          <Input
            id="p-name"
            required
            value={form.name}
            onChange={(e) => {
              const name = e.target.value;
              setForm((f) => ({ ...f, name, slug: slugEdited ? f.slug : slugify(name) }));
            }}
          />
        </Field>

        <Field label="Slug" htmlFor="p-slug" error={error?.fieldError("slug")}>
          <Input
            id="p-slug"
            required
            value={form.slug}
            onChange={(e) => {
              setSlugEdited(true);
              setForm((f) => ({ ...f, slug: slugify(e.target.value) }));
            }}
          />
        </Field>

        <Field label="Redirect URL" htmlFor="p-redirect" error={error?.fieldError("redirect_url")}>
          <Input
            id="p-redirect"
            type="url"
            required
            placeholder="https://app.example.com/auth/callback"
            value={form.redirect_url}
            onChange={(e) => setForm((f) => ({ ...f, redirect_url: e.target.value }))}
          />
        </Field>

        <Field
          label="Org address redirect URL (optional)"
          htmlFor="p-tenant-redirect"
          error={error?.fieldError("tenant_redirect_url")}
        >
          <Input
            id="p-tenant-redirect"
            placeholder="https://{tenant}.example.com/auth/callback"
            value={form.tenant_redirect_url}
            onChange={(e) => setForm((f) => ({ ...f, tenant_redirect_url: e.target.value }))}
          />
        </Field>

        <Field label="Description (optional)" htmlFor="p-description">
          <Input
            id="p-description"
            value={form.description}
            onChange={(e) => setForm((f) => ({ ...f, description: e.target.value }))}
          />
        </Field>

        <label className="flex items-center gap-2 text-sm text-foreground">
          <input
            type="checkbox"
            checked={form.super_admin_only}
            onChange={(e) => setForm((f) => ({ ...f, super_admin_only: e.target.checked }))}
            className="h-4 w-4 rounded border-border accent-foreground"
          />
          Super admins only <span className="text-xs text-muted">(no plans or seats; others are refused at sign-in)</span>
        </label>

        <div className="flex gap-2">
          <Button type="submit" loading={submitting}>
            {submitLabel}
          </Button>
          <Button type="button" variant="ghost" onClick={onCancel}>
            Cancel
          </Button>
        </div>
      </form>
    </Card>
  );
}

export default function AdminProductsPage() {
  const [products, setProducts] = useState<Product[]>([]);
  const [creating, setCreating] = useState(false);
  const [editing, setEditing] = useState<Product | null>(null);
  const [newSecret, setNewSecret] = useState<{ slug: string; secret: string } | null>(null);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(async () => {
    const { products } = await api.get<{ products: Product[] }>("/admin/products");
    setProducts(products);
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  async function createProduct(form: FormState) {
    const { product, secret_key } = await api.post<{ product: Product; secret_key: string }>("/admin/products", {
      name: form.name,
      slug: form.slug,
      redirect_url: form.redirect_url,
      tenant_redirect_url: form.tenant_redirect_url || null,
      description: form.description || undefined,
      super_admin_only: form.super_admin_only,
    });
    setCreating(false);
    setNewSecret({ slug: product.slug, secret: secret_key });
    await load();
  }

  async function updateProduct(product: Product, form: FormState) {
    await api.put(`/admin/products/${product.id}`, {
      name: form.name,
      slug: form.slug,
      redirect_url: form.redirect_url,
      tenant_redirect_url: form.tenant_redirect_url || null,
      description: form.description || null,
      super_admin_only: form.super_admin_only,
    });
    setEditing(null);
    await load();
  }

  async function toggleActive(product: Product) {
    try {
      await api.put(`/admin/products/${product.id}`, { is_active: !product.is_active });
      await load();
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Could not update product.");
    }
  }

  async function deleteProduct(product: Product) {
    if (!confirm(`Delete "${product.name}"? Any product currently using this integration will stop working.`)) return;
    try {
      await api.delete(`/admin/products/${product.id}`);
      await load();
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Could not delete product.");
    }
  }

  return (
    <div>
      <div className="mb-6 flex items-center justify-between">
        <h1 className="text-xl font-semibold text-foreground">Products</h1>
        {!creating && !editing && <Button onClick={() => setCreating(true)}>New product</Button>}
      </div>

      {error && (
        <div className="mb-4">
          <Banner>{error}</Banner>
        </div>
      )}

      {newSecret && (
        <div className="mb-4">
          <Banner variant="success">
            <p className="mb-1 font-medium">
              Secret key for &ldquo;{newSecret.slug}&rdquo; — copy it now, it won&apos;t be shown again:
            </p>
            <code className="block break-all rounded bg-black/20 px-2 py-1 text-xs">{newSecret.secret}</code>
            <button className="mt-2 text-xs underline" onClick={() => setNewSecret(null)}>
              Dismiss
            </button>
          </Banner>
        </div>
      )}

      {creating && (
        <div className="mb-6">
          <ProductForm initial={emptyForm} submitLabel="Create product" onCancel={() => setCreating(false)} onSubmit={createProduct} />
        </div>
      )}

      {editing && (
        <div className="mb-6">
          <ProductForm
            initial={{
              name: editing.name,
              slug: editing.slug,
              description: editing.description ?? "",
              redirect_url: editing.redirect_url,
              tenant_redirect_url: editing.tenant_redirect_url ?? "",
              super_admin_only: editing.super_admin_only,
            }}
            submitLabel="Save changes"
            onCancel={() => setEditing(null)}
            onSubmit={(form) => updateProduct(editing, form)}
          />
        </div>
      )}

      <Card className="p-0 overflow-hidden">
        <table className="w-full text-sm">
          <thead className="border-b border-border text-left text-muted">
            <tr>
              <th className="px-4 py-2 font-medium">Name</th>
              <th className="px-4 py-2 font-medium">Slug</th>
              <th className="px-4 py-2 font-medium">Redirect URL</th>
              <th className="px-4 py-2 font-medium">Access</th>
              <th className="px-4 py-2 font-medium">Stripe</th>
              <th className="px-4 py-2 font-medium">Status</th>
              <th className="px-4 py-2" />
            </tr>
          </thead>
          <tbody>
            {products.map((product) => (
              <tr key={product.id} className="border-b border-border last:border-0">
                <td className="px-4 py-3 text-foreground">{product.name}</td>
                <td className="px-4 py-3 text-muted">{product.slug}</td>
                <td className="max-w-xs truncate px-4 py-3 text-muted">{product.redirect_url}</td>
                <td className="px-4 py-3 text-muted">
                  {product.super_admin_only ? (
                    <span className="rounded-full border border-border px-2 py-0.5 text-xs">Super admins only</span>
                  ) : (
                    "—"
                  )}
                </td>
                <td className="px-4 py-3">
                  <Link href={`/admin/products/${product.id}/plans`}>
                    <StripeSummaryBadge summary={product.stripe_sync_summary} />
                  </Link>
                </td>
                <td className="px-4 py-3">
                  <button
                    onClick={() => toggleActive(product)}
                    className={`rounded-full px-2 py-0.5 text-xs ${
                      product.is_active
                        ? "bg-emerald-500/10 text-emerald-400"
                        : "bg-muted/20 text-muted"
                    }`}
                  >
                    {product.is_active ? "Active" : "Inactive"}
                  </button>
                </td>
                <td className="px-4 py-3 text-right">
                  <div className="flex justify-end gap-3">
                    <Link href={`/admin/products/${product.id}/plans`} className="text-xs text-muted hover:text-foreground">
                      Plans
                    </Link>
                    <button onClick={() => setEditing(product)} className="text-xs text-muted hover:text-foreground">
                      Edit
                    </button>
                    <button onClick={() => deleteProduct(product)} className="text-xs text-danger hover:underline">
                      Delete
                    </button>
                  </div>
                </td>
              </tr>
            ))}
            {products.length === 0 && (
              <tr>
                <td colSpan={7} className="px-4 py-6 text-center text-muted">
                  No products registered yet.
                </td>
              </tr>
            )}
          </tbody>
        </table>
      </Card>
    </div>
  );
}
