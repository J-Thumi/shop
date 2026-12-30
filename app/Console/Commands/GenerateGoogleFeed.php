<?php

namespace App\Console\Commands;

use App\Models\Product;
use Illuminate\Console\Command;

class GenerateGoogleFeed extends Command
{
    protected $signature = 'feed:google';

    protected $description = 'Generate the Google Merchant Center product feed (public/google-feed.tsv) for Jostech Shop';

    public function handle(): int
    {
        $this->info('Generating Google Merchant feed...');

        // Always emit absolute https URLs, regardless of the scheme the
        // app happens to be reached over when the command runs.
        $base = rtrim((string) config('app.url', 'https://shop.jostech.co.ke'), '/');
        $base = preg_replace('#^http://#', 'https://', $base);

        $columns = [
            'id', 'title', 'description', 'link', 'image_link', 'availability',
            'price', 'sale_price', 'brand', 'condition', 'product_type',
            'identifier_exists',
        ];

        $lines = [implode("\t", $columns)];
        $count = 0;

        Product::query()->with('category')->orderBy('slug')->each(function (Product $product) use (&$lines, &$count, $base) {
            $features = is_array($product->features) ? $product->features : [];

            $description = $this->clean($product->short_description)
                ?: $this->clean($product->description)
                ?: $this->clean($product->title) . ' in Kenya';

            $image = $product->image_url ?: $product->local_image_path;
            if ($image && ! preg_match('#^https?://#i', $image)) {
                $image = $base . '/' . ltrim($image, '/');
            }
            $image = $image ? preg_replace('#^http://#', 'https://', $image) : '';

            $availability = stripos((string) ($features['Availability'] ?? ''), 'out') !== false
                ? 'out_of_stock'
                : 'in_stock';

            $brand = $this->clean($features['Brand'] ?? '') ?: 'Jostech Shop';

            $salePrice = '';
            if ($product->sale_price !== null
                && (float) $product->sale_price > 0
                && (float) $product->sale_price < (float) $product->regular_price) {
                $salePrice = number_format((float) $product->sale_price, 2, '.', '') . ' KES';
            }

            $row = [
                $product->slug,
                $this->clean($product->title),
                mb_substr($description, 0, 5000),
                $base . '/products/' . $product->slug,
                $image,
                $availability,
                number_format((float) $product->regular_price, 2, '.', '') . ' KES',
                $salePrice,
                $brand,
                'new',
                $this->clean($product->category?->name ?? ''),
                $brand === 'Jostech Shop' ? 'no' : '',
            ];

            $lines[] = implode("\t", array_map(fn ($v) => $this->sanitize((string) $v), $row));
            $count++;
        });

        file_put_contents(public_path('google-feed.tsv'), implode("\r\n", $lines) . "\r\n");

        $this->info("Google Merchant feed generated at " . public_path('google-feed.tsv') . " ({$count} products)");

        return self::SUCCESS;
    }

    private function clean(?string $value): string
    {
        $text = html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    private function sanitize(string $value): string
    {
        return trim(str_replace(["\t", "\r", "\n"], ' ', $value));
    }
}
