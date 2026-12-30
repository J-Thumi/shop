<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ProductController extends Controller
{
    /**
     * Display catalog with search, category filtering, and sorting.
     */
    public function index(Request $request)
    {
        $query = Product::query()->with('category');

        // Search by title or short_description
        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                  ->orWhere('short_description', 'like', "%{$search}%");
            });
        }

        // Filter by category: accept ID, slug, or display name
        // (Google/sitemap links use slugs, shoppers may arrive with
        // names like "Networking Products & Accessories").
        $selectedCategory = null;
        if ($request->filled('category')) {
            $selectedCategory = $this->resolveCategory((string) $request->input('category'));

            if ($selectedCategory) {
                $query->where('category_id', $selectedCategory->id);
            } else {
                // Unknown category: show the empty state, not everything.
                $query->whereRaw('1 = 0');
            }
        }

        $products = $query->latest()->paginate(12)->withQueryString();
        $categories = Category::withCount('products')->get();

        return view('products.index', compact('products', 'categories', 'selectedCategory'));
    }

    /**
     * Display a single product detail page using route model binding with slug.
     */
    public function show(Product $product)
    {
        $product->load('category');
        return $this->showWithRelatedProducts($product);
    }

    /**
     * Show related products sharing the same category.
     */
    protected function showWithRelatedProducts(Product $product)
    {
        $relatedProducts = Product::where('id', '!=', $product->id)
            ->when($product->category_id, function ($q) use ($product) {
                $q->where('category_id', $product->category_id);
            })
            ->with('category')
            ->latest()
            ->take(4)
            ->get();

        return view('products.show', compact('product', 'relatedProducts'));
    }

    /**
     * Resolve a category filter value given as an ID, a slug
     * ("networking-products-accessories"), or a display name
     * ("Networking Products & Accessories"), ignoring case,
     * spacing, punctuation and the word "and".
     */
    protected function resolveCategory(string $param): ?Category
    {
        if (is_numeric($param)) {
            return Category::find((int) $param);
        }

        $normalize = fn (string $value): string => Str::slug(
            preg_replace('/\band\b/i', ' ', str_replace('&', ' ', $value))
        );

        $needle = $normalize($param);
        if ($needle === '') {
            return null;
        }

        $categories = Category::all();

        // Exact slug or normalized name match.
        $match = $categories->first(
            fn (Category $c) => $normalize($c->slug) === $needle
                || $normalize($c->name) === $needle
        );
        if ($match) {
            return $match;
        }

        // Partial slug/name ("networking-products") when it
        // points at exactly one category.
        $partial = $categories->filter(
            fn (Category $c) => str_starts_with($normalize($c->slug), $needle . '-')
                || str_starts_with($normalize($c->name), $needle . '-')
        );

        return $partial->count() === 1 ? $partial->first() : null;
    }
}
