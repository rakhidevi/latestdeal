<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Deal;
use App\Models\PriceHistory;
use App\Models\Tag;
use App\Events\DealIngested;
use App\Jobs\PublishDealToTelegramJob;
use App\Jobs\PingGoogleIndexingApiJob;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use App\Models\Setting;

class DealIngestionController
{
    /**
     * Handles the payload from the Python Local Worker.
     */
    public function store(Request $request)
    {
        // 1. Validate the Request
        // Note: In production, you would also use middleware to check the Bearer token.
        $validated = $request->validate([
            'asin' => 'required|string',
            'trace_id' => 'required|string',
            'pipeline_run_id' => 'required|string',
            'title' => 'required|string',
            'original_price' => 'required|numeric',
            'discounted_price' => 'required|numeric',
            'calculated_discount' => 'nullable|numeric',
            'url' => 'required|url',
            'category_id' => 'nullable|integer',
            'category_name' => 'nullable|string',
            'merchant_id' => 'nullable|integer', // Made nullable so we can auto-resolve
            'ai_caption' => 'nullable|string',
            'image_base64' => 'nullable|string',
            'image_url' => 'nullable|url',
            'promo_code' => 'nullable|string',
            'coupon_code' => 'nullable|string',
            'bank_offer' => 'nullable|string',
            'structured_offers' => 'nullable|array',
            'idempotency_key' => 'nullable|string',
            'offer_fingerprint' => 'nullable|string',
            'brand' => 'nullable|string',
            'tags' => 'nullable|array',
            'tags.*' => 'string',
            'features' => 'nullable|array',
            'features.*' => 'string',
            'verdict' => 'nullable|string',
            'trust_metrics' => 'nullable|string',
            'confidence_score' => 'nullable|integer',
            'confidence_reasons' => 'nullable|string',
            'ai_score' => 'nullable|integer|min:-100|max:100',
            'short_url' => 'nullable|url',
            'observation_id' => 'required|string',
            'editorial_status' => 'nullable|string', // Will be ignored and determined by deterministic gate
            'price_intelligence' => 'nullable', // Accept factual price intelligence data
            'deal_qualification' => 'nullable|string',
            'verdict_code' => 'nullable|string',
            'secondary_category_ids' => 'nullable|array',
            'secondary_category_ids.*' => 'integer'
        ]);

        // 0. Idempotency Gate (Phase 4): Return existing deal if idempotency_key was processed recently
        if (!empty($validated['idempotency_key'])) {
            $existingDeal = \App\Models\Deal::where('idempotency_key', $validated['idempotency_key'])->first();
            if ($existingDeal) {
                return response()->json([
                    'success' => true,
                    'deal_id' => $existingDeal->id,
                    'idempotent' => true,
                    'message' => 'Deal already ingested with this idempotency key.'
                ], 200);
            }
        }

        // 1.1 Deterministic Multi-Tier Category Resolution (Phase 2)
        $resolvedCategoryId = null;
        $resolvedCategoryName = null;

        // Precedence 1: Exact / Case-insensitive match on Category Name from ingestion payload
        $rawCatName = !empty($validated['category_name']) ? trim($validated['category_name']) : null;
        if (!empty($rawCatName) && strtolower($rawCatName) !== 'uncategorized') {
            $matchedCategory = \App\Models\Category::whereRaw('LOWER(name) = ?', [strtolower($rawCatName)])->first();
            if ($matchedCategory) {
                $resolvedCategoryId = $matchedCategory->id;
                $resolvedCategoryName = $matchedCategory->name;
            }
        }

        // Precedence 2: Check explicitly supplied category_id if valid in DB (and not legacy fallback ID 1)
        if (!$resolvedCategoryId && !empty($validated['category_id']) && (int)$validated['category_id'] > 1) {
            $existingCat = \App\Models\Category::find($validated['category_id']);
            if ($existingCat) {
                $resolvedCategoryId = $existingCat->id;
                $resolvedCategoryName = $existingCat->name;
            }
        }

        // Precedence 3: Confidence-Scored Domain Classifier on Title & Features (when category_id is missing or ID 1)
        if (!$resolvedCategoryId && !empty($validated['title'])) {
            $textToAnalyze = strtolower($validated['title'] . ' ' . implode(' ', $validated['features'] ?? []));
            $classificationRules = [
                'Mobiles' => '/\b(phone|mobile|iphone|smartphone|poco|samsung galaxy|oneplus|realme|redmi|iqoo|motorola edge)\b/i',
                'Electronics' => '/\b(laptop|tv|television|earbuds|earphone|headphone|smartwatch|soundbar|speaker|charger|tablet|ipad|monitor|keyboard|mouse|power bank)\b/i',
                'Fashion' => '/\b(shoe|sneaker|shirt|t-shirt|jeans|trousers|kurta|saree|dress|jacket|hoodie|sandals|running shoes|wallet|handbag|backpack)\b/i',
                'Home & Kitchen' => '/\b(faucet|tap|bedsheet|mattress|curtain|pillow|cookware|bottle|furniture|wardrobe|mop|cleaner|towel|blanket|cushion|bulb|led bulb|water purifier|vacuum)\b/i',
                'Beauty & Personal Care' => '/\b(face wash|cream|serum|shampoo|lotion|skincare|moisturizer|perfume|deodorant|sunscreen|conditioner)\b/i',
                'Food & Grocery' => '/\b(cookie|biscuit|chocolate|chips|snack|grocery|tea|coffee|almonds|cashews|oats|noodles|spices)\b/i',
                'Education' => '/\b(course|udemy|certification|tutorial|book|novel)\b/i',
            ];

            foreach ($classificationRules as $categoryName => $pattern) {
                if (preg_match($pattern, $textToAnalyze)) {
                    $cat = \App\Models\Category::firstOrCreate(
                        ['slug' => \Illuminate\Support\Str::slug($categoryName)],
                        ['name' => $categoryName]
                    );
                    $resolvedCategoryId = $cat->id;
                    $resolvedCategoryName = $cat->name;
                    break;
                }
            }
        }

        // Precedence 4: Fallback to 'Uncategorized' (NEVER default to arbitrary ID 1)
        if (!$resolvedCategoryId) {
            $uncategorized = \App\Models\Category::firstOrCreate(
                ['slug' => 'uncategorized'],
                ['name' => 'Uncategorized']
            );
            $resolvedCategoryId = $uncategorized->id;
            $resolvedCategoryName = $uncategorized->name;
        }

        $validated['category_id'] = $resolvedCategoryId;
        $validated['category_name'] = $resolvedCategoryName;

        // 1.2 Resolve Merchant from URL Domain
        $host = parse_url($validated['url'], PHP_URL_HOST);
        $resolvedMerchantId = null;
        
        if ($host) {
            $host = preg_replace('/^www\./', '', $host);
            if (in_array($host, ['amzn.to', 'amazon.in', 'amazon.com', 'link.amazon'])) {
                $merchant = \App\Models\Merchant::where('name', 'LIKE', '%Amazon%')->first();
            } else {
                $merchant = \App\Models\Merchant::where('domain', 'LIKE', '%' . $host . '%')->first();
            }
            if ($merchant) {
                $resolvedMerchantId = $merchant->id;
            }
        }

        if (!$resolvedMerchantId) {
            return response()->json([
                'error' => 'Deal rejected: Unsupported merchant domain (' . ($host ?? 'unknown') . ').'
            ], 422);
        }
        $validated['merchant_id'] = $resolvedMerchantId;

        // 1.5 Block Illegal / Pirated Content (Safety Net)
        $blockedKeywords = ['mod apk', 'cracked apk', 'premium unlocked', 'unlocked all', 'crack', 'keygen', 'pirated', 'warez'];
        $titleLower = strtolower($validated['title']);
        foreach ($blockedKeywords as $keyword) {
            if (str_contains($titleLower, $keyword)) {
                return response()->json(['error' => 'Deal rejected: illegal content'], 422);
            }
        }
        
        // 1.5.1 Block Zero Price Deals (Out of Stock items parsed incorrectly)
        if (empty($validated['discounted_price']) || $validated['discounted_price'] <= 0) {
            return response()->json(['error' => 'Deal rejected: Discounted price cannot be 0 (likely out of stock)'], 422);
        }

        // 1.5.2 Block 0% Discount Deals
        if ($validated['discounted_price'] >= $validated['original_price']) {
            return response()->json(['error' => 'Deal rejected: Discounted price must be less than original price (No discount).'], 422);
        }

        \Illuminate\Support\Facades\Log::info('Validated category_id before Deal::create: ' . json_encode($validated['category_id']));

        // 1.6 Process Image
        $imagePath = 'deals/default.png';
        if (!empty($validated['image_base64'])) {
            $base64Str = $validated['image_base64'];
            $type = 'png';
            if (preg_match('/^data:image\/(\w+);base64,/', $base64Str, $matches)) {
                $base64Str = substr($base64Str, strpos($base64Str, ',') + 1);
                $type = strtolower($matches[1]);
            }
            $imageName = Str::random(20) . '.' . $type;
            \Illuminate\Support\Facades\Storage::disk('public')->put('deals/' . $imageName, base64_decode($base64Str));
            $imagePath = 'deals/' . $imageName;
        }

        // Add image_url to payload for the Listener if we don't have a base64
        $validated['image_path'] = $imagePath;
        if (!empty($validated['image_url'])) {
            $validated['image_url'] = $validated['image_url'];
        }

        // Resolve Price Intelligence Payload
        $priceIntel = $validated['price_intelligence'] ?? null;
        if (is_string($priceIntel)) {
            $priceIntel = json_decode($priceIntel, true);
        }

        $dealQual = $validated['deal_qualification'] ?? ($priceIntel['deal_qualification'] ?? null);
        $dealScore = $validated['ai_score'] ?? ($priceIntel['deal_score'] ?? 0);
        $verdictCode = $validated['verdict_code'] ?? ($priceIntel['verdict_code'] ?? null);

        // Availability & Stock gate: Out of stock offers cannot be published
        $isOutOfStock = !empty($validated['out_of_stock']) || (isset($validated['in_stock']) && $validated['in_stock'] === false);

        // Price sanity check: positive prices and valid discount
        $hasValidPrice = !empty($validated['discounted_price']) && $validated['discounted_price'] > 0;
        $hasValidMrp = empty($validated['original_price']) || $validated['original_price'] >= $validated['discounted_price'];

        // Strict Deterministic Publishing Gate:
        // 1. Only HOT_DEAL or GOOD_DEAL qualify for instant frontpage publication.
        // 2. Score MUST be >= 50 (NO bypass for poor score even if marked LOWEST_30D/90D).
        // 3. Verdict Code MUST NOT be WAIT or DO_NOT_BUY.
        // 4. Must be in stock and have valid positive pricing.
        $isPublishableDeal = in_array($dealQual, ['HOT_DEAL', 'GOOD_DEAL']) 
            && $dealScore >= 50 
            && $verdictCode !== 'WAIT' 
            && $verdictCode !== 'DO_NOT_BUY'
            && !$isOutOfStock
            && $hasValidPrice
            && $hasValidMrp;

        $dealStatus = $isOutOfStock ? 'out_of_stock' : ($isPublishableDeal ? 'active' : 'pending');
        $dealEditorialStatus = $isPublishableDeal ? Deal::STATUS_PUBLISHED : Deal::STATUS_DRAFT;

        // Strict Brand Resolution (Never allow marketplace names as brand)
        $brandId = null;
        $cleanBrand = null;
        if (!empty($validated['brand'])) {
            $candidateBrand = trim($validated['brand']);
            $lowerCandidate = strtolower($candidateBrand);
            $disallowedBrands = [
                'amazon', 'amazon.in', 'amazon in', 'amazon india', 'amazon.com',
                'flipkart', 'flipkart.com',
                'myntra', 'ajio', 'meesho', 'croma', 'reliance digital', 'tata cliq',
                'unknown', 'generic', 'n/a', 'na', 'none'
            ];
            if (!in_array($lowerCandidate, $disallowedBrands)) {
                $cleanBrand = Str::limit($candidateBrand, 250, '');
                $slug = Str::slug($cleanBrand);
                if (!empty($slug)) {
                    $brand = \App\Models\Brand::firstOrCreate(
                        ['slug' => $slug],
                        ['name' => $cleanBrand, 'is_active' => true]
                    );
                    $brandId = $brand->id;
                }
            }
        }

        // 2. Check for Duplicates based on URL or ASIN or Exact Title (Strict Idempotency & Variation handling)
        $existingUrlDeal = Deal::where('url', $validated['url'])->first();
        if (!$existingUrlDeal && !empty($validated['asin']) && $validated['asin'] !== 'unknown') {
            $existingUrlDeal = Deal::where('asin', $validated['asin'])->first();
        }
        if (!$existingUrlDeal && !empty($validated['title'])) {
            // Prevent multiple variations of the same product (different ASIN/URL but exact same title)
            $existingUrlDeal = Deal::where('title', $validated['title'])
                                   ->where('merchant_id', $validated['merchant_id'])
                                   ->first();
        }
        
        if ($existingUrlDeal) {
            $status = 'existing';
            $message = 'Deal already exists. No changes made.';
            
            // Re-publish the deal if it was previously not publishable or missing editorial content
            $needsEditorialUpdate = $existingUrlDeal->editorial_status !== 'PUBLISHED' 
                || is_null($existingUrlDeal->editorial_summary) 
                || is_null($existingUrlDeal->pros);
                
            // Check if coupon or bank offer details changed on re-ingestion
            $incomingCouponCode = $validated['coupon_code'] ?? $validated['promo_code'] ?? null;
            $incomingBankOffer = $validated['bank_offer'] ?? null;
            $incomingStructuredOffers = $validated['structured_offers'] ?? null;
            $hasOfferChange = (
                ($incomingCouponCode !== null && $incomingCouponCode !== $existingUrlDeal->coupon_code) ||
                ($incomingBankOffer !== null && $incomingBankOffer !== $existingUrlDeal->bank_offer) ||
                ($incomingStructuredOffers !== null && $incomingStructuredOffers != $existingUrlDeal->structured_offers)
            );

            // If price changed, offer changed, or needs editorial update
            if ($existingUrlDeal->discounted_price != $validated['discounted_price'] || $hasOfferChange || $needsEditorialUpdate) {
                if ($existingUrlDeal->discounted_price != $validated['discounted_price']) {
                    \App\Models\PriceHistory::create([
                        'deal_id' => $existingUrlDeal->id,
                        'price' => $existingUrlDeal->discounted_price,
                        'recorded_at' => now(),
                    ]);
                }
                
                $updateData = [
                    'original_price' => $validated['original_price'],
                    'discounted_price' => $validated['discounted_price'],
                    'status' => $dealStatus,
                    'editorial_status' => $dealEditorialStatus,
                    'price_intelligence' => $priceIntel,
                    'ai_score' => $dealScore,
                    'coupon_code' => $incomingCouponCode ?? $existingUrlDeal->coupon_code,
                    'promo_code' => $incomingCouponCode ?? $existingUrlDeal->promo_code,
                    'bank_offer' => $incomingBankOffer ?? $existingUrlDeal->bank_offer,
                    'structured_offers' => $incomingStructuredOffers ?? $existingUrlDeal->structured_offers,
                    'offer_fingerprint' => $validated['offer_fingerprint'] ?? $existingUrlDeal->offer_fingerprint,
                ];

                if (!empty($validated['idempotency_key'])) {
                    $updateData['idempotency_key'] = $validated['idempotency_key'];
                }

                if ($cleanBrand) {
                    $updateData['brand'] = $cleanBrand;
                    $updateData['brand_id'] = $brandId;
                }
                
                if ($needsEditorialUpdate) {
                    $updateData['editorial_summary'] = preg_replace('/(?m)^.*?(?:Buy Now|Grab it here):\s*https?:\/\/[^\s]+.*$/iu', '', $validated['ai_caption'] ?? 'Great deal found by LatestDeal AI.');
                    $updateData['editorial_verdict'] = $validated['verdict'] ?? 'Recommended buy based on price drop.';
                    $updateData['pros'] = isset($validated['features']) ? (is_string($validated['features']) ? json_decode($validated['features'], true) : $validated['features']) : ['Great value', 'Verified by AI'];
                    $updateData['cons'] = ['Price subject to change based on merchant availability'];
                }
                
                $existingUrlDeal->update($updateData);

                // Pre-warm multi-store price intelligence cache
                if (!empty($priceIntel['comparison_results'])) {
                    \Illuminate\Support\Facades\Cache::put("compare_prices_{$existingUrlDeal->id}", [
                        'results' => $priceIntel['comparison_results'],
                        'ai_score' => $dealScore
                    ], now()->addMinutes(60));
                }
                
                $status = 'updated';
                $message = 'Deal already exists. Updated with price intelligence.';
            }
            
            return response()->json([
                'status' => $status,
                'message' => $message,
                'deal_id' => $existingUrlDeal->id,
                'correlation_id' => null
            ], 200);
        }

        // 3. Persist Raw Payload (with concurrent idempotency race-condition protection)
        try {
            $deal = Deal::create([
                'asin' => $validated['asin'] ?? null,
                'url' => $validated['url'],
                'image_path' => $imagePath,
                'category_id' => $validated['category_id'],
                'merchant_id' => $validated['merchant_id'],
                'brand_id' => $brandId,
                'title' => Str::limit($validated['title'], 250, ''),
                'original_price' => $validated['original_price'],
                'discounted_price' => $validated['discounted_price'],
                'calculated_discount_percent' => $validated['calculated_discount'] ?? null,
                'price_intelligence' => $priceIntel,
                'coupon_code' => $validated['coupon_code'] ?? $validated['promo_code'] ?? null,
                'promo_code' => $validated['coupon_code'] ?? $validated['promo_code'] ?? null,
                'bank_offer' => $validated['bank_offer'] ?? null,
                'structured_offers' => $validated['structured_offers'] ?? null,
                'idempotency_key' => $validated['idempotency_key'] ?? null,
                'offer_fingerprint' => $validated['offer_fingerprint'] ?? null,
                'brand' => $cleanBrand,
                'features' => isset($validated['features']) ? (is_string($validated['features']) ? json_decode($validated['features'], true) : $validated['features']) : null,
                'verdict' => $validated['verdict'] ?? null,
                'trust_metrics' => isset($validated['trust_metrics']) ? (is_string($validated['trust_metrics']) ? json_decode($validated['trust_metrics'], true) : $validated['trust_metrics']) : null,
                'confidence_score' => $validated['confidence_score'] ?? null,
                'confidence_reasons' => isset($validated['confidence_reasons']) ? (is_string($validated['confidence_reasons']) ? json_decode($validated['confidence_reasons'], true) : $validated['confidence_reasons']) : null,
                'ai_caption' => $validated['ai_caption'] ?? null,
                'ai_score' => $dealScore,
                'status' => $dealStatus,
                'editorial_status' => $dealEditorialStatus,
                'editorial_summary' => preg_replace('/(?m)^.*?(?:Buy Now|Grab it here):\s*https?:\/\/[^\s]+.*$/iu', '', $validated['ai_caption'] ?? 'Great deal found by LatestDeal AI.'),
                'editorial_verdict' => $validated['verdict'] ?? 'Recommended buy based on price drop.',
                'pros' => isset($validated['features']) ? (is_string($validated['features']) ? json_decode($validated['features'], true) : $validated['features']) : ['Great value', 'Verified by AI'],
                'cons' => ['Price subject to change based on merchant availability'],
                'observation_id' => $validated['observation_id'],
                'trace_id' => $validated['trace_id'] ?? null,
                'pipeline_run_id' => $validated['pipeline_run_id'] ?? null,
                'short_url' => $validated['short_url'] ?? null,
            ]);
        } catch (\Illuminate\Database\QueryException $qe) {
            // Concurrent race condition on unique idempotency_key or url
            if (!empty($validated['idempotency_key'])) {
                $existing = Deal::where('idempotency_key', $validated['idempotency_key'])->first();
                if ($existing) {
                    return response()->json([
                        'status' => 'duplicate',
                        'message' => 'Deal ingestion skipped: idempotency_key already processed concurrently.',
                        'deal_id' => $existing->id,
                        'idempotent' => true,
                        'correlation_id' => null
                    ], 200);
                }
            }
            throw $qe;
        }

        // 4. Queue Processing (Dispatch Event only if publishable)
        $correlationId = Str::uuid()->toString();
        if ($isPublishableDeal) {
            event(new \App\Events\DealDiscovered($deal, $correlationId, 'unknown', '1.0', ['raw_payload' => $validated]));
        }
        
        // 4.5 Save secondary categories
        if (!empty($validated['secondary_category_ids'])) {
            $deal->categories()->syncWithoutDetaching($validated['secondary_category_ids']);
        }

        // 4.6 Warm Multi-Store Price Comparison Cache
        if (!empty($priceIntel['comparison_results'])) {
            \Illuminate\Support\Facades\Cache::put("compare_prices_{$deal->id}", [
                'results' => $priceIntel['comparison_results'],
                'ai_score' => $dealScore
            ], now()->addMinutes(60));
        }

        // 5. Return HTTP 200 immediately
        return response()->json([
            'status' => 'created',
            'message' => 'Deal ingested and queued successfully',
            'deal_id' => $deal->id,
            'idempotent' => false,
            'correlation_id' => $correlationId
        ], 200);
    }

    /**
     * Marks a deal as expired. Called by the Python Worker.
     */
    /**
     * Returns a batch of active deals for the Python Worker's expiry checker.
     */
    public function activeDeals()
    {
        $deals = Deal::where('status', 'active')
            ->select('id', 'url', 'canonical_url', 'discounted_price', 'original_price', 'updated_at')
            ->orderBy('updated_at', 'asc')
            ->limit(100)
            ->get();

        return response()->json([
            'deals' => $deals
        ]);
    }

    public function expire(Deal $deal)
    {
        $deal->update(['status' => 'expired']);
        return response()->json(['message' => 'Deal expired successfully']);
    }

    /**
     * API endpoint to remotely trigger AI and QA pipeline for specific deals.
     */
    public function processPipeline(\Illuminate\Http\Request $request)
    {
        $validated = $request->validate([
            'deal_ids' => 'required|array',
            'deal_ids.*' => 'integer|exists:deals,id'
        ]);

        $dealIds = $validated['deal_ids'];
        $results = [
            'processed' => 0,
            'in_review' => 0,
            'qa_failed' => 0,
            'failed' => 0
        ];

        if (count($dealIds) === 0) {
            return response()->json($results);
        }

        // Trigger AI Summarization on the specific deals
        try {
            \Illuminate\Support\Facades\Artisan::call('deals:summarize', [
                '--pilot' => true,
                '--deal-ids' => implode(',', $dealIds)
            ]);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error("Pipeline process error: " . $e->getMessage());
        }

        // Tally results
        foreach ($dealIds as $dealId) {
            $deal = \App\Models\Deal::find($dealId);
            if (!$deal) continue;

            $results['processed']++;
            
            if ($deal->editorial_status === \App\Models\Deal::STATUS_IN_REVIEW) {
                $results['in_review']++;
            } elseif ($deal->editorial_status === \App\Models\Deal::STATUS_QUALITY_CHECK || $deal->editorial_status === \App\Models\Deal::STATUS_REJECTED) {
                $results['qa_failed']++;
            } else {
                $results['failed']++;
            }
        }

        return response()->json($results);
    }

    /**
     * API endpoint to get current deal counts in the pipeline.
     */
    public function pipelineStatus()
    {
        $statusCounts = \Illuminate\Support\Facades\DB::table('deals')
            ->select('editorial_status', \Illuminate\Support\Facades\DB::raw('count(*) as count'))
            ->groupBy('editorial_status')
            ->get();
            
        return response()->json($statusCounts);
    }

    /**
     * Production endpoint to securely receive fully assembled AI payloads from the local worker.
     */
    public function productionSync(\Illuminate\Http\Request $request)
    {
        $validated = $request->validate([
            'asin' => 'required|string',
            'title' => 'required|string',
            'brand' => 'required|string',
            'category_id' => 'required|integer',
            'original_price' => 'required|numeric',
            'discounted_price' => 'required|numeric',
            'calculated_discount_percent' => 'required|numeric',
            'url' => 'required|url',
            'short_url' => 'nullable|url',
            'image_url' => 'nullable|string',
            'editorial_summary' => 'required|string',
            'editorial_verdict' => 'required|string',
            'pros' => 'required|array',
            'cons' => 'present|array',
            'qa_status' => 'required|string|in:PASSED',
            'trace_id' => 'required|string',
            'pipeline_run_id' => 'required|string'
        ]);

        // Business logic validation
        if ($validated['discounted_price'] >= $validated['original_price']) {
            return response()->json(['error' => 'Discounted price must be less than original price.'], 422);
        }

        // Prevent duplicate ASINs but handle idempotency
        $existingDeal = Deal::where('asin', $validated['asin'])->first();
        if ($existingDeal) {
            if ($existingDeal->trace_id === $validated['trace_id']) {
                return response()->json([
                    'status' => 'success',
                    'message' => 'Already synchronized by us',
                    'deal_id' => $existingDeal->id
                ], 200);
            }
            return response()->json(['error' => 'Deal with this ASIN already exists but belongs to another record.'], 409);
        }

        $deal = Deal::create([
            'asin' => $validated['asin'],
            'title' => $validated['title'],
            'brand' => $validated['brand'],
            'category_id' => $validated['category_id'],
            'original_price' => $validated['original_price'],
            'discounted_price' => $validated['discounted_price'],
            'calculated_discount_percent' => $validated['calculated_discount_percent'],
            'url' => $validated['url'],
            'short_url' => $validated['short_url'],
            'image_path' => $validated['image_url'] ?? 'deals/default.png',
            'editorial_summary' => $validated['editorial_summary'],
            'editorial_verdict' => $validated['editorial_verdict'],
            'pros' => $validated['pros'],
            'cons' => $validated['cons'],
            'trace_id' => $validated['trace_id'],
            'pipeline_run_id' => $validated['pipeline_run_id'],
            
            // Set editorial status to PUBLISHED immediately so it appears on the frontend
            'editorial_status' => Deal::STATUS_PUBLISHED,
            'editor_id' => 1,
            'reviewed_at' => now(),
            'status' => 'active',
            
            // Optional/Empty fields
            'brand_id' => null,
            'merchant_id' => 1, // Assume Amazon for now
        ]);

        return response()->json([
            'status' => 'success',
            'deal_id' => $deal->id
        ], 201);
    }

    /**
     * Batch ingest multiple deals from worker.
     */
    public function batchIngest(Request $request)
    {
        $payload = $request->json()->all() ?: $request->all();
        $items = isset($payload['deals']) && is_array($payload['deals']) ? $payload['deals'] : (is_array($payload) && array_is_list($payload) ? $payload : [$payload]);

        if (empty($items)) {
            return response()->json([
                'status' => 'error',
                'message' => 'No deals provided in payload'
            ], 422);
        }

        $results = [
            'total' => count($items),
            'created' => 0,
            'updated' => 0,
            'rejected' => 0,
            'errors' => []
        ];

        foreach ($items as $index => $item) {
            try {
                $subRequest = Request::create('/api/worker/ingest', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($item));
                $subRequest->headers->set('Accept', 'application/json');
                $response = $this->store($subRequest);
                $data = json_decode($response->getContent(), true);

                if ($response->getStatusCode() === 200 || $response->getStatusCode() === 201) {
                    if (($data['status'] ?? '') === 'created') {
                        $results['created']++;
                    } else {
                        $results['updated']++;
                    }
                } else {
                    $results['rejected']++;
                    $results['errors'][] = [
                        'index' => $index,
                        'asin' => $item['asin'] ?? 'unknown',
                        'error' => $data['error'] ?? $data['message'] ?? 'Rejected'
                    ];
                }
            } catch (\Illuminate\Validation\ValidationException $ve) {
                $results['rejected']++;
                $results['errors'][] = [
                    'index' => $index,
                    'asin' => $item['asin'] ?? 'unknown',
                    'error' => $ve->errors()
                ];
            } catch (\Exception $e) {
                $results['rejected']++;
                $results['errors'][] = [
                    'index' => $index,
                    'asin' => $item['asin'] ?? 'unknown',
                    'error' => $e->getMessage()
                ];
            }
        }

        return response()->json([
            'status' => 'completed',
            'summary' => $results
        ], 200);
    }
}

