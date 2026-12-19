<?php

namespace App\Livewire;

use App\Models\Order;
use App\Models\ProductCatalog;
use App\Services\QuickFillParser;
use App\Support\ErpMoney;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Isolate;
use Livewire\Component;

#[Isolate]
class QuickFillModal extends Component
{
    public int $userId = 0;

    public string $step = 'input'; // 'input' | 'preview'

    /** @var array<string, mixed>|null */
    public ?array $parsed = null;

    public ?string $parseError = null;

    public function mount(?int $userId = null): void
    {
        $this->userId = $userId ?? (int) (auth()->id() ?? 0);
    }

    public function parseText(string $rawText): bool
    {
        if (! Gate::allows('create', Order::class)) {
            $this->parseError = 'You do not have permission to create orders.';

            return false;
        }

        if (trim($rawText) === '') {
            $this->parseError = 'Please paste a customer message first.';

            return false;
        }

        try {
            $this->parseError = null;
            $this->parsed = app(QuickFillParser::class)->parse($rawText);
            $this->step = 'preview';

            return true;
        } catch (\Throwable $e) {
            report($e);
            $this->parseError = 'Could not read this text — please check the format.';
            $this->step = 'input';

            return false;
        }
    }

    public function backToInput(): void
    {
        $this->step = 'input';
        $this->parseError = null;
    }

    public function resetModalState(): void
    {
        $this->step = 'input';
        $this->parsed = null;
        $this->parseError = null;
    }

    public function pickCandidate(int $itemIndex, int $productId): void
    {
        if (! is_array($this->parsed) || ! isset($this->parsed['items'][$itemIndex])) {
            return;
        }

        $product = ProductCatalog::query()->where('is_active', true)->find($productId);
        if (! $product) {
            return;
        }

        $item = $this->parsed['items'][$itemIndex];
        $item['product_id'] = $product->id;
        $item['model_code'] = $product->model_code;
        $item['model_name'] = $product->model_name;
        $item['catalog_price'] = (float) $product->standard_price;
        $item['match_status'] = 'found';
        $item['match_reason'] = 'Selected from suggestions';
        $this->parsed['items'][$itemIndex] = $item;

        $this->recalculatePreviewTotals();
    }

    public function applyToForm(): bool
    {
        if (! Gate::allows('create', Order::class) || ! is_array($this->parsed)) {
            return false;
        }

        $payload = $this->parsed;
        $this->dispatch('quick-fill-apply', parsed: $payload);
        $this->resetModalState();

        return true;
    }

    private function recalculatePreviewTotals(): void
    {
        if (! is_array($this->parsed)) {
            return;
        }

        $items = $this->parsed['items'] ?? [];
        $subTotal = 0.0;
        $totalDiscount = 0.0;
        $allMatched = count($items) > 0;

        foreach ($items as $idx => $item) {
            $catPrice = $item['catalog_price'] ?? null;
            $qty = max(1, (int) ($item['quantity'] ?? 1));
            $pastedPrice = $item['pasted_price'] ?? null;

            if ($catPrice === null) {
                $allMatched = false;

                continue;
            }

            $subTotal = round($subTotal + ((float) $catPrice * $qty), 2);
            if ($pastedPrice !== null && (float) $pastedPrice < (float) $catPrice) {
                $diff = round(((float) $catPrice - (float) $pastedPrice) * $qty, 2);
                $items[$idx]['item_discount'] = $diff;
                $totalDiscount = round($totalDiscount + $diff, 2);
            } else {
                $items[$idx]['item_discount'] = 0.0;
            }
        }

        $this->parsed['items'] = $items;
        $this->parsed['discount'] = $totalDiscount;

        $delivery = (float) ($this->parsed['delivery_charge'] ?? 0.0);
        $advance = (float) ($this->parsed['advance_paid'] ?? 0.0);
        $calcTotal = $allMatched ? round(max(0.0, $subTotal - $totalDiscount) + $delivery, 2) : null;
        $calcDue = $calcTotal !== null ? round(max(0.0, $calcTotal - $advance), 2) : null;

        $pastedTotal = $this->parsed['checks']['pasted_total'] ?? null;
        $pastedDue = $this->parsed['checks']['pasted_due'] ?? null;

        foreach ($this->parsed['preview'] as $pIdx => $row) {
            $key = $row['key'] ?? '';
            if (preg_match('/^item_(\d+)_product$/', $key, $m)) {
                $i = (int) $m[1];
                if (isset($items[$i]) && $items[$i]['product_id']) {
                    $this->parsed['preview'][$pIdx]['value'] = "{$items[$i]['model_code']} — {$items[$i]['model_name']} (×{$items[$i]['quantity']})";
                    $this->parsed['preview'][$pIdx]['status'] = $items[$i]['match_status'];
                    $this->parsed['preview'][$pIdx]['reason'] = $items[$i]['match_reason'];
                }
            } elseif ($key === 'total_check' && $pastedTotal !== null && $calcTotal !== null) {
                $ok = abs($pastedTotal - $calcTotal) < 0.01;
                $this->parsed['preview'][$pIdx]['status'] = $ok ? 'found' : 'check';
                $this->parsed['preview'][$pIdx]['reason'] = $ok
                    ? 'Total ✓ matches '.ErpMoney::format($calcTotal)
                    : 'Pasted total '.ErpMoney::format($pastedTotal).' ≠ calculated '.ErpMoney::format($calcTotal);
            } elseif ($key === 'due_check' && $pastedDue !== null && $calcDue !== null) {
                $ok = abs($pastedDue - $calcDue) < 0.01;
                $this->parsed['preview'][$pIdx]['status'] = $ok ? 'found' : 'check';
                $this->parsed['preview'][$pIdx]['reason'] = $ok
                    ? 'Due ✓ matches '.ErpMoney::format($calcDue)
                    : 'Pasted due '.ErpMoney::format($pastedDue).' ≠ calculated '.ErpMoney::format($calcDue);
            }
        }
    }

    public function render(): View
    {
        return view('livewire.quick-fill-modal');
    }
}
