<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use App\Models\Category;
use App\Models\Brand;
use App\Models\Merchant;

class NavigationService
{
    protected NavigationVersionManager $versionManager;

    public function __construct(NavigationVersionManager $versionManager)
    {
        $this->versionManager = $versionManager;
    }

    public function getNavigationTree()
    {
        $cacheKey = $this->versionManager->getCacheKey();

        $cached = Cache::get($cacheKey);
        // The cache is valid if it's a structured array, even if some collections are empty.
        if (is_array($cached) && isset($cached['categories'], $cached['brands'], $cached['merchants'])) {
            return $cached;
        }

        try {
            $hasCategoriesTable = \Illuminate\Support\Facades\Schema::hasTable('categories');
            $hasBrandsTable = \Illuminate\Support\Facades\Schema::hasTable('brands');
            $hasMerchantsTable = \Illuminate\Support\Facades\Schema::hasTable('merchants');
        } catch (\Throwable $e) {
            return [
                'categories' => collect(),
                'brands' => collect(),
                'merchants' => collect(),
            ];
        }

        if (!$hasCategoriesTable && !$hasBrandsTable && !$hasMerchantsTable) {
            return [
                'categories' => collect(),
                'brands' => collect(),
                'merchants' => collect(),
            ];
        }

        $hasCatCount = $hasCategoriesTable && \Illuminate\Support\Facades\Schema::hasColumn('categories', 'deal_count');
        $hasBrandCount = $hasBrandsTable && \Illuminate\Support\Facades\Schema::hasColumn('brands', 'deal_count');
        $hasMercCount = $hasMerchantsTable && \Illuminate\Support\Facades\Schema::hasColumn('merchants', 'deal_count');

        $disallowedBrandNames = [
            'amazon', 'amazon.in', 'amazon india', 'amazon.com',
            'flipkart', 'flipkart.com', 'myntra', 'ajio', 'meesho',
            'croma', 'reliance digital', 'tata cliq',
            'unknown', 'generic', 'n/a', 'na', 'none',
        ];

        $categoryIcons = [
            'mobiles' => '📱',
            'mobile-phones' => '📱',
            'smartphones' => '📱',
            'electronics' => '💻',
            'home-kitchen' => '🏡',
            'sports-fitness' => '🏋️',
            'fashion-accessories' => '👗',
            'beauty-personal-care' => '💄',
            'software' => '🛡️',
            'televisions' => '📺',
            'smart-watches' => '⌚',
            'personal-computers' => '🖥️',
            'gaming' => '🎮',
            'courses-education' => '🎓',
        ];

        $categories = collect();
        if ($hasCategoriesTable) {
            $categories = Category::whereNotIn('slug', ['general', 'uncategorized', 'all-other-categories'])
                ->whereNotIn('name', ['General', 'Uncategorized', 'uncategorized', 'All Other Categories'])
                ->where('slug', 'NOT LIKE', '%.url%')
                ->withCount(['deals as active_deals_count' => fn($q) => $q->publishable()->where('status', 'active')])
                ->get()
                ->filter(fn($c) => ($c->active_deals_count ?? 0) > 0)
                ->map(function ($c) use ($categoryIcons) {
                    $c->deal_count = (int) $c->active_deals_count;
                    if (isset($categoryIcons[$c->slug])) {
                        $c->icon = $categoryIcons[$c->slug];
                    }
                    return $c;
                })
                ->sortByDesc('deal_count')
                ->values();
        }

        $brands = collect();
        if ($hasBrandsTable) {
            $brands = Brand::where('is_active', true)
                ->withCount(['deals as active_deals_count' => fn($q) => $q->publishable()->where('status', 'active')])
                ->get()
                ->filter(function ($b) use ($disallowedBrandNames) {
                    $nameLower = strtolower(trim((string) $b->name));
                    return ($b->active_deals_count ?? 0) > 0 && !in_array($nameLower, $disallowedBrandNames, true);
                })
                ->map(function ($b) {
                    $b->deal_count = (int) $b->active_deals_count;
                    return $b;
                })
                ->sortByDesc('deal_count')
                ->take(20)
                ->values();
        }

        $merchants = collect();
        if ($hasMerchantsTable) {
            $rawMerchants = Merchant::active()
                ->withCount(['deals as active_deals_count' => fn($q) => $q->publishable()->where('status', 'active')])
                ->get()
                ->filter(fn($m) => ($m->active_deals_count ?? 0) > 0);

            $merchants = $rawMerchants
                ->groupBy(function ($m) {
                    $k = strtolower(trim((string) $m->name));
                    return str_contains($k, 'amazon') ? 'amazon' : $k;
                })
                ->map(function ($group) {
                    $preferred = $group->first(fn($m) => str_contains(strtolower((string) $m->name), 'india')) ?? $group->first();
                    $preferred->deal_count = (int) $group->sum('active_deals_count');
                    return $preferred;
                })
                ->sortByDesc('deal_count')
                ->values();
        }

        $tree = [
            'categories' => $categories,
            'brands' => $brands,
            'merchants' => $merchants,
        ];

        if ($categories->isNotEmpty() || $brands->isNotEmpty() || $merchants->isNotEmpty()) {
            Cache::forever($cacheKey, $tree);
        }

        return $tree;
    }
}
