<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\product_warehouse;
use App\Models\Provider;
use App\Models\Setting;
use Exception;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AiBillScannerService
{
    /**
     * Resolve the active AI API key.
     */
    public function resolveApiKey(?string $customKey = null, string $provider = 'openai'): ?string
    {
        if (! empty($customKey)) {
            return trim($customKey);
        }

        $setting = Setting::whereNull('deleted_at')->first();

        if ($provider === 'gemini') {
            return env('GEMINI_API_KEY')
                ?: config('services.gemini.key')
                ?: ($setting ? $setting->gemini_api_key : null);
        }

        // Default: OpenAI
        return env('OPENAI_API_KEY')
            ?: config('services.openai.key')
            ?: ($setting ? $setting->openai_api_key : null);
    }

    /**
     * Save an API key into settings.
     */
    public function saveApiKey(string $key, string $provider = 'gemini'): void
    {
        $setting = Setting::whereNull('deleted_at')->first();
        if ($setting) {
            if ($provider === 'openai') {
                $setting->openai_api_key = trim($key);
            } else {
                $setting->gemini_api_key = trim($key);
            }
            $setting->ai_provider = $provider;
            $setting->save();
        }
    }

    /**
     * Get monthly scan usage statistics.
     */
    public function getMonthlyUsage(): array
    {
        $monthlyLimit = (int) env('AI_MONTHLY_REQUEST_LIMIT', config('services.ai.monthly_limit', 250));
        if ($monthlyLimit <= 0) {
            $monthlyLimit = 250;
        }

        $monthStart = strtotime(date('Y-m-01 00:00:00'));
        $monthEnd = strtotime(date('Y-m-t 23:59:59'));

        $cacheKey = 'ai_scans_' . date('Y_m');
        $cacheUsage = (int) Cache::get($cacheKey, 0);

        // Count actual bills saved in public/images/purchases_bills for this month
        $folderUsage = 0;
        $billsDir = public_path('images/purchases_bills');
        if (File::isDirectory($billsDir)) {
            $files = File::files($billsDir);
            foreach ($files as $file) {
                $filename = $file->getFilename();
                if (preg_match('/^bill_(\d+)_/i', $filename, $m)) {
                    $timestamp = (int) $m[1];
                    if ($timestamp >= $monthStart && $timestamp <= $monthEnd) {
                        $folderUsage++;
                    }
                }
            }
        }

        $currentUsage = max($cacheUsage, $folderUsage);

        if ($currentUsage > $cacheUsage) {
            Cache::forever($cacheKey, $currentUsage);
        }

        return [
            'monthly_limit' => $monthlyLimit,
            'used' => $currentUsage,
            'remaining' => max(0, $monthlyLimit - $currentUsage),
            'limit_reached' => $currentUsage >= $monthlyLimit,
        ];
    }

    /**
     * Scan an uploaded purchase bill image or PDF file.
     *
     * @return array
     */
    public function scanBill(UploadedFile $file, ?string $customApiKey = null, ?int $warehouseId = null)
    {
        @set_time_limit(180);
        @ini_set('max_execution_time', '180');

        // 1. Store the uploaded bill image in public folder for preview and archiving
        $destinationPath = public_path('images/purchases_bills');
        $extension = strtolower($file->getClientOriginalExtension());
        $filename = 'bill_' . time() . '_' . uniqid() . '.' . $extension;
        $savedFilePath = '';
        $billUrl = '';

        try {
            if (! File::isDirectory($destinationPath)) {
                @File::makeDirectory($destinationPath, 0777, true, true);
            }
            @chmod($destinationPath, 0777);

            if (is_writable($destinationPath)) {
                $file->move($destinationPath, $filename);
                $savedFilePath = $destinationPath . DIRECTORY_SEPARATOR . $filename;
                $billUrl = '/images/purchases_bills/' . $filename;
                @chmod($savedFilePath, 0666);
            } else {
                throw new Exception("Directory {$destinationPath} is not writable by web server.");
            }
        } catch (\Throwable $moveEx) {
            Log::warning("AI Scanner: Failed to save bill to {$destinationPath}: " . $moveEx->getMessage() . ". Trying fallback directories.");

            // Fallback for Linux servers when public/images is permission restricted
            $fallbackDirs = [
                storage_path('app/public/purchases_bills'),
                storage_path('framework/temp'),
                sys_get_temp_dir(),
            ];

            $saved = false;
            foreach ($fallbackDirs as $fDir) {
                try {
                    if (! File::isDirectory($fDir)) {
                        @File::makeDirectory($fDir, 0777, true, true);
                    }
                    @chmod($fDir, 0777);
                    $file->move($fDir, $filename);
                    $savedFilePath = $fDir . DIRECTORY_SEPARATOR . $filename;
                    $billUrl = '';
                    $saved = true;
                    break;
                } catch (\Throwable $e) {
                    continue;
                }
            }

            if (! $saved) {
                // If moving failed everywhere, copy from uploaded temp file path
                $realPath = $file->getRealPath() ?: $file->getPathname();
                $tempTarget = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $filename;
                if ($realPath && @copy($realPath, $tempTarget)) {
                    $savedFilePath = $tempTarget;
                } elseif ($realPath && file_exists($realPath)) {
                    $savedFilePath = $realPath;
                } else {
                    throw new Exception("Server file permission error: Server par 'public/images/purchases_bills' directory me file save karne ki permission nahi hai. Barah-e-karam server par ye command run karein: chmod -R 777 " . public_path('images/purchases_bills'));
                }
            }
        }

        // Check monthly request limit (120 bills / month)
        $quota = $this->getMonthlyUsage();
        if ($quota['limit_reached']) {
            throw new Exception("Is month ki AI bill scan limit ({$quota['monthly_limit']}) poori ho chuki hai. Aap is month mazeed bills scan nahi kar saktay. Aglay month quota automatically reset ho jaye ga.");
        }

        // 2. Resolve API key
        $openaiKey = $this->resolveApiKey($customApiKey, 'openai');
        $geminiKey = $this->resolveApiKey($customApiKey, 'gemini');

        $rawJson = null;

        if ($extension === 'pdf') {
            if ($openaiKey) {
                $rawJson = $this->handlePdfWithOpenAI($openaiKey, $savedFilePath);
            } elseif ($geminiKey) {
                $rawJson = $this->callGemini($geminiKey, base64_encode(file_get_contents($savedFilePath)), 'application/pdf');
            } else {
                throw new Exception('OpenAI API Key missing. Please set OPENAI_API_KEY in your .env file.');
            }
        } else {
            // Optimize large images to prevent timeouts and reduce payload
            $optimized = $this->optimizeImageForAi($savedFilePath, $extension);
            if ($openaiKey) {
                $rawJson = $this->callOpenAI($openaiKey, $optimized['base64'], $optimized['mimeType']);
            } elseif ($geminiKey) {
                $rawJson = $this->callGemini($geminiKey, $optimized['base64'], $optimized['mimeType']);
            } else {
                throw new Exception('OpenAI API Key missing. Please set OPENAI_API_KEY in your .env file.');
            }
        }

        if (empty($rawJson)) {
            throw new Exception('AI was unable to extract information from this document. Please ensure the invoice is clear and readable.');
        }

        $cacheKey = 'ai_scans_' . date('Y_m');
        Cache::increment($cacheKey);

        // 4. Match extracted data with inventory products and suppliers
        $matchedResult = $this->matchWithInventory($rawJson, $warehouseId);
        $matchedResult['bill_url'] = $billUrl;
        $matchedResult['filename'] = $filename;
        $matchedResult['quota'] = $this->getMonthlyUsage();

        return $matchedResult;
    }

    /**
     * Call Google Gemini API (gemini-1.5-flash) with structured JSON output.
     */
    protected function callGemini(string $apiKey, string $base64Data, string $mimeType): array
    {
        $prompt = <<<PROMPT
You are an expert purchase bill / invoice analyzer for an inventory ERP system.
Read and extract all data from this purchase invoice / bill image or PDF.
Return a STRICT JSON object only, with no markdown code fence or extra text.

The JSON schema must be exactly:
{
  "supplier": {
    "name": "Supplier or Vendor or Company name on bill",
    "phone": "Phone number or null",
    "tax_number": "NTN or GST or VAT or Tax number or null",
    "address": "Supplier address or null"
  },
  "invoice": {
    "ref": "Invoice or Bill number",
    "date": "YYYY-MM-DD",
    "due_date": "YYYY-MM-DD or null"
  },
  "items": [
    {
      "name": "Product or item description",
      "code": "Item code, SKU, or barcode if visible, otherwise null",
      "quantity": 1,
      "unit_cost": 100.00,
      "discount": 0.00,
      "tax_percent": 0.00,
      "total": 100.00
    }
  ],
  "financials": {
    "tax_amount": 0.00,
    "tax_rate": 0.00,
    "discount": 0.00,
    "shipping": 0.00,
    "grand_total": 100.00,
    "notes": "Any terms or payment instructions"
  }
}

Important Rules:
1. "date" MUST be formatted as YYYY-MM-DD (e.g. 2026-11-26). If the year is 2-digit, convert to 4-digit. If date is missing, use today's date.
2. "quantity", "unit_cost", "total", "grand_total" MUST be valid numbers (not strings with currency symbols).
3. If an item total does not have tax or discount, keep discount as 0 and tax_percent as 0.
4. Extract every line item carefully without skipping.
PROMPT;

        $models = ['gemini-1.5-flash', 'gemini-2.0-flash', 'gemini-1.5-pro'];
        $lastException = null;

        foreach ($models as $model) {
            try {
                $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key=" . urlencode($apiKey);

                $response = Http::withoutVerifying()
                    ->timeout(45)
                    ->withHeaders(['Content-Type' => 'application/json'])
                    ->post($endpoint, [
                        'contents' => [
                            [
                                'parts' => [
                                    ['text' => $prompt],
                                    [
                                        'inlineData' => [
                                            'mimeType' => $mimeType,
                                            'data' => $base64Data,
                                        ],
                                    ],
                                ],
                            ],
                        ],
                        'generationConfig' => [
                            'responseMimeType' => 'application/json',
                            'temperature' => 0.1,
                        ],
                    ]);

                if ($response->successful()) {
                    $json = $response->json();
                    $text = $json['candidates'][0]['content']['parts'][0]['text'] ?? '';
                    $cleanJson = $this->cleanJsonString($text);
                    $parsed = json_decode($cleanJson, true);
                    if (is_array($parsed)) {
                        return $parsed;
                    }
                } else {
                    $err = $response->json()['error']['message'] ?? $response->body();
                    Log::warning("Gemini model {$model} failed: " . $err);
                    $lastException = new Exception("Gemini API Error: " . $err);
                }
            } catch (Exception $e) {
                Log::warning("Gemini call exception on {$model}: " . $e->getMessage());
                $lastException = $e;
            }
        }

        throw ($lastException ?: new Exception('Failed to connect to Google Gemini API.'));
    }

    /**
     * Optimize and compress large image before sending to AI to avoid timeouts.
     */
    protected function optimizeImageForAi(string $filePath, string $extension): array
    {
        $mimeType = match ($extension) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };

        if (! function_exists('imagecreatefromstring')) {
            return [
                'base64' => base64_encode(file_get_contents($filePath)),
                'mimeType' => $mimeType,
            ];
        }

        $raw = @file_get_contents($filePath);
        if (! $raw) {
            return [
                'base64' => '',
                'mimeType' => $mimeType,
            ];
        }

        // If file is already small (< 1MB), no need to re-encode
        if (strlen($raw) < 1048576) {
            return [
                'base64' => base64_encode($raw),
                'mimeType' => $mimeType,
            ];
        }

        $img = @imagecreatefromstring($raw);
        if (! $img) {
            return [
                'base64' => base64_encode($raw),
                'mimeType' => $mimeType,
            ];
        }

        $origW = imagesx($img);
        $origH = imagesy($img);

        $maxDim = 1920;
        if ($origW > $maxDim || $origH > $maxDim) {
            $ratio = min($maxDim / $origW, $maxDim / $origH);
            $newW = (int) round($origW * $ratio);
            $newH = (int) round($origH * $ratio);

            $resized = imagecreatetruecolor($newW, $newH);
            imagecopyresampled($resized, $img, 0, 0, 0, 0, $newW, $newH, $origW, $origH);
            imagedestroy($img);
            $img = $resized;
        }

        ob_start();
        imagejpeg($img, null, 85);
        $compressed = ob_get_clean();
        imagedestroy($img);

        return [
            'base64' => base64_encode($compressed),
            'mimeType' => 'image/jpeg',
        ];
    }

    /**
     * Call OpenAI Vision API (gpt-4o / gpt-4o-mini).
     */
    protected function callOpenAI(string $apiKey, string $base64Data, string $mimeType): array
    {
        $prompt = <<<PROMPT
You are an expert purchase bill / invoice analyzer for an inventory ERP system.
Read and extract all data from this purchase invoice / bill image.
Return a STRICT JSON object only.

The JSON schema must be exactly:
{
  "supplier": {
    "name": "Vendor / Supplier Company Name",
    "phone": "Phone number or empty string",
    "tax_number": "Tax / NTN / VAT number or empty string",
    "address": "Address or empty string"
  },
  "invoice": {
    "ref": "Invoice / Bill / Reference number",
    "date": "Invoice Date in YYYY-MM-DD format",
    "due_date": "Due date in YYYY-MM-DD format or empty string"
  },
  "items": [
    {
      "name": "Item description or product name",
      "code": "Item code, barcode, SKU or empty string",
      "quantity": 1.0,
      "unit_cost": 0.0,
      "discount": 0.0,
      "tax_percent": 0.0,
      "total": 0.0
    }
  ],
  "financials": {
    "subtotal": 0.0,
    "tax_amount": 0.0,
    "tax_rate": 0.0,
    "discount": 0.0,
    "shipping": 0.0,
    "grand_total": 0.0,
    "notes": "Any payment terms or notes"
  }
}

Rules:
1. Extract ALL line items. For each item provide clear name, quantity, unit_cost, and total.
2. If quantity is missing, default to 1.
3. If unit_cost is missing but total is present, calculate unit_cost = total / quantity.
4. Date MUST be normalized to YYYY-MM-DD.
5. All numeric values must be numbers, not strings.
PROMPT;

        $imageUrl = "data:{$mimeType};base64,{$base64Data}";
        $model = env('OPENAI_MODEL', 'gpt-4o-mini');

        $response = Http::withoutVerifying()
            ->timeout(120)
            ->withHeaders([
                'Authorization' => 'Bearer ' . $apiKey,
                'Content-Type' => 'application/json',
            ])
            ->post('https://api.openai.com/v1/chat/completions', [
                'model' => $model,
                'response_format' => ['type' => 'json_object'],
                'temperature' => 0.1,
                'max_tokens' => 4000,
                'messages' => [
                    [
                        'role' => 'system',
                        'content' => 'You extract purchase bills and return pure JSON conforming to the requested schema.',
                    ],
                    [
                        'role' => 'user',
                        'content' => [
                            ['type' => 'text', 'text' => $prompt],
                            [
                                'type' => 'image_url',
                                'image_url' => ['url' => $imageUrl],
                            ],
                        ],
                    ],
                ],
            ]);

        if ($response->successful()) {
            $json = $response->json();
            $content = $json['choices'][0]['message']['content'] ?? '';
            $parsed = json_decode($this->cleanJsonString($content), true);
            if (is_array($parsed)) {
                return $parsed;
            }
        }

        throw new Exception('OpenAI Error: ' . ($response->json()['error']['message'] ?? $response->body()));
    }

    /**
     * Handle PDF documents when using OpenAI (since OpenAI vision does not accept application/pdf).
     */
    protected function handlePdfWithOpenAI(string $apiKey, string $pdfFilePath): array
    {
        $content = @file_get_contents($pdfFilePath);
        if (!$content) {
            throw new Exception("Unable to read PDF file for scanning.");
        }

        // 1. Try extracting raw text from PDF streams (works for 1-page, 3-page, any digital PDF)
        $extractedText = $this->extractTextFromPdfContent($content);

        if (mb_strlen(trim($extractedText)) > 40) {
            return $this->callOpenAiWithText($apiKey, $extractedText);
        }

        // 2. If text was minimal (scanned PDF), extract all embedded images (page 1, 2, 3...)
        $images = $this->extractAllImagesFromPdfContent($content);
        if (! empty($images)) {
            if (count($images) === 1) {
                return $this->callOpenAI($apiKey, base64_encode($images[0]), 'image/jpeg');
            }
            return $this->callOpenAiWithMultipleImages($apiKey, $images);
        }

        // 3. Fallback: If Gemini key is available, Gemini natively supports application/pdf
        $geminiKey = env('GEMINI_API_KEY') ?: config('services.gemini.key');
        if ($geminiKey) {
            return $this->callGemini($geminiKey, base64_encode($content), 'application/pdf');
        }

        // 4. If we extracted some text even if short, give it a shot with OpenAI
        if (! empty(trim($extractedText))) {
            return $this->callOpenAiWithText($apiKey, $extractedText);
        }

        throw new Exception("PDF scanning: Is PDF se text ya images extract nahi ho sakein. Barah-e-karam bill ki saaf picture (PNG/JPG) upload karein ya text-readable PDF dein.");
    }

    /**
     * Extract plain text from PDF stream objects (pure PHP FlateDecode).
     */
    protected function extractTextFromPdfContent(string $content): string
    {
        $text = '';

        try {
            if (preg_match_all('/stream[\r\n]+(.*?)[\r\n]+endstream/s', $content, $matches)) {
                foreach ($matches[1] as $stream) {
                    $decompressed = @gzuncompress($stream);
                    $data = ($decompressed !== false) ? $decompressed : $stream;

                    if (preg_match_all('/\((.*?)\)\s*T[jJ]/s', $data, $textMatches)) {
                        foreach ($textMatches[1] as $tm) {
                            $cleaned = preg_replace('/\\\([()\\\\])/', '$1', $tm);
                            $text .= ' ' . $cleaned;
                        }
                        $text .= "\n";
                    } elseif (preg_match_all('/\[(.*?)\]\s*TJ/s', $data, $tjMatches)) {
                        foreach ($tjMatches[1] as $arrayContent) {
                            if (preg_match_all('/\((.*?)\)/s', $arrayContent, $subMatches)) {
                                foreach ($subMatches[1] as $sm) {
                                    $cleaned = preg_replace('/\\\([()\\\\])/', '$1', $sm);
                                    $text .= $cleaned;
                                }
                                $text .= ' ';
                            }
                        }
                        $text .= "\n";
                    }
                }
            }

            // Remove non-printable control characters
            $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', ' ', $text);
            $text = preg_replace('/[ \t]+/', ' ', $text);
            $text = preg_replace('/[\r\n]{2,}/', "\n", $text);
        } catch (\Throwable $e) {
            // Fallback
        }

        return trim($text);
    }

    /**
     * Extract all embedded JPEG images from PDF (/Filter /DCTDecode), up to 5 pages.
     */
    protected function extractAllImagesFromPdfContent(string $content): array
    {
        $images = [];
        $offset = 0;

        while (($pos = strpos($content, '/DCTDecode', $offset)) !== false) {
            $streamPos = strpos($content, 'stream', $pos);
            $endstreamPos = strpos($content, 'endstream', $streamPos);
            if ($streamPos !== false && $endstreamPos !== false) {
                $start = $streamPos + 6;
                if (substr($content, $start, 2) === "\r\n") {
                    $start += 2;
                } elseif (substr($content, $start, 1) === "\n" || substr($content, $start, 1) === "\r") {
                    $start += 1;
                }
                $imgData = substr($content, $start, $endstreamPos - $start);
                // Check JPEG magic bytes: FF D8 FF and ignore tiny logos/icons (< 8KB)
                if (str_starts_with($imgData, "\xFF\xD8\xFF") && strlen($imgData) > 8192) {
                    $images[] = $imgData;
                    if (count($images) >= 6) {
                        break;
                    }
                }
            }
            $offset = $pos + 10;
        }

        return $images;
    }

    /**
     * Call OpenAI with multiple scanned page images (e.g. multi-page scanned PDF bill).
     */
    protected function callOpenAiWithMultipleImages(string $apiKey, array $images): array
    {
        $prompt = <<<PROMPT
You are an expert purchase bill / invoice analyzer for an inventory ERP system.
This invoice consists of multiple scanned pages. Read and extract all data across ALL pages.
Combine all line items into one single items list.
Return a STRICT JSON object only.

The JSON schema must be exactly:
{
  "supplier": {
    "name": "Vendor / Supplier Company Name",
    "phone": "Phone number or empty string",
    "tax_number": "Tax / NTN / VAT number or empty string",
    "address": "Address or empty string"
  },
  "invoice": {
    "ref": "Invoice / Bill / Purchase Order / Reference number",
    "date": "Invoice Date in YYYY-MM-DD format",
    "due_date": "Due date in YYYY-MM-DD format or empty string"
  },
  "items": [
    {
      "name": "Item description or product name",
      "code": "Item code, barcode, SKU or empty string",
      "quantity": 1.0,
      "unit_cost": 0.0,
      "discount": 0.0,
      "tax_percent": 0.0,
      "total": 0.0
    }
  ],
  "financials": {
    "subtotal": 0.0,
    "tax_amount": 0.0,
    "tax_rate": 0.0,
    "discount": 0.0,
    "shipping": 0.0,
    "grand_total": 0.0,
    "notes": "Any payment terms or notes"
  }
}

Rules:
1. Extract ALL line items across ALL pages. Do not skip items from page 2 or page 3.
2. If quantity is missing, default to 1.
3. If unit_cost is missing but total is present, calculate unit_cost = total / quantity.
4. Date MUST be normalized to YYYY-MM-DD.
5. All numeric values must be numbers, not strings.
PROMPT;

        $contentParts = [
            ['type' => 'text', 'text' => $prompt],
        ];

        foreach ($images as $imgBytes) {
            $base64 = base64_encode($imgBytes);
            $contentParts[] = [
                'type' => 'image_url',
                'image_url' => ['url' => "data:image/jpeg;base64,{$base64}"],
            ];
        }

        $model = env('OPENAI_MODEL', 'gpt-4o-mini');

        $response = Http::withoutVerifying()
            ->timeout(120)
            ->withHeaders([
                'Authorization' => 'Bearer ' . $apiKey,
                'Content-Type' => 'application/json',
            ])
            ->post('https://api.openai.com/v1/chat/completions', [
                'model' => $model,
                'response_format' => ['type' => 'json_object'],
                'temperature' => 0.1,
                'max_tokens' => 4000,
                'messages' => [
                    [
                        'role' => 'system',
                        'content' => 'You extract purchase bills and return pure JSON conforming to the requested schema.',
                    ],
                    [
                        'role' => 'user',
                        'content' => $contentParts,
                    ],
                ],
            ]);

        if ($response->successful()) {
            $json = $response->json();
            $content = $json['choices'][0]['message']['content'] ?? '';
            $parsed = json_decode($this->cleanJsonString($content), true);
            if (is_array($parsed)) {
                return $parsed;
            }
        }

        throw new Exception('OpenAI Error: ' . ($response->json()['error']['message'] ?? $response->body()));
    }

    /**
     * Call OpenAI Chat Completion with text content extracted from document.
     */
    protected function callOpenAiWithText(string $apiKey, string $invoiceText): array
    {
        $prompt = <<<PROMPT
You are an expert purchase bill / invoice analyzer for an inventory ERP system.
Read and extract all data from this purchase invoice / bill text content.
Return a STRICT JSON object only.

The JSON schema must be exactly:
{
  "supplier": {
    "name": "Vendor / Supplier Company Name",
    "phone": "Phone number or empty string",
    "tax_number": "Tax / NTN / VAT number or empty string",
    "address": "Address or empty string"
  },
  "invoice": {
    "ref": "Invoice / Bill / Purchase Order / Reference number",
    "date": "Invoice Date in YYYY-MM-DD format",
    "due_date": "Due date in YYYY-MM-DD format or empty string"
  },
  "items": [
    {
      "name": "Item description or product name",
      "code": "Item code, barcode, SKU or empty string",
      "quantity": 1.0,
      "unit_cost": 0.0,
      "discount": 0.0,
      "tax_percent": 0.0,
      "total": 0.0
    }
  ],
  "financials": {
    "subtotal": 0.0,
    "tax_amount": 0.0,
    "tax_rate": 0.0,
    "discount": 0.0,
    "shipping": 0.0,
    "grand_total": 0.0,
    "notes": "Any payment terms or notes"
  }
}

Rules:
1. Extract ALL line items. For each item provide clear name, quantity, unit_cost, and total.
2. If quantity is missing, default to 1.
3. If unit_cost is missing but total is present, calculate unit_cost = total / quantity.
4. Date MUST be normalized to YYYY-MM-DD.
5. All numeric values must be numbers, not strings.

Document text content:
---
{$invoiceText}
---
PROMPT;

        $model = env('OPENAI_MODEL', 'gpt-4o-mini');

        $response = Http::withoutVerifying()
            ->timeout(120)
            ->withHeaders([
                'Authorization' => 'Bearer ' . $apiKey,
                'Content-Type' => 'application/json',
            ])
            ->post('https://api.openai.com/v1/chat/completions', [
                'model' => $model,
                'response_format' => ['type' => 'json_object'],
                'temperature' => 0.1,
                'max_tokens' => 4000,
                'messages' => [
                    [
                        'role' => 'system',
                        'content' => 'You extract purchase bills and return pure JSON conforming to the requested schema.',
                    ],
                    [
                        'role' => 'user',
                        'content' => $prompt,
                    ],
                ],
            ]);

        if ($response->successful()) {
            $json = $response->json();
            $content = $json['choices'][0]['message']['content'] ?? '';
            $parsed = json_decode($this->cleanJsonString($content), true);
            if (is_array($parsed)) {
                return $parsed;
            }
        }

        throw new Exception('OpenAI Error: ' . ($response->json()['error']['message'] ?? $response->body()));
    }

    /**
     * Clean JSON string from potential markdown code fences and surrounding text.
     */
    protected function cleanJsonString(string $text): string
    {
        $text = trim($text);

        if (preg_match('/```(?:json)?\s*([\s\S]*?)\s*```/', $text, $matches)) {
            $text = trim($matches[1]);
        }

        $firstBrace = strpos($text, '{');
        $lastBrace = strrpos($text, '}');
        if ($firstBrace !== false && $lastBrace !== false && $lastBrace > $firstBrace) {
            $text = substr($text, $firstBrace, $lastBrace - $firstBrace + 1);
        }

        return trim($text);
    }

    /**
     * Match extracted supplier and products with the database using multi-stage
     * code, normalized text, bidirectional containment, and token/fuzzy scoring.
     */
    public function matchWithInventory(array $data, ?int $warehouseId = null): array
    {
        // 1. Supplier Matching
        $supplierData = $data['supplier'] ?? [];
        $supplierName = trim((string) ($supplierData['name'] ?? ''));
        $supplierPhone = trim((string) ($supplierData['phone'] ?? ''));
        $supplierTax = trim((string) ($supplierData['tax_number'] ?? ''));

        $matchedProvider = $this->findBestSupplierMatch($supplierName, $supplierPhone, $supplierTax);

        $supplierResult = [
            'matched' => (bool) $matchedProvider,
            'id' => $matchedProvider ? $matchedProvider->id : null,
            'name' => $matchedProvider ? $matchedProvider->name : ($supplierName ?: 'Unknown Supplier'),
            'extracted_name' => $supplierName,
            'phone' => $supplierPhone ?: ($matchedProvider ? $matchedProvider->phone : ''),
            'tax_number' => ($supplierData['tax_number'] ?? '') ?: ($matchedProvider ? $matchedProvider->tax_number : ''),
            'address' => ($supplierData['address'] ?? '') ?: ($matchedProvider ? $matchedProvider->adresse : ''),
            'is_new' => ! $matchedProvider,
        ];

        // 2. Invoice Metadata
        $invoiceData = $data['invoice'] ?? [];
        $invoiceRef = trim((string) ($invoiceData['ref'] ?? ''));
        $invoiceDate = trim((string) ($invoiceData['date'] ?? date('Y-m-d')));

        // Basic date format validation
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $invoiceDate)) {
            $invoiceDate = date('Y-m-d');
        }

        // 3. Build searchable product catalog (active products + variants + optional warehouse stock)
        $catalog = $this->buildSearchableCatalog($warehouseId);

        // 4. Line Items Matching
        $rawItems = $data['items'] ?? [];
        $matchedItems = [];

        foreach ($rawItems as $index => $item) {
            $itemName = trim((string) ($item['name'] ?? ''));
            $itemCode = trim((string) ($item['code'] ?? ''));
            if (preg_match('/^NEW_\d+$/i', $itemCode)) {
                $itemCode = '';
            }

            $quantity = max((float) ($item['quantity'] ?? 1), 0.01);
            $unitCost = (float) ($item['unit_cost'] ?? 0);
            $itemDiscount = (float) ($item['discount'] ?? 0);
            $taxPercent = (float) ($item['tax_percent'] ?? 0);
            $itemTotal = (float) ($item['total'] ?? ($quantity * $unitCost));

            $matchOutcome = $this->findBestProductMatch($itemName, $itemCode, $catalog);
            $bestMatch = $matchOutcome['match'];
            $suggestions = $matchOutcome['suggestions'];

            if ($bestMatch) {
                $effectiveCost = $unitCost > 0 ? $unitCost : (float) $bestMatch['cost'];
                $effectiveTax = $taxPercent > 0 ? $taxPercent : (float) $bestMatch['tax_percent'];
                $effectiveSubtotal = $itemTotal > 0 ? $itemTotal : ($quantity * $effectiveCost);

                $matchedItems[] = [
                    'detail_id' => $index + 1,
                    'matched' => true,
                    'is_new' => false,
                    'match_score' => $matchOutcome['score'],
                    'match_type' => $matchOutcome['match_type'],
                    'product_id' => $bestMatch['product_id'],
                    'product_variant_id' => $bestMatch['product_variant_id'],
                    'name' => $bestMatch['name'],
                    'code' => $bestMatch['code'],
                    'extracted_name' => $itemName,
                    'extracted_code' => $itemCode,
                    'quantity' => $quantity,
                    'cost' => $effectiveCost,
                    'Unit_cost' => $effectiveCost,
                    'Net_cost' => $effectiveCost,
                    'fix_cost' => (float) $bestMatch['cost'],
                    'discount' => $itemDiscount,
                    'DiscountNet' => $itemDiscount,
                    'discount_Method' => '2',
                    'tax_percent' => $effectiveTax,
                    'taxe' => 0,
                    'tax_method' => $bestMatch['tax_method'],
                    'unitPurchase' => $bestMatch['unitPurchase'],
                    'purchase_unit_id' => $bestMatch['purchase_unit_id'],
                    'stock' => (float) $bestMatch['stock'],
                    'subtotal' => $effectiveSubtotal,
                    'is_imei' => (bool) $bestMatch['is_imei'],
                    'is_batch_tracked' => (bool) $bestMatch['is_batch_tracked'],
                    'batches' => [],
                    'suggestions' => $suggestions,
                ];
            } else {
                // Unmatched / New product
                $matchedItems[] = [
                    'detail_id' => $index + 1,
                    'matched' => false,
                    'is_new' => true,
                    'match_score' => $matchOutcome['score'],
                    'match_type' => 'none',
                    'product_id' => null,
                    'product_variant_id' => null,
                    'name' => $itemName ?: 'Unmatched Item #' . ($index + 1),
                    'code' => $itemCode,
                    'extracted_name' => $itemName,
                    'extracted_code' => $itemCode,
                    'quantity' => $quantity,
                    'cost' => $unitCost,
                    'Unit_cost' => $unitCost,
                    'Net_cost' => $unitCost,
                    'fix_cost' => $unitCost,
                    'discount' => $itemDiscount,
                    'DiscountNet' => $itemDiscount,
                    'discount_Method' => '2',
                    'tax_percent' => $taxPercent,
                    'taxe' => 0,
                    'tax_method' => '1',
                    'unitPurchase' => 'pc',
                    'purchase_unit_id' => null,
                    'stock' => 0,
                    'subtotal' => $itemTotal > 0 ? $itemTotal : ($quantity * $unitCost),
                    'is_imei' => false,
                    'is_batch_tracked' => false,
                    'batches' => [],
                    'suggestions' => $suggestions,
                ];
            }
        }

        // 5. Financials
        $financials = $data['financials'] ?? [];
        $grandTotal = (float) ($financials['grand_total'] ?? 0);
        $taxAmount = (float) ($financials['tax_amount'] ?? 0);
        $taxRate = (float) ($financials['tax_rate'] ?? 0);
        $discount = (float) ($financials['discount'] ?? 0);
        $shipping = (float) ($financials['shipping'] ?? 0);
        $notes = trim((string) ($financials['notes'] ?? ''));

        // If items sum up but grand total wasn't provided
        $computedItemsSubtotal = array_sum(array_column($matchedItems, 'subtotal'));
        if ($grandTotal <= 0 && $computedItemsSubtotal > 0) {
            $grandTotal = $computedItemsSubtotal - $discount + $taxAmount + $shipping;
        }

        return [
            'success' => true,
            'supplier' => $supplierResult,
            'invoice' => [
                'ref' => $invoiceRef,
                'date' => $invoiceDate,
                'due_date' => $invoiceData['due_date'] ?? null,
            ],
            'items' => $matchedItems,
            'total_items_count' => count($matchedItems),
            'matched_items_count' => count(array_filter($matchedItems, fn($i) => $i['matched'])),
            'financials' => [
                'subtotal' => $computedItemsSubtotal,
                'tax_amount' => $taxAmount,
                'tax_rate' => $taxRate,
                'discount' => $discount,
                'shipping' => $shipping,
                'grand_total' => $grandTotal,
                'notes' => $notes,
            ],
        ];
    }

    /**
     * Find the best matching supplier in DB using phone, tax number, normalized name, and fuzzy tokens.
     */
    protected function findBestSupplierMatch(string $name, string $phone, string $taxNumber): ?Provider
    {
        $providers = Provider::whereNull('deleted_at')->get();
        if ($providers->isEmpty()) {
            return null;
        }

        $phoneDigits = preg_replace('/[^0-9]/', '', $phone);
        if (strlen($phoneDigits) >= 7) {
            $phoneTail = substr($phoneDigits, -7);
            foreach ($providers as $provider) {
                $pDigits = preg_replace('/[^0-9]/', '', (string) $provider->phone);
                if (strlen($pDigits) >= 7 && (str_contains($pDigits, $phoneTail) || str_contains($phoneDigits, substr($pDigits, -7)))) {
                    return $provider;
                }
            }
        }

        $taxNorm = $this->normalizeCode($taxNumber);
        if (strlen($taxNorm) >= 5) {
            foreach ($providers as $provider) {
                $pTax = $this->normalizeCode((string) $provider->tax_number);
                if ($pTax !== '' && $pTax === $taxNorm) {
                    return $provider;
                }
            }
        }

        if ($name === '') {
            return null;
        }

        $queryNorm = $this->normalizeText($name);
        $queryTokens = $this->tokenizeText($queryNorm);

        $bestProvider = null;
        $bestScore = 0;

        foreach ($providers as $provider) {
            $candNorm = $this->normalizeText((string) $provider->name);
            if ($candNorm === '') {
                continue;
            }
            if ($candNorm === $queryNorm) {
                return $provider;
            }

            $candTokens = $this->tokenizeText($candNorm);
            $score = $this->scoreTextSimilarity($queryNorm, $queryTokens, $candNorm, $candTokens, false);
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestProvider = $provider;
            }
        }

        return ($bestScore >= 72) ? $bestProvider : null;
    }

    /**
     * Load all active products & variants once for fast in-memory matching.
     */
    protected function buildSearchableCatalog(?int $warehouseId = null): array
    {
        $products = Product::with('unitPurchase')
            ->whereNull('deleted_at')
            ->get([
                'id', 'code', 'name', 'cost', 'price', 'TaxNet', 'tax_method',
                'unit_purchase_id', 'is_batch_tracked', 'is_imei', 'is_variant', 'type',
            ]);

        $variantsByProduct = ProductVariant::whereNull('deleted_at')
            ->get(['id', 'product_id', 'code', 'name', 'cost', 'price'])
            ->groupBy('product_id');

        $stockMap = [];
        if ($warehouseId) {
            $stocks = product_warehouse::where('warehouse_id', $warehouseId)
                ->whereNull('deleted_at')
                ->get(['product_id', 'product_variant_id', 'qte']);
            foreach ($stocks as $st) {
                $k = $st->product_id . ':' . ($st->product_variant_id ?? '0');
                $stockMap[$k] = (float) $st->qte;
            }
        }

        $catalog = [];

        foreach ($products as $product) {
            $unitName = $product->unitPurchase ? $product->unitPurchase->ShortName : 'pc';
            $unitId = $product->unit_purchase_id ?: 1;
            $variants = $variantsByProduct->get($product->id);

            if ($variants && $variants->isNotEmpty()) {
                foreach ($variants as $variant) {
                    $displayName = trim($product->name . ' - ' . $variant->name);
                    $variantCode = trim((string) ($variant->code ?: $product->code));
                    $normName = $this->normalizeText($displayName);
                    $stockKey = $product->id . ':' . $variant->id;

                    $catalog[] = [
                        'product_id' => $product->id,
                        'product_variant_id' => $variant->id,
                        'name' => $displayName,
                        'code' => $variantCode,
                        'code_norm' => $this->normalizeCode($variantCode),
                        'name_norm' => $normName,
                        'tokens' => $this->tokenizeText($normName),
                        'spec_tokens' => $this->extractSpecTokens($normName),
                        'cost' => (float) ($variant->cost > 0 ? $variant->cost : $product->cost),
                        'tax_percent' => (float) ($product->TaxNet ?? 0),
                        'tax_method' => (string) ($product->tax_method ?? '1'),
                        'unitPurchase' => $unitName,
                        'purchase_unit_id' => $unitId,
                        'stock' => $stockMap[$stockKey] ?? 0.0,
                        'is_imei' => (bool) $product->is_imei,
                        'is_batch_tracked' => (bool) $product->is_batch_tracked,
                    ];
                }
            } else {
                $normName = $this->normalizeText((string) $product->name);
                $stockKey = $product->id . ':0';

                $catalog[] = [
                    'product_id' => $product->id,
                    'product_variant_id' => null,
                    'name' => $product->name,
                    'code' => (string) $product->code,
                    'code_norm' => $this->normalizeCode((string) $product->code),
                    'name_norm' => $normName,
                    'tokens' => $this->tokenizeText($normName),
                    'spec_tokens' => $this->extractSpecTokens($normName),
                    'cost' => (float) $product->cost,
                    'tax_percent' => (float) ($product->TaxNet ?? 0),
                    'tax_method' => (string) ($product->tax_method ?? '1'),
                    'unitPurchase' => $unitName,
                    'purchase_unit_id' => $unitId,
                    'stock' => $stockMap[$stockKey] ?? 0.0,
                    'is_imei' => (bool) $product->is_imei,
                    'is_batch_tracked' => (bool) $product->is_batch_tracked,
                ];
            }
        }

        return $catalog;
    }

    /**
     * Find the best matching catalog item and top suggestions for an extracted line item.
     */
    protected function findBestProductMatch(string $itemName, string $itemCode, array $catalog): array
    {
        $codeNorm = $this->normalizeCode($itemCode);
        $queryNorm = $this->normalizeText($itemName);
        $queryTokens = $this->tokenizeText($queryNorm);
        $querySpecTokens = $this->extractSpecTokens($queryNorm);

        $scored = [];

        foreach ($catalog as $entry) {
            $score = 0;
            $matchType = 'none';

            // Stage 1: Exact / normalized code match
            if ($itemCode !== '' && strcasecmp($entry['code'], $itemCode) === 0) {
                $score = 100;
                $matchType = 'exact_code';
            } elseif ($codeNorm !== '' && strlen($codeNorm) >= 3 && $entry['code_norm'] === $codeNorm) {
                $score = 98;
                $matchType = 'normalized_code';
            }

            // Stage 2: Exact normalized name match
            if ($score < 100 && $queryNorm !== '' && $entry['name_norm'] === $queryNorm) {
                $score = 100;
                $matchType = 'exact_name';
            }

            // Stage 3: Code embedded inside extracted description (if code length >= 4)
            if ($score < 96 && $queryNorm !== '' && strlen($entry['code_norm']) >= 4) {
                if (str_contains(strtoupper(preg_replace('/[^A-Z0-9]/i', '', $itemName)), $entry['code_norm'])) {
                    $score = 96;
                    $matchType = 'code_in_name';
                }
            }

            // Stage 4: Bidirectional containment + token-set & fuzzy similarity
            if ($score === 0 && $queryNorm !== '' && $entry['name_norm'] !== '') {
                $textScore = $this->scoreTextSimilarity(
                    $queryNorm,
                    $queryTokens,
                    $entry['name_norm'],
                    $entry['tokens'],
                    true,
                    $querySpecTokens,
                    $entry['spec_tokens']
                );
                if ($textScore > 0) {
                    $score = $textScore;
                    $matchType = $textScore >= 85 ? 'fuzzy_high' : 'fuzzy_token';
                }
            }

            if ($score >= 35) {
                $scored[] = [
                    'score' => $score,
                    'match_type' => $matchType,
                    'entry' => $entry,
                ];
            }
        }

        if (empty($scored)) {
            return [
                'match' => null,
                'score' => 0,
                'match_type' => 'none',
                'suggestions' => [],
            ];
        }

        usort($scored, fn ($a, $b) => $b['score'] <=> $a['score']);

        $top = $scored[0];
        $secondScore = isset($scored[1]) ? $scored[1]['score'] : 0;

        // Auto-match if high confidence or clear winner without ambiguity
        $autoMatched = null;
        if ($top['score'] >= 95) {
            $autoMatched = $top;
        } elseif ($top['score'] >= 72 && ($top['score'] - $secondScore >= 4 || $top['score'] >= 84)) {
            $autoMatched = $top;
        }

        $suggestions = array_map(function ($row) {
            $e = $row['entry'];
            return [
                'product_id' => $e['product_id'],
                'product_variant_id' => $e['product_variant_id'],
                'name' => $e['name'],
                'code' => $e['code'],
                'cost' => $e['cost'],
                'tax_percent' => $e['tax_percent'],
                'tax_method' => $e['tax_method'],
                'unitPurchase' => $e['unitPurchase'],
                'purchase_unit_id' => $e['purchase_unit_id'],
                'stock' => $e['stock'],
                'is_imei' => $e['is_imei'],
                'is_batch_tracked' => $e['is_batch_tracked'],
                'score' => $row['score'],
            ];
        }, array_slice($scored, 0, 5));

        return [
            'match' => $autoMatched ? $autoMatched['entry'] : null,
            'score' => $top['score'],
            'match_type' => $autoMatched ? $autoMatched['match_type'] : 'none',
            'suggestions' => $suggestions,
        ];
    }

    /**
     * Normalize text for matching: lowercase, convert separators to spaces (keeping decimals like 1.5), collapse whitespace.
     */
    public function normalizeText(string $text): string
    {
        $s = mb_strtolower(trim($text), 'UTF-8');
        $s = preg_replace('/(?<!\d)\.(?!\d)/', ' ', $s);
        $s = preg_replace('/[\/\\\-_\(\)\[\],:;+&*#"\']+/', ' ', $s);
        $s = preg_replace('/\s+/', ' ', $s);
        return trim($s);
    }

    protected function normalizeCode(string $code): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper(trim($code)));
    }

    protected function tokenizeText(string $norm): array
    {
        if ($norm === '') {
            return [];
        }
        $stopWords = ['pc', 'pcs', 'piece', 'pieces', 'pkt', 'pack', 'box', 'nos', 'qty', 'unit', 'units', 'item', 'the', 'and', 'with', 'for'];
        $parts = explode(' ', $norm);
        $tokens = [];
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '' || in_array($part, $stopWords, true)) {
                continue;
            }
            $tokens[] = $part;
        }
        return ! empty($tokens) ? array_values(array_unique($tokens)) : explode(' ', $norm);
    }

    protected function extractSpecTokens(string $norm): array
    {
        if ($norm === '') {
            return [];
        }
        $specs = [];
        foreach (explode(' ', $norm) as $tok) {
            if (preg_match('/\d/', $tok)) {
                $specs[] = $tok;
            }
        }
        return array_values(array_unique($specs));
    }

    /**
     * Score similarity between two normalized strings/token sets on a 0..99 scale.
     */
    protected function scoreTextSimilarity(
        string $queryNorm,
        array $queryTokens,
        string $candNorm,
        array $candTokens,
        bool $checkSpecs = true,
        array $querySpecs = [],
        array $candSpecs = []
    ): int {
        if ($queryNorm === '' || $candNorm === '') {
            return 0;
        }

        // Bidirectional token similarity (order-independent + minor spelling tolerance)
        $queryMatchSum = 0.0;
        foreach ($queryTokens as $qt) {
            $bestTok = 0.0;
            foreach ($candTokens as $ct) {
                if ($qt === $ct) {
                    $bestTok = 1.0;
                    break;
                }
                if (strlen($qt) >= 4 && strlen($ct) >= 4) {
                    similar_text($qt, $ct, $pct);
                    if ($pct >= 74) {
                        $bestTok = max($bestTok, $pct / 100.0);
                    }
                }
            }
            $queryMatchSum += $bestTok;
        }

        $candMatchSum = 0.0;
        foreach ($candTokens as $ct) {
            $bestTok = 0.0;
            foreach ($queryTokens as $qt) {
                if ($ct === $qt) {
                    $bestTok = 1.0;
                    break;
                }
                if (strlen($ct) >= 4 && strlen($qt) >= 4) {
                    similar_text($ct, $qt, $pct);
                    if ($pct >= 74) {
                        $bestTok = max($bestTok, $pct / 100.0);
                    }
                }
            }
            $candMatchSum += $bestTok;
        }

        $qCount = max(count($queryTokens), 1);
        $cCount = max(count($candTokens), 1);
        $qRecall = $queryMatchSum / $qCount;
        $cRecall = $candMatchSum / $cCount;

        $tokenScore = ($qRecall + $cRecall) > 0
            ? (2.0 * $qRecall * $cRecall) / ($qRecall + $cRecall)
            : 0.0;

        // Boost when ALL tokens of one string match cleanly into the other (extra descriptive words on bill)
        if ($cRecall >= 0.99 && $qRecall >= 0.5) {
            $tokenScore = max($tokenScore, 0.72 + (0.25 * $qRecall));
        } elseif ($qRecall >= 0.99 && $cRecall >= 0.5) {
            $tokenScore = max($tokenScore, 0.72 + (0.25 * $cRecall));
        }

        similar_text($queryNorm, $candNorm, $overallPct);
        $overallSim = $overallPct / 100.0;

        // Compare sorted tokens too so reordered words (e.g. "Anker Cable 60W 1M" vs "Anker 60w 1m cable") score accurately
        $qSorted = $queryTokens;
        $cSorted = $candTokens;
        sort($qSorted);
        sort($cSorted);
        similar_text(implode(' ', $qSorted), implode(' ', $cSorted), $sortedPct);
        $overallSim = max($overallSim, $sortedPct / 100.0);

        $containBonus = 0.0;
        if (strlen($candNorm) >= 4 && strlen($queryNorm) >= 4) {
            if (str_contains($queryNorm, $candNorm) || str_contains($candNorm, $queryNorm)) {
                $containBonus = 0.16;
            }
        }

        // Penalize conflicting model numbers / wattages / lengths (e.g. 60w vs 240w, 1m vs 1.5m)
        $specPenalty = 0.0;
        if ($checkSpecs && (! empty($querySpecs) || ! empty($candSpecs))) {
            $missingInCand = array_diff($querySpecs, $candSpecs);
            $missingInQuery = array_diff($candSpecs, $querySpecs);
            if (! empty($missingInCand) && ! empty($missingInQuery)) {
                $specPenalty = 0.38;
            } elseif (! empty($missingInCand) || ! empty($missingInQuery)) {
                // One side has an extra number token (e.g. "20w" vs missing wattage)
                $specPenalty = 0.10;
            }
        }

        $raw = (0.65 * $tokenScore) + (0.35 * $overallSim) + $containBonus - $specPenalty;
        return (int) round(max(0.0, min(0.99, $raw)) * 100);
    }
}
