<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Deal extends Model
{
    // Editorial Status Constants
    public const STATUS_DISCOVERED = 'DISCOVERED';
    public const STATUS_QUALIFIED = 'QUALIFIED';
    public const STATUS_INTELLIGENCE = 'INTELLIGENCE_PROCESSING';
    public const STATUS_DRAFT = 'DRAFT';
    public const STATUS_AI_GENERATING = 'AI_GENERATING';
    public const STATUS_QUALITY_CHECK = 'QUALITY_CHECK';
    public const STATUS_IN_REVIEW = 'IN_REVIEW';
    public const STATUS_PUBLISHED = 'PUBLISHED';
    public const STATUS_EXPIRED = 'EXPIRED';
    public const STATUS_ARCHIVED = 'ARCHIVED';
    public const STATUS_REJECTED = 'REJECTED';

    // Production Sync Constants
    public const SYNC_PENDING = 'PENDING';
    public const SYNC_PUSHED = 'PUSHED';
    public const SYNC_ERROR = 'ERROR';

    protected $fillable = [
        'category_id', 'merchant_id', 'brand_id', 'title', 'original_price', 
        'discounted_price', 'discount_percentage', 'amount_saved', 'price_drop', 'effective_price',
        'needs_brand_review', 'coupon_code', 'promo_code', 'bank_offer', 'structured_offers', 'idempotency_key', 'offer_fingerprint', 'url', 'short_url', 'image_path', 'status', 'brand',
        'features', 'verdict', 'trust_metrics', 'ai_caption', 'ai_score', 'slug', 'hash_id',
        'editorial_status', 'editorial_summary', 'editorial_verdict', 'pros', 'cons', 
        'best_for', 'not_for', 'editor_id', 'reviewed_at', 'is_editor_pick', 'typical_price',
        'asin', 'trace_id', 'pipeline_run_id', 'observation_id', 'price_intelligence', 'calculated_discount_percent',
        'production_sync_status', 'production_deal_id', 'production_pushed_at', 'production_push_error'
    ];

    protected $dispatchesEvents = [
        'created' => \App\Events\DealCreated::class,
        'updated' => \App\Events\DealUpdated::class,
        'deleted' => \App\Events\DealDeleted::class,
    ];

    protected static function booted()
    {
        static::saved(function ($deal) {
            \Illuminate\Support\Facades\Cache::forget('recommendations_trending_5');
            \Illuminate\Support\Facades\Cache::forget('recommendations_trending_10');
            \Illuminate\Support\Facades\Cache::forget('recommendations_trending_15');
            \Illuminate\Support\Facades\Cache::forget('hero_deals_10');
            \Illuminate\Support\Facades\Cache::forget('deals.assistant');
            \Illuminate\Support\Facades\Cache::forget('admin_catalog_domains');
        });

        static::creating(function ($deal) {
            if (empty($deal->slug)) {
                $baseSlug = Str::slug($deal->title);
                $slug = $baseSlug;
                $count = 1;
                while (static::where('slug', $slug)->exists()) {
                    $slug = $baseSlug . '-' . $count++;
                }
                $deal->slug = $slug;
            }
            if (empty($deal->hash_id)) {
                $hash = Str::random(6);
                while (static::where('hash_id', $hash)->exists()) {
                    $hash = Str::random(6);
                }
                $deal->hash_id = $hash;
            }
            
            // Critical Scraper Safeguard: unauthenticated scraper cannot directly publish
            $isWorkerApi = request() ? request()->is('api/worker/*') : false;
            if (!auth()->check() && !$isWorkerApi && $deal->editorial_status === self::STATUS_PUBLISHED) {
                $deal->editorial_status = self::STATUS_DISCOVERED;
            }

            // Ensure default editorial status if null
            if (empty($deal->editorial_status)) {
                $deal->editorial_status = self::STATUS_DISCOVERED;
            }
        });

        static::updating(function ($deal) {
            // Critical Scraper Safeguard
            $isWorkerApi = request() ? request()->is('api/worker/*') : false;
            if (!auth()->check() && !$isWorkerApi && $deal->isDirty('editorial_status') && $deal->editorial_status === self::STATUS_PUBLISHED) {
                $deal->editorial_status = $deal->getOriginal('editorial_status') ?: self::STATUS_DISCOVERED;
            }

            // State transition validation
            if ($deal->isDirty('editorial_status')) {
                $oldStatus = $deal->getOriginal('editorial_status');
                $newStatus = $deal->editorial_status;
                
                if ($oldStatus !== null && $oldStatus !== $newStatus) {
                    $allowed = [
                        self::STATUS_DISCOVERED => [self::STATUS_QUALIFIED, self::STATUS_DRAFT, self::STATUS_REJECTED],
                        self::STATUS_QUALIFIED => [self::STATUS_DRAFT, self::STATUS_REJECTED],
                        self::STATUS_DRAFT => [self::STATUS_AI_GENERATING, self::STATUS_QUALITY_CHECK, self::STATUS_REJECTED, self::STATUS_PUBLISHED],
                        self::STATUS_AI_GENERATING => [self::STATUS_QUALITY_CHECK, self::STATUS_IN_REVIEW, self::STATUS_DRAFT, self::STATUS_REJECTED],
                        self::STATUS_QUALITY_CHECK => [self::STATUS_IN_REVIEW, self::STATUS_DRAFT, self::STATUS_REJECTED],
                        self::STATUS_IN_REVIEW => [self::STATUS_PUBLISHED, self::STATUS_AI_GENERATING, self::STATUS_DRAFT, self::STATUS_REJECTED],
                        self::STATUS_PUBLISHED => [self::STATUS_EXPIRED, self::STATUS_ARCHIVED, self::STATUS_DRAFT, self::STATUS_AI_GENERATING, self::STATUS_IN_REVIEW],
                        self::STATUS_EXPIRED => [self::STATUS_ARCHIVED, self::STATUS_DRAFT],
                        self::STATUS_ARCHIVED => [self::STATUS_DRAFT],
                        self::STATUS_REJECTED => [self::STATUS_DRAFT],
                    ];
                    
                    if (isset($allowed[$oldStatus]) && !in_array($newStatus, $allowed[$oldStatus])) {
                        throw new \Exception("Invalid editorial status transition from {$oldStatus} to {$newStatus}");
                    }
                }
            }

            // Guard against empty editorial status
            if (empty($deal->editorial_status)) {
                $deal->editorial_status = $deal->getOriginal('editorial_status') ?: self::STATUS_DISCOVERED;
            }
        });

    }

    protected $casts = [
        'features' => 'array',
        'trust_metrics' => 'array',
        'confidence_reasons' => 'array',
        'pros' => 'array',
        'cons' => 'array',
        'best_for' => 'array',
        'not_for' => 'array',
        'reviewed_at' => 'datetime',
        'is_editor_pick' => 'boolean',
        'price_intelligence' => 'array',
        'structured_offers' => 'array'
    ];

    public function getDealQualificationAttribute()
    {
        return $this->price_intelligence['deal_qualification'] ?? null;
    }

    public function getVerdictCodeAttribute()
    {
        return $this->price_intelligence['verdict_code'] ?? null;
    }

    public function getHistoricalStatusAttribute()
    {
        return $this->price_intelligence['historical_status'] ?? null;
    }

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }

    public function brand()
    {
        return $this->belongsTo(Brand::class);
    }

    /**
     * Alias for brand() relationship to avoid collision with 'brand' string column.
     * Use $deal->brandRelation->name in views to safely access the Brand model.
     */
    public function brandRelation()
    {
        return $this->belongsTo(Brand::class, 'brand_id');
    }

    public function guideArticle()
    {
        return $this->hasOne(Article::class, 'deal_id');
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function editor()
    {
        return $this->belongsTo(User::class, 'editor_id');
    }

    /**
     * Get the social shares for this deal.
     */
    public function socialShares()
    {
        return $this->hasMany(SocialShare::class);
    }
    
    /**
     * Get the AI generations for this deal.
     */
    public function aiGenerations()
    {
        return $this->hasMany(DealAiGeneration::class);
    }

    public function priceHistories()
    {
        return $this->hasMany(PriceHistory::class);
    }

    public function tags()
    {
        return $this->belongsToMany(Tag::class);
    }

    public function collections()
    {
        return $this->belongsToMany(Collection::class);
    }

    public function categories()
    {
        return $this->belongsToMany(Category::class);
    }

    public function productTypes()
    {
        return $this->belongsToMany(ProductType::class);
    }

    /**
     * Generate a fallback slug for deals missing one in DB.
     * IMPORTANT: must only 'return', never assign $this->slug or saveQuietly()
     * to avoid infinite recursion.
     */
    public function getSlugAttribute($value)
    {
        if (!empty($value)) {
            return $value;
        }
        $baseSlug = \Illuminate\Support\Str::slug($this->attributes['title'] ?? '');
        return ($baseSlug ?: 'deal') . '-' . ($this->attributes['id'] ?? 0);
    }

    /**
     * Generate a fallback hash_id for deals missing one in DB.
     * Returns the numeric ID as string so links don't break.
     */
    public function getHashIdAttribute($value)
    {
        if (!empty($value)) {
            return $value;
        }
        return (string) ($this->attributes['id'] ?? 0);
    }

    public function resolveRouteBinding($value, $field = null)
    {
        if ($field === 'slug') {
            // Try exact slug match first
            $deal = $this->where('slug', $value)->first();
            if ($deal) {
                return $deal;
            }
            // Fallback: extract trailing ID from slug (e.g. "puma-sneakers-413" -> id 413)
            if (preg_match('/-(\d+)$/', $value, $matches)) {
                return $this->find($matches[1]);
            }
            return null;
        }
        
        if ($field === 'hash_id') {
            $deal = $this->where('hash_id', $value)->first();
            if ($deal) {
                return $deal;
            }
            // Numeric fallback: treat as ID
            if (is_numeric($value)) {
                return $this->find($value);
            }
            return null;
        }

        return parent::resolveRouteBinding($value, $field);
    }

    /**
     * Get the fully qualified absolute URL for the deal image.
     *
     * Production images are stored via Storage::disk('public') in storage/app/public/deals/
     * and served via the public/storage symlink at /storage/deals/filename.jpeg.
     * This requires `php artisan storage:link` which is run automatically by unzip.php on deploy.
     */
    public function getImageUrlAttribute(): string
    {
        $path = $this->attributes['image_path'] ?? '';
        if (empty($path)) {
            return asset('images/product-placeholder.svg');
        }

        // Already a full HTTP/HTTPS URL — upgrade to https and return as-is
        if (filter_var($path, FILTER_VALIDATE_URL) || Str::startsWith($path, ['http://', 'https://'])) {
            return preg_replace('/^http:/i', 'https:', $path);
        }

        $cleanPath = ltrim($path, '/');

        // Check if file exists in public/ or storage/
        if (Str::startsWith($cleanPath, 'storage/')) {
            if (file_exists(public_path($cleanPath))) {
                return asset($cleanPath);
            }
            $storageSub = Str::after($cleanPath, 'storage/');
            if (file_exists(storage_path('app/public/' . $storageSub))) {
                return asset($cleanPath);
            }
        } else {
            if (file_exists(public_path($cleanPath))) {
                return asset($cleanPath);
            }
            if (file_exists(storage_path('app/public/' . $cleanPath))) {
                return asset('storage/' . $cleanPath);
            }
        }

        // If on staging or local, fallback to production storage where real deal images live
        if (str_contains(config('app.url'), 'staging') || !app()->isProduction()) {
            return 'https://www.latestdeal.in/' . (Str::startsWith($cleanPath, 'storage/') ? $cleanPath : 'storage/' . $cleanPath);
        }

        // Realistic product placeholder rather than brand text logo
        return asset('images/product-placeholder.svg');
    }

    /**
     * Helper to get the fully constructed affiliate URL.
     */
    public function getAffiliateUrlAttribute()
    {
        if (!empty($this->short_url)) {
            return $this->short_url;
        }

        $url = $this->url ?? '';
        if (empty($url)) {
            return '#';
        }
        
        // Check if it's an Amazon URL
        if (\Illuminate\Support\Str::contains($url, ['amazon.in', 'amazon.com'])) {
            $urlParts = parse_url($url);
            if (is_array($urlParts) && isset($urlParts['host'])) {
                $scheme = $urlParts['scheme'] ?? 'https';
                $host = $urlParts['host'];
                $path = $urlParts['path'] ?? '';
                
                $asin = null;
                if (preg_match('/\/dp\/([A-Z0-9]{10})/i', $path, $matches)) {
                    $asin = $matches[1];
                } elseif (preg_match('/\/gp\/product\/([A-Z0-9]{10})/i', $path, $matches)) {
                    $asin = $matches[1];
                }
                
                $queryParams = [];
                if (isset($urlParts['query'])) {
                    parse_str($urlParts['query'], $queryParams);
                }
                
                $queryParams['linkCode'] = 'll2';
                $queryParams['tag'] = 'kridaymart-21';
                
                if (!isset($queryParams['linkId'])) {
                    $queryParams['linkId'] = '9c069790f13a8b75cb7b4a3989e1698d';
                }
                
                $queryParams['ref_'] = 'as_li_ss_tl';
                unset($queryParams['pd_rd_w'], $queryParams['pd_rd_wg'], $queryParams['pd_rd_r'], $queryParams['pf_rd_p'], $queryParams['pf_rd_r']);
                
                $queryStr = http_build_query($queryParams);
                if ($asin) {
                    $path = '/dp/' . $asin;
                }
                
                return $scheme . '://' . $host . $path . ($queryStr ? '?' . $queryStr : '');
            }
        }

        $merchant = $this->merchant;
        $placeholderIds = ['latestdeal', 'latestdeal-21', '1', 'dummy', 'placeholder', 'your-id', 'none', 'n/a'];
        if (
            !$merchant
            || empty($merchant->affiliate_param_key)
            || empty($merchant->store_id)
            || in_array(strtolower(trim((string) $merchant->store_id)), $placeholderIds, true)
        ) {
            return $url;
        }

        $separator = \Illuminate\Support\Str::contains($url, '?') ? '&' : '?';
        return $url . $separator . $merchant->affiliate_param_key . '=' . $merchant->store_id;
    }

    /**
     * Database scope mirroring the isPublishable() logic.
     */
    public function scopePublishable($query)
    {
        return $query->whereIn(\Illuminate\Support\Facades\DB::raw('UPPER(editorial_status)'), [self::STATUS_PUBLISHED, 'PUBLISHED']);
    }

    /**
     * Database scope mirroring the isIndexable() logic.
     */
    public function scopeIndexable($query)
    {
        return $query->whereIn(\Illuminate\Support\Facades\DB::raw('UPPER(editorial_status)'), [self::STATUS_PUBLISHED, 'PUBLISHED'])
            ->where(function ($q) {
                $q->where(function ($subActive) {
                    $subActive->whereIn(\Illuminate\Support\Facades\DB::raw('LOWER(status)'), ['active', 'out_of_stock']);
                })->orWhere(function ($subExpired) {
                    $subExpired->whereIn(\Illuminate\Support\Facades\DB::raw('LOWER(status)'), ['expired', 'archived'])
                        ->where(function ($hist) {
                            $hist->where('is_editor_pick', true)
                                 ->orWhereRaw('LENGTH(editorial_summary) > 200');
                        });
                });
            });
    }

    /**
     * Publication Quality Firewall logic gate.
     * Determines if a deal has sufficient original value to exist publicly.
     */
    public function isPublishable(bool $allowExpired = false): bool
    {
        $statusLower = strtolower($this->status ?? '');
        $isExpired = $statusLower === 'expired' || $this->status === self::STATUS_EXPIRED;
        $isActive = in_array($statusLower, ['active', 'out_of_stock']);
        if (!$allowExpired && !$isActive) return false;
        if ($allowExpired && !$isExpired && !$isActive) return false;
        
        $editorialStatusUpper = strtoupper($this->editorial_status ?? '');
        if ($editorialStatusUpper !== self::STATUS_PUBLISHED && $editorialStatusUpper !== 'PUBLISHED') return false;
        return true;
    }

    /**
     * Determines if the deal CAN be published from IN_REVIEW.
     */
    public function canPublish(bool $isManualAdminOverride = false): bool
    {
        if ($this->editorial_status !== self::STATUS_IN_REVIEW && $this->editorial_status !== self::STATUS_PUBLISHED) return false;
        if (is_null($this->editorial_summary) || is_null($this->editorial_verdict)) return false;
        if (is_null($this->pros) || is_null($this->cons)) return false;
        
        if ($isManualAdminOverride) {
            return true;
        }

        $hasPassedQa = $this->aiGenerations()->where(function ($q) {
            $q->where('qa_result', true)
              ->orWhere('qa_result', 1)
              ->orWhere('qa_result', 'PASS');
        })->exists();

        if (!$hasPassedQa) return false;

        return true;
    }

    /**
     * Determines if the deal should be indexed by search engines.
     */
    public function isIndexable(): bool
    {
        if (!$this->isPublishable(allowExpired: true)) return false;
        
        $isExpired = strtolower($this->status) === 'expired' || $this->status === self::STATUS_EXPIRED;
        if ($isExpired) {
            // Expired deals are only indexable if they have substantial historical value
            // Proxy for high value: Editor's pick or lengthy editorial summary
            return (bool) ($this->is_editor_pick || strlen((string)$this->editorial_summary) > 200);
        }

        return true;
    }

    /**
     * Determines if the deal is eligible for AdSense.
     */
    public function isAdsEligible(): bool
    {
        return $this->isIndexable() && $this->status === 'active';
    }

    /**
     * Editor's Pick logic gate.
     * Must be publishable, explicitly flagged, and represent a meaningful discount or top AI score.
     */
    public function isEditorPick(): bool
    {
        if (!$this->isPublishable() || !$this->is_editor_pick) {
            return false;
        }
        $discPct = ($this->original_price > 0 && $this->original_price > $this->discounted_price)
            ? (($this->original_price - $this->discounted_price) / $this->original_price) * 100
            : 0;
        return $discPct >= 15 || (int) ($this->ai_score ?? 0) >= 90;
    }
}

