<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Services\AiBillScannerService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PurchaseAiScanController extends Controller
{
    /**
     * Get current AI bill scanner configuration status.
     */
    public function getAiConfig(AiBillScannerService $service)
    {
        $setting = Setting::whereNull('deleted_at')->first();
        $provider = $setting && $setting->ai_provider ? $setting->ai_provider : 'gemini';

        $hasGemini = ! empty($service->resolveApiKey(null, 'gemini'));
        $hasOpenAI = ! empty($service->resolveApiKey(null, 'openai'));

        return response()->json([
            'configured' => $hasGemini || $hasOpenAI,
            'provider' => $provider,
            'has_gemini' => $hasGemini,
            'has_openai' => $hasOpenAI,
            'masked_key' => $hasGemini ? '••••••••' . substr($service->resolveApiKey(null, 'gemini') ?? '', -4) : '',
            'quota' => $service->getMonthlyUsage(),
        ]);
    }

    /**
     * Save AI API Key to system settings.
     */
    public function saveAiKey(Request $request, AiBillScannerService $service)
    {
        $this->validate($request, [
            'api_key' => 'required|string|min:10',
            'provider' => 'nullable|string|in:gemini,openai',
        ]);

        $provider = $request->input('provider', 'gemini');
        $service->saveApiKey($request->input('api_key'), $provider);

        return response()->json([
            'success' => true,
            'message' => 'AI API Key saved successfully.',
        ]);
    }

    /**
     * Search existing products & variants for manual linking inside the AI Bill Review modal.
     */
    public function searchProducts(Request $request, AiBillScannerService $service)
    {
        $q = trim((string) $request->input('q', ''));
        $warehouseId = $request->filled('warehouse_id') ? (int) $request->input('warehouse_id') : null;

        $query = \App\Models\Product::with('unitPurchase')
            ->whereNull('deleted_at');

        if ($q !== '') {
            $normQ = $service->normalizeText($q);
            $words = array_values(array_filter(explode(' ', $normQ), fn ($w) => $w !== ''));

            $query->where(function ($outer) use ($q, $words) {
                $outer->where('code', 'LIKE', "%{$q}%")
                    ->orWhere('name', 'LIKE', "%{$q}%");

                if (count($words) > 0) {
                    $outer->orWhere(function ($andWords) use ($words) {
                        foreach ($words as $word) {
                            $andWords->where(function ($wQ) use ($word) {
                                $wQ->where('name', 'LIKE', "%{$word}%")
                                    ->orWhere('code', 'LIKE', "%{$word}%");
                            });
                        }
                    });
                }

                $outer->orWhereHas('variants', function ($vq) use ($q) {
                    $vq->whereNull('deleted_at')
                        ->where(function ($vInner) use ($q) {
                            $vInner->where('name', 'LIKE', "%{$q}%")
                                ->orWhere('code', 'LIKE', "%{$q}%");
                        });
                });
            });
        }

        $products = $query->orderByDesc('id')->limit(25)->get([
            'id', 'code', 'name', 'cost', 'TaxNet', 'tax_method',
            'unit_purchase_id', 'is_batch_tracked', 'is_imei',
        ]);

        $variantsByProduct = \App\Models\ProductVariant::whereIn('product_id', $products->pluck('id'))
            ->whereNull('deleted_at')
            ->get(['id', 'product_id', 'code', 'name', 'cost'])
            ->groupBy('product_id');

        $stockMap = [];
        if ($warehouseId && $products->isNotEmpty()) {
            $stocks = \App\Models\product_warehouse::where('warehouse_id', $warehouseId)
                ->whereIn('product_id', $products->pluck('id'))
                ->whereNull('deleted_at')
                ->get(['product_id', 'product_variant_id', 'qte']);
            foreach ($stocks as $st) {
                $stockMap[$st->product_id . ':' . ($st->product_variant_id ?? '0')] = (float) $st->qte;
            }
        }

        $results = [];
        foreach ($products as $p) {
            $unitName = $p->unitPurchase ? $p->unitPurchase->ShortName : 'pc';
            $unitId = $p->unit_purchase_id ?: 1;
            $variants = $variantsByProduct->get($p->id);

            if ($variants && $variants->isNotEmpty()) {
                foreach ($variants as $v) {
                    $results[] = [
                        'product_id' => $p->id,
                        'product_variant_id' => $v->id,
                        'name' => trim($p->name . ' - ' . $v->name),
                        'code' => (string) ($v->code ?: $p->code),
                        'cost' => (float) ($v->cost > 0 ? $v->cost : $p->cost),
                        'tax_percent' => (float) ($p->TaxNet ?? 0),
                        'tax_method' => (string) ($p->tax_method ?? '1'),
                        'unitPurchase' => $unitName,
                        'purchase_unit_id' => $unitId,
                        'stock' => $stockMap[$p->id . ':' . $v->id] ?? 0.0,
                        'is_imei' => (bool) $p->is_imei,
                        'is_batch_tracked' => (bool) $p->is_batch_tracked,
                    ];
                }
            } else {
                $results[] = [
                    'product_id' => $p->id,
                    'product_variant_id' => null,
                    'name' => $p->name,
                    'code' => (string) $p->code,
                    'cost' => (float) $p->cost,
                    'tax_percent' => (float) ($p->TaxNet ?? 0),
                    'tax_method' => (string) ($p->tax_method ?? '1'),
                    'unitPurchase' => $unitName,
                    'purchase_unit_id' => $unitId,
                    'stock' => $stockMap[$p->id . ':0'] ?? 0.0,
                    'is_imei' => (bool) $p->is_imei,
                    'is_batch_tracked' => (bool) $p->is_batch_tracked,
                ];
            }
        }

        return response()->json([
            'success' => true,
            'products' => array_slice($results, 0, 30),
        ]);
    }

    /**
     * Quick-create a product discovered by the AI Bill Scanner (reuses existing if duplicate).
     */
    public function quickCreateProduct(Request $request, AiBillScannerService $service)
    {
        $this->authorizeForUser($request->user('api'), 'create', \App\Models\Product::class);

        $request->validate([
            'name' => 'required|string|max:255',
            'cost' => 'required|numeric|min:0',
            'code' => 'nullable|string|max:191',
            'warehouse_id' => 'nullable|integer',
        ]);

        $inputName = trim((string) $request->input('name'));
        $rawCode = trim((string) ($request->input('code') ?? ''));
        if (preg_match('/^NEW_\d+$/i', $rawCode)) {
            $rawCode = '';
        }

        // Prevent accidental duplicate products: check existing by exact code or normalized name
        $existing = null;
        if ($rawCode !== '') {
            $existing = \App\Models\Product::with('unitPurchase')
                ->whereNull('deleted_at')
                ->where('code', $rawCode)
                ->first();
        }
        if (! $existing) {
            $normInput = $service->normalizeText($inputName);
            $candidates = \App\Models\Product::with('unitPurchase')
                ->whereNull('deleted_at')
                ->get(['id', 'name', 'code', 'cost', 'unit_purchase_id', 'TaxNet', 'tax_method', 'is_imei', 'is_batch_tracked']);
            foreach ($candidates as $cand) {
                if ($service->normalizeText((string) $cand->name) === $normInput) {
                    $existing = $cand;
                    break;
                }
            }
        }

        if ($existing) {
            return response()->json([
                'success' => true,
                'reused_existing' => true,
                'product' => [
                    'id' => $existing->id,
                    'name' => $existing->name,
                    'code' => $existing->code,
                    'cost' => (float) $existing->cost,
                    'tax_percent' => (float) ($existing->TaxNet ?? 0),
                    'tax_method' => (string) ($existing->tax_method ?? '1'),
                    'unitPurchase' => $existing->unitPurchase?->ShortName ?? 'pc',
                    'purchase_unit_id' => $existing->unit_purchase_id ?: 1,
                    'is_imei' => (bool) $existing->is_imei,
                    'is_batch_tracked' => (bool) $existing->is_batch_tracked,
                ],
            ]);
        }

        $defaultCat = \App\Models\Category::whereNull('deleted_at')->first()?->id ?? 1;
        $defaultUnit = \App\Models\Unit::whereNull('deleted_at')->first()?->id ?? 1;

        $code = $rawCode;
        if (empty($code)) {
            $code = 'PRD' . str_pad((string) mt_rand(100000, 999999), 6, '0', STR_PAD_LEFT);
        }

        // Ensure unique code
        while (\App\Models\Product::where('code', $code)->whereNull('deleted_at')->exists()) {
            $code = 'PRD' . str_pad((string) mt_rand(100000, 999999), 6, '0', STR_PAD_LEFT);
        }

        $cost = (float) $request->input('cost', 0);
        $price = (float) $request->input('price', round($cost * 1.25, 2));

        $product = \App\Models\Product::create([
            'code' => $code,
            'name' => $inputName,
            'cost' => $cost,
            'price' => $price,
            'category_id' => $defaultCat,
            'unit_id' => $defaultUnit,
            'unit_sale_id' => $defaultUnit,
            'unit_purchase_id' => $defaultUnit,
            'TaxNet' => 0,
            'tax_method' => '1',
            'Type_barcode' => 'CODE128',
            'type' => 'is_single',
            'is_active' => 1,
            'note' => 'Auto-created via AI Bill Scanner',
        ]);

        if ($request->filled('warehouse_id')) {
            \App\Models\product_warehouse::create([
                'product_id' => $product->id,
                'warehouse_id' => (int) $request->warehouse_id,
                'qte' => 0,
            ]);
        }

        return response()->json([
            'success' => true,
            'reused_existing' => false,
            'product' => [
                'id' => $product->id,
                'name' => $product->name,
                'code' => $product->code,
                'cost' => (float) $product->cost,
                'tax_percent' => 0.0,
                'tax_method' => '1',
                'unitPurchase' => $product->unitPurchase?->ShortName ?? 'pc',
                'purchase_unit_id' => $product->unit_purchase_id,
                'is_imei' => false,
                'is_batch_tracked' => false,
            ],
        ]);
    }

    /**
     * Quick-create a supplier discovered by the AI Bill Scanner (reuses existing if duplicate).
     */
    public function quickCreateSupplier(Request $request, AiBillScannerService $service)
    {
        $this->authorizeForUser($request->user('api'), 'create', \App\Models\Provider::class);

        $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:50',
            'tax_number' => 'nullable|string|max:100',
            'adresse' => 'nullable|string|max:255',
        ]);

        $inputName = trim((string) $request->input('name'));
        $normInput = $service->normalizeText($inputName);
        foreach (\App\Models\Provider::whereNull('deleted_at')->get() as $existing) {
            if ($service->normalizeText((string) $existing->name) === $normInput) {
                return response()->json([
                    'success' => true,
                    'reused_existing' => true,
                    'supplier' => [
                        'id' => $existing->id,
                        'name' => $existing->name,
                        'phone' => $existing->phone,
                    ],
                ]);
            }
        }

        $lastProvider = \App\Models\Provider::latest('id')->first();
        $code = $lastProvider ? ((int) $lastProvider->code + 1) : 1;

        $provider = \App\Models\Provider::create([
            'name' => $inputName,
            'code' => $code,
            'phone' => $request->input('phone'),
            'tax_number' => $request->input('tax_number'),
            'adresse' => $request->input('adresse'),
            'email' => $request->input('email'),
            'country' => $request->input('country', 'Pakistan'),
            'city' => $request->input('city', 'Karachi'),
        ]);

        return response()->json([
            'success' => true,
            'reused_existing' => false,
            'supplier' => [
                'id' => $provider->id,
                'name' => $provider->name,
                'phone' => $provider->phone,
            ],
        ]);
    }

    /**
     * Scan an uploaded purchase bill image or PDF.
     */
    public function scan(Request $request, AiBillScannerService $service)
    {
        @set_time_limit(180);
        @ini_set('max_execution_time', '180');

        $request->validate([
            'bill_file' => 'required|file|mimes:jpeg,png,jpg,webp,pdf|max:10240',
            'api_key' => 'nullable|string',
            'warehouse_id' => 'nullable|integer',
            'save_key' => 'nullable|boolean',
        ]);

        $file = $request->file('bill_file');
        $customKey = $request->input('api_key');
        $warehouseId = $request->input('warehouse_id');

        if ($request->boolean('save_key') && ! empty($customKey)) {
            $service->saveApiKey($customKey, 'gemini');
        }

        try {
            $result = $service->scanBill($file, $customKey, $warehouseId);
            return response()->json($result);
        } catch (\Throwable $e) {
            Log::error('AI Bill Scan Error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }
}
