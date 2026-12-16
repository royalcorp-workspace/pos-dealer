<?php

declare(strict_types=1);

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Models\Frontend\Banner;
use App\Models\Frontend\Event;
use App\Models\Frontend\HomepageSection;
use App\Models\Frontend\Notification;
use App\Models\Frontend\ProductsCatalog\Brand;
use App\Models\Frontend\ProductsCatalog\Product;
use App\Models\Frontend\ProductsCatalog\ProductBundling;
use App\Models\Frontend\ProductsCatalog\ProductCategory;
use Illuminate\Http\Request;

class HomeController extends Controller
{
    /**
     * Exclude products flagged as New Arrival or Best Seller (column or tag) from recommendation queries.
     */
    private function excludeNewAndBestSeller($query)
    {
        return $query
            ->where(function ($q) {
                $q->where('is_new', false)->orWhereNull('is_new');
            })
            ->where(function ($q) {
                $q->where('best_seller', false)->orWhereNull('best_seller');
            })
            ->whereDoesntHave('tags', function ($tq) {
                $tq->whereRaw("UPPER(TRIM(name)) IN ('NEW ARRIVAL', 'NEW ARRIVALS', 'BEST SELLER', 'BEST SELLERS', 'BESTSELLER')");
            });
    }

    public function index()
    {
        $homepageSections = HomepageSection::where('is_visible', true)
            ->orderBy('sort_order', 'asc')
            ->get();

        $hiddenSectionKeys = HomepageSection::where('is_visible', false)->pluck('section_key')->map(fn($k) => strtolower($k))->toArray();

        // 1. Best Sellers: check if specific products are selected in homepage section
        $bestsellerSection = $homepageSections->first(function ($s) {
            return in_array($s->section_key, ['best_seller', 'bestseller'])
                || str_contains(strtolower($s->section_key), 'best');
        });
        $bestsellerMeta = $bestsellerSection && is_array($bestsellerSection->meta)
            ? $bestsellerSection->meta
            : (is_string($bestsellerSection?->meta) ? json_decode($bestsellerSection->meta, true) : []);
        $selectedBestsellerIds = $bestsellerMeta['selected_products'] ?? [];

        if (!empty($selectedBestsellerIds) && is_array($selectedBestsellerIds)) {
            $bestsellers = Product::where('deleted', false)
                ->whereIn('id', $selectedBestsellerIds)
                ->with(['brand', 'category', 'images', 'variants', 'tags'])
                ->get()
                ->sortBy(function($p) use ($selectedBestsellerIds) {
                    return array_search($p->id, $selectedBestsellerIds);
                })
                ->values();
        } else {
            $bestsellers = Product::where('deleted', false)
                ->where(function ($q) {
                    $q->where('is_bundle', false)
                      ->orWhereNull('is_bundle');
                })
                ->where('best_seller', true)
                ->with(['brand', 'category', 'images', 'variants', 'tags'])
                ->take(10)
                ->get();
        }

        // 1b. New Arrivals (Produk Terbaru): check if specific products are selected in homepage section
        $newArrivalSection = $homepageSections->first(function ($s) {
            return in_array($s->section_key, ['new_arrival', 'new_arrivals'])
                || str_contains(strtolower($s->section_key), 'new_arrival');
        });
        $newArrivalMeta = $newArrivalSection && is_array($newArrivalSection->meta)
            ? $newArrivalSection->meta
            : (is_string($newArrivalSection?->meta) ? json_decode($newArrivalSection->meta, true) : []);
        $selectedNewArrivalIds = $newArrivalMeta['selected_products'] ?? [];

        if (!empty($selectedNewArrivalIds) && is_array($selectedNewArrivalIds)) {
            $newArrivals = Product::where('deleted', false)
                ->where(function ($q) {
                    $q->where('is_new', true)
                      ->orWhereHas('tags', fn($tq) => $tq->whereRaw("UPPER(TRIM(name)) IN ('NEW ARRIVAL', 'NEW ARRIVALS')"));
                })
                ->whereIn('id', $selectedNewArrivalIds)
                ->with(['brand', 'category', 'images', 'variants', 'tags'])
                ->get()
                ->sortBy(function($p) use ($selectedNewArrivalIds) {
                    return array_search($p->id, $selectedNewArrivalIds);
                })
                ->take(10)
                ->values();
        } else {
            $newArrivals = Product::where('deleted', false)
                ->where(function ($q) {
                    $q->where('is_new', true)
                      ->orWhereHas('tags', fn($tq) => $tq->whereRaw("UPPER(TRIM(name)) IN ('NEW ARRIVAL', 'NEW ARRIVALS')"));
                })
                ->where(function ($q) {
                    $q->where('is_bundle', false)
                      ->orWhereNull('is_bundle');
                })
                ->with(['brand', 'category', 'images', 'variants', 'tags'])
                ->orderByDesc('created_at')
                ->take(10)
                ->get();
        }

        // 2. Recommendations: check if specific products are selected in homepage section
        $rekomendasiSection = $homepageSections->first(function ($s) {
            return in_array($s->section_key, ['rekomendasi', 'recommended'])
                || str_contains(strtolower($s->section_key), 'rekomendasi')
                || str_contains(strtolower($s->section_key), 'recommend');
        });
        $rekomendasiMeta = $rekomendasiSection && is_array($rekomendasiSection->meta)
            ? $rekomendasiSection->meta
            : (is_string($rekomendasiSection?->meta) ? json_decode($rekomendasiSection->meta, true) : []);
        $selectedRekomendasiIds = $rekomendasiMeta['selected_products'] ?? [];

        if (!empty($selectedRekomendasiIds) && is_array($selectedRekomendasiIds)) {
            $allRecommended = $this->excludeNewAndBestSeller(
                Product::where('deleted', false)->whereIn('id', $selectedRekomendasiIds)
            )
                ->with(['brand', 'category', 'images', 'variants', 'tags'])
                ->get()
                ->sortBy(function($p) use ($selectedRekomendasiIds) {
                    return array_search($p->id, $selectedRekomendasiIds);
                })
                ->values();
            $recommendedTotal = $allRecommended->count();
            $recommended = $allRecommended->take(10);
        } else {
            $recommended = $this->excludeNewAndBestSeller(
                Product::where('deleted', false)
                    ->where(function ($q) {
                        $q->where('is_bundle', false)
                          ->orWhereNull('is_bundle');
                    })
                    ->whereNotIn('id', $bestsellers->pluck('id'))
            )
                ->with(['brand', 'category', 'images', 'variants', 'tags'])
                ->take(10)
                ->get();

            $recommendedTotal = $this->excludeNewAndBestSeller(
                Product::where('deleted', false)
                    ->where(function ($q) {
                        $q->where('is_bundle', false)
                          ->orWhereNull('is_bundle');
                    })
            )->count();
        }

        $specialSection = HomepageSection::where('section_key', 'like', '%spesial%')
            ->orWhere('section_key', 'like', '%special%')
            ->first();
            
        $featuredProductId = null;
        if ($specialSection && $specialSection->meta) {
            $meta = is_string($specialSection->meta) ? json_decode($specialSection->meta, true) : (array)$specialSection->meta;
            $featuredProductId = $meta['featured_product_id'] ?? null;
        }

        $featuredQuery = Product::where('deleted', false)
            ->with(['brand', 'category', 'images', 'variants', 'tags']);
            
        if ($featuredProductId) {
            $featured = $featuredQuery->where('id', $featuredProductId)->first();
        } else {
            $featured = $featuredQuery->where('is_new', true)->first();
        }

        // 3. Categories: check if specific categories are selected in homepage section
        $categorySection = $homepageSections->first(function ($s) {
            $m = is_array($s->meta) ? $s->meta : (is_string($s->meta) ? json_decode($s->meta, true) : []);
            return in_array($s->section_key, ['kategori', 'category'])
                || str_contains(strtolower($s->section_key), 'kategori') 
                || str_contains(strtolower($s->section_key), 'category')
                || ($m['content_type'] ?? '') === 'category';
        });

        $catMeta = $categorySection && is_array($categorySection->meta) 
            ? $categorySection->meta 
            : (is_string($categorySection?->meta) ? json_decode($categorySection->meta, true) : []);

        $selectedCatIds = $catMeta['selected_categories'] ?? [];

        $categories = collect();
        if (!empty($selectedCatIds) && is_array($selectedCatIds)) {
            $categories = ProductCategory::where('deleted', false)
                ->whereIn('id', $selectedCatIds)
                ->whereNull('parent_id')
                ->with(['children' => fn($q) => $q->where('deleted', false)->orderBy('sort_order')])
                ->withCount('products')
                ->get()
                ->sortBy(function($cat) use ($selectedCatIds) {
                    return array_search($cat->id, $selectedCatIds);
                })
                ->values();
        }

        if ($categories->isEmpty()) {
            $categories = ProductCategory::where('deleted', false)
                ->whereNull('parent_id')
                ->with(['children' => fn($q) => $q->where('deleted', false)->orderBy('sort_order')])
                ->withCount('products')
                ->orderBy('sort_order')
                ->get();
        }

        // 4. Brands: check if specific brands are selected in homepage section
        $brandSection = $homepageSections->first(function ($s) {
            $m = is_array($s->meta) ? $s->meta : (is_string($s->meta) ? json_decode($s->meta, true) : []);
            return in_array($s->section_key, ['pilihan_brand', 'brand'])
                || str_contains(strtolower($s->section_key), 'pilihan') 
                || str_contains(strtolower($s->section_key), 'brand')
                || str_contains(strtolower($s->section_key), 'merek')
                || ($m['content_type'] ?? '') === 'brand';
        });

        $brandMeta = $brandSection && is_array($brandSection->meta) 
            ? $brandSection->meta 
            : (is_string($brandSection?->meta) ? json_decode($brandSection->meta, true) : []);

        $selectedBrandIds = $brandMeta['selected_brands'] ?? [];

        $brandsQuery = Brand::where('deleted', false)
            ->where('status', true)
            ->with(['products' => function ($q) {
                $q->where('deleted', false)
                  ->where('status', true)
                  ->with(['variants', 'images', 'brand', 'category'])
                  ->take(20);
            }]);

        if (!empty($selectedBrandIds) && is_array($selectedBrandIds)) {
            $brands = $brandsQuery->whereIn('id', $selectedBrandIds)
                ->get()
                ->sortBy(function($b) use ($selectedBrandIds) {
                    return array_search($b->id, $selectedBrandIds);
                })
                ->values();
        } else {
            $brands = $brandsQuery->orderBy('sort_order', 'asc')->get();
        }

        foreach ($brands as $brand) {
            $brand->top_promo_products = $brand->products->map(function($product) {
                $validVariants = $product->variants->where('sell_price', '>', 0);
                $originalPrice = $validVariants->isNotEmpty() ? (float) $validVariants->min('sell_price') : (float) (0 ?? 0);
                $promo = \App\Services\StaticPromoService::forProduct($product, $originalPrice);
                $discountedPrice = \App\Services\StaticPromoService::discountedPrice($originalPrice, $promo);
                
                $discountPercent = $originalPrice > 0 ? (($originalPrice - $discountedPrice) / $originalPrice) * 100 : 0;
                $product->calculated_discount = $discountPercent;
                return $product;
            })->sortByDesc('calculated_discount')->take(3)->values();
        }

        $banners = Banner::where('is_active', true)
            ->where('deleted', false)
            ->with(['images' => fn($q) => $q->where('deleted', false)->orderBy('sort_order')])
            ->orderBy('sort_order', 'asc')
            ->get()
            ->groupBy('type');

        $eventPopups = Event::where('is_active', true)
            ->where('deleted', false)
            ->where('start_date', '<=', now())
            ->where('end_date', '>=', now())
            ->with('popups')
            ->get();

        $notifications = Notification::where('is_broadcast', true)
            ->orderBy('created_at', 'desc')
            ->get();

        // Bundling: check if specific bundles are selected in homepage section
        $bundlingSection = $homepageSections->first(function ($s) {
            $m = is_array($s->meta) ? $s->meta : (is_string($s->meta) ? json_decode($s->meta, true) : []);
            return in_array($s->section_key, ['bundling', 'paket_bundling'])
                || str_contains(strtolower($s->section_key), 'bundl')
                || !empty($m['selected_bundles']);
        });

        $bundlingMeta = $bundlingSection && is_array($bundlingSection->meta)
            ? $bundlingSection->meta
            : (is_string($bundlingSection?->meta) ? json_decode($bundlingSection->meta, true) : []);

        $selectedBundleIds = $bundlingMeta['selected_bundles'] ?? [];

        $bundlesQuery = ProductBundling::where('is_active', true)
            ->where('deleted', false)
            ->with(['items.product.brand', 'items.product.images', 'items.variant']);

        if (!empty($selectedBundleIds) && is_array($selectedBundleIds)) {
            $bundles = $bundlesQuery->whereIn('id', $selectedBundleIds)
                ->get()
                ->sortBy(function($b) use ($selectedBundleIds) {
                    return array_search($b->id, $selectedBundleIds);
                })
                ->values();
        } else {
            $bundles = $bundlesQuery->orderBy('created_at', 'desc')
                ->take(8)
                ->get();
        }

        foreach ($bundles as $bundle) {
            // Hitung total harga normal produk-produk di dalam bundling
            $totalProductPrice = 0;
            if ($bundle->items) {
                foreach ($bundle->items as $item) {
                    if ($item->variant) {
                        $totalProductPrice += (float) $item->variant->sell_price * $item->quantity;
                    } elseif ($item->product) {
                        $minPrice = $item->product->variants->where('status', true)->min('sell_price') ?? 0;
                        $totalProductPrice += (float) $minPrice * $item->quantity;
                    }
                }
            }

            // Secara default, harga coret adalah harga bundle itu sendiri
            $bundle->total_original = (float) $bundle->price;

            // Harga dasar Bundling adalah Harga Fix yang diinput Admin
            $bundlePrice = (float) $bundle->price;
            
            // Cek apakah Bundling ini di-override oleh Price Product Setting (PPS)
            $ppsPromo = \App\Services\StaticPromoService::forBundling($bundle, $bundlePrice);
            if ($ppsPromo) {
                // Potong diskon PPS dari Harga Fix Bundling
                $bundlePrice = \App\Services\StaticPromoService::discountedPrice($bundlePrice, $ppsPromo);
                $bundle->pps_label = $ppsPromo['label'];
                
                // Jika masuk PPS, harga coretnya ngambil ke total harga produk
                if ($totalProductPrice > 0) {
                    $bundle->total_original = $totalProductPrice;
                }
            }

            $bundle->total_price = $bundlePrice;
            $bundle->discount_percent = $bundle->total_original > 0
                ? round((($bundle->total_original - $bundle->total_price) / $bundle->total_original) * 100, 0)
                : 0;
            $bundle->thumbnail_url = $bundle->items->first()?->product?->thumbnail_url;
        }

        $sectionTitles = $homepageSections->pluck('title', 'section_key')->toArray();

        // 6. Dynamic Custom Sections added via Master Homepages in CMS
        $customSectionsData = [];
        foreach ($homepageSections as $sec) {
            $k = strtolower((string) $sec->section_key);
            $isBuiltIn = $k === 'hero'
                || str_contains($k, 'kategori') || str_contains($k, 'category')
                || str_contains($k, 'pilihan') || str_contains($k, 'brand') || str_contains($k, 'merek')
                || str_contains($k, 'promo_brand')
                || str_contains($k, 'best')
                || $k === 'spesial' || str_contains($k, 'sorotan')
                || str_contains($k, 'bundl') || str_contains($k, 'paket')
                || str_contains($k, 'rekomendasi') || str_contains($k, 'recommend')
                || str_contains($k, 'new_arrival') || str_contains($k, 'produk_terbaru');

            if ($isBuiltIn) {
                continue;
            }

            $sMeta = is_array($sec->meta) ? $sec->meta : (is_string($sec->meta) ? json_decode($sec->meta, true) : []);
            $selProds = (array) ($sMeta['selected_products'] ?? []);
            $selCats = (array) ($sMeta['selected_categories'] ?? []);
            $selBrands = (array) ($sMeta['selected_brands'] ?? []);

            $secProducts = !empty($selProds)
                ? Product::where('deleted', false)->whereIn('id', $selProds)
                    ->with(['brand', 'category', 'images', 'variants', 'tags'])
                    ->get()
                    ->sortBy(fn($p) => array_search($p->id, $selProds))
                    ->values()
                : collect();

            // Auto-fallback untuk special_promo jika belum ada produk dipilih manual di CMS
            if ($secProducts->isEmpty() && empty($selCats) && empty($selBrands) && str_contains($k, 'special_promo')) {
                $basePromoQuery = Product::where('deleted', false)
                    ->where(function ($q) {
                        $q->where('is_bundle', false)->orWhereNull('is_bundle');
                    })
                    ->whereHas('variants', function ($vq) {
                        $vq->where('deleted', false)
                            ->where('status', true)
                            ->where('sell_price', '>', 0);
                    });

                $secProducts = (clone $basePromoQuery)
                    ->whereHas('variants', function ($vq) {
                        $vq->where('deleted', false)
                            ->where('status', true)
                            ->where('sell_price', '>', 0)
                            ->where('base_price', '>', 0)
                            ->whereColumn('sell_price', '<', 'base_price');
                    })
                    ->with(['brand', 'category', 'images', 'variants', 'tags'])
                    ->orderByDesc('updated_at')
                    ->take(10)
                    ->get();

                if ($secProducts->isEmpty()) {
                    $secProducts = $basePromoQuery
                        ->with(['brand', 'category', 'images', 'variants', 'tags'])
                        ->orderByDesc('updated_at')
                        ->take(10)
                        ->get();
                }
            }

            $secCategories = !empty($selCats)
                ? Category::where('deleted', false)->whereIn('id', $selCats)->get()
                    ->sortBy(fn($c) => array_search($c->id, $selCats))
                    ->values()
                : collect();

            $secBrands = !empty($selBrands)
                ? Brand::where('deleted', false)->whereIn('id', $selBrands)->get()
                    ->sortBy(fn($b) => array_search($b->id, $selBrands))
                    ->values()
                : collect();

            $customSectionsData[$sec->section_key] = [
                'title' => $sec->title,
                'note' => $sMeta['custom_note'] ?? null,
                'products' => $secProducts,
                'categories' => $secCategories,
                'brands' => $secBrands,
            ];
        }

        return view('frontend.home', compact(
            'bestsellers',
            'newArrivals',
            'recommended',
            'recommendedTotal',
            'featured',
            'categories',
            'brands',
            'banners',
            'homepageSections',
            'sectionTitles',
            'hiddenSectionKeys',
            'eventPopups',
            'notifications',
            'bundles',
            'customSectionsData'
        ));
    }


    public function homepages3()
    {
        $bestsellers = Product::where('deleted', false)
            ->where('best_seller', true)
            ->with(['brand', 'category', 'images', 'variants', 'tags'])
            ->take(10)
            ->get();

        $recommended = $this->excludeNewAndBestSeller(
            Product::where('deleted', false)->whereNotIn('id', $bestsellers->pluck('id'))
        )
            ->with(['brand', 'category', 'images', 'variants', 'tags'])
            ->take(10)
            ->get();

        $recommendedTotal = $this->excludeNewAndBestSeller(Product::where('deleted', false))->count();

        $specialSection = HomepageSection::where('section_key', 'like', '%spesial%')
            ->orWhere('section_key', 'like', '%special%')
            ->first();
            
        $featuredProductId = null;
        if ($specialSection && $specialSection->meta) {
            $meta = is_string($specialSection->meta) ? json_decode($specialSection->meta, true) : (array)$specialSection->meta;
            $featuredProductId = $meta['featured_product_id'] ?? null;
        }

        $featuredQuery = Product::where('deleted', false)
            ->with(['brand', 'category', 'images', 'variants', 'tags']);
            
        if ($featuredProductId) {
            $featured = $featuredQuery->where('id', $featuredProductId)->first();
        } else {
            $featured = $featuredQuery->where('is_new', true)->first();
        }

        $categories = ProductCategory::where('deleted', false)
            ->whereNull('parent_id')
            ->withCount('products')
            ->take(8)
            ->get();

        $brands = Brand::where('deleted', false)
            ->where('status', true)
            ->with(['products' => function ($q) {
                $q->where('deleted', false)
                  ->where('status', true)
                  ->with(['variants', 'images', 'brand', 'category'])
                  ->take(20);
            }])
            ->orderBy('sort_order', 'asc')
            ->get();

        foreach ($brands as $brand) {
            $brand->top_promo_products = $brand->products->map(function($product) {
                $validVariants = $product->variants->where('sell_price', '>', 0);
                $originalPrice = $validVariants->isNotEmpty() ? (float) $validVariants->min('sell_price') : (float) (0 ?? 0);
                $promo = \App\Services\StaticPromoService::forProduct($product, $originalPrice);
                $discountedPrice = \App\Services\StaticPromoService::discountedPrice($originalPrice, $promo);
                
                $discountPercent = $originalPrice > 0 ? (($originalPrice - $discountedPrice) / $originalPrice) * 100 : 0;
                $product->calculated_discount = $discountPercent;
                return $product;
            })->sortByDesc('calculated_discount')->take(3)->values();
        }

        $banners = Banner::where('is_active', true)
            ->where('deleted', false)
            ->with(['images' => fn($q) => $q->where('deleted', false)->orderBy('sort_order')])
            ->orderBy('sort_order', 'asc')
            ->get()
            ->groupBy('type');

        $homepageSections = HomepageSection::where('is_visible', true)
            ->orderBy('sort_order', 'asc')
            ->get();

        $eventPopups = Event::where('is_active', true)
            ->where('deleted', false)
            ->where('start_date', '<=', now())
            ->where('end_date', '>=', now())
            ->with('popups')
            ->get();

        $notifications = Notification::where('is_broadcast', true)
            ->orderBy('created_at', 'desc')
            ->get();

        $bundles = ProductBundling::where('is_active', true)
            ->with(['items.product.brand', 'items.product.images', 'items.variant'])
            ->orderBy('created_at', 'desc')
            ->take(8)
            ->get();

        foreach ($bundles as $bundle) {
            // Hitung total harga normal produk-produk di dalam bundling
            $totalProductPrice = 0;
            if ($bundle->items) {
                foreach ($bundle->items as $item) {
                    if ($item->variant) {
                        $totalProductPrice += (float) $item->variant->sell_price * $item->quantity;
                    } elseif ($item->product) {
                        $minPrice = $item->product->variants->where('status', true)->min('sell_price') ?? 0;
                        $totalProductPrice += (float) $minPrice * $item->quantity;
                    }
                }
            }

            // Secara default, harga coret adalah harga bundle itu sendiri
            $bundle->total_original = (float) $bundle->price;

            // Harga dasar Bundling adalah Harga Fix yang diinput Admin
            $bundlePrice = (float) $bundle->price;
            
            // Cek apakah Bundling ini di-override oleh Price Product Setting (PPS)
            $ppsPromo = \App\Services\StaticPromoService::forBundling($bundle, $bundlePrice);
            if ($ppsPromo) {
                // Potong diskon PPS dari Harga Fix Bundling
                $bundlePrice = \App\Services\StaticPromoService::discountedPrice($bundlePrice, $ppsPromo);
                $bundle->pps_label = $ppsPromo['label'];
                
                // Jika masuk PPS, harga coretnya ngambil ke total harga produk
                if ($totalProductPrice > 0) {
                    $bundle->total_original = $totalProductPrice;
                }
            }

            $bundle->total_price = $bundlePrice;
            $bundle->discount_percent = $bundle->total_original > 0
                ? round((($bundle->total_original - $bundle->total_price) / $bundle->total_original) * 100, 0)
                : 0;
            $bundle->thumbnail_url = $bundle->items->first()?->product?->thumbnail_url;
        }

        return view('frontend.homepages3', compact(
            'bestsellers',
            'recommended',
            'recommendedTotal',
            'featured',
            'categories',
            'brands',
            'banners',
            'homepageSections',
            'eventPopups',
            'notifications',
            'bundles'
        ));
    }


    public function homepages4()
    {
        $bestsellers = Product::where('deleted', false)
            ->where('best_seller', true)
            ->with(['brand', 'category', 'images', 'variants', 'tags'])
            ->take(10)
            ->get();

        $recommended = $this->excludeNewAndBestSeller(
            Product::where('deleted', false)->whereNotIn('id', $bestsellers->pluck('id'))
        )
            ->with(['brand', 'category', 'images', 'variants', 'tags'])
            ->take(10)
            ->get();

        $recommendedTotal = $this->excludeNewAndBestSeller(Product::where('deleted', false))->count();

        $specialSection = HomepageSection::where('section_key', 'like', '%spesial%')
            ->orWhere('section_key', 'like', '%special%')
            ->first();
            
        $featuredProductId = null;
        if ($specialSection && $specialSection->meta) {
            $meta = is_string($specialSection->meta) ? json_decode($specialSection->meta, true) : (array)$specialSection->meta;
            $featuredProductId = $meta['featured_product_id'] ?? null;
        }

        $featuredQuery = Product::where('deleted', false)
            ->with(['brand', 'category', 'images', 'variants', 'tags']);
            
        if ($featuredProductId) {
            $featured = $featuredQuery->where('id', $featuredProductId)->first();
        } else {
            $featured = $featuredQuery->where('is_new', true)->first();
        }

        $categories = ProductCategory::where('deleted', false)
            ->whereNull('parent_id')
            ->withCount('products')
            ->take(8)
            ->get();

        $brands = Brand::where('deleted', false)
            ->where('status', true)
            ->with(['products' => function ($q) {
                $q->where('deleted', false)
                  ->where('status', true)
                  ->with(['variants', 'images', 'brand', 'category'])
                  ->take(20);
            }])
            ->orderBy('sort_order', 'asc')
            ->get();

        foreach ($brands as $brand) {
            $brand->top_promo_products = $brand->products->map(function($product) {
                $validVariants = $product->variants->where('sell_price', '>', 0);
                $originalPrice = $validVariants->isNotEmpty() ? (float) $validVariants->min('sell_price') : (float) (0 ?? 0);
                $promo = \App\Services\StaticPromoService::forProduct($product, $originalPrice);
                $discountedPrice = \App\Services\StaticPromoService::discountedPrice($originalPrice, $promo);
                
                $discountPercent = $originalPrice > 0 ? (($originalPrice - $discountedPrice) / $originalPrice) * 100 : 0;
                $product->calculated_discount = $discountPercent;
                return $product;
            })->sortByDesc('calculated_discount')->take(3)->values();
        }

        $banners = Banner::where('is_active', true)
            ->where('deleted', false)
            ->with(['images' => fn($q) => $q->where('deleted', false)->orderBy('sort_order')])
            ->orderBy('sort_order', 'asc')
            ->get()
            ->groupBy('type');

        $homepageSections = HomepageSection::where('is_visible', true)
            ->orderBy('sort_order', 'asc')
            ->get();

        $eventPopups = Event::where('is_active', true)
            ->where('deleted', false)
            ->where('start_date', '<=', now())
            ->where('end_date', '>=', now())
            ->with('popups')
            ->get();

        $notifications = Notification::where('is_broadcast', true)
            ->orderBy('created_at', 'desc')
            ->get();

        $bundles = ProductBundling::where('is_active', true)
            ->with(['items.product.brand', 'items.product.images', 'items.variant'])
            ->orderBy('created_at', 'desc')
            ->take(8)
            ->get();

        foreach ($bundles as $bundle) {
            // Hitung total harga normal produk-produk di dalam bundling
            $totalProductPrice = 0;
            if ($bundle->items) {
                foreach ($bundle->items as $item) {
                    if ($item->variant) {
                        $totalProductPrice += (float) $item->variant->sell_price * $item->quantity;
                    } elseif ($item->product) {
                        $minPrice = $item->product->variants->where('status', true)->min('sell_price') ?? 0;
                        $totalProductPrice += (float) $minPrice * $item->quantity;
                    }
                }
            }

            // Secara default, harga coret adalah harga bundle itu sendiri
            $bundle->total_original = (float) $bundle->price;

            // Harga dasar Bundling adalah Harga Fix yang diinput Admin
            $bundlePrice = (float) $bundle->price;
            
            // Cek apakah Bundling ini di-override oleh Price Product Setting (PPS)
            $ppsPromo = \App\Services\StaticPromoService::forBundling($bundle, $bundlePrice);
            if ($ppsPromo) {
                // Potong diskon PPS dari Harga Fix Bundling
                $bundlePrice = \App\Services\StaticPromoService::discountedPrice($bundlePrice, $ppsPromo);
                $bundle->pps_label = $ppsPromo['label'];
                
                // Jika masuk PPS, harga coretnya ngambil ke total harga produk
                if ($totalProductPrice > 0) {
                    $bundle->total_original = $totalProductPrice;
                }
            }

            $bundle->total_price = $bundlePrice;
            $bundle->discount_percent = $bundle->total_original > 0
                ? round((($bundle->total_original - $bundle->total_price) / $bundle->total_original) * 100, 0)
                : 0;
            $bundle->thumbnail_url = $bundle->items->first()?->product?->thumbnail_url;
        }

        return view('frontend.homepages4', compact(
            'bestsellers',
            'recommended',
            'recommendedTotal',
            'featured',
            'categories',
            'brands',
            'banners',
            'homepageSections',
            'eventPopups',
            'notifications',
            'bundles'
        ));
    }


    public function homepages5()
    {
        $bestsellers = Product::where('deleted', false)
            ->where('best_seller', true)
            ->with(['brand', 'category', 'images', 'variants', 'tags'])
            ->take(10)
            ->get();

        $recommended = $this->excludeNewAndBestSeller(
            Product::where('deleted', false)->whereNotIn('id', $bestsellers->pluck('id'))
        )
            ->with(['brand', 'category', 'images', 'variants', 'tags'])
            ->take(10)
            ->get();

        $recommendedTotal = $this->excludeNewAndBestSeller(Product::where('deleted', false))->count();

        $specialSection = HomepageSection::where('section_key', 'like', '%spesial%')
            ->orWhere('section_key', 'like', '%special%')
            ->first();
            
        $featuredProductId = null;
        if ($specialSection && $specialSection->meta) {
            $meta = is_string($specialSection->meta) ? json_decode($specialSection->meta, true) : (array)$specialSection->meta;
            $featuredProductId = $meta['featured_product_id'] ?? null;
        }

        $featuredQuery = Product::where('deleted', false)
            ->with(['brand', 'category', 'images', 'variants', 'tags']);
            
        if ($featuredProductId) {
            $featured = $featuredQuery->where('id', $featuredProductId)->first();
        } else {
            $featured = $featuredQuery->where('is_new', true)->first();
        }

        $categories = ProductCategory::where('deleted', false)
            ->whereNull('parent_id')
            ->withCount('products')
            ->take(8)
            ->get();

        $brands = Brand::where('deleted', false)
            ->where('status', true)
            ->with(['products' => function ($q) {
                $q->where('deleted', false)
                  ->where('status', true)
                  ->with(['variants', 'images', 'brand', 'category'])
                  ->take(20);
            }])
            ->orderBy('sort_order', 'asc')
            ->get();

        foreach ($brands as $brand) {
            $brand->top_promo_products = $brand->products->map(function($product) {
                $validVariants = $product->variants->where('sell_price', '>', 0);
                $originalPrice = $validVariants->isNotEmpty() ? (float) $validVariants->min('sell_price') : (float) (0 ?? 0);
                $promo = \App\Services\StaticPromoService::forProduct($product, $originalPrice);
                $discountedPrice = \App\Services\StaticPromoService::discountedPrice($originalPrice, $promo);
                
                $discountPercent = $originalPrice > 0 ? (($originalPrice - $discountedPrice) / $originalPrice) * 100 : 0;
                $product->calculated_discount = $discountPercent;
                return $product;
            })->sortByDesc('calculated_discount')->take(3)->values();
        }

        $banners = Banner::where('is_active', true)
            ->where('deleted', false)
            ->with(['images' => fn($q) => $q->where('deleted', false)->orderBy('sort_order')])
            ->orderBy('sort_order', 'asc')
            ->get()
            ->groupBy('type');

        $homepageSections = HomepageSection::where('is_visible', true)
            ->orderBy('sort_order', 'asc')
            ->get();

        $eventPopups = Event::where('is_active', true)
            ->where('deleted', false)
            ->where('start_date', '<=', now())
            ->where('end_date', '>=', now())
            ->with('popups')
            ->get();

        $notifications = Notification::where('is_broadcast', true)
            ->orderBy('created_at', 'desc')
            ->get();

        $bundles = ProductBundling::where('is_active', true)
            ->with(['items.product.brand', 'items.product.images', 'items.variant'])
            ->orderBy('created_at', 'desc')
            ->take(8)
            ->get();

        foreach ($bundles as $bundle) {
            // Hitung total harga normal produk-produk di dalam bundling
            $totalProductPrice = 0;
            if ($bundle->items) {
                foreach ($bundle->items as $item) {
                    if ($item->variant) {
                        $totalProductPrice += (float) $item->variant->sell_price * $item->quantity;
                    } elseif ($item->product) {
                        $minPrice = $item->product->variants->where('status', true)->min('sell_price') ?? 0;
                        $totalProductPrice += (float) $minPrice * $item->quantity;
                    }
                }
            }

            // Secara default, harga coret adalah harga bundle itu sendiri
            $bundle->total_original = (float) $bundle->price;

            // Harga dasar Bundling adalah Harga Fix yang diinput Admin
            $bundlePrice = (float) $bundle->price;
            
            // Cek apakah Bundling ini di-override oleh Price Product Setting (PPS)
            $ppsPromo = \App\Services\StaticPromoService::forBundling($bundle, $bundlePrice);
            if ($ppsPromo) {
                // Potong diskon PPS dari Harga Fix Bundling
                $bundlePrice = \App\Services\StaticPromoService::discountedPrice($bundlePrice, $ppsPromo);
                $bundle->pps_label = $ppsPromo['label'];
                
                // Jika masuk PPS, harga coretnya ngambil ke total harga produk
                if ($totalProductPrice > 0) {
                    $bundle->total_original = $totalProductPrice;
                }
            }

            $bundle->total_price = $bundlePrice;
            $bundle->discount_percent = $bundle->total_original > 0
                ? round((($bundle->total_original - $bundle->total_price) / $bundle->total_original) * 100, 0)
                : 0;
            $bundle->thumbnail_url = $bundle->items->first()?->product?->thumbnail_url;
        }

        return view('frontend.homepages5', compact(
            'bestsellers',
            'recommended',
            'recommendedTotal',
            'featured',
            'categories',
            'brands',
            'banners',
            'homepageSections',
            'eventPopups',
            'notifications',
            'bundles'
        ));
    }


    public function homepages6()
    {
        $bestsellers = Product::where('deleted', false)
            ->where('best_seller', true)
            ->with(['brand', 'category', 'images', 'variants', 'tags'])
            ->take(10)
            ->get();

        $recommended = $this->excludeNewAndBestSeller(
            Product::where('deleted', false)->whereNotIn('id', $bestsellers->pluck('id'))
        )
            ->with(['brand', 'category', 'images', 'variants', 'tags'])
            ->take(10)
            ->get();

        $recommendedTotal = $this->excludeNewAndBestSeller(Product::where('deleted', false))->count();

        $specialSection = HomepageSection::where('section_key', 'like', '%spesial%')
            ->orWhere('section_key', 'like', '%special%')
            ->first();
            
        $featuredProductId = null;
        if ($specialSection && $specialSection->meta) {
            $meta = is_string($specialSection->meta) ? json_decode($specialSection->meta, true) : (array)$specialSection->meta;
            $featuredProductId = $meta['featured_product_id'] ?? null;
        }

        $featuredQuery = Product::where('deleted', false)
            ->with(['brand', 'category', 'images', 'variants', 'tags']);
            
        if ($featuredProductId) {
            $featured = $featuredQuery->where('id', $featuredProductId)->first();
        } else {
            $featured = $featuredQuery->where('is_new', true)->first();
        }

        $categories = ProductCategory::where('deleted', false)
            ->whereNull('parent_id')
            ->withCount('products')
            ->take(8)
            ->get();

        $brands = Brand::where('deleted', false)
            ->where('status', true)
            ->with(['products' => function ($q) {
                $q->where('deleted', false)
                  ->where('status', true)
                  ->with(['variants', 'images', 'brand', 'category'])
                  ->take(20);
            }])
            ->orderBy('sort_order', 'asc')
            ->get();

        foreach ($brands as $brand) {
            $brand->top_promo_products = $brand->products->map(function($product) {
                $validVariants = $product->variants->where('sell_price', '>', 0);
                $originalPrice = $validVariants->isNotEmpty() ? (float) $validVariants->min('sell_price') : (float) (0 ?? 0);
                $promo = \App\Services\StaticPromoService::forProduct($product, $originalPrice);
                $discountedPrice = \App\Services\StaticPromoService::discountedPrice($originalPrice, $promo);
                
                $discountPercent = $originalPrice > 0 ? (($originalPrice - $discountedPrice) / $originalPrice) * 100 : 0;
                $product->calculated_discount = $discountPercent;
                return $product;
            })->sortByDesc('calculated_discount')->take(3)->values();
        }

        $banners = Banner::where('is_active', true)
            ->where('deleted', false)
            ->with(['images' => fn($q) => $q->where('deleted', false)->orderBy('sort_order')])
            ->orderBy('sort_order', 'asc')
            ->get()
            ->groupBy('type');

        $homepageSections = HomepageSection::where('is_visible', true)
            ->orderBy('sort_order', 'asc')
            ->get();

        $eventPopups = Event::where('is_active', true)
            ->where('deleted', false)
            ->where('start_date', '<=', now())
            ->where('end_date', '>=', now())
            ->with('popups')
            ->get();

        $notifications = Notification::where('is_broadcast', true)
            ->orderBy('created_at', 'desc')
            ->get();

        $bundles = ProductBundling::where('is_active', true)
            ->with(['items.product.brand', 'items.product.images', 'items.variant'])
            ->orderBy('created_at', 'desc')
            ->take(8)
            ->get();

        foreach ($bundles as $bundle) {
            // Hitung total harga normal produk-produk di dalam bundling
            $totalProductPrice = 0;
            if ($bundle->items) {
                foreach ($bundle->items as $item) {
                    if ($item->variant) {
                        $totalProductPrice += (float) $item->variant->sell_price * $item->quantity;
                    } elseif ($item->product) {
                        $minPrice = $item->product->variants->where('status', true)->min('sell_price') ?? 0;
                        $totalProductPrice += (float) $minPrice * $item->quantity;
                    }
                }
            }

            // Secara default, harga coret adalah harga bundle itu sendiri
            $bundle->total_original = (float) $bundle->price;

            // Harga dasar Bundling adalah Harga Fix yang diinput Admin
            $bundlePrice = (float) $bundle->price;
            
            // Cek apakah Bundling ini di-override oleh Price Product Setting (PPS)
            $ppsPromo = \App\Services\StaticPromoService::forBundling($bundle, $bundlePrice);
            if ($ppsPromo) {
                // Potong diskon PPS dari Harga Fix Bundling
                $bundlePrice = \App\Services\StaticPromoService::discountedPrice($bundlePrice, $ppsPromo);
                $bundle->pps_label = $ppsPromo['label'];
                
                // Jika masuk PPS, harga coretnya ngambil ke total harga produk
                if ($totalProductPrice > 0) {
                    $bundle->total_original = $totalProductPrice;
                }
            }

            $bundle->total_price = $bundlePrice;
            $bundle->discount_percent = $bundle->total_original > 0
                ? round((($bundle->total_original - $bundle->total_price) / $bundle->total_original) * 100, 0)
                : 0;
            $bundle->thumbnail_url = $bundle->items->first()?->product?->thumbnail_url;
        }

        return view('frontend.homepages6', compact(
            'bestsellers',
            'recommended',
            'recommendedTotal',
            'featured',
            'categories',
            'brands',
            'banners',
            'homepageSections',
            'eventPopups',
            'notifications',
            'bundles'
        ));
    }


    public function loadMore(Request $request)
    {
        $offset = (int) $request->query('offset', 10);
        $limit = (int) $request->query('limit', 10);

        $homepageSections = HomepageSection::where('is_visible', true)
            ->orderBy('sort_order', 'asc')
            ->get();
        $rekomendasiSection = $homepageSections->first(function ($s) {
            return in_array($s->section_key, ['rekomendasi', 'recommended'])
                || str_contains(strtolower($s->section_key), 'rekomendasi')
                || str_contains(strtolower($s->section_key), 'recommend');
        });
        $rekomendasiMeta = $rekomendasiSection && is_array($rekomendasiSection->meta)
            ? $rekomendasiSection->meta
            : (is_string($rekomendasiSection?->meta) ? json_decode($rekomendasiSection->meta, true) : []);
        $selectedRekomendasiIds = $rekomendasiMeta['selected_products'] ?? [];

        if (!empty($selectedRekomendasiIds) && is_array($selectedRekomendasiIds)) {
            $products = $this->excludeNewAndBestSeller(
                Product::where('deleted', false)->whereIn('id', $selectedRekomendasiIds)
            )
                ->with(['brand', 'category', 'images', 'variants', 'tags'])
                ->get()
                ->sortBy(function($p) use ($selectedRekomendasiIds) {
                    return array_search($p->id, $selectedRekomendasiIds);
                })
                ->slice($offset, $limit)
                ->values();
        } else {
            $query = $this->excludeNewAndBestSeller(
                Product::where('deleted', false)
                    ->where(function ($q) {
                        $q->where('is_bundle', false)
                          ->orWhereNull('is_bundle');
                    })
            );

            if ($request->query('sort')) {
                $query->orderByRaw($this->getSortExpression($request->query('sort')));
            }

            $products = $query
                ->with(['brand', 'category', 'images', 'variants', 'tags'])
                ->skip($offset)
                ->take($limit)
                ->get();
        }

        $html = '';
        foreach ($products as $product) {
            $html .= view('frontend.components.product-card-dynamic', ['product' => $product])->render();
        }

        return response()->json([
            'html' => $html,
            'count' => $products->count(),
        ]);
    }

    private function getSortExpression(?string $sort): string
    {
        $minPriceSubquery = '(SELECT CAST(MIN(sell_price) AS numeric) FROM product_variants WHERE product_id = products.id AND status = true AND deleted = false AND sell_price > 0)';
        return match ($sort) {
            'price_asc' => 'CASE WHEN ' . $minPriceSubquery . ' IS NULL OR ' . $minPriceSubquery . ' <= 0 THEN 999999999999 ELSE ' . $minPriceSubquery . ' END ASC',
            'price_desc' => 'COALESCE(' . $minPriceSubquery . ', 0) DESC',
            'newest' => 'created_at DESC',
            'oldest' => 'created_at ASC',
            'name_asc' => 'name ASC',
            'name_desc' => 'name DESC',
            default => 'created_at DESC',
        };
    }
}

