<?php

namespace App\Console\Commands;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Console\Command;
use Spatie\Sitemap\Sitemap;
use Spatie\Sitemap\Tags\Url;

class GenerateSitemap extends Command
{
    protected $signature = 'sitemap:generate';

    protected $description = 'Generate the sitemap.xml file in the public folder for Jostech Shop';

    public function handle(): int
    {
        $this->info('Generating sitemap...');

        // Always emit absolute https URLs, regardless of the scheme the
        // app happens to be reached over when the command runs.
        $base = rtrim((string) config('app.url', 'https://shop.jostech.co.ke'), '/');
        $base = preg_replace('#^http://#', 'https://', $base);

        $sitemap = Sitemap::create();

        $sitemap->add(Url::create($base . '/')->setPriority(1.0)->setChangeFrequency(Url::CHANGE_FREQUENCY_DAILY));

        foreach (['/contact', '/terms', '/privacy', '/returns'] as $path) {
            $sitemap->add(Url::create($base . $path)->setPriority(0.5)->setChangeFrequency(Url::CHANGE_FREQUENCY_MONTHLY));
        }

        Category::query()->orderBy('slug')->each(function (Category $category) use ($sitemap, $base) {
            $sitemap->add(
                Url::create($base . '/?category=' . $category->slug)
                    ->setPriority(0.8)
                    ->setChangeFrequency(Url::CHANGE_FREQUENCY_WEEKLY)
            );
        });

        Product::query()->orderBy('slug')->each(function (Product $product) use ($sitemap, $base) {
            $url = Url::create($base . '/products/' . $product->slug)
                ->setPriority(0.9)
                ->setChangeFrequency(Url::CHANGE_FREQUENCY_WEEKLY);

            if ($product->updated_at) {
                $url->setLastModificationDate($product->updated_at);
            }

            $sitemap->add($url);
        });

        $sitemap->writeToFile(public_path('sitemap.xml'));

        $this->info('Sitemap generated successfully at ' . public_path('sitemap.xml'));

        return self::SUCCESS;
    }
}
