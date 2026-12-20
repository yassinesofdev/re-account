// Run: node --test tests/*.test.mjs (Node strips the TS types). Login ?next= validation.
import { test } from "node:test";
import assert from "node:assert/strict";
import { isAllowedProductUrl, isSafeRelativePath } from "../src/lib/safe-redirect.ts";

const allowed = { origins: ["http://app.re.localsite:3741"], tenant_templates: ["http://{tenant}.re.localsite:3741"] };

test("relative paths only on this site", () => {
  assert.equal(isSafeRelativePath("/orgs/acme?tab=1"), true);
  assert.equal(isSafeRelativePath("//evil.com"), false);
  assert.equal(isSafeRelativePath("/\\evil.com"), false);
  assert.equal(isSafeRelativePath("https://evil.com"), false);
  assert.equal(isSafeRelativePath("javascript:alert(1)"), false);
  assert.equal(isSafeRelativePath("/x\n//evil"), false);
});

test("absolute URLs only on product origins", () => {
  assert.equal(isAllowedProductUrl("http://app.re.localsite:3741/intelligence", allowed), true);
  assert.equal(isAllowedProductUrl("http://acme.re.localsite:3741/intelligence", allowed), true);
  assert.equal(isAllowedProductUrl("http://a.b.re.localsite:3741/", allowed), false);
  assert.equal(isAllowedProductUrl("http://evil.com/?http://app.re.localsite:3741", allowed), false);
  assert.equal(isAllowedProductUrl("http://app.re.localsite:9999/", allowed), false);
  assert.equal(isAllowedProductUrl("https://app.re.localsite:3741/", allowed), false, "scheme is part of the origin");
  assert.equal(isAllowedProductUrl("javascript:alert(1)", allowed), false);
  assert.equal(isAllowedProductUrl("http://app.re.localsite:3741@evil.com/", allowed), false);
});
