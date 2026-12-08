<?php

namespace App\Support;

use App\Exceptions\PermissionDenied;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class OrderProductReturns
{
    public const CONDITIONS = ['intact' => 'Sağlam', 'damaged' => 'Hasarlı', 'waste' => 'Fire'];

    public function __construct(private readonly StockLedger $stock) {}

    public function lines(int $company, int $order): Builder
    {
        return DB::table('order_delivery_lines as line')
            ->join('order_deliveries as delivery', 'delivery.id', '=', 'line.order_delivery_id')
            ->join('order_lines as ordered', 'ordered.id', '=', 'line.order_line_id')
            ->where('delivery.company_id', $company)->where('delivery.order_id', $order);
    }

    public function reserved(int $company): Builder
    {
        return DB::table('order_product_returns')->where('company_id', $company)
            ->where(fn (Builder $query) => $query->whereNull('decision')->orWhere('decision', 'approved'));
    }

    public function history(int $company, int $order): Builder
    {
        return $this->lines($company, $order)
            ->join('order_product_returns as product_return', 'product_return.order_delivery_line_id', '=', 'line.id')
            ->where('product_return.company_id', $company);
    }

    /** @param array{operation: string, delivery_line: int, quantity: int, condition: string, reason: string} $data */
    public function request(int $company, int $order, array $data, User $actor): void
    {
        DB::transaction(function () use ($company, $order, $data, $actor): void {
            $this->lockCompany($company);
            $line = $this->lines($company, $order)->where('line.id', $data['delivery_line'])->first(['line.id', 'line.quantity']);
            abort_if($line === null, 404);
            $operation = strtolower($data['operation']);
            $previous = DB::table('order_product_returns')->where(['company_id' => $company, 'operation_id' => $operation])->first();
            if ($previous !== null) {
                if ((int) $previous->order_delivery_line_id !== (int) $line->id || (int) $previous->requested_by !== (int) $actor->id
                    || (int) $previous->quantity !== $data['quantity'] || $previous->condition !== $data['condition'] || $previous->reason !== $data['reason']) {
                    throw ValidationException::withMessages(['operation' => 'Bu form farklı bilgilerle kaydedilmiş.']);
                }

                return;
            }

            $reserved = (int) $this->reserved($company)->where('order_delivery_line_id', $line->id)->sum('quantity');
            if ($data['quantity'] > (int) $line->quantity - $reserved) {
                throw ValidationException::withMessages(['quantity' => 'İade adedi, teslimattan iade edilebilecek kalan adedi aşamaz. Açık talepleri kontrol edin.']);
            }
            DB::table('order_product_returns')->insert([
                'company_id' => $company, 'order_delivery_line_id' => $line->id, 'operation_id' => $operation,
                'quantity' => $data['quantity'], 'condition' => $data['condition'], 'reason' => $data['reason'],
                'requested_by' => $actor->id, 'requester_name' => $actor->name, 'requested_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        }, attempts: 3);
    }

    public function decide(int $company, int $order, int $returnId, string $decision, ?string $reason, User $actor, bool $owner): void
    {
        DB::transaction(function () use ($company, $order, $returnId, $decision, $reason, $actor, $owner): void {
            $this->lockCompany($company);
            $entry = $this->history($company, $order)->where('product_return.id', $returnId)
                ->first(['product_return.*', 'delivery.warehouse_id', 'line.stock_movement_id', 'ordered.product_id']);
            abort_if($entry === null, 404);

            if ($entry->decision !== null) {
                if ($entry->decision === $decision && (int) $entry->decided_by === (int) $actor->id && $entry->decision_reason === $reason) {
                    return;
                }
                throw ValidationException::withMessages(['decision' => 'Bu iade talebi için karar zaten kaydedildi.']);
            }
            if ($decision === 'approved' && ! $owner && (int) $entry->requested_by === (int) $actor->id) {
                throw new PermissionDenied(false, 'Kendi ürün iade talebinizi onaylayamazsınız. Talebi başka bir yetkili yöneticiye bildirin.');
            }
            if ($decision === 'approved' && $entry->condition === 'intact') {
                $this->restoreStock($company, $entry);
            }

            DB::table('order_product_returns')->where('id', $returnId)->update([
                'decision' => $decision, 'decision_reason' => $reason, 'decided_by' => $actor->id,
                'reviewer_name' => $actor->name, 'decided_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        }, attempts: 3);
    }

    private function restoreStock(int $company, object $entry): void
    {
        $skip = (int) $this->reserved($company)->where('order_delivery_line_id', $entry->order_delivery_line_id)
            ->where('decision', 'approved')->sum('quantity');
        $remaining = (int) $entry->quantity;
        $allocations = DB::table('stock_allocations as allocation')
            ->join('stock_layers as layer', 'layer.receipt_id', '=', 'allocation.receipt_id')
            ->where('allocation.issue_id', $entry->stock_movement_id)->orderBy('allocation.receipt_id')
            ->get(['allocation.receipt_id', 'allocation.quantity', 'layer.unit_cost']);

        foreach ($allocations as $allocation) {
            $skipped = min($skip, (int) $allocation->quantity);
            $skip -= $skipped;
            $quantity = min($remaining, (int) $allocation->quantity - $skipped);
            if ($quantity === 0) {
                continue;
            }

            $unitCost = (string) BigDecimal::of((string) $allocation->unit_cost)->toScale(6);
            $movement = $this->stock->record($company, (int) $entry->warehouse_id, (int) $entry->product_id, (string) Str::uuid(), $quantity, $unitCost);
            DB::table('order_product_return_movements')->insert([
                'order_product_return_id' => $entry->id, 'original_receipt_id' => $allocation->receipt_id, 'stock_movement_id' => $movement['id'],
            ]);

            $remaining -= $quantity;
            if ($remaining === 0) {
                return;
            }
        }

        throw ValidationException::withMessages(['decision' => 'Teslimatın maliyet kaydı eksik. Teslimat numarasını stok yöneticisine bildirin.']);
    }

    private function lockCompany(int $company): void
    {
        DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
    }
}
