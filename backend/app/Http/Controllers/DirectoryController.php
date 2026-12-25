<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Brand;
use App\Models\Merchant;
use App\Models\Deal;
use Illuminate\Http\Request;

class DirectoryController extends Controller
{
    public function categories(Request $request)
    {
        $bogusCategorySlugs = [
            'c.url', 'item.url', 'b.url', 'd.url', 'm.url', '"', "'",
            'general', 'uncategorized', 'all-other-categories'
        ];

        $categories = Category::whereNotIn('slug', $bogusCategorySlugs)
            ->where('slug', 'NOT LIKE', '%.url%')
            ->where('slug', 'NOT LIKE', '%"%')
            ->whereNotIn('name', ['General', 'Uncategorized', 'uncategorized', 'All Other Categories'])
            ->withCount(['deals as active_deals_count' => function ($q) {
                $q->publishable()->where('status', 'active');
            }])
            ->get()
            ->filter(function ($cat) {
                return preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $cat->slug) && (($cat->active_deals_count ?? 0) > 0);
            })
            ->map(function ($cat) {
                $cat->deal_count = $cat->active_deals_count ?? $cat->deal_count ?? 0;
                if (empty($cat->icon) || $cat->icon === '📦') {
                    $icons = [
                        'mobiles' => '📱',
                        'mobile-phones' => '📱',
                        'electronics' => '💻',
                        'home-kitchen' => '🏡',
                        'sports-fitness' => '🏋️',
                        'fashion-accessories' => '👗',
                        'beauty-personal-care' => '💄',
                        'software' => '🛡️',
                        'data-storage-devices' => '💾',
                        'televisions' => '📺',
                        'smart-watches' => '⌚',
                        'personal-computers' => '🖥️',
                        'bill-payment-recharges' => '💳',
                        'gaming' => '🎮',
                        'courses-education' => '🎓'
                    ];
                    $cat->icon = $icons[$cat->slug] ?? '📦';
                }
                return $cat;
            })
            ->sortByDesc('deal_count')
            ->values();

        return view('directory.categories', compact('categories'));
    }

    public function brands(Request $request)
    {
        $disallowedBrandNames = [
            'amazon', 'amazon.in', 'amazon india', 'amazon.com',
            'flipkart', 'flipkart.com', 'myntra', 'ajio', 'meesho',
            'croma', 'reliance digital', 'tata cliq',
            'unknown', 'generic', 'n/a', 'na', 'none',
        ];

        $brands = Brand::where('is_active', true)
            ->withCount(['deals as active_deals_count' => function ($q) {
                $q->publishable()->where('status', 'active');
            }])
            ->get()
            ->filter(function ($b) use ($disallowedBrandNames) {
                $nameLower = strtolower(trim((string) $b->name));
                return ($b->active_deals_count ?? 0) > 0 && !in_array($nameLower, $disallowedBrandNames, true);
            })
            ->map(function ($b) {
                $b->deal_count = $b->active_deals_count ?? $b->deal_count ?? 0;
                return $b;
            })
            ->sortByDesc('deal_count')
            ->values();

        return view('directory.brands', compact('brands'));
    }

    public function merchants(Request $request)
    {
        $rawMerchants = Merchant::active()
            ->withCount(['deals as active_deals_count' => function ($q) {
                $q->publishable()->where('status', 'active');
            }])
            ->get()
            ->filter(function ($m) {
                return ($m->active_deals_count ?? 0) > 0;
            });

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

        return view('directory.merchants', compact('merchants'));
    }
}
