<?php

namespace App\Http\Controllers;
use League\Csv\Reader;
use League\Csv\Statement;
use Illuminate\Http\Request;
use App\Models\ProductModel;
use App\Models\ProductFeatureModel;
use App\Models\ProductVariantModel;
use App\Models\BrandModel;
use App\Models\CategoryModel;
use App\Models\UploadModel;
use App\Models\UsersDiscountModel;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;
use Auth;

class ProductController extends Controller
{
    public function uploadDescriptionImage(Request $request)
    {
        $request->validate([
            'image' => 'required|file|image|max:5120',
        ]);

        $path = $request->file('image')->store('products/descriptions', 'public');

        return response()->json([
            'code' => 200,
            'success' => true,
            'message' => 'Image uploaded successfully.',
            'data' => [
                'path' => $path,
                'url' => Storage::disk('public')->url($path),
            ],
        ], 200);
    }

    //upload product banner
    public function uploadBanner(Request $request, int $variant)
    {
        // Accept banners[], banner[] (array), or banner (single)
        $request->validate([
            'banners'    => 'nullable|array',
            'banners.*'  => 'file|mimes:jpg,jpeg,png,webp,avif,gif|max:61440',
            'banner'     => 'nullable', // can be array or single file
            'banner.*'   => 'file|mimes:jpg,jpeg,png,webp,avif,gif|max:61440',
        ]);

        $variant = ProductVariantModel::findOrFail($variant);

        // Normalize to an array of files
        $files = [];
        if ($request->hasFile('banners')) {
            $files = $request->file('banners');          // banners[]
        } elseif ($request->hasFile('banner')) {
            $b = $request->file('banner');               // banner[] or banner
            $files = is_array($b) ? $b : [$b];
        }

        if (empty($files)) {
            return response()->json([
                'message' => 'No files received. Use "banners[]", "banner[]", or "banner".',
            ], 422);
        }

        DB::beginTransaction();
        try {
            $newIds = [];

            foreach ($files as $file) {
                $ext      = strtolower($file->getClientOriginalExtension());
                $origName = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
                $base     = Str::slug($origName) ?: 'banner';
                $filename = $base . '_' . now()->format('Ymd_His') . '_' . Str::random(6) . '.' . $ext;

                // Save to: storage/app/public/upload/product_banner/{filename}
                $path = $file->storeAs('upload/product_banner', $filename, 'public');
                // If you need a public URL at runtime, compute it with:
                // $url = Storage::disk('public')->url($path);

                // 🔧 EXACT INSERT YOU ASKED FOR (matches your schema)
                $upload = UploadModel::create([
                    'type'      => 'image',
                    'file_path' => $path,
                    'size'      => (int) round($file->getSize() / 1024), // KB
                    'alt_text'  => $filename,
                ]);

                $newIds[] = (int) $upload->id;
            }

            // Merge into CSV field on the VARIANT
            $existing = array_filter(array_map('intval', explode(',', (string) $variant->banner_id)));
            $all      = array_values(array_unique(array_merge($existing, $newIds)));

            $variant->banner_id = implode(',', $all);
            $variant->save();

            DB::commit();

            // Fetch all banners with full URL and all data
            $allBanners = UploadModel::whereIn('id', $all)
                ->get(['id', 'file_path', 'type', 'size', 'alt_text'])
                ->map(function ($upload) {
                    $fullUrl = Storage::disk('public')->url($upload->file_path);
                    return [
                        'id'        => $upload->id,
                        'file_path' => $fullUrl,
                        'type'      => $upload->type,
                        'size'      => $upload->size,
                        'alt_text'  => $upload->alt_text,
                    ];
                });

            return response()->json([
                'message'        => 'Variant banners uploaded successfully.',
                'variant_id'     => $variant->id,
                'new_upload_ids' => $newIds,
                'all_banner_ids' => $allBanners,  // Return all banner data
                // 'new_banners'    => $allBanners->whereIn('id', $newIds),  // Only new banners
            ], 201);

        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Failed to upload variant banners.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }
    //upload product photos
    public function uploadPhotos(Request $request, int $variant)
    {
        // Accept photos[], photo[] (array), or photo (single)
        $request->validate([
            'photos'    => 'nullable|array',
            'photos.*'  => 'file|mimes:jpg,jpeg,png,webp,avif,gif|max:61440',

            'photo'     => 'nullable',  // can be array or single
            'photo.*'   => 'file|mimes:jpg,jpeg,png,webp,avif,gif|max:61440',
        ]);

        $variant = ProductVariantModel::findOrFail($variant);

        // Normalize files
        $files = [];
        if ($request->hasFile('photos')) {
            $files = $request->file('photos');              // photos[]
        } elseif ($request->hasFile('photo')) {
            $p = $request->file('photo');                   // photo[] or photo
            $files = is_array($p) ? $p : [$p];
        }

        if (empty($files)) {
            return response()->json([
                'message' => 'No files received. Use "photos[]", "photo[]", or "photo".',
            ], 422);
        }

        DB::beginTransaction();
        try {
            $variantId = (int) $variant->id;

            // Find current max sequence for this variant based on file_path like "upload/products/{variantId}-<n>.<ext>"
            $existingPaths = UploadModel::where('file_path', 'like', "upload/products/{$variantId}-%")->pluck('file_path')->all();

            $maxSeq = 0;
            foreach ($existingPaths as $p) {
                if (preg_match("#^upload/products/{$variantId}-(\d+)\.[A-Za-z0-9]+$#i", $p, $m)) {
                    $num = (int) $m[1];
                    if ($num > $maxSeq) $maxSeq = $num;
                }
            }

            $newIds   = [];
            $newPaths = [];
            $seq      = $maxSeq;

            foreach ($files as $file) {
                // Normalize extension
                $ext = strtolower($file->getClientOriginalExtension());
                if ($ext === 'jpeg') $ext = 'jpg';

                // Increment sequence and ensure uniqueness in storage
                do {
                    $seq++;
                    $filename = "{$variantId}-{$seq}.{$ext}";
                    $relativePath = "upload/products/{$filename}";
                } while (Storage::disk('public')->exists($relativePath));

                // Save to storage/app/public/upload/products/{variantId}-{seq}.{ext}
                $stored = $file->storeAs('upload/products', "{$variantId}-{$seq}.{$ext}", 'public');

                // Persist upload row
                $upload = UploadModel::create([
                    'type'      => 'image',
                    'file_path' => $stored,                        // e.g., upload/products/2-3.jpg
                    'size'      => (int) round($file->getSize() / 1024), // KB
                    'alt_text'  => "{$variantId}-{$seq}.{$ext}",
                ]);

                $newIds[]   = (int) $upload->id;
                $newPaths[] = $stored; // save the exact DB path requested (upload/products/2-1.jpg)
            }

            // Merge upload IDs into variant->photo_id (CSV of IDs)
            $existingIds = array_filter(array_map('intval', explode(',', (string) $variant->photo_id)));
            $allIds = array_values(array_unique(array_merge($existingIds, $newIds)));
            $variant->photo_id = implode(',', $allIds);
            $variant->save();

            DB::commit();

            // Build ALL photo URLs for this variant (sorted by numeric sequence after "-")
            $allUploads = UploadModel::whereIn('id', $allIds)->get(['id', 'file_path', 'type', 'size', 'alt_text']);

            // Sort by the number after "{variantId}-"
            $sortedAll = $allUploads->sortBy(function ($u) use ($variantId) {
                if (preg_match("#^upload/products/{$variantId}-(\d+)\.#i", $u->file_path, $m)) {
                    return (int) $m[1];
                }
                return PHP_INT_MAX;
            })->values();

            // Format response data
            $allPhotosData = $sortedAll->map(function ($upload) {
                $fullUrl = Storage::disk('public')->url($upload->file_path);
                return [
                    'id'        => $upload->id,
                    'file_path' => $fullUrl,
                    'type'      => $upload->type,
                    'size'      => $upload->size,
                    'alt_text'  => $upload->alt_text,
                ];
            });

            return response()->json([
                'message'        => 'Variant photos uploaded successfully.',
                'variant_id'     => $variantId,
                'new_upload_ids' => $newIds,
                'all_photos_ids' => $allPhotosData, // All photos data in the format you requested
            ], 201);

        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Failed to upload variant photos.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    public function upload3dFile(Request $request, int $variant)
    {
        $request->validate([
            'file'      => $this->glbUploadRules('required_without:glb_model'),
            'glb_model' => $this->glbUploadRules('required_without:file'),
        ]);

        $variant = ProductVariantModel::findOrFail($variant);
        $file = $request->file('file') ?? $request->file('glb_model');

        if (!$file) {
            return response()->json([
                'message' => 'No file received. Use "file" or "glb_model" field.',
            ], 422);
        }

        DB::beginTransaction();
        try {
            $ext = 'glb';
            $origName = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
            $base = Str::slug($origName) ?: 'model';
            $filename = $base . '_' . now()->format('Ymd_His') . '_' . Str::random(6) . '.' . $ext;
            $path = $file->storeAs('upload/product_3d', $filename, 'public');

            $upload = UploadModel::create([
                'type'      => '3d_model',
                'file_path' => $path,
                'size'      => (int) round($file->getSize() / 1024),
                'alt_text'  => $filename,
            ]);

            $this->deleteUploadRecord($variant->{'3d_file'} ? (int) $variant->{'3d_file'} : null);

            $variant->{'3d_file'} = $upload->id;
            $variant->save();

            DB::commit();

            return response()->json([
                'message'    => '3D file uploaded successfully.',
                'variant_id' => $variant->id,
                '3d_file'    => [
                    'id'  => $upload->id,
                    'url' => Storage::disk('public')->url($path),
                ],
            ], 201);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Failed to upload 3D file.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    public function upload3dPlaceholder(Request $request, int $variant)
    {
        $request->validate([
            'file' => 'required_without:placeholder|file|mimes:jpg,jpeg,png,webp|max:10240',
            'placeholder' => 'required_without:file|file|mimes:jpg,jpeg,png,webp|max:10240',
        ]);

        $variant = ProductVariantModel::findOrFail($variant);
        $file = $request->file('file') ?? $request->file('placeholder');

        if (!$file) {
            return response()->json([
                'message' => 'No file received. Use "file" or "placeholder" field.',
            ], 422);
        }

        DB::beginTransaction();
        try {
            $ext = strtolower($file->getClientOriginalExtension());
            if ($ext === 'jpeg') {
                $ext = 'jpg';
            }
            $origName = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
            $base = Str::slug($origName) ?: 'placeholder';
            $filename = $base . '_' . now()->format('Ymd_His') . '_' . Str::random(6) . '.' . $ext;
            $path = $file->storeAs('upload/product_3d_placeholder', $filename, 'public');

            $upload = UploadModel::create([
                'type'      => 'image',
                'file_path' => $path,
                'size'      => (int) round($file->getSize() / 1024),
                'alt_text'  => $filename,
            ]);

            $this->deleteUploadRecord($variant->{'3d_placeholder'} ? (int) $variant->{'3d_placeholder'} : null);

            $variant->{'3d_placeholder'} = $upload->id;
            $variant->save();

            DB::commit();

            return response()->json([
                'message'         => '3D placeholder uploaded successfully.',
                'variant_id'      => $variant->id,
                '3d_placeholder'  => [
                    'id'  => $upload->id,
                    'url' => Storage::disk('public')->url($path),
                ],
            ], 201);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Failed to upload 3D placeholder.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    // Created
    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string',
            'brand_id' => 'required|integer|exists:t_brands,id',
            'category_id' => 'required|integer|exists:t_categories,id',
            'slug' => 'required|string|unique:t_products,slug',
            'description' => 'required|string',
            'is_active' => 'required|boolean',
            'is_ecommerce' => 'required|boolean',
            'meta_title' => 'nullable|string|max:255',
            'meta_description' => 'nullable|string|max:1000',
            'meta_keywords' => 'nullable|string|max:2000',
            'canonical_url' => 'nullable|url|max:2048',
            'og_title' => 'nullable|string|max:255',
            'og_description' => 'nullable|string|max:1000',
            'og_image' => 'nullable|url|max:2048',
            // Validate product features
            'features' => 'nullable|array',
            'features.*.feature_name' => 'required_with:features|string',
            'features.*.is_filterable' => 'nullable|boolean',
            // Validate product variants
            'variants' => 'nullable|array',
            'variants.*.photo_id' => 'nullable|integer|exists:t_uploads,id',  // Optional photo
            'variants.*.min_qty' => 'nullable|integer|min:1',
            'variants.*.is_cod' => 'nullable|boolean',  // Optional COD flag
            'variants.*.is_ecommerce' => 'nullable|boolean', // false = enquiry-only for this variant
            'variants.*.weight' => 'nullable|numeric', // Optional weight
            'variants.*.description' => 'nullable|string', // Optional description
            'variants.*.variant_type' => 'required_with:variants|string',
            'variants.*.variant_value' => 'required_with:variants|string',
            'variants.*.light_option' => 'nullable|in:with,without',
            'variants.*.regular_price' => 'required_with:variants|numeric',
            // 'variants.*.selling_price' => 'required_with:variants|numeric',
            // 'variants.*.sales_price_vendor' => 'required_with:variants|numeric',
            'variants.*.customer_discount' => 'nullable|numeric',
            'variants.*.dealer_discount' => 'nullable|numeric',
            'variants.*.architect_discount' => 'nullable|numeric',
            'variants.*.hsn' => 'required_with:variants|string',
            'variants.*.regular_tax' => 'required_with:variants|numeric',
            'variants.*.selling_tax' => 'required_with:variants|numeric',
            'variants.*.video_url' => 'nullable|string',
            'variants.*.product_pdf' => 'nullable|string',
        ]);

        $product = ProductModel::create([
            'name' => $request->input('name'),
            'brand_id' => $request->input('brand_id'),
            'category_id' => $request->input('category_id'),
            'slug' => $request->input('slug'),
            'description' => $request->input('description'),
            'is_active' => $request->input('is_active'),
            'is_ecommerce' => $request->input('is_ecommerce'),
            'meta_title' => $this->nullableString($request->input('meta_title')),
            'meta_description' => $this->nullableString($request->input('meta_description')),
            'meta_keywords' => $this->nullableString($request->input('meta_keywords')),
            'canonical_url' => $this->nullableString($request->input('canonical_url')),
            'og_title' => $this->nullableString($request->input('og_title')),
            'og_description' => $this->nullableString($request->input('og_description')),
            'og_image' => $this->nullableString($request->input('og_image')),
        ]);

        // Add product features
        if ($request->has('features') && is_array($request->input('features'))) {
            foreach ($request->input('features') as $feature) {
                ProductFeatureModel::create([
                    'product_id' => $product->id,
                    'feature_name' => $feature['feature_name'],
                    'feature_value' => $feature['feature_value'],
                    'is_filterable' => $feature['is_filterable'] ?? false,
                ]);
            }
        }

        // Add product variants
        if ($request->has('variants') && is_array($request->input('variants'))) {
            foreach ($request->input('variants') as $variant) {
                $createdVariant = ProductVariantModel::create([
                    'product_id' => $product->id,
                    'photo_id' => $variant['photo_id'] ?? null,
                    'min_qty' => $variant['min_qty'] ?? 1,
                    'is_cod' => $variant['is_cod'] ?? true,  // Default true if not provided
                    'is_ecommerce' => $variant['is_ecommerce'] ?? true, // false = enquiry-only colour/option
                    'weight' => $variant['weight'] ?? null,
                    'description' => $variant['description'] ?? null,
                    'variant_type' => $variant['variant_type'],
                    'variant_value' => $variant['variant_value'],
                    'light_option' => $this->lightOption($variant['light_option'] ?? null),
                    'regular_price' => $variant['regular_price'],
                    'customer_discount' => $variant['customer_discount'] ?? null,
                    'dealer_discount' => $variant['dealer_discount'] ?? null,
                    'architect_discount' => $variant['architect_discount'] ?? null,
                    'hsn' => $variant['hsn'],
                    'regular_tax' => $variant['regular_tax'],
                    'selling_tax' => $variant['selling_tax'],
                    'video_url' => $variant['video_url'],
                    'product_pdf' => $variant['product_pdf'],
                ]);

                // Collect the variants to return in the response
                $variants[] = [
                    'id' => $createdVariant->id,
                    'variant_type' => $createdVariant->variant_type,
                    'variant_value' => $createdVariant->variant_value,
                    'light_option' => $createdVariant->light_option,
                    'hsn' => $createdVariant->hsn,
                ];
            }
        }

        // Prepare product response
        $product->variants = $variants;

        unset($product['id'], $product['created_at'], $product['updated_at']);

        return response()->json(['message' => 'Product created successfully!', 'data' => $product], 201);
    }

    public function index(Request $request, $id = null)
    {
        try {

            $token = $request->bearerToken();
            $user = null;

            if ($token) {
                $user = Auth::guard('sanctum')->user();
            }

            if ($user) {
                $userId = $user->id;
                $userRole = $user->role;
            } else {
                $userId = 0;
                $userRole = "customer";
            }

            /* ----------  SINGLE PRODUCT  ---------- */
            if ($id) {
                $product = ProductModel::with([
                    'brand:id,name',
                    'category:id,name',
                    'features:id,product_id,feature_name,feature_value,is_filterable',
                    'variants:id,product_id,photo_id,banner_id,variant_type,min_qty,is_cod,is_ecommerce,weight,description,variant_value,light_option,discount_price,regular_price,hsn,regular_tax,selling_tax,video_url,product_pdf,3d_file,3d_placeholder,customer_discount,dealer_discount,architect_discount'
                ])
                    ->when(is_numeric($id), function ($query) use ($id) {
                        $query->where('id', $id);
                    }, function ($query) use ($id) {
                        $query->where('slug', $id);
                    })
                    ->firstOrFail();

                // $user = auth()->user();

                /* --- main images --- */
                $uploadIds = $product->image ? explode(',', $product->image) : [];
                $uploads   = UploadModel::whereIn('id', $uploadIds)->pluck('file_path', 'id');
                $product->image = array_map(fn($uid) => $uploads[$uid] ?? null, $uploadIds);

                /* --- variants: compute selling_price & file_urls --- */
                $product->variants = $product->variants->map(function ($variant) use ($userId, $userRole) {

                    /* 1. discount */
                    $discount = 0;
                    // if ($user) {
                        $userDiscount = UsersDiscountModel::where('user_id', $userId)
                            ->where('product_variant_id', $variant->id)
                            ->first();
                        $discount = $userDiscount?->discount
                            ?? match ($userRole) {
                                'customer'  => $variant->customer_discount,
                                'dealer'    => $variant->dealer_discount,
                                'architect' => $variant->architect_discount,
                                default     => 0,
                            };
                    // }

                    /* 2. selling price */
                    $regularPrice = $variant->regular_price;
                    $data = $variant->toArray();
                    $data['selling_price'] = round($regularPrice - ($regularPrice * ($discount / 100)), 0);

                    /* 3. images */
                    $fileUrls = [];
                    $fileAlts = [];
                    if (!empty($data['photo_id'])) {
                        $ids  = array_values(array_filter(array_map('intval', explode(',', $data['photo_id']))));
                        $rows = UploadModel::whereIn('id', $ids)
                            ->get(['id','file_path','alt_text'])
                            ->keyBy('id');

                        // build URLs in the same order as $ids
                        foreach ($ids as $imgId) {
                            if (isset($rows[$imgId])) {
                                $fileUrls[] = Storage::disk('public')->url($rows[$imgId]->file_path);
                                $fileAlts[] = $this->publicImageAlt($rows[$imgId]->alt_text);
                            }
                        }
                    }
                    $data['file_urls'] = $fileUrls;
                    $data['file_alts'] = $fileAlts;

                    $bannerUrls = [];
                    $bannerAlts = [];
                    if (!empty($data['banner_id'])) {
                        $bids  = array_values(array_filter(array_map('intval', explode(',', $data['banner_id']))));
                        $brows = UploadModel::whereIn('id', $bids)
                            ->get(['id','file_path','alt_text'])
                            ->keyBy('id');
                        
                        // Define the order you want the banners to appear in
                        $bannerOrder = [
                            'ProductPage_Main'   => 1,
                            'ProductPage_BLDC'   => 2,
                            'ProductPage_Scan'   => 3,
                            'ProductPage_Color'  => 4,
                            'Unknown'            => 5 // 'Unknown' goes to the last
                        ];

                        // Convert collection to array for sorting
                        $browsArray = $brows->toArray();

                        // Sort banners based on the desired order
                        usort($browsArray, function($a, $b) use ($bannerOrder) {
                            // Extract the product page type from the file path
                            $aType = $this->getBannerType($a['file_path']);
                            $bType = $this->getBannerType($b['file_path']);
                            
                            // Compare their order value based on predefined $bannerOrder
                            return $bannerOrder[$aType] <=> $bannerOrder[$bType];
                        });

                        // Map the sorted file paths to URLs
                        foreach ($browsArray as $banner) {
                            $bannerUrls[] = Storage::disk('public')->url($banner['file_path']);
                            $bannerAlts[] = $this->publicImageAlt($banner['alt_text'] ?? null);
                        }
                    }
                    $data['banner_urls'] = $bannerUrls;
                    $data['banner_alts'] = $bannerAlts;

                    $this->resolveVariant3dForPublic($data);

                    /* 5. hide raw CSV & discount cols (do this ONCE) */
                    unset(
                        $data['photo_id'],
                        $data['banner_id'],
                        $data['customer_discount'],
                        $data['dealer_discount'],
                        $data['architect_discount']
                    );

                    return $data;
                });

                $response = [
                    'brand'    => $product->brand?->name,
                    'category' => $product->category?->name,
                    'features' => $product->features,
                    'variants' => $product->variants,
                ] + $product->toArray();

                return response()->json([
                    'success' => true,
                    'message' => 'Product details fetched successfully!',
                    'data'    => collect($response)
                        ->except(['brand_id', 'category_id', 'created_at', 'updated_at']),
                ], 200);
            }

            /* ---------- MULTIPLE PRODUCTS ---------- */
            $searchProduct  = $request->input('search_product');
            $searchBrand    = $request->input('search_brand');
            $searchCategory = $request->input('search_category');
            $isActive       = $request->input('is_active');
            $limit          = $request->input('limit', 10);
            $offset         = $request->input('offset', 0);
            $variantType    = $request->input('variant_type');

            // NEW: order by selling price
            $orderPriceRaw  = $request->input('order_price'); // e.g. "Ascending" / "Descending"
            $orderPrice     = strtolower(trim((string) $orderPriceRaw)); // "ascending"/"descending"/"asc"/"desc"

            // --- parsed filters for per-product variant trimming ---
            $minPrice = (float) $request->input('min_priceFilter', 0);
            $maxPrice = (float) $request->input('max_priceFilter', 0);
            $applyPrice = ($minPrice > 0 || $maxPrice > 0);
            $low  = max(0, $minPrice);
            $high = ($maxPrice > 0) ? $maxPrice : INF;

            $colorCsv   = $request->input('color');
            $colorsArr  = array_values(array_filter(array_map('trim', explode(',', (string)$colorCsv))));
            $applyColor = !empty($colorsArr);

            $sweepCsv   = $request->input('sweep_size'); // or you can standardize key to 'sweep_size'
            $sweepSizes = array_values(array_filter(array_map('trim', explode(',', (string)$sweepCsv))));
            $applySweep = !empty($sweepSizes);



            $query = ProductModel::with([
                'brand:id,name',
                'category:id,name',
                'features:id,product_id,feature_name,feature_value,is_filterable',
                'variants:id,product_id,photo_id,banner_id,variant_type,min_qty,is_cod,is_ecommerce,weight,description,variant_value,light_option,discount_price,regular_price,hsn,regular_tax,selling_tax,video_url,product_pdf,3d_file,3d_placeholder,customer_discount,dealer_discount,architect_discount'
            ])->where('is_active', '!=', 0);

            /* --- filters --- */
            if ($searchProduct) {
                $names = explode(',', $searchProduct);
                $query->where(fn($q) => collect($names)->each(fn($n) => $q->orWhere('name', 'LIKE', '%' . trim($n) . '%')));
            }
            if ($searchBrand) {
                $brands = explode(',', $searchBrand);
                $query->whereHas('brand', fn($q) => collect($brands)->each(fn($b) => $q->orWhere('name', 'LIKE', '%' . trim($b) . '%')));
            }
            if ($searchCategory) {
                $cats = array_filter(array_map('trim', explode(',', $searchCategory)));
                $query->whereHas('category', fn($q) => $q->where(function ($q2) use ($cats) {
                    foreach ($cats as $c) $q2->orWhere('name', 'LIKE', "%{$c}%");
                }));
            }
            if (!is_null($isActive)) $query->where('is_active', $isActive);
            if ($variantType) $query->whereHas('variants', fn($q) => $q->where('variant_type', $variantType));

            /** Price range filter (based on variants.regular_price)
             *  Defaults: min=0, max=“highest” (i.e., no upper cap) when not provided.
             *  Only applied if either bound is non-zero.
             */
            $minPrice = (float) $request->input('min_priceFilter', 0);
            $maxPrice = (float) $request->input('max_priceFilter', 0);

            if ($minPrice > 0 || $maxPrice > 0) {
                $low  = max(0, $minPrice);
                $high = ($maxPrice > 0) ? $maxPrice : 999999999; // effectively "highest price"
                $query->whereHas('variants', function ($q) use ($low, $high) {
                    $q->whereBetween('regular_price', [$low, $high]);
                });
            }

            /* Color filter */
            $colorCsv = $request->input('color');
            if (!empty($colorCsv)) {
                $colors = array_filter(array_map('trim', explode(',', $colorCsv)));
                if (!empty($colors)) {
                    $query->whereHas('variants', function ($q) use ($colors) {
                        $q->where('variant_type', 'color')
                        ->whereIn('variant_value', $colors);
                    });
                }
            }

            /** Sweep Size filter
             * Expecting: "Sweep Size": "1320mm,1200mm"
             * Matches products that have a feature with
             * feature_name = 'Sweep Size' AND feature_value IN (...)
             */
            if ($applySweep) {
                $query->whereHas('features', function ($q) use ($sweepSizes) {
                    $q->where('feature_name', 'Sweep Size')
                    ->whereIn('feature_value', $sweepSizes);
                });
            }

            $totalRecords = $query->count();
            $products     = $query->offset($offset)->limit($limit)->get();

            /* --- image helper --- */
            $allImageIds = $products->flatMap(fn($p) => explode(',', $p->image ?? ''))->unique()->filter();
            $uploads     = UploadModel::whereIn('id', $allImageIds)->pluck('file_path', 'id');

            /* --- transform products --- */
            $products = $products->map(function ($prod) use ($uploads, $userId, $userRole, $applyPrice, $low, $high, $applyColor, $colorsArr) {
                $image = array_map(fn($uid) => $uploads[$uid] ?? null, explode(',', $prod->image ?? ''));

                // ---- NEW: trim variants to match filters (color/price) before mapping ----
                $trimmedVariants = ($prod->variants ?? collect())->filter(function ($variant) use ($applyPrice, $low, $high, $applyColor, $colorsArr) {
                    // Price check (if applied)
                    if ($applyPrice) {
                        $rp = (float) $variant->regular_price;
                        if (!($rp >= $low && $rp <= $high)) return false;
                    }
                    // Color check (if applied)
                    if ($applyColor) {
                        if (strtolower($variant->variant_type) !== 'color') return false;
                        // Case-insensitive match on variant_value
                        return in_array($variant->variant_value, $colorsArr, true);
                    }
                    return true; // no color filter; passes
                })->values();

                // $variants = $prod->variants->map(function ($variant) {
                $variants = $trimmedVariants ->map(function ($variant) use ($userId, $userRole) {
                    //$user = auth()->user();
                    $discount = 0;
                    // if ($user) {
                        $discount = UsersDiscountModel::where('user_id', $userId)
                            ->where('product_variant_id', $variant->id)
                            ->value('discount')
                            ?? match ($userRole) {
                                'customer' => $variant->customer_discount,
                                'dealer' => $variant->dealer_discount,
                                'architect' => $variant->architect_discount,
                                default => 0,
                            };
                    // }
                    // Calculate selling price
                    $regularPrice = $variant->regular_price;
                    $data = $variant->toArray();
                    $data['selling_price'] = number_format($regularPrice - ($regularPrice * ($discount / 100)), 0);
                    
                    // Process images
                    $fileUrls = [];
                    $fileAlts = [];
                    if (!empty($data['photo_id'])) {
                        $ids  = array_values(array_filter(array_map('intval', explode(',', $data['photo_id']))));
                        $rows = UploadModel::whereIn('id', $ids)
                            ->get(['id','file_path','alt_text'])
                            ->keyBy('id');

                        // build URLs in the same order as $ids
                        foreach ($ids as $imgId) {
                            if (isset($rows[$imgId])) {
                                $fileUrls[] = Storage::disk('public')->url($rows[$imgId]->file_path);
                                $fileAlts[] = $this->publicImageAlt($rows[$imgId]->alt_text);
                            }
                        }
                    }
                    $data['file_urls'] = $fileUrls;
                    $data['file_alts'] = $fileAlts;

                    /* 4. banners (ordered by banner_id CSV) */
                    $bannerUrls = [];
                    $bannerAlts = [];
                    if (!empty($data['banner_id'])) {
                        $bids  = array_values(array_filter(array_map('intval', explode(',', $data['banner_id']))));
                        $brows = UploadModel::whereIn('id', $bids)
                            ->get(['id','file_path','alt_text'])
                            ->keyBy('id');

                        foreach ($bids as $bid) {
                            if (isset($brows[$bid])) {
                                $bannerUrls[] = Storage::disk('public')->url($brows[$bid]->file_path);
                                $bannerAlts[] = $this->publicImageAlt($brows[$bid]->alt_text);
                            }
                        }
                    }
                    $data['banner_urls'] = $bannerUrls;
                    $data['banner_alts'] = $bannerAlts;

                    $this->resolveVariant3dForPublic($data);

                    /* 5. Clean-up and hide raw CSV & discount cols */
                    unset(
                        $data['photo_id'],
                        $data['banner_id'],
                        $data['customer_discount'],
                        $data['dealer_discount'],
                        $data['architect_discount']
                    );

                    
                    return $data;
                });
                $brand = $prod->brand?->name;
                $category = $prod->category?->name;
                $features = $prod->features instanceof \Illuminate\Support\Collection
                    ? $prod->features->toArray()
                    : $prod->features;

                return [
                    'id' => $prod->id,
                    'slug' => $prod->slug,
                    'name' => $prod->name,
                    'description' => $prod->description,
                    'type' => $prod->type,
                    'is_active' => $prod->is_active,
                    'is_ecommerce' => (bool) $prod->is_ecommerce,
                    'image' => $image,
                    'variants' => $variants,
                    'brand' => $brand,
                    'category' => $category,
                    'features' => $features,
                ];
            });
            
            // 🔥 NEW: sort products by selling_price (min price among variants)
            if (in_array($orderPrice, ['ascending', 'asc', 'descending', 'desc'], true)) {
                $descending = in_array($orderPrice, ['descending', 'desc'], true);

                $products = $products->sortBy(function ($prod) {
                    if (empty($prod['variants'])) {
                        return 0;
                    }

                    $prices = collect($prod['variants'])->map(function ($variant) {
                        $sp = $variant['selling_price'] ?? 0;

                        // "9,999" -> 9999
                        if (is_string($sp)) {
                            $sp = str_replace(',', '', $sp);
                        }

                        return (float) $sp;
                    });

                    // we use MIN here; sortBy's $descending flag will flip direction
                    return $prices->min();
                }, SORT_NUMERIC, $descending)->values(); // reset keys
            }
            return response()->json([
                'success'       => true,
                'message'       => 'Products fetched successfully!',
                'data'          => $products,
                'total_records' => $totalRecords,
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Something went wrong: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function getProductModels(Request $request)
    {
        try {
            $productId   = $request->input('id');     // optional
            $productName = $request->input('name');   // optional

            $query = ProductModel::with('category:id,name')
                ->where('is_active', '!=', 0);

            // Filter by ID
            if (!empty($productId)) {
                $query->where('id', $productId);
            }

            // Filter by Name
            if (!empty($productName)) {
                $query->where('name', 'LIKE', '%' . $productName . '%');
            }

            $products = $query
                ->select('id', 'name', 'category_id')
                ->orderBy('name')
                ->get();

            $data = $products->map(function ($p) {
                $modelName = $p->name;

                // If category exists, remove category name from product name
                if ($p->category && !empty($p->category->name)) {
                    $catName = $p->category->name;

                    // Case-insensitive remove of category name from product name
                    $modelName = str_ireplace($catName, '', $modelName);

                    // Clean extra spaces
                    $modelName = trim(preg_replace('/\s+/', ' ', $modelName));
                }

                return [
                    'model_id'   => $p->id,
                    'model_name' => $modelName,
                ];
            });

            return response()->json([
                'code'    => 200,
                'success' => true,
                'message' => 'Product models fetched successfully.',
                'data'    => $data,
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'code'    => 500,
                'success' => false,
                'message' => 'Something went wrong: ' . $e->getMessage(),
                'data'    => [],
            ], 500);
        }
    }

    /**
     * Prefer human-written alt text; treat auto-generated filenames as empty
     * so the storefront can fall back to the product name.
     */
    private function publicImageAlt(?string $altText): string
    {
        $alt = trim((string) $altText);
        if ($alt === '') {
            return '';
        }

        if (preg_match('/\.(jpe?g|png|gif|webp|pdf|glb|avif|svg)$/i', $alt)) {
            return '';
        }

        return $alt;
    }

    /* Helper function to extract product page type (e.g., 'ProductPage_Main') from file path */
    private function getBannerType($filePath)
    {
        if (strpos($filePath, 'productpage-main') !== false) {
            return 'ProductPage_Main';
        } elseif (strpos($filePath, 'productpage-bldc') !== false) {
            return 'ProductPage_BLDC';
        } elseif (strpos($filePath, 'productpage-scan') !== false) {
            return 'ProductPage_Scan';
        } elseif (strpos($filePath, 'productpage-colors') !== false) {
            return 'ProductPage_Color';
        }

        return 'Unknown';
    }

    private function glbUploadRules(string $presenceRule): array
    {
        return [
            $presenceRule,
            'file',
            'max:102400',
            function (string $attribute, $value, \Closure $fail) {
                if (!$value instanceof UploadedFile) {
                    $fail('The uploaded file is invalid.');
                    return;
                }

                if (strtolower($value->getClientOriginalExtension()) !== 'glb') {
                    $fail('The file must have a .glb extension.');
                }
            },
        ];
    }

    private function deleteUploadRecord(?int $uploadId): void
    {
        if (!$uploadId) {
            return;
        }

        if ($upload = UploadModel::find($uploadId)) {
            if (Storage::disk('public')->exists($upload->file_path)) {
                Storage::disk('public')->delete($upload->file_path);
            }
            $upload->delete();
        }
    }

    private function resolveVariant3dForPublic(array &$data): void
    {
        $threeDFileId = !empty($data['3d_file']) ? (int) $data['3d_file'] : 0;
        $threeDPlaceholderId = !empty($data['3d_placeholder']) ? (int) $data['3d_placeholder'] : 0;
        $ids = array_values(array_filter([$threeDFileId, $threeDPlaceholderId]));

        $rows = $ids
            ? UploadModel::whereIn('id', $ids)->get(['id', 'file_path'])->keyBy('id')
            : collect();

        $data['3d_file'] = ($threeDFileId && isset($rows[$threeDFileId]))
            ? Storage::disk('public')->url($rows[$threeDFileId]->file_path)
            : null;
        $data['3d_placeholder'] = ($threeDPlaceholderId && isset($rows[$threeDPlaceholderId]))
            ? Storage::disk('public')->url($rows[$threeDPlaceholderId]->file_path)
            : null;
    }

    private function resolveVariant3dForAdmin(array &$data): void
    {
        $threeDFileId = !empty($data['3d_file']) ? (int) $data['3d_file'] : 0;
        $threeDPlaceholderId = !empty($data['3d_placeholder']) ? (int) $data['3d_placeholder'] : 0;
        $ids = array_values(array_filter([$threeDFileId, $threeDPlaceholderId]));

        $rows = $ids
            ? UploadModel::whereIn('id', $ids)->get(['id', 'file_path'])->keyBy('id')
            : collect();

        $data['3d_file'] = ($threeDFileId && isset($rows[$threeDFileId]))
            ? [
                'id'  => $threeDFileId,
                'url' => Storage::disk('public')->url($rows[$threeDFileId]->file_path),
            ]
            : null;
        $data['3d_placeholder'] = ($threeDPlaceholderId && isset($rows[$threeDPlaceholderId]))
            ? [
                'id'  => $threeDPlaceholderId,
                'url' => Storage::disk('public')->url($rows[$threeDPlaceholderId]->file_path),
            ]
            : null;
    }

    public function index_admin(Request $request, $id = null)
    {
        try {
            /* ----------  SINGLE PRODUCT  ---------- */
            if ($id) {
                $product = ProductModel::with([
                    'brand:id,name',
                    'category:id,name',
                    'features:id,product_id,feature_name,feature_value,is_filterable',
                    'variants:id,product_id,photo_id,banner_id,variant_type,min_qty,is_cod,is_ecommerce,weight,description,variant_value,light_option,discount_price,regular_price,hsn,regular_tax,selling_tax,video_url,product_pdf,3d_file,3d_placeholder,customer_discount,dealer_discount,architect_discount'
                ])->findOrFail($id);

                $user = auth()->user();

                /* --- main images --- */
                $uploadIds = $product->image ? explode(',', $product->image) : [];
                $uploads   = UploadModel::whereIn('id', $uploadIds)->pluck('file_path', 'id');
                $product->image = array_map(fn($uid) => $uploads[$uid] ?? null, $uploadIds);

                /* --- variants: compute selling_price & file_urls --- */
                $product->variants = $product->variants->map(function ($variant) use ($user) {

                    /* 1. discount */
                    $discount = 0;
                    if ($user) {
                        $userDiscount = UsersDiscountModel::where('user_id', $user->id)
                            ->where('product_variant_id', $variant->id)
                            ->first();
                        $discount = $userDiscount?->discount
                            ?? match ($user->role) {
                                'customer'  => $variant->customer_discount,
                                'dealer'    => $variant->dealer_discount,
                                'architect' => $variant->architect_discount,
                                default     => 0,
                            };
                    }

                    /* 2. selling price */
                    $regularPrice = $variant->regular_price;
                    $data = $variant->toArray();
                    $data['selling_price'] = round($regularPrice - ($regularPrice * ($discount / 100)), 0);

                    /* 3) images -> [{id, url, alt_text}] in the SAME order as photo_id CSV */
                    $fileObjs = [];
                    if (!empty($data['photo_id'])) {
                        $ids  = array_values(array_filter(array_map('intval', explode(',', $data['photo_id']))));
                        $rows = UploadModel::whereIn('id', $ids)
                            ->get(['id','file_path','alt_text'])
                            ->keyBy('id');

                        foreach ($ids as $imgId) {
                            if (isset($rows[$imgId])) {
                                $fileObjs[] = [
                                    'id'       => $imgId,
                                    'url'      => Storage::disk('public')->url($rows[$imgId]->file_path),
                                    'alt_text' => $rows[$imgId]->alt_text,
                                ];
                            }
                        }
                    }
                    $data['file_urls'] = $fileObjs;

                    /* 4) banners -> [{id, url, alt_text}] in custom order:
                        Main (1st), BLDC (2nd), Scan (3rd), Color (4th), Unknown (last) */
                    $bannerObjs = [];
                    if (!empty($data['banner_id'])) {
                        $bids  = array_values(array_filter(array_map('intval', explode(',', $data['banner_id']))));
                        $brows = UploadModel::whereIn('id', $bids)
                            ->get(['id','file_path','alt_text'])
                            ->keyBy('id');

                        $bannerOrder = [
                            'ProductPage_Main'  => 1,
                            'ProductPage_BLDC'  => 2,
                            'ProductPage_Scan'  => 3,
                            'ProductPage_Color' => 4,
                            'Unknown'           => 99, // push unknowns to the end
                        ];

                        // Build a plain array that includes id + path for sorting
                        $browsArray = [];
                        foreach ($bids as $bid) {
                            if (isset($brows[$bid])) {
                                $filePath = $brows[$bid]->file_path;
                                $type     = $this->getBannerType($filePath);  // your private helper
                                $browsArray[] = [
                                    'id'       => $bid,
                                    'file_path'=> $filePath,
                                    'alt_text' => $brows[$bid]->alt_text,
                                    'sort_key' => $bannerOrder[$type] ?? $bannerOrder['Unknown'],
                                ];
                            }
                        }

                        // Sort by our defined order, unknowns last
                        usort($browsArray, fn($a, $b) => $a['sort_key'] <=> $b['sort_key']);

                        // Map to [{id,url,alt_text}]
                        foreach ($browsArray as $b) {
                            $bannerObjs[] = [
                                'id'       => $b['id'],
                                'url'      => Storage::disk('public')->url($b['file_path']),
                                'alt_text' => $b['alt_text'],
                            ];
                        }
                    }
                    $data['banner_urls'] = $bannerObjs;

                    $this->resolveVariant3dForAdmin($data);

                    /* 5) hide raw CSV & discount cols */
                    unset(
                        $data['photo_id'],
                        $data['banner_id']
                        // $data['customer_discount'],
                        // $data['dealer_discount'],
                        // $data['architect_discount']
                    );

                    return $data;
                });

                $response = [
                    'brand'    => $product->brand?->name,
                    'category' => $product->category?->name,
                    'features' => $product->features,
                    'variants' => $product->variants,
                ] + $product->toArray();

                return response()->json([
                    'success' => true,
                    'message' => 'Product details fetched successfully!',
                    'data'    => collect($response)
                        ->except(['id', 'brand_id', 'category_id', 'created_at', 'updated_at']),
                ], 200);
            }

            /* ---------- MULTIPLE PRODUCTS ---------- */
            $searchProduct  = $request->input('search_product');
            $searchBrand    = $request->input('search_brand');
            $searchCategory = $request->input('search_category');
            $isActive       = $request->input('is_active');
            $limit          = $request->input('limit', 10);
            $offset         = $request->input('offset', 0);
            $variantType    = $request->input('variant_type');
            $orderPriceRaw  = $request->input('order_price'); // e.g. "Ascending" / "Descending"
            $orderPrice     = strtolower(trim((string) $orderPriceRaw)); // normalize

            $query = ProductModel::with([
                'brand:id,name',
                'category:id,name',
                'features:id,product_id,feature_name,feature_value,is_filterable',
                'variants:id,product_id,photo_id,variant_type,min_qty,is_cod,is_ecommerce,weight,description,variant_value,light_option,discount_price,regular_price,hsn,regular_tax,selling_tax,video_url,product_pdf,customer_discount,dealer_discount,architect_discount'
            ]);

            /* --- filters --- */
            if ($searchProduct) {
                $names = explode(',', $searchProduct);
                $query->where(fn($q) => collect($names)->each(fn($n) => $q->orWhere('name', 'LIKE', '%' . trim($n) . '%')));
            }
            if ($searchBrand) {
                $brands = explode(',', $searchBrand);
                $query->whereHas('brand', fn($q) => collect($brands)->each(fn($b) => $q->orWhere('name', 'LIKE', '%' . trim($b) . '%')));
            }
            if ($searchCategory) {
                $cats = array_filter(array_map('trim', explode(',', $searchCategory)));
                $query->whereHas('category', fn($q) => $q->where(function ($q2) use ($cats) {
                    foreach ($cats as $c) $q2->orWhere('name', 'LIKE', "%{$c}%");
                }));
            }
            if (!is_null($isActive)) $query->where('is_active', $isActive);
            if ($variantType) $query->whereHas('variants', fn($q) => $q->where('variant_type', $variantType));

            $totalRecords = $query->count();
            $products     = $query->offset($offset)->limit($limit)->get();

            /* --- image helper --- */
            $allImageIds = $products->flatMap(fn($p) => explode(',', $p->image ?? ''))->unique()->filter();
            $uploads     = UploadModel::whereIn('id', $allImageIds)->pluck('file_path', 'id');

            /* --- transform products --- */
            $products = $products->map(function ($prod) use ($uploads) {
                $image = array_map(fn($uid) => $uploads[$uid] ?? null, explode(',', $prod->image ?? ''));
                $variants = $prod->variants->map(function ($variant) {
                    $user = auth()->user();
                    $discount = 0;
                    if ($user) {
                        $discount = UsersDiscountModel::where('user_id', $user->id)
                            ->where('product_variant_id', $variant->id)
                            ->value('discount')
                            ?? match ($user->role) {
                                'customer' => $variant->customer_discount,
                                'dealer' => $variant->dealer_discount,
                                'architect' => $variant->architect_discount,
                                default => 0,
                            };
                    }
                    // Calculate selling price
                    $regularPrice = $variant->regular_price;
                    $data = $variant->toArray();
                    $data['selling_price'] = number_format($regularPrice - ($regularPrice * ($discount / 100)), 0);
                    // Process images
                    $fileUrls = [];
                    if (!empty($data['photo_id'])) {
                        $ids = array_filter(explode(',', $data['photo_id']));
                        $rows = UploadModel::whereIn('id', $ids)->get();
                        $fileUrls = $rows
                            ->map(fn($u) => Storage::disk('public')->url($u->file_path))
                            ->filter()
                            ->values()
                            ->all();
                    }
                    $data['file_urls'] = $fileUrls;
                    return $data;
                });
                $brand = $prod->brand?->name;
                $category = $prod->category?->name;
                $features = $prod->features instanceof \Illuminate\Support\Collection
                    ? $prod->features->toArray()
                    : $prod->features;

                $hasSeo = (bool) (
                    $prod->meta_title || $prod->meta_description || $prod->meta_keywords ||
                    $prod->canonical_url || $prod->og_title || $prod->og_description || $prod->og_image
                );

                return [
                    'id' => $prod->id,
                    'slug' => $prod->slug,
                    'name' => $prod->name,
                    'description' => $prod->description,
                    'type' => $prod->type,
                    'is_active' => $prod->is_active,
                    'is_ecommerce' => (bool) $prod->is_ecommerce,
                    'has_seo' => $hasSeo,
                    'image' => $image,
                    'variants' => $variants,
                    'brand' => $brand,
                    'category' => $category,
                    'features' => $features,
                ];
            });
            // --- sort products by selling_price if requested ---
            if (in_array($orderPrice, ['ascending', 'descending', 'asc', 'desc'], true)) {
                $descending = in_array($orderPrice, ['descending', 'desc'], true);

                $products = $products->sortBy(function ($prod) use ($descending) {
                    // No variants = treat as zero
                    if (empty($prod['variants'])) {
                        return 0;
                    }

                    $prices = collect($prod['variants'])->map(function ($variant) {
                        $sp = $variant['selling_price'] ?? 0;

                        // handle "9,999" string -> 9999.0
                        if (is_string($sp)) {
                            $sp = str_replace(',', '', $sp);
                        }

                        return (float) $sp;
                    });

                    // For ASC: use MIN price (cheapest variant)
                    // For DESC: use MAX price (costliest variant)
                    return $descending ? $prices->max() : $prices->min();
                }, SORT_NUMERIC, $descending)->values(); // ->values() to reset keys
            }

            return response()->json([
                'success'       => true,
                'message'       => 'Products fetched successfully!',
                'data'          => $products,
                'total_records' => $totalRecords,
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Something went wrong: ' . $e->getMessage(),
            ], 500);
        }
    }

    // View Single
    public function show($slug)
    {
        $product = ProductModel::with(['photo', 'variants', 'features', 'brand', 'category'])
        ->select(
            'id',
            'name',
            'brand_id',
            'category_id',
            'slug',
            'description',
            'is_active',
            'is_ecommerce',
            'meta_title',
            'meta_description',
            'meta_keywords',
            'canonical_url',
            'og_title',
            'og_description',
            'og_image'
        )
        ->where('slug', $slug)
        ->first();

        if ($product) 
        {
            $response = [
                'name' => $product->name,
                'brand' => $product->brand ? $product->brand->makeHidden(['id', 'created_at', 'updated_at']) : null,
                'category' => $product->category ? $product->category->makeHidden(['id', 'created_at', 'updated_at']) : null,
                'photo' => $product->photo ? $product->photo->makeHidden(['id', 'created_at', 'updated_at']) : null,
                'price' => $product->price,
                'discount_price' => $product->discount_price,
                'slug' => $product->slug,
                'description' => $product->description,
                'is_active' => $product->is_active,
                'is_ecommerce' => (bool) $product->is_ecommerce,
                'meta_title' => $product->meta_title,
                'meta_description' => $product->meta_description,
                'meta_keywords' => $product->meta_keywords,
                'canonical_url' => $product->canonical_url,
                'og_title' => $product->og_title,
                'og_description' => $product->og_description,
                'og_image' => $product->og_image,
                'variants' => $product->variants ? $product->variants->makeHidden(['id', 'created_at', 'updated_at']) : null,
                'features' => $product->features ? $product->features->makeHidden(['id', 'created_at', 'updated_at']) : null,
            ];

            return response()->json(['message' => 'Product fetched successfully!', 'data' => $response], 200);
        } else {
                return response()->json(['message' => 'Product not found.'], 200);
            }
    }

    // Update
    public function update(Request $request, $id)
    {
        $product = ProductModel::find($id);
        if (!$product) {
            return response()->json(['success' => false, 'message' => 'Product not found.'], 404);
        }

        // ✅ Validate (no photo/file fields here)
        $request->validate([
            'name' => 'sometimes|string',
            'brand_id' => 'sometimes|integer|exists:t_brands,id',
            'category_id' => 'sometimes|integer|exists:t_categories,id',
            'slug' => 'sometimes|string|unique:t_products,slug,' . $id,
            'description' => 'sometimes|string',
            'is_active' => 'sometimes|boolean',
            'is_ecommerce' => 'sometimes|boolean',
            'meta_title' => 'nullable|string|max:255',
            'meta_description' => 'nullable|string|max:1000',
            'meta_keywords' => 'nullable|string|max:2000',
            'canonical_url' => 'nullable|url|max:2048',
            'og_title' => 'nullable|string|max:255',
            'og_description' => 'nullable|string|max:1000',
            'og_image' => 'nullable|url|max:2048',

            'features' => 'nullable|array',
            'features.*.id' => 'nullable|integer|exists:t_product_features,id',
            'features.*.feature_name' => 'required_with:features|string',
            'features.*.feature_value' => 'required_with:features|string',
            'features.*.is_filterable' => 'nullable|boolean',

            'variants' => 'nullable|array',
            'variants.*.id' => 'nullable|integer|exists:t_product_variants,id',
            'variants.*.min_qty' => 'sometimes|integer|min:1',
            'variants.*.is_cod' => 'sometimes|boolean',
            'variants.*.is_ecommerce' => 'sometimes|boolean',
            'variants.*.weight' => 'nullable|numeric',
            'variants.*.description' => 'sometimes|string',
            'variants.*.variant_type' => 'required_with:variants|string',
            'variants.*.variant_value' => 'required_with:variants|string',
            'variants.*.light_option' => 'nullable|in:with,without',
            'variants.*.discount_price' => 'nullable|numeric',
            'variants.*.regular_price' => 'sometimes|numeric',
            'variants.*.customer_discount' => 'nullable|numeric',
            'variants.*.dealer_discount' => 'nullable|numeric',
            'variants.*.architect_discount' => 'nullable|numeric',
            'variants.*.hsn' => 'sometimes|string',
            'variants.*.regular_tax' => 'sometimes|numeric',
            'variants.*.selling_tax' => 'sometimes|numeric',
            'variants.*.video_url' => 'sometimes|string|nullable',
            'variants.*.product_pdf' => 'sometimes|string|nullable',
        ]);

        \DB::beginTransaction();
        try {
            // ✅ Update only product fields you actually store on t_products
            $product->update([
                'name' => $request->input('name', $product->name),
                'brand_id' => $request->input('brand_id', $product->brand_id),
                'category_id' => $request->input('category_id', $product->category_id),
                'slug' => $request->input('slug', $product->slug),
                'description' => $request->input('description', $product->description),
                'is_active' => $request->input('is_active', $product->is_active),
                'is_ecommerce' => $request->input('is_ecommerce', $product->is_ecommerce),
                'meta_title' => $request->exists('meta_title') ? $this->nullableString($request->input('meta_title')) : $product->meta_title,
                'meta_description' => $request->exists('meta_description') ? $this->nullableString($request->input('meta_description')) : $product->meta_description,
                'meta_keywords' => $request->exists('meta_keywords') ? $this->nullableString($request->input('meta_keywords')) : $product->meta_keywords,
                'canonical_url' => $request->exists('canonical_url') ? $this->nullableString($request->input('canonical_url')) : $product->canonical_url,
                'og_title' => $request->exists('og_title') ? $this->nullableString($request->input('og_title')) : $product->og_title,
                'og_description' => $request->exists('og_description') ? $this->nullableString($request->input('og_description')) : $product->og_description,
                'og_image' => $request->exists('og_image') ? $this->nullableString($request->input('og_image')) : $product->og_image,
            ]);

            // ✅ Features upsert (scoped to this product)
            if ($request->filled('features')) {
                foreach ($request->features as $feature) {
                    if (!empty($feature['id'])) {
                        $existing = ProductFeatureModel::where('id', $feature['id'])
                            ->where('product_id', $product->id)->first();
                        if ($existing) {
                            $existing->update([
                                'feature_name' => $feature['feature_name'],
                                'feature_value' => $feature['feature_value'],
                                'is_filterable' => $feature['is_filterable'] ?? $existing->is_filterable,
                            ]);
                        }
                    } else {
                        ProductFeatureModel::create([
                            'product_id' => $product->id,
                            'feature_name' => $feature['feature_name'],
                            'feature_value' => $feature['feature_value'],
                            'is_filterable' => $feature['is_filterable'] ?? false,
                        ]);
                    }
                }
            }

            // ✅ Variants upsert (scoped to this product) — no photo/file updates here
            if ($request->filled('variants')) {
                foreach ($request->variants as $variant) {
                    if (!empty($variant['id'])) {
                        $existing = ProductVariantModel::where('id', $variant['id'])
                            ->where('product_id', $product->id)->first();

                        if ($existing) {
                            $existing->update([
                                'min_qty' => $variant['min_qty'] ?? $existing->min_qty,
                                'is_cod' => $variant['is_cod'] ?? $existing->is_cod,
                                'is_ecommerce' => $variant['is_ecommerce'] ?? $existing->is_ecommerce,
                                'weight' => $variant['weight'] ?? $existing->weight,
                                'description' => $variant['description'] ?? $existing->description,
                                'variant_type' => $variant['variant_type'] ?? $existing->variant_type,
                                'variant_value' => $variant['variant_value'] ?? $existing->variant_value,
                                'light_option' => array_key_exists('light_option', $variant)
                                    ? $this->lightOption($variant['light_option'])
                                    : $existing->light_option,
                                'discount_price' => array_key_exists('discount_price', $variant) ? $variant['discount_price'] : $existing->discount_price,
                                'regular_price' => $variant['regular_price'] ?? $existing->regular_price,
                                'customer_discount' => array_key_exists('customer_discount', $variant) ? $variant['customer_discount'] : $existing->customer_discount,
                                'dealer_discount' => array_key_exists('dealer_discount', $variant) ? $variant['dealer_discount'] : $existing->dealer_discount,
                                'architect_discount' => array_key_exists('architect_discount', $variant) ? $variant['architect_discount'] : $existing->architect_discount,
                                'hsn' => $variant['hsn'] ?? $existing->hsn,
                                'regular_tax' => $variant['regular_tax'] ?? $existing->regular_tax,
                                'selling_tax' => $variant['selling_tax'] ?? $existing->selling_tax,
                                'video_url' => array_key_exists('video_url', $variant) ? $variant['video_url'] : $existing->video_url,
                                'product_pdf' => array_key_exists('product_pdf', $variant) ? $variant['product_pdf'] : $existing->product_pdf,
                            ]);
                        }
                    } else {
                        ProductVariantModel::create([
                            'product_id' => $product->id,
                            'min_qty' => $variant['min_qty'] ?? 1,
                            'is_cod' => $variant['is_cod'] ?? true,
                            'is_ecommerce' => $variant['is_ecommerce'] ?? true,
                            'weight' => $variant['weight'] ?? null,
                            'description' => $variant['description'] ?? null,
                            'variant_type' => $variant['variant_type'],
                            'variant_value' => $variant['variant_value'],
                            'light_option' => $this->lightOption($variant['light_option'] ?? null),
                            'discount_price' => $variant['discount_price'] ?? null,
                            'regular_price' => $variant['regular_price'] ?? 0,
                            'customer_discount' => $variant['customer_discount'] ?? null,
                            'dealer_discount' => $variant['dealer_discount'] ?? null,
                            'architect_discount' => $variant['architect_discount'] ?? null,
                            'hsn' => $variant['hsn'] ?? null,
                            'regular_tax' => $variant['regular_tax'] ?? null,
                            'selling_tax' => $variant['selling_tax'] ?? null,
                            'video_url' => $variant['video_url'] ?? null,
                            'product_pdf' => $variant['product_pdf'] ?? null,
                        ]);
                    }
                }
            }

            \DB::commit();

            // 🔄 Reload relations (include file/banner relations if you have them)
            // 🔄 Reload relations WITHOUT non-existent relations
            $product->load([
                'brand:id,name',
                'category:id,name',
                'features:id,product_id,feature_name,feature_value,is_filterable',
                'variants:id,product_id,variant_type,min_qty,is_cod,is_ecommerce,weight,description,variant_value,light_option,discount_price,regular_price,customer_discount,dealer_discount,architect_discount,hsn,regular_tax,selling_tax,video_url,product_pdf'
            ]);

            // 🎯 Build response EXACTLY like your original format
            $data = [
                'brand' => optional($product->brand)->name,
                'category' => optional($product->category)->name,
                'features' => $product->features->map(function ($f) {
                    return [
                        'id' => $f->id,
                        'product_id' => $f->product_id,
                        'feature_name' => $f->feature_name,
                        'feature_value' => $f->feature_value,
                        'is_filterable' => (int) ($f->is_filterable ?? 0),
                    ];
                })->values(),
                'variants' => $product->variants->map(function ($v) {
                    // Compute selling_price (keep your behavior; here: if discount_price else regular_price)
                    $sellingPrice = $v->discount_price !== null ? (float)$v->discount_price : (float)$v->regular_price;

                    return [
                        'id' => $v->id,
                        'product_id' => $v->product_id,
                        'variant_type' => $v->variant_type,
                        'min_qty' => (int) $v->min_qty,
                        'is_cod' => (int) $v->is_cod,
                        'is_ecommerce' => (bool) ($v->is_ecommerce ?? true),
                        'weight' => $v->weight !== null ? (string)$v->weight : null,
                        'description' => $v->description,
                        'variant_value' => $v->variant_value,
                        'light_option' => $v->light_option,
                        'discount_price' => $v->discount_price !== null ? number_format((float)$v->discount_price, 2, '.', '') : null,
                        'regular_price' => number_format((float)$v->regular_price, 2, '.', ''),
                        'hsn' => $v->hsn,
                        'regular_tax' => $v->regular_tax !== null ? number_format((float)$v->regular_tax, 2, '.', '') : null,
                        'selling_tax' => $v->selling_tax !== null ? number_format((float)$v->selling_tax, 2, '.', '') : null,
                        'video_url' => $v->video_url,
                        'product_pdf' => $v->product_pdf,
                        'customer_discount' => $v->customer_discount !== null ? (float)$v->customer_discount : null,
                        'dealer_discount' => $v->dealer_discount !== null ? (float)$v->dealer_discount : null,
                        'architect_discount' => $v->architect_discount !== null ? (float)$v->architect_discount : null,
                        'selling_price' => $sellingPrice,

                        // These expect relations `files` and `banners` on the Variant model.
                        // If you don’t have them, they’ll default to empty arrays.
                        'file_urls' => method_exists($v, 'files') && $v->relationLoaded('files')
                            ? $v->files->map(fn ($u) => ['id' => $u->id, 'url' => $u->url])->values()
                            : [],
                        'banner_urls' => method_exists($v, 'banners') && $v->relationLoaded('banners')
                            ? $v->banners->map(fn ($u) => ['id' => $u->id, 'url' => $u->url])->values()
                            : [],
                    ];
                })->values(),
                'slug' => $product->slug,
                'name' => $product->name,
                'description' => $product->description,
                'type' => $product->type ?? 'simple',
                'is_active' => (int) $product->is_active,
                'is_ecommerce' => (bool) $product->is_ecommerce,
                'image' => [], // keeping as per your original response
            ];

            return response()->json([
                'success' => true,
                'message' => 'Product Updated successfully!',
                'data' => $data,
            ], 200);

        } catch (\Throwable $e) {
            \DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Update failed.',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    public function destroy(Request $request, int $productId)
    {
        $product = ProductModel::find($productId);
        if (!$product) {
            return response()->json([
                'code' => 404,
                'success' => false,
                'message' => 'Product not found.',
                'data' => []
            ], 404);
        }

        // Get all variant IDs for this product
        $variantIds = ProductVariantModel::where('product_id', $productId)
            ->pluck('id')
            ->toArray();

        $deletedVariantIds = [];
        foreach ($variantIds as $vid) {
            // Call your existing deleteVariant(Request $request, int $variantId)
            // We pass a new Request (or reuse $request) since your signature requires it.
            $response = $this->deleteVariant(new Request(), $vid);

            // If your deleteVariant returns a Laravel response, decode to check status
            if (method_exists($response, 'getStatusCode')) {
                if ($response->getStatusCode() !== 200) {
                    // Stop on first failure; do NOT delete the product
                    return response()->json([
                        'code' => 500,
                        'success' => false,
                        'message' => 'Failed while deleting one of the variants. Product not deleted.',
                        'data' => [
                            'failed_variant_id' => $vid,
                            'deleted_variant_ids' => $deletedVariantIds
                        ]
                    ], 500);
                }
            }

            $deletedVariantIds[] = $vid;
        }

        // All variants gone → delete product
        $product->delete();

        return response()->json([
            'code' => 200,
            'success' => true,
            'message' => 'Product and associated variants deleted successfully!',
            'data' => [
                'product_id' => $productId,
                'variants_deleted' => count($deletedVariantIds),
                'deleted_variant_ids' => $deletedVariantIds
            ]
        ], 200);
    }

    // Delete
    // public function destroy($id)
    // {
    //     $product = ProductModel::find($id);
    //     if (!$product) {
    //         return response()->json(['message' => 'Product not found.'], 404);
    //     }

    //     $product->delete();

    //     return response()->json(['message' => 'Product deleted successfully!'], 200);
    // }

    // import csv
    public function importProductsFromCsv()
    {
        try {
            // URL of the CSV file from Google Sheets
            $get_product_csv_url = 'https://docs.google.com/spreadsheets/d/e/2PACX-1vSCT6XqtlJtx8Wcktt3fUH_0GUyvIy1o_zaIahnW56-V-Pbc_ms5CPQcFu8ToL7n6PfNTa3CGZ-IhLC/pub?gid=0&single=true&output=csv';

            // Clear old data before import
            ProductModel::truncate();
            BrandModel::truncate();
            CategoryModel::truncate();
            ProductFeatureModel::truncate();
            ProductVariantModel::truncate();

            // Fetch the CSV content using file_get_contents
            $csvContent_product = file_get_contents($get_product_csv_url);

            // Parse the CSV content using League\Csv\Reader
            $csv_product = Reader::createFromString($csvContent_product);
            $csv_product->setHeaderOffset(0); // Set the header offset

            // Extract records from the CSV
            $records_csv = (new Statement())->process($csv_product);

            // Get the headers from the CSV
            $headers = $csv_product->getHeader();

            // Dynamically detect variant columns (prefixed with "v_")
            $variantColumns = array_filter($headers, fn($header) => str_starts_with($header, 'v_'));

            // Dynamically detect feature columns (prefixed with "Feature")
            $featureColumns = array_filter($headers, fn($header) => str_starts_with($header, 'Feature'));

            // Initialize record count and error array
            $recordCount = 0;
            $skippedCount = 0;
            $errors = [];

            // Loop through each product row in the CSV
            foreach ($records_csv as $row) {
                try {
                    // Check if the product already exists
                    $existingProduct = ProductModel::where('slug', Str::slug($row['Product Name']))->first();

                    if ($existingProduct) {
                        $skippedCount++;
                        Log::info("Skipped duplicate product: {$row['Product Name']}");
                        continue; // Skip this product if it already exists
                    }

                    // Check if Brand exists, otherwise create a new Brand
                    $brand = BrandModel::firstOrCreate([
                        'name' => $row['Brand'], // Assuming 'Brand' column in the CSV has the brand name
                    ]);

                    // Check if Category exists, otherwise create a new Category
                    $category = CategoryModel::firstOrCreate([
                        'name' => $row['Category'], // Assuming 'Category' column in the CSV has the category name
                    ]);

                    // Insert the product
                    $product = ProductModel::create([
                        'name' => $row['Product Name'], // Product Name
                        'description' => $row['Description'], // Product Description
                        'brand_id' => $brand->id, // Link the product to the brand
                        'category_id' => $category->id, // Link the product to the category
                        'slug' => Str::slug($row['Product Name']) . '-' . time(), // Generate SEO-friendly slug
                        'is_active' => true, // Set product status (this can be changed based on CSV data)
                        'is_ecommerce' => true,
                    ]);

                    // Handle features dynamically
                    foreach ($featureColumns as $featureColumn) {
                        // Make sure we have a value for this feature in the row
                        if (!empty($row[$featureColumn])) {
                            ProductFeatureModel::create([
                                'product_id' => $product->id,
                                'feature_name' => $featureColumn, // Use the column name as feature name
                                'feature_value' => $row[$featureColumn], // Feature value
                                'is_filterable' => false, // Set based on your logic
                            ]);
                        }
                    }

                    // Handle variants dynamically
                    foreach ($variantColumns as $variantColumn) {
                        if (!empty($row[$variantColumn])) {
                            // Extract variant name (without "v_" prefix)
                            $variantType = str_replace('v_', '', $variantColumn);

                            $sellingPrice = !empty($row['Sale Price']) ? $row['Sale Price'] : 0000;

                            ProductVariantModel::create([
                                'product_id' => $product->id,
                                'variant_type' => $variantType, // Variant type e.g., 'Speed', 'Power'
                                'variant_value' => $row[$variantColumn], // Value from CSV
                                'regular_price' => $row['Regular Price'], // Map prices as required
                                'hsn' => '1234', // Set your HSN code if available
                                'regular_tax' => $row['Tax Rate'], // Use tax rate from the row
                                'selling_tax' => $row['Tax Rate'],
                            ]);
                        }
                    }

                    // Increment record count
                    $recordCount++;
                } catch (\Exception $e) {
                    // Log and track errors for each product import
                    $errors[] = "Error importing product '{$row['Product Name']}': " . $e->getMessage();
                }
            }

            // Log total records processed, skipped, and any errors
            Log::info("Total products imported: {$recordCount}, skipped: {$skippedCount}");
            if (!empty($errors)) {
                Log::error("Errors encountered during import: " . implode(', ', $errors));
            }

            return response()->json([
                'message' => 'Products and related data imported successfully.',
                'total_records' => $recordCount,
                'skipped_records' => $skippedCount,
                'errors' => $errors
            ]);
        } catch (\Exception $e) {
            // General error handling for the entire process
            Log::error('Import failed: ' . $e->getMessage());
            return response()->json([
                'message' => 'Product import failed.',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    // unique variant type
    public function unique_type()
    {
        try {
            // Fetch unique variant types using distinct() and pluck() for a clean array.
            $uniqueTypes = ProductVariantModel::distinct()->pluck('variant_type');
            
            return response()->json([
                'success' => true,
                'data' => $uniqueTypes,
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage(),
            ], 500);
        }
    }

    // map product variant image
    public function mapVariantImagesToPhotoId()
    {
        try {
            $variants = ProductVariantModel::all();
            $baseFolder = 'upload/products';
            $summary = [];

            foreach ($variants as $variant) {
                try {
                    $folder = $baseFolder . '/' . $variant->variant_value;
                    // dd(Storage::disk('public')->path($folder));  // This will show the correct absolute path

                    if (!Storage::disk('public')->exists($folder)) {
                        $summary[] = [
                            'variant_id' => $variant->id,
                            'variant_value' => $variant->variant_value,
                            'status' => 'folder_not_found',
                            'photo_id' => null,
                            'files' => [],
                        ];
                        continue;
                    }

                    $files = Storage::disk('public')->files($folder);
                    $uploadIds = [];
                    foreach ($files as $filePath) {
                        try {
                            $fileName = basename($filePath);

                            // Check for existing upload (matching file_path)
                            $existingUpload = UploadModel::where('file_path', $filePath)->first();

                            if ($existingUpload) {
                                $uploadIds[] = $existingUpload->id;
                            } else {
                                $upload = UploadModel::create([
                                    'file_path' => $filePath,
                                    'type' => pathinfo($fileName, PATHINFO_EXTENSION),
                                    'size' => Storage::disk('public')->size($filePath),
                                    'alt_text' => $fileName,
                                ]);
                                $uploadIds[] = $upload->id;
                            }
                        } catch (\Exception $e) {
                            Log::error("File processing failed for variant_id {$variant->id} file {$filePath}: {$e->getMessage()}");
                            continue;
                        }
                    }

                    // Update the photo_id field (comma-separated IDs or null if no files)
                    $variant->photo_id = $uploadIds ? implode(',', $uploadIds) : null;
                    $variant->save();


                    $summary[] = [
                        'variant_id' => $variant->id,
                        'variant_value' => $variant->variant_value,
                        'status' => $uploadIds ? 'updated' : 'no_files',
                        'photo_id' => $variant->photo_id,
                        'files' => $uploadIds,
                    ];
                } catch (\Exception $e) {
                    Log::error("Variant processing failed for variant_id {$variant->id}: {$e->getMessage()}");
                    $summary[] = [
                        'variant_id' => $variant->id,
                        'variant_value' => $variant->variant_value,
                        'status' => 'error',
                        'photo_id' => null,
                        'error' => $e->getMessage(),
                    ];
                    continue;
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Photo IDs mapped to variants based on folder images.',
                'summary' => $summary,
            ]);
        } catch (\Exception $e) {
            Log::error("Error in mapVariantImagesToPhotoId API: {$e->getMessage()}");
            return response()->json([
                'success' => false,
                'message' => 'Error mapping images to product variants.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function addVariant(Request $request, $productId)
    {
        $product = ProductModel::find($productId);
        if (!$product) {
            return response()->json([
                'code' => 404,
                'success' => false,
                'message' => 'Product not found.',
                'data' => []
            ], 404);
        }

        // Allow both bulk and single payload
        $payload = $request->input('variants');
        if (is_null($payload)) {
            $payload = [$request->only([
                'photo_id', 'min_qty', 'is_cod', 'is_ecommerce', 'weight', 'description',
                'variant_type', 'variant_value', 'discount_price', 'regular_price',
                'customer_discount', 'dealer_discount', 'architect_discount',
                'hsn', 'regular_tax', 'selling_tax', 'video_url', 'product_pdf'
            ])];
        }
        $request->merge(['variants' => $payload]);

        // Validate (no media upload here; photo_id optional if you already have an upload id)
        $request->validate([
            'variants' => 'required|array|min:1',
            'variants.*.photo_id' => 'nullable|integer|exists:t_uploads,id',
            'variants.*.min_qty' => 'nullable|integer|min:1',
            'variants.*.is_cod' => 'nullable|boolean',
            'variants.*.is_ecommerce' => 'nullable|boolean',
            'variants.*.weight' => 'nullable|numeric',
            'variants.*.description' => 'nullable|string',
            'variants.*.variant_type' => 'required|string',
            'variants.*.variant_value' => 'required|string',
            'variants.*.light_option' => 'nullable|in:with,without',
            'variants.*.discount_price' => 'nullable|numeric',
            'variants.*.regular_price' => 'required|numeric',
            'variants.*.customer_discount' => 'nullable|numeric',
            'variants.*.dealer_discount' => 'nullable|numeric',
            'variants.*.architect_discount' => 'nullable|numeric',
            'variants.*.hsn' => 'nullable|string',
            'variants.*.regular_tax' => 'nullable|numeric',
            'variants.*.selling_tax' => 'nullable|numeric',
            'variants.*.video_url' => 'nullable|string',
            'variants.*.product_pdf' => 'nullable|string',
        ]);

        DB::beginTransaction();
        try {
            $created = [];
            foreach ($request->variants as $v) {
                $created[] = ProductVariantModel::create([
                    'product_id'         => $product->id,
                    'photo_id'           => $v['photo_id'] ?? null,      // optional; managed by your media API
                    'min_qty'            => $v['min_qty'] ?? 1,
                    'is_cod'             => $v['is_cod'] ?? true,
                    'is_ecommerce'       => $v['is_ecommerce'] ?? true,
                    'weight'             => $v['weight'] ?? null,
                    'description'        => $v['description'] ?? null,
                    'variant_type'       => $v['variant_type'],
                    'variant_value'      => $v['variant_value'],
                    'light_option'       => $this->lightOption($v['light_option'] ?? null),
                    'discount_price'     => $v['discount_price'] ?? null,
                    'regular_price'      => $v['regular_price'],
                    'customer_discount'  => $v['customer_discount'] ?? null,
                    'dealer_discount'    => $v['dealer_discount'] ?? null,
                    'architect_discount' => $v['architect_discount'] ?? null,
                    'hsn'                => $v['hsn'] ?? null,
                    'regular_tax'        => $v['regular_tax'] ?? null,
                    'selling_tax'        => $v['selling_tax'] ?? null,
                    'video_url'          => $v['video_url'] ?? null,
                    'product_pdf'        => $v['product_pdf'] ?? null,
                ]);
            }

            DB::commit();

            // Match your response style used in product details (no files/banners here)
            $data = collect($created)->map(function ($v) {
                $sellingPrice = $v->discount_price !== null
                    ? (float) $v->discount_price
                    : (float) $v->regular_price;

                return [
                    'id' => $v->id,
                    'product_id' => $v->product_id,
                    'variant_type' => $v->variant_type,
                    'min_qty' => (int) $v->min_qty,
                    'is_cod' => (int) $v->is_cod,
                    'is_ecommerce' => (bool) ($v->is_ecommerce ?? true),
                    'weight' => $v->weight !== null ? (string)$v->weight : null,
                    'description' => $v->description,
                    'variant_value' => $v->variant_value,
                    'light_option' => $v->light_option,
                    'discount_price' => $v->discount_price !== null ? number_format((float)$v->discount_price, 2, '.', '') : null,
                    'regular_price' => number_format((float)$v->regular_price, 2, '.', ''),
                    'hsn' => $v->hsn,
                    'regular_tax' => $v->regular_tax !== null ? number_format((float)$v->regular_tax, 2, '.', '') : null,
                    'selling_tax' => $v->selling_tax !== null ? number_format((float)$v->selling_tax, 2, '.', '') : null,
                    'video_url' => $v->video_url,
                    'product_pdf' => $v->product_pdf,
                    'customer_discount' => $v->customer_discount !== null ? (float)$v->customer_discount : null,
                    'dealer_discount' => $v->dealer_discount !== null ? (float)$v->dealer_discount : null,
                    'architect_discount' => $v->architect_discount !== null ? (float)$v->architect_discount : null,
                    'selling_price' => $sellingPrice,
                    'file_urls' => [],   // managed by your media API
                    'banner_urls' => []  // managed by your media API
                ];
            })->values();

            return response()->json([
                'code' => 201,
                'success' => true,
                'message' => 'Variant(s) created successfully!',
                'data' => $data
            ], 201);

        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'code' => 500,
                'success' => false,
                'message' => 'Failed to create variants.',
                'data' => ['error' => $e->getMessage()]
            ], 500);
        }
    }
    public function deleteVariant(Request $request, int $variantId)
    {
        DB::beginTransaction();

        try {
            // Fetch the variant by variant_id
            $variant = ProductVariantModel::findOrFail($variantId);

            // Get photo_id and banner_id (comma-separated IDs)
            $photoIds = explode(',', $variant->photo_id); // Array of photo IDs
            $bannerIds = explode(',', $variant->banner_id); // Array of banner IDs

            // Delete photos
            foreach ($photoIds as $photoId) {
                $upload = UploadModel::find($photoId);

                if ($upload) {
                    // Construct the file path for photos
                    $filePath = $upload->file_path;

                    // Check if the file exists and delete from storage
                    if (Storage::disk('public')->exists($filePath)) {
                        Storage::disk('public')->delete($filePath);
                    }

                    // Now delete the row from the uploads table
                    $upload->delete();
                }
            }

            // Delete banners
            foreach ($bannerIds as $bannerId) {
                $upload = UploadModel::find($bannerId);

                if ($upload) {
                    // Construct the file path for banners
                    $filePath = $upload->file_path;

                    // Check if the file exists and delete from storage
                    if (Storage::disk('public')->exists($filePath)) {
                        Storage::disk('public')->delete($filePath);
                    }

                    // Now delete the row from the uploads table
                    $upload->delete();
                }
            }

            $this->deleteUploadRecord($variant->{'3d_file'} ? (int) $variant->{'3d_file'} : null);
            $this->deleteUploadRecord($variant->{'3d_placeholder'} ? (int) $variant->{'3d_placeholder'} : null);

            // Finally, delete the variant itself
            $variant->delete();

            DB::commit();

            return response()->json([
                'message' => 'Variant and associated images have been successfully deleted.',
                'variant_id' => $variantId,
            ], 200);

        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Failed to delete variant and images.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function addFeature(Request $request, $productId)
    {
        $product = ProductModel::find($productId);
        if (!$product) {
            return response()->json([
                'code' => 404,
                'success' => false,
                'message' => 'Product not found.',
                'data' => []
            ], 404);
        }

        // Accept either a single feature object or an array of features
        $payload = $request->input('features', null);
        if (is_null($payload)) {
            // If "features" not provided, allow single feature keys at root
            $payload = [$request->only(['feature_name', 'feature_value', 'is_filterable'])];
        }

        $request->merge(['features' => $payload]);

        $request->validate([
            'features' => 'required|array|min:1',
            'features.*.feature_name'   => 'required|string',
            'features.*.feature_value'  => 'nullable|string',
            'features.*.is_filterable'  => 'nullable|boolean',
        ]);

        DB::beginTransaction();
        try {
            $created = [];
            foreach ($request->features as $f) {
                $created[] = ProductFeatureModel::create([
                    'product_id'    => (int)$product->id,
                    'feature_name'  => $f['feature_name'],
                    'feature_value' => $f['feature_value'] ?? null,
                    'is_filterable' => isset($f['is_filterable']) ? (bool)$f['is_filterable'] : false,
                ]);
            }

            DB::commit();

            // shape data like your existing responses
            $data = collect($created)->map(function ($feat) {
                return [
                    'id'             => $feat->id,
                    'product_id'     => $feat->product_id,
                    'feature_name'   => $feat->feature_name,
                    'feature_value'  => $feat->feature_value,
                    'is_filterable'  => (int) ($feat->is_filterable ?? 0),
                ];
            })->values();

            return response()->json([
                'code' => 201,
                'success' => true,
                'message' => 'Feature(s) added successfully!',
                'data' => $data
            ], 201);

        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'code' => 500,
                'success' => false,
                'message' => 'Failed to add features.',
                'data' => ['error' => $e->getMessage()]
            ], 500);
        }
    }
    public function deleteFeature($id)
    {
        $feature = ProductFeatureModel::find($id);

        if (!$feature) {
            return response()->json([
                'code' => 404,
                'success' => false,
                'message' => 'Feature not found.',
                'data' => []
            ], 404);
        }

        try {
            $feature->delete();

            return response()->json([
                'code' => 200,
                'success' => true,
                'message' => 'Feature deleted successfully!',
                'data' => [
                    'deleted_id' => $id
                ]
            ], 200);

        } catch (\Throwable $e) {
            return response()->json([
                'code' => 500,
                'success' => false,
                'message' => 'Failed to delete feature.',
                'data' => ['error' => $e->getMessage()]
            ], 500);
        }
    }

    public function variantDimensions()
    {
        $rows = ProductVariantModel::query()
            ->join('t_products', 't_products.id', '=', 't_product_variants.product_id')
            ->orderBy('t_products.name')
            ->orderBy('t_product_variants.variant_value')
            ->orderBy('t_product_variants.id')
            ->get([
                't_product_variants.id',
                't_product_variants.product_id',
                't_products.name as product_name',
                't_product_variants.variant_value',
                't_product_variants.sku',
                't_product_variants.length',
                't_product_variants.width',
                't_product_variants.height',
                't_product_variants.weight',
            ]);

        return response()->json([
            'success' => true,
            'data' => $rows->map(function ($row) {
                return [
                    'id' => (int) $row->id,
                    'product_id' => (int) $row->product_id,
                    'sku' => $row->sku,
                    'name' => $row->product_name,
                    'color' => $row->variant_value,
                    'length' => $row->length !== null ? (float) $row->length : null,
                    'width' => $row->width !== null ? (float) $row->width : null,
                    'height' => $row->height !== null ? (float) $row->height : null,
                    'weight' => $row->weight !== null ? (float) $row->weight : null,
                ];
            })->values(),
        ]);
    }

    public function updateVariantDimensions(Request $request)
    {
        $validated = $request->validate([
            'variants' => 'required|array|min:1',
            'variants.*.id' => 'required|integer|exists:t_product_variants,id',
            'variants.*.sku' => 'nullable|string|max:100',
            'variants.*.length' => 'nullable|numeric|min:0',
            'variants.*.width' => 'nullable|numeric|min:0',
            'variants.*.height' => 'nullable|numeric|min:0',
            'variants.*.weight' => 'nullable|numeric|min:0',
        ]);

        \DB::transaction(function () use ($validated) {
            foreach ($validated['variants'] as $row) {
                ProductVariantModel::where('id', $row['id'])->update([
                    'sku' => $this->nullableString($row['sku'] ?? null),
                    'length' => $row['length'] ?? null,
                    'width' => $row['width'] ?? null,
                    'height' => $row['height'] ?? null,
                    'weight' => $row['weight'] ?? null,
                ]);
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Dimensions saved.',
        ]);
    }

    private function lightOption($value): ?string
    {
        $value = is_string($value) ? strtolower(trim($value)) : '';

        return in_array($value, ['with', 'without'], true) ? $value : null;
    }

    private function nullableString($value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);
        return $trimmed === '' ? null : $trimmed;
    }

}
