<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/** Product server-to-server auth: `product` slug + X-Product-Secret (like user-status). */
trait AuthenticatesProduct
{
    protected function product(Request $request, string $slug): Product
    {
        $secret = $request->header('X-Product-Secret');
        abort_if(! $secret, 401, 'Missing X-Product-Secret header.');

        $product = Product::where('slug', $slug)->where('is_active', true)->first();
        abort_if(! $product || ! Hash::check($secret, $product->secret_key), 401, 'Invalid product credentials.');

        return $product;
    }
}
