<?php

namespace App\Services;

use App\Enums\PaymentMethod;
use App\Models\Customer;
use App\Models\ProductCatalog;
use App\Rules\BangladeshPhoneRule;
use App\Support\BangladeshPhone;
use App\Support\ErpMoney;
use Illuminate\Support\Collection;

class QuickFillParser
{
    /**
     * Parse raw pasted Bangla/English customer message into structured order fields,
     * preview items with status badges (found | check | missing), and unused lines.
     *
     * @param  Collection<int, ProductCatalog>|null  $activeCatalog  Optional override for pure unit testing
     * @param  Customer|null  $matchedCustomerOverride  Optional override for pure unit testing
     * @return array<string, mixed>
     */
    public function parse(
        string $rawText,
        ?Collection $activeCatalog = null,
        ?Customer $matchedCustomerOverride = null,
        bool $lookupCustomerInDb = true,
    ): array {
        $catalog = $activeCatalog ?? ProductCatalog::query()
            ->where('is_active', true)
            ->orderBy('model_code')
            ->get(['id', 'model_code', 'model_name', 'standard_price', 'category']);

        $extracted = $this->extractLines($rawText);

        $name = $extracted['name'];
        $rawPhone = $extracted['phone'];
        $rawAddress = $extracted['address'];
        $rawMattress = $extracted['mattress_price'];
        $rawDeliveryCharge = $extracted['delivery_charge'];
        $rawAdvance = $extracted['advance'];
        $rawTotal = $extracted['total'];
        $rawDue = $extracted['due'];
        $rawDiscount = $extracted['discount'];
        $rawItems = $extracted['items'];
        $unmatchedLines = $extracted['unmatched_lines'];

        $preview = [];

        // 1. Phone & Customer Lookup (handles spaces, dashes, +88, 0088, Bangla digits, hidden chars, and 2 pasted numbers)
        $extractedPhones = $rawPhone !== null ? BangladeshPhone::extractAll($rawPhone) : [];
        $normalizedPhone = $extractedPhones[0] ?? ($rawPhone !== null ? $this->normalizePhone($rawPhone) : null);
        $phoneValid = $normalizedPhone !== null && $this->isValidBangladeshPhone($normalizedPhone);

        if (count($extractedPhones) > 1) {
            foreach (array_slice($extractedPhones, 1) as $extraPhone) {
                $unmatchedLines[] = 'অতিরিক্ত ফোন : '.$extraPhone;
            }
        }

        $existingCustomer = null;
        if ($phoneValid) {
            if ($matchedCustomerOverride !== null) {
                $existingCustomer = $matchedCustomerOverride;
            } elseif ($lookupCustomerInDb) {
                $existingCustomer = Customer::query()
                    ->where('primary_phone', $normalizedPhone)
                    ->first();
            }
        }

        // Name preview
        if ($name !== null && $name !== '') {
            $nameStatus = 'found';
            $nameReason = null;

            if ($existingCustomer && mb_strtolower(trim($existingCustomer->full_name)) !== mb_strtolower(trim($name))) {
                $nameStatus = 'check';
                $nameReason = "Name differs from saved customer ({$existingCustomer->full_name})";
            }

            $preview[] = [
                'key' => 'name',
                'label' => 'Customer Name',
                'value' => $name,
                'status' => $nameStatus,
                'reason' => $nameReason,
            ];
        } else {
            $preview[] = [
                'key' => 'name',
                'label' => 'Customer Name',
                'value' => $existingCustomer?->full_name,
                'status' => $existingCustomer ? 'found' : 'missing',
                'reason' => $existingCustomer ? 'Filled from existing customer' : 'Not found in message',
            ];
        }

        // Phone preview
        if ($rawPhone === null) {
            $preview[] = [
                'key' => 'phone',
                'label' => 'Phone',
                'value' => null,
                'status' => 'missing',
                'reason' => 'Not found in message',
            ];
        } elseif (! $phoneValid) {
            $preview[] = [
                'key' => 'phone',
                'label' => 'Phone',
                'value' => $normalizedPhone ?? $rawPhone,
                'status' => 'check',
                'reason' => 'Invalid Bangladesh mobile number (expected 01XXXXXXXXX)',
            ];
        } elseif ($existingCustomer) {
            $preview[] = [
                'key' => 'phone',
                'label' => 'Phone',
                'value' => $normalizedPhone,
                'status' => 'found',
                'reason' => "Existing customer found: {$existingCustomer->full_name} ({$existingCustomer->customer_code})",
            ];
        } else {
            $preview[] = [
                'key' => 'phone',
                'label' => 'Phone',
                'value' => $normalizedPhone,
                'status' => 'found',
                'reason' => 'New customer will be filled',
            ];
        }

        // 2. Address
        $addressParts = $rawAddress !== null ? $this->parseAddressParts($rawAddress) : [
            'delivery_location' => null,
            'street_address' => null,
            'area_thana' => null,
            'district' => null,
        ];

        if ($addressParts['delivery_location'] !== null) {
            $subParts = array_filter([
                $addressParts['area_thana'] ? "Thana: {$addressParts['area_thana']}" : null,
                $addressParts['district'] ? "District: {$addressParts['district']}" : null,
            ]);
            $preview[] = [
                'key' => 'delivery_location',
                'label' => 'Delivery Location',
                'value' => str_replace("\n", ', ', $addressParts['delivery_location']),
                'status' => 'found',
                'reason' => count($subParts) > 0 ? implode(' · ', $subParts) : null,
            ];
        } else {
            $preview[] = [
                'key' => 'delivery_location',
                'label' => 'Delivery Location',
                'value' => null,
                'status' => 'missing',
                'reason' => 'Not found in message',
            ];
        }

        // 3. Items (Products, Qty, Color, Wood, Size, Manual Unit Price — never auto-filled from catalog)
        $parsedItems = [];
        $subTotal = 0.0;
        $allPricesKnown = count($rawItems) > 0;

        foreach ($rawItems as $idx => $rawItem) {
            $itemNum = $idx + 1;
            $itemPrefix = count($rawItems) > 1 ? "Item {$itemNum} · " : '';

            $modelMatch = $this->matchCatalogModel($rawItem['product'] ?? null, $catalog);
            $matchedProduct = $modelMatch['product'];

            $qty = max(1, (int) ($rawItem['quantity'] ?? 1));
            $color = $rawItem['color'] ?? null;
            $woodResult = $this->mapWood($rawItem['wood'] ?? null);
            $sizeResult = $this->parseSize($rawItem['size'] ?? null);
            $pastedPrice = isset($rawItem['price']) ? $this->parseAmount($rawItem['price']) : null;

            $catalogPrice = ($matchedProduct && (float) $matchedProduct->standard_price > 0)
                ? (float) $matchedProduct->standard_price
                : null;
            $unitPrice = null;
            $priceStatus = 'missing';
            $priceReason = 'Price not found';

            if ($pastedPrice !== null && $pastedPrice > 0) {
                if ($qty > 1) {
                    $unitPrice = round($pastedPrice / $qty, 2);
                    $pFmt = str_replace('৳ ', '৳', ErpMoney::format($pastedPrice));
                    $uFmt = str_replace('৳ ', '৳', ErpMoney::format($unitPrice));
                    $priceStatus = 'check';
                    $priceReason = "Price {$pFmt} for {$qty} pcs → unit {$uFmt}, please confirm";
                } else {
                    $unitPrice = round($pastedPrice, 2);
                    $priceStatus = 'found';
                    $priceReason = null;
                }

                if ($catalogPrice !== null && ($unitPrice < ($catalogPrice * 0.5) || $unitPrice > ($catalogPrice * 2.0))) {
                    $catFmt = str_replace('৳ ', '৳', ErpMoney::format($catalogPrice));
                    $unusualMsg = "Price looks unusual (catalog {$catFmt}) — please check.";
                    $priceStatus = 'check';
                    $priceReason = $priceReason ? "{$priceReason} · {$unusualMsg}" : $unusualMsg;
                }

                $subTotal = round($subTotal + ($unitPrice * $qty), 2);
            } else {
                $allPricesKnown = false;
            }

            $parsedItems[] = [
                'index' => $idx,
                'raw_product' => $rawItem['product'] ?? null,
                'product_id' => $matchedProduct?->id,
                'model_code' => $matchedProduct?->model_code,
                'model_name' => $matchedProduct?->model_name,
                'catalog_price' => $catalogPrice,
                'pasted_price' => $pastedPrice,
                'unit_price' => $unitPrice,
                'item_discount' => 0.0,
                'match_status' => $modelMatch['status'],
                'match_reason' => $modelMatch['reason'],
                'candidates' => $modelMatch['candidates'],
                'quantity' => $qty,
                'polish_color' => $color,
                'wood_type' => $woodResult['value'],
                'wood_raw' => $rawItem['wood'] ?? null,
                'wood_status' => $woodResult['status'],
                'wood_reason' => $woodResult['reason'],
                'size_type' => $sizeResult['size_type'],
                'custom_size' => $sizeResult['custom_size'],
                'size_normalized' => $sizeResult['normalized'],
                'size_raw' => $rawItem['size'] ?? null,
            ];

            // Preview rows for this item
            $preview[] = [
                'key' => "item_{$idx}_product",
                'label' => "{$itemPrefix}Model",
                'value' => $matchedProduct
                    ? "{$matchedProduct->model_code} — {$matchedProduct->model_name} (×{$qty})"
                    : ($rawItem['product'] ?? null),
                'status' => $modelMatch['status'],
                'reason' => $modelMatch['reason'],
                'item_index' => $idx,
                'candidates' => $modelMatch['candidates'],
            ];

            if ($color !== null) {
                $preview[] = [
                    'key' => "item_{$idx}_color",
                    'label' => "{$itemPrefix}Color",
                    'value' => $color,
                    'status' => 'found',
                    'reason' => null,
                ];
            }

            if (isset($rawItem['wood'])) {
                $preview[] = [
                    'key' => "item_{$idx}_wood",
                    'label' => "{$itemPrefix}Wood",
                    'value' => $woodResult['value'] ?? $rawItem['wood'],
                    'status' => $woodResult['status'],
                    'reason' => $woodResult['reason'],
                ];
            }

            if (isset($rawItem['size'])) {
                $sizeLabel = $sizeResult['size_type'] === 'Regular'
                    ? "Regular ({$sizeResult['normalized']})"
                    : "Custom ({$sizeResult['custom_size']})";
                $preview[] = [
                    'key' => "item_{$idx}_size",
                    'label' => "{$itemPrefix}Size",
                    'value' => $sizeLabel,
                    'status' => 'found',
                    'reason' => null,
                ];
            }

            $preview[] = [
                'key' => "item_{$idx}_price",
                'label' => "{$itemPrefix}Unit Price",
                'value' => $unitPrice !== null ? str_replace('৳ ', '৳', ErpMoney::format($unitPrice)) : null,
                'status' => $priceStatus,
                'reason' => $priceReason,
            ];
        }

        if (count($rawItems) === 0) {
            $preview[] = [
                'key' => 'items',
                'label' => 'Product / Model',
                'value' => null,
                'status' => 'missing',
                'reason' => 'No product line found',
            ];
        }

        // 4. Discount (ONLY when pasted text has an explicit discount line; never auto-calculated from catalog)
        $explicitDiscount = $rawDiscount !== null ? $this->parseAmount($rawDiscount) : null;
        $finalDiscount = ($explicitDiscount !== null && $explicitDiscount > 0) ? $explicitDiscount : null;

        if ($finalDiscount !== null) {
            $preview[] = [
                'key' => 'discount',
                'label' => 'Discount',
                'value' => str_replace('৳ ', '৳', ErpMoney::format($finalDiscount)),
                'status' => 'found',
                'reason' => 'From pasted discount line',
            ];
        }

        // 5. Delivery Charge
        // 5a. Mattress (optional)
        $mattressPrice = null;
        if ($rawMattress !== null) {
            $mattressParsed = $this->parseMattressValue($rawMattress);
            $mattressPrice = $mattressParsed['amount'];
            $preview[] = [
                'key' => 'mattress_price',
                'label' => 'Mattress',
                'value' => $mattressParsed['display'],
                'status' => $mattressParsed['status'],
                'reason' => $mattressParsed['reason'],
            ];
        }

        // 5b. Delivery Charge (3 states: explicit free/ফ্রি -> Free; > 0 -> Charged; 0 / 00 / 0.00 / empty -> Not decided yet)
        $deliveryCharge = null;
        $isFreeDelivery = false;
        if ($rawDeliveryCharge !== null) {
            $cleanDel = mb_strtolower(trim($this->banglaToEnglishDigits($rawDeliveryCharge)));
            $isExplicitFree = in_array($cleanDel, ['free', 'ফ্রি', 'বিনামূল্যে', 'ফ্রি ডেলিভারি', 'free delivery'], true);

            if ($isExplicitFree) {
                $deliveryCharge = 0.0;
                $isFreeDelivery = true;
                $preview[] = [
                    'key' => 'delivery_charge',
                    'label' => 'Delivery Charge',
                    'value' => 'Free',
                    'status' => 'found',
                    'reason' => 'Free delivery (included in price)',
                ];
            } else {
                $parsedAmount = $this->parseAmount($rawDeliveryCharge);
                if ($parsedAmount !== null && $parsedAmount > 0.0) {
                    $deliveryCharge = $parsedAmount;
                    $preview[] = [
                        'key' => 'delivery_charge',
                        'label' => 'Delivery Charge',
                        'value' => ErpMoney::format($deliveryCharge),
                        'status' => 'found',
                        'reason' => null,
                    ];
                } else {
                    // 0, 00, 0.00, N/A, or empty -> Not decided yet (never treated as Free)
                    $deliveryCharge = null;
                    $isFreeDelivery = false;
                    $preview[] = [
                        'key' => 'delivery_charge',
                        'label' => 'Delivery Charge',
                        'value' => 'Not decided yet',
                        'status' => 'found',
                        'reason' => 'Can be set later or ticked Free',
                    ];
                }
            }
        }

        // 6. Advance & Payment Method
        $advance = $rawAdvance !== null ? $this->parseAmount($rawAdvance) : null;
        $advanceMethod = $this->detectPaymentMethod($rawAdvance ?? '', $rawText);

        if ($advance !== null && $advance > 0) {
            $methodEnum = $advanceMethod ? PaymentMethod::tryFrom($advanceMethod) : null;
            $preview[] = [
                'key' => 'advance_paid',
                'label' => 'Advance',
                'value' => ErpMoney::format($advance).($methodEnum ? " ({$methodEnum->label()})" : ''),
                'status' => $methodEnum ? 'found' : 'check',
                'reason' => $methodEnum ? null : 'Select payment method',
            ];
        } elseif ($advance !== null) {
            $preview[] = [
                'key' => 'advance_paid',
                'label' => 'Advance',
                'value' => ErpMoney::format(0),
                'status' => 'found',
                'reason' => null,
            ];
        }

        // 7. Total & Due cross-checks (never filled into form)
        $pastedTotal = $rawTotal !== null ? $this->parseAmount($rawTotal) : null;
        $pastedDue = $rawDue !== null ? $this->parseAmount($rawDue) : null;

        $calculatedGrandTotal = $allPricesKnown
            ? round(max(0.0, $subTotal - (float) ($finalDiscount ?? 0.0)) + (float) ($mattressPrice ?? 0.0) + (float) ($deliveryCharge ?? 0.0), 2)
            : null;
        $calculatedDue = $calculatedGrandTotal !== null
            ? round(max(0.0, $calculatedGrandTotal - (float) ($advance ?? 0.0)), 2)
            : null;

        $totalCheck = null;
        if ($pastedTotal !== null) {
            if ($calculatedGrandTotal === null) {
                $totalCheck = [
                    'status' => 'check',
                    'pasted' => $pastedTotal,
                    'calculated' => null,
                    'message' => 'Cannot verify total until model is matched',
                ];
            } elseif (abs($pastedTotal - $calculatedGrandTotal) < 0.01) {
                $totalCheck = [
                    'status' => 'found',
                    'pasted' => $pastedTotal,
                    'calculated' => $calculatedGrandTotal,
                    'message' => 'Total ✓ matches '.ErpMoney::format($calculatedGrandTotal),
                ];
            } else {
                $totalCheck = [
                    'status' => 'check',
                    'pasted' => $pastedTotal,
                    'calculated' => $calculatedGrandTotal,
                    'message' => 'Pasted total '.ErpMoney::format($pastedTotal).' ≠ calculated '.ErpMoney::format($calculatedGrandTotal),
                ];
            }

            $preview[] = [
                'key' => 'total_check',
                'label' => 'Total Check',
                'value' => ErpMoney::format($pastedTotal),
                'status' => $totalCheck['status'],
                'reason' => $totalCheck['message'],
            ];
        }

        $dueCheck = null;
        if ($pastedDue !== null) {
            if ($calculatedDue === null) {
                $dueCheck = [
                    'status' => 'check',
                    'pasted' => $pastedDue,
                    'calculated' => null,
                    'message' => 'Cannot verify due until model is matched',
                ];
            } elseif (abs($pastedDue - $calculatedDue) < 0.01) {
                $dueCheck = [
                    'status' => 'found',
                    'pasted' => $pastedDue,
                    'calculated' => $calculatedDue,
                    'message' => 'Due ✓ matches '.ErpMoney::format($calculatedDue),
                ];
            } else {
                $dueCheck = [
                    'status' => 'check',
                    'pasted' => $pastedDue,
                    'calculated' => $calculatedDue,
                    'message' => 'Pasted due '.ErpMoney::format($pastedDue).' ≠ calculated '.ErpMoney::format($calculatedDue),
                ];
            }

            $preview[] = [
                'key' => 'due_check',
                'label' => 'Due Check',
                'value' => ErpMoney::format($pastedDue),
                'status' => $dueCheck['status'],
                'reason' => $dueCheck['message'],
            ];
        }

        return [
            'customer' => [
                'existing_id' => $existingCustomer?->id,
                'existing_code' => $existingCustomer?->customer_code,
                'existing_name' => $existingCustomer?->full_name,
                'name' => $name,
                'phone' => $phoneValid ? $normalizedPhone : null,
                'raw_phone' => $rawPhone,
                'phone_valid' => $phoneValid,
                'street_address' => $addressParts['street_address'],
                'area_thana' => $addressParts['area_thana'],
                'district' => $addressParts['district'],
            ],
            'delivery_location' => $addressParts['delivery_location'],
            'items' => $parsedItems,
            'discount' => $finalDiscount,
            'mattress_price' => $mattressPrice,
            'delivery_charge' => $deliveryCharge,
            'is_free_delivery' => $isFreeDelivery,
            'advance_paid' => $advance,
            'advance_payment_method' => $advanceMethod,
            'checks' => [
                'pasted_total' => $pastedTotal,
                'calculated_total' => $calculatedGrandTotal,
                'total' => $totalCheck,
                'pasted_due' => $pastedDue,
                'calculated_due' => $calculatedDue,
                'due' => $dueCheck,
            ],
            'preview' => $preview,
            'unmatched_lines' => $unmatchedLines,
        ];
    }

    /**
     * Extract key-value pairs and multi-line values from raw pasted text.
     *
     * @return array<string, mixed>
     */
    public function extractLines(string $rawText): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $rawText) ?: [];

        $result = [
            'name' => null,
            'phone' => null,
            'address' => null,
            'mattress_price' => null,
            'delivery_charge' => null,
            'advance' => null,
            'total' => null,
            'due' => null,
            'discount' => null,
            'items' => [],
            'unmatched_lines' => [],
        ];

        $currentItemIdx = -1;
        $lastField = null;

        foreach ($lines as $rawLine) {
            $line = trim($rawLine);
            if ($line === '') {
                continue;
            }

            // Skip decorative separator lines (e.g. "----------------------" in Short Summary)
            if (preg_match('/^[-_=~*•·—–]{3,}$/u', $line)) {
                $lastField = null;

                continue;
            }

            $split = $this->splitLabelValue($line);

            if ($split !== null) {
                [$field, $value] = $split;
                $cleanVal = $this->cleanTextValue($value);
                $lastField = $field;

                if ($field === 'polish' || $field === 'after_discount') {
                    // Explicitly ignored
                    continue;
                }

                if ($field === 'product') {
                    $currentItemIdx++;
                    $result['items'][$currentItemIdx] = [
                        'product' => $cleanVal,
                        'quantity' => 1,
                    ];

                    continue;
                }

                if (in_array($field, ['quantity', 'color', 'size', 'wood', 'price'], true)) {
                    if ($currentItemIdx < 0) {
                        $currentItemIdx = 0;
                        $result['items'][$currentItemIdx] = [
                            'product' => null,
                            'quantity' => 1,
                        ];
                    }

                    if ($field === 'quantity') {
                        $qtyNum = $this->parseAmount($cleanVal);
                        $result['items'][$currentItemIdx]['quantity'] = $qtyNum !== null ? max(1, (int) round($qtyNum)) : 1;
                    } else {
                        $result['items'][$currentItemIdx][$field] = $cleanVal;
                    }

                    continue;
                }

                if ($field === 'address') {
                    $result['address'] = $result['address'] !== null
                        ? $result['address']."\n".$cleanVal
                        : $cleanVal;

                    continue;
                }

                $result[$field] = $cleanVal;

                continue;
            }

            // Continuation line for multi-line address
            if ($lastField === 'address') {
                // Stop / strip if this line is a standalone Bangladesh phone number
                $cleanLine = $this->cleanTextValue($line);
                $maybePhone = $this->normalizePhone($cleanLine);
                if ($this->isValidBangladeshPhone($maybePhone) && preg_match('/^[\+\-\s\(\)0-9০-৯]+$/u', $cleanLine)) {
                    if ($result['phone'] === null) {
                        $result['phone'] = $cleanLine;
                    }
                    $lastField = 'phone';

                    continue;
                }

                $strippedLine = $this->stripPhoneNumbers($cleanLine);
                if ($strippedLine !== '') {
                    $result['address'] = $result['address'] !== null
                        ? $result['address']."\n".$strippedLine
                        : $strippedLine;
                }

                continue;
            }

            $result['unmatched_lines'][] = $line;
        }

        $result['items'] = array_values($result['items']);

        return $result;
    }

    /**
     * Try splitting a line into [canonicalField, rawValue] if left side matches a known label.
     *
     * @return array{0: string, 1: string}|null
     */
    private function splitLabelValue(string $line): ?array
    {
        // Match first separator: ":-", ":", "—", "–", "=", or "-"
        if (! preg_match('/^(.+?)\s*(?::-|[:=—–]|-)\s*(.*)$/u', $line, $m)) {
            return null;
        }

        $rawLabel = trim($m[1]);
        $rawValue = trim($m[2]);

        $field = $this->identifyLabel($rawLabel);
        if ($field === null) {
            return null;
        }

        return [$field, $rawValue];
    }

    private function identifyLabel(string $rawLabel): ?string
    {
        $normalized = mb_strtolower(trim($rawLabel));
        // Strip leading bullets/numbers/colons
        $normalized = preg_replace('/^[\s•·\-\*\d\.\)]+/u', '', $normalized) ?? $normalized;
        $compact = preg_replace('/\s+/u', '', $normalized) ?? $normalized;

        // 1. Due (check BEFORE product/delivery_charge because Bangla messages often say "প্রোডাক্ট ডেলিভারি হওয়ার পর ডিউ টাকা")
        if (
            str_contains($normalized, 'ডিউ')
            || str_contains($normalized, 'বাকি')
            || preg_match('/\bdue\b/i', $normalized)
        ) {
            return 'due';
        }

        // 2. After-discount subtotal line from Short Summary (ignore)
        if (str_contains($normalized, 'ডিসকাউন্টের পর') || str_contains($normalized, 'after discount')) {
            return 'after_discount';
        }

        // 3. Discount (ডিসকাউন্ট / ছাড় / discount)
        if (in_array($compact, ['ডিসকাউন্ট', 'ছাড়', 'ছাড়', 'discount'], true)) {
            return 'discount';
        }

        // 3b. Mattress (check BEFORE price because "ম্যাট্রেস প্রাইজ" contains "প্রাইজ")
        if (
            str_contains($normalized, 'ম্যাট্রেস')
            || str_contains($normalized, 'mattress')
            || str_contains($normalized, 'matress')
            || str_contains($normalized, 'mattres')
            || in_array($compact, ['ম্যাট্রেস', 'ম্যাট্রেসপ্রাইজ', 'ম্যাট্রেসেরদাম', 'mattress', 'matress', 'mattres', 'mattressprice', 'matressprice'], true)
        ) {
            return 'mattress_price';
        }

        // 4. Delivery Charge (check BEFORE delivery_location)
        if (
            str_contains($normalized, 'ডেলিভারি চার্জ')
            || str_contains($normalized, 'delivery charge')
            || in_array($compact, ['ডেলিভারি', 'ডেলিভারিচার্জ', 'delivery', 'deliverycharge'], true)
        ) {
            return 'delivery_charge';
        }

        // 5. Polish (explicitly ignored)
        if (in_array($compact, ['পলিশ', 'polish'], true)) {
            return 'polish';
        }

        // 6. Name
        if (in_array($compact, ['নাম', 'name', 'customer', 'customername'], true)) {
            return 'name';
        }

        // 7. Phone
        if (in_array($compact, ['ফোন', 'মোবাইল', 'নম্বর', 'নাম্বার', 'phone', 'mobile', 'number', 'phonenumber', 'contact'], true)) {
            return 'phone';
        }

        // 8. Address
        if (in_array($compact, ['ঠিকানা', 'address', 'deliverylocation', 'deliveryaddress', 'location'], true)) {
            return 'address';
        }

        // 9. Product / Model
        if (in_array($compact, ['প্রোডাক্ট', 'প্রডাক্ট', 'মডেল', 'product', 'model', 'item', 'productname', 'modelcode'], true)) {
            return 'product';
        }

        // 10. Quantity
        if (in_array($compact, ['পরিমাণ', 'পরিমান', 'সংখ্যা', 'qty', 'quantity'], true)) {
            return 'quantity';
        }

        // 11. Color
        if (in_array($compact, ['কালার', 'রং', 'রঙ', 'color', 'colour', 'color/polish'], true)) {
            return 'color';
        }

        // 12. Size
        if (in_array($compact, ['সাইজ', 'মাপ', 'size'], true)) {
            return 'size';
        }

        // 13. Wood
        if (in_array($compact, ['কাঠ', 'wood', 'woodtype'], true)) {
            return 'wood';
        }

        // 14. Price
        if (in_array($compact, ['প্রাইজ', 'প্রাইস', 'দাম', 'মূল্য', 'price', 'unitprice'], true)) {
            return 'price';
        }

        // 15. Total
        if (in_array($compact, ['টোটাল', 'মোট', 'total', 'grandtotal'], true)) {
            return 'total';
        }

        // 16. Advance
        if (in_array($compact, ['এডভান্স', 'অ্যাডভান্স', 'অগ্রিম', 'advance', 'advancepaid'], true)) {
            return 'advance';
        }

        return null;
    }

    public function banglaToEnglishDigits(string $text): string
    {
        return strtr($text, [
            '০' => '0',
            '১' => '1',
            '২' => '2',
            '৩' => '3',
            '৪' => '4',
            '৫' => '5',
            '৬' => '6',
            '৭' => '7',
            '৮' => '8',
            '৯' => '9',
        ]);
    }

    public function parseAmount(?string $raw): ?float
    {
        if ($raw === null) {
            return null;
        }

        $text = $this->banglaToEnglishDigits($raw);
        $text = preg_replace('/(টাকা|tk\.?|bdt|৳|\/-|।)/iu', '', $text) ?? $text;
        $text = str_replace([',', ' '], '', $text);

        if (preg_match('/(\d+(?:\.\d+)?)/', $text, $m)) {
            return round((float) $m[1], 2);
        }

        return null;
    }

    /**
     * @return array{amount: ?float, status: 'found'|'check', display: string, reason: ?string}
     */
    private function parseMattressValue(string $raw): array
    {
        $clean = trim(preg_replace('/[।\.]+$/u', '', trim($raw)) ?? trim($raw));
        $lower = mb_strtolower($clean);

        if (in_array($lower, ['', 'n/a', 'na', 'নাই', 'নেই', 'না', 'none', 'no', '0', '০', '0.00', '-', '—'], true)) {
            return [
                'amount' => 0.0,
                'status' => 'found',
                'display' => 'No mattress',
                'reason' => null,
            ];
        }

        $amt = $this->parseAmount($clean);
        if ($amt !== null) {
            if ($amt <= 0.0) {
                return [
                    'amount' => 0.0,
                    'status' => 'found',
                    'display' => 'No mattress',
                    'reason' => null,
                ];
            }

            $formatted = str_replace('৳ ', '৳', ErpMoney::format($amt));

            return [
                'amount' => $amt,
                'status' => 'found',
                'display' => "Mattress {$formatted}",
                'reason' => null,
            ];
        }

        return [
            'amount' => null,
            'status' => 'check',
            'display' => $clean !== '' ? $clean : '—',
            'reason' => 'Could not read mattress price',
        ];
    }

    public function normalizePhone(string $raw): string
    {
        return BangladeshPhone::clean($raw);
    }

    public function isValidBangladeshPhone(string $phone): bool
    {
        $failed = false;
        (new BangladeshPhoneRule)->validate('phone', $phone, function () use (&$failed): void {
            $failed = true;
        });

        return ! $failed;
    }

    public function stripPhoneNumbers(string $text): string
    {
        $eng = $this->banglaToEnglishDigits($text);
        // Remove any Bangladesh phone number (with optional +88/88, spaces, or dashes)
        $cleaned = preg_replace('/(?:\+?88[\s\-]?)?\b01[3-9]\d[\s\-]?\d{3}[\s\-]?\d{4}\b/u', '', $eng) ?? $eng;
        // Also remove if written in Bangla digits in original text
        if ($cleaned === $eng) {
            return trim($text);
        }

        // Remove phone numbers directly from original text preserving Bangla letters
        $out = preg_replace('/(?:\+?88[\s\-]?)?(?:\+?৮৮[\s\-]?)?[0০][1১][3-9৩-৯][0-9০-৯][\s\-]?[0-9০-৯]{3}[\s\-]?[0-9০-৯]{4}/u', '', $text) ?? $text;
        // Clean leftover empty commas/spaces on each line
        $lines = preg_split('/\r\n|\r|\n/', $out) ?: [];
        $kept = [];
        foreach ($lines as $ln) {
            $ln = preg_replace('/\s*,\s*,+\s*/u', ', ', $ln) ?? $ln;
            $ln = trim($ln, " \t\n\r\0\x0B,;-–—");
            if ($ln !== '') {
                $kept[] = $ln;
            }
        }

        return implode("\n", $kept);
    }

    /**
     * @return array{delivery_location: ?string, street_address: ?string, area_thana: ?string, district: ?string}
     */
    public function parseAddressParts(string $rawAddress): array
    {
        $cleanFull = $this->stripPhoneNumbers(trim($rawAddress));
        if ($cleanFull === '') {
            return [
                'delivery_location' => null,
                'street_address' => null,
                'area_thana' => null,
                'district' => null,
            ];
        }

        $parts = preg_split('/[\r\n,]+/u', $cleanFull) ?: [];
        $areaThana = null;
        $district = null;
        $streetParts = [];

        foreach ($parts as $part) {
            $p = trim($this->cleanTextValue($part));
            if ($p === '') {
                continue;
            }

            if ($areaThana === null && preg_match('/(থানা|উপজেলা|\bthana\b|\bupazila\b)/iu', $p)) {
                $cleaned = trim(preg_replace('/(থানা|উপজেলা|\bthana\b|\bupazila\b)/iu', '', $p) ?? '');
                $cleaned = trim($cleaned, " \t\n\r\0\x0B:-.,");
                if ($cleaned !== '') {
                    $areaThana = $cleaned;

                    continue;
                }
            }

            if ($district === null && preg_match('/(জেলা|জিলা|\bdistrict\b|\bdist\.?)/iu', $p)) {
                $cleaned = trim(preg_replace('/(জেলা|জিলা|\bdistrict\b|\bdist\.?)/iu', '', $p) ?? '');
                $cleaned = trim($cleaned, " \t\n\r\0\x0B:-.,");
                if ($cleaned !== '') {
                    $district = $cleaned;

                    continue;
                }
            }

            $streetParts[] = $p;
        }

        // Only populate customer address parts if we confidently detected at least thana or district
        if ($areaThana === null && $district === null) {
            return [
                'delivery_location' => $cleanFull,
                'street_address' => null,
                'area_thana' => null,
                'district' => null,
            ];
        }

        return [
            'delivery_location' => $cleanFull,
            'street_address' => count($streetParts) > 0 ? implode(', ', $streetParts) : null,
            'area_thana' => $areaThana,
            'district' => $district,
        ];
    }

    public function normalizeCode(string $value): string
    {
        $eng = $this->banglaToEnglishDigits($value);

        return strtoupper(preg_replace('/[\s\-\._]+/u', '', trim($eng)) ?? '');
    }

    /**
     * @param  Collection<int, ProductCatalog>  $catalog
     * @return array{product: ?ProductCatalog, status: 'found'|'check'|'missing', reason: ?string, candidates: array<int, array{id: int, code: string, name: string, price: float}>}
     */
    public function matchCatalogModel(?string $rawModel, Collection $catalog): array
    {
        if ($rawModel === null || trim($rawModel) === '') {
            return ['product' => null, 'status' => 'missing', 'reason' => 'No model specified', 'candidates' => []];
        }

        $needleCode = $this->normalizeCode($rawModel);
        $needleLower = mb_strtolower(trim($this->banglaToEnglishDigits($rawModel)));

        // 1. Exact normalized code match
        foreach ($catalog as $product) {
            if ($this->normalizeCode((string) $product->model_code) === $needleCode && $needleCode !== '') {
                return [
                    'product' => $product,
                    'status' => 'found',
                    'reason' => null,
                    'candidates' => [],
                ];
            }
        }

        // 2. Fuzzy match on code and model name
        $scored = [];
        foreach ($catalog as $product) {
            $pCode = $this->normalizeCode((string) $product->model_code);
            $pName = mb_strtolower(trim((string) $product->model_name));
            $pNameCompact = $this->normalizeCode((string) $product->model_name);

            similar_text($needleCode, $pCode, $codePct);
            similar_text($needleLower, $pName, $namePct);

            $score = max($codePct, $namePct);

            if ($needleCode !== '' && $pCode !== '' && strlen($needleCode) <= 12 && strlen($pCode) <= 12) {
                $lev = levenshtein($needleCode, $pCode);
                if ($lev === 1) {
                    $score = max($score, 85.0);
                } elseif ($lev === 2 && strlen($needleCode) >= 4) {
                    $score = max($score, 70.0);
                }
            }

            if ($needleCode !== '' && strlen($needleCode) >= 3 && (str_contains($pCode, $needleCode) || str_contains($pNameCompact, $needleCode))) {
                $score = max($score, 78.0);
            }

            if ($score >= 60.0) {
                $scored[] = [
                    'product' => $product,
                    'score' => $score,
                ];
            }
        }

        if (count($scored) === 0) {
            return [
                'product' => null,
                'status' => 'missing',
                'reason' => "No active model matched \"{$rawModel}\"",
                'candidates' => [],
            ];
        }

        usort($scored, fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        $top3 = array_map(fn (array $row): array => [
            'id' => (int) $row['product']->id,
            'code' => (string) $row['product']->model_code,
            'name' => (string) $row['product']->model_name,
            'price' => (float) $row['product']->standard_price,
        ], array_slice($scored, 0, 3));

        // Exactly one good match, or clear winner (>= 15 points ahead)
        if (count($scored) === 1 || ($scored[0]['score'] - $scored[1]['score']) >= 15.0) {
            return [
                'product' => $scored[0]['product'],
                'status' => 'check',
                'reason' => 'Best match, please confirm',
                'candidates' => $top3,
            ];
        }

        // Multiple close matches -> let user pick from top 3
        return [
            'product' => null,
            'status' => 'check',
            'reason' => 'Multiple possible models — pick one below',
            'candidates' => $top3,
        ];
    }

    /**
     * @return array{value: ?string, status: 'found'|'check'|'missing', reason: ?string}
     */
    public function mapWood(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return ['value' => null, 'status' => 'missing', 'reason' => null];
        }

        $lower = mb_strtolower($this->cleanTextValue($raw));

        if (preg_match('/(মেহেগুনি|মেহগনি|মেহগুনি|meheguni|mahogany|mehguni)/u', $lower)) {
            return ['value' => 'Meheguni', 'status' => 'found', 'reason' => null];
        }

        if (preg_match('/(সেগুন|সেগুনি|segun|shegun|teak)/u', $lower)) {
            return ['value' => 'Shegun', 'status' => 'found', 'reason' => null];
        }

        return ['value' => null, 'status' => 'check', 'reason' => "Unknown wood \"{$raw}\" — please select manually"];
    }

    /**
     * @return array{size_type: ?string, custom_size: ?string, normalized: ?string}
     */
    public function parseSize(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return ['size_type' => null, 'custom_size' => null, 'normalized' => null];
        }

        $cleanOriginal = $this->cleanTextValue($raw);
        $eng = mb_strtolower($this->banglaToEnglishDigits($cleanOriginal));

        $normalized = null;
        if (preg_match('/(\d+(?:\.\d+)?)\s*(?:\*|×|x|by)\s*(\d+(?:\.\d+)?)/iu', $eng, $m)) {
            $normalized = $m[1].'x'.$m[2];
        }

        $regularSizes = array_map(
            fn ($s): string => mb_strtolower(trim((string) $s)),
            (array) config('quickfill.regular_sizes', ['6x4'])
        );

        if ($normalized !== null && in_array($normalized, $regularSizes, true)) {
            return [
                'size_type' => 'Regular',
                'custom_size' => null,
                'normalized' => $normalized,
            ];
        }

        if ($eng === 'regular' || $eng === 'রেগুলার') {
            return [
                'size_type' => 'Regular',
                'custom_size' => null,
                'normalized' => 'regular',
            ];
        }

        return [
            'size_type' => 'Custom',
            'custom_size' => $cleanOriginal,
            'normalized' => $normalized,
        ];
    }

    public function detectPaymentMethod(string $advanceValue, string $fullText): ?string
    {
        // First inspect the advance value itself, then fall back to scanning explicit keywords near advance
        $candidates = [$advanceValue];
        if (trim($advanceValue) !== '') {
            $candidates[] = $fullText;
        }

        foreach ($candidates as $text) {
            if (preg_match('/(bkash|বিকাশ)/iu', $text)) {
                return PaymentMethod::Bkash->value;
            }
            if (preg_match('/(cash|ক্যাশ|নগদ\s*টাকা)/iu', $text)) {
                return PaymentMethod::Cash->value;
            }
            if (preg_match('/(nagad|নগদ)/iu', $text)) {
                return PaymentMethod::Nagad->value;
            }
            if (preg_match('/(bank|ব্যাংক)/iu', $text)) {
                return PaymentMethod::Bank->value;
            }
        }

        return null;
    }

    private function cleanTextValue(string $value): string
    {
        $trimmed = trim($value);
        // Strip trailing Bangla dari "।"
        $trimmed = preg_replace('/[।]+$/u', '', $trimmed) ?? $trimmed;

        return trim($trimmed);
    }
}
