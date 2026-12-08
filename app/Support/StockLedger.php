<?php

namespace App\Support;

use App\Models\User;
use Brick\Math\BigDecimal;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class StockLedger
{
    public function availableQuantity(int $company, int $warehouse, int $product): int
    {
        return (int) $this->receiptLayers($company, $warehouse)->where('movement.product_id', $product)->sum('layer.remaining')
            - (int) $this->unsettled($company, $warehouse, $product)->sum('quantity');
    }

    public function balances(int $company, ?int $warehouse): Builder
    {
        $receipts = $this->receiptLayers($company, $warehouse)
            ->selectRaw('movement.product_id, SUM(layer.remaining) AS quantity')->groupBy('movement.product_id');
        $approvedShortages = DB::table('stock_shortage_requests')->where('company_id', $company)
            ->where('decision', 'approved')->whereNull('movement_id')
            ->when($warehouse !== null, fn (Builder $query) => $query->where('warehouse_id', $warehouse))
            ->selectRaw('product_id, -SUM(quantity) AS quantity')->groupBy('product_id');

        return DB::query()->fromSub($receipts->unionAll($approvedShortages), 'stock_totals')
            ->selectRaw('product_id, SUM(quantity) AS available_quantity')->groupBy('product_id');
    }

    private function receiptLayers(int $company, ?int $warehouse): Builder
    {
        return DB::table('stock_movements as movement')
            ->join('stock_layers as layer', 'layer.receipt_id', '=', 'movement.id')
            ->where('movement.company_id', $company)
            ->when($warehouse !== null, fn (Builder $query) => $query->where('movement.warehouse_id', $warehouse));
    }

    public function settleShortage(int $company, int $id, int $actor): void
    {
        DB::transaction(function () use ($company, $id, $actor): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $shortage = DB::table('stock_shortage_requests')->where('company_id', $company)->where('id', $id)->first();
            abort_if($shortage === null, 404);
            if ($shortage->decision !== 'approved') {
                throw new DomainException('Önce eksi stok talebi onaylanmalıdır.');
            }
            if ($shortage->movement_id !== null) {
                return;
            }

            $warehouse = (int) $shortage->warehouse_id;
            $product = (int) $shortage->product_id;
            $oldest = $this->unsettled($company, $warehouse, $product)->orderBy('decided_at')->orderBy('id')->value('id');
            if ((int) $oldest !== $id) {
                throw new DomainException('Önce bu ürünün daha önce onaylanan eksi stok kaydını kesinleştirin.');
            }
            $movement = $this->recordMovement($company, $warehouse, $product, (string) Str::uuid(), (int) $shortage->quantity, null, true);
            DB::table('stock_shortage_requests')->where('id', $id)->update(['movement_id' => $movement['id'], 'settled_by' => $actor]);
        }, attempts: 3);
    }

    private function unsettled(int $company, int $warehouse, int $product): Builder
    {
        return DB::table('stock_shortage_requests')->where('company_id', $company)->where('warehouse_id', $warehouse)
            ->where('product_id', $product)->where('decision', 'approved')->whereNull('movement_id');
    }

    public function transfer(int $company, int $source, int $destination, int $product, string $operation, int $quantity, int $actor): int
    {
        if (! Str::isUuid($operation) || $quantity < 1 || $quantity > 1_000_000_000 || $source === $destination) {
            throw new InvalidArgumentException('Invalid stock transfer.');
        }
        $operation = strtolower($operation);

        return DB::transaction(function () use ($company, $source, $destination, $product, $operation, $quantity, $actor): int {
            if (DB::table('companies')->where('id', $company)->lockForUpdate()->value('id') === null
                || ! DB::table('warehouses')->where('company_id', $company)->where('id', $destination)->exists()) {
                throw new DomainException('Warehouse or product is outside the company.');
            }

            $previous = DB::table('stock_transfers')->where('company_id', $company)->where('operation_id', $operation)->first();
            if ($previous !== null) {
                if ((int) $previous->source_id !== $source || (int) $previous->destination_id !== $destination
                    || (int) $previous->product_id !== $product || (int) $previous->quantity !== $quantity) {
                    throw new DomainException('Stock operation was already used with different details.');
                }

                return (int) $previous->id;
            }

            if (DB::table('stock_movements')->where('company_id', $company)->where('operation_id', $operation)->exists()) {
                throw new DomainException('Stock operation was already used with different details.');
            }

            $issue = $this->record($company, $source, $product, (string) Str::uuid(), $quantity);
            $transfer = DB::table('stock_transfers')->insertGetId([
                'company_id' => $company, 'source_id' => $source, 'destination_id' => $destination,
                'product_id' => $product, 'operation_id' => $operation, 'quantity' => $quantity, 'created_by' => $actor,
            ]);
            DB::table('stock_movements')->where('id', $issue['id'])->update(['transfer_id' => $transfer]);

            $allocations = DB::table('stock_allocations as allocation')
                ->join('stock_layers as layer', 'layer.receipt_id', '=', 'allocation.receipt_id')
                ->where('allocation.issue_id', $issue['id'])
                ->orderBy('allocation.receipt_id')
                ->get(['allocation.quantity', 'layer.unit_cost']);
            foreach ($allocations as $allocation) {
                $unitCost = (string) BigDecimal::of((string) $allocation->unit_cost)->toScale(6);
                $receipt = $this->record($company, $destination, $product, (string) Str::uuid(), (int) $allocation->quantity, $unitCost);
                DB::table('stock_movements')->where('id', $receipt['id'])->update(['transfer_id' => $transfer]);
            }

            return $transfer;
        }, attempts: 3);
    }

    /** @return array{id: int, cost: string} */
    public function record(int $company, int $warehouse, int $product, string $operation, int $quantity, ?string $unitCost = null): array
    {
        return $this->recordMovement($company, $warehouse, $product, $operation, $quantity, $unitCost);
    }

    /** @return array{id: int, cost: string} */
    public function recordLoss(int $company, int $warehouse, int $product, string $operation, int $quantity, string $type, string $reason, User $actor): array
    {
        if (! in_array($type, ['damage', 'waste'], true) || trim($reason) === '' || Str::length($reason) > 500) {
            throw new InvalidArgumentException('Invalid stock loss type or reason.');
        }

        return $this->recordMovement($company, $warehouse, $product, $operation, $quantity, null, details: [
            'loss_type' => $type, 'loss_reason' => $reason, 'loss_actor_id' => (int) $actor->getKey(), 'loss_actor_name' => $actor->name,
        ]);
    }

    /** @return array{id: int, cost: string} */
    public function recordOpening(int $company, int $warehouse, int $product, string $operation, int $quantity, string $unitCost, ?string $note, User $actor): array
    {
        if ($note !== null && Str::length($note) > 500) {
            throw new InvalidArgumentException('Invalid opening stock note.');
        }

        return $this->recordMovement($company, $warehouse, $product, $operation, $quantity, $unitCost, details: [
            'is_opening' => true, 'opening_note' => $note, 'opening_actor_id' => (int) $actor->getKey(), 'opening_actor_name' => $actor->name,
        ]);
    }

    /**
     * @param  array{loss_type?: string, loss_reason?: string, loss_actor_id?: int, loss_actor_name?: string, is_opening?: bool, opening_note?: string|null, opening_actor_id?: int, opening_actor_name?: string}  $details
     * @return array{id: int, cost: string}
     */
    private function recordMovement(int $company, int $warehouse, int $product, string $operation, int $quantity, ?string $unitCost, bool $settlingShortage = false, array $details = []): array
    {
        if (! Str::isUuid($operation) || $quantity < 1 || $quantity > 1_000_000_000) {
            throw new InvalidArgumentException('Invalid stock operation or quantity.');
        }
        $operation = strtolower($operation);
        if ($unitCost !== null && ! preg_match('/^[0-9]{1,6}(?:\.[0-9]{1,6})?$/D', $unitCost)) {
            throw new InvalidArgumentException('Invalid unit cost.');
        }
        $incoming = $unitCost !== null;
        $direction = $incoming ? 'in' : 'out';
        $receiptCost = $incoming ? BigDecimal::of($unitCost)->multipliedBy($quantity)->toScale(6) : null;
        $opening = $details['is_opening'] ?? false;

        return DB::transaction(function () use ($company, $warehouse, $product, $operation, $quantity, $unitCost, $direction, $incoming, $receiptCost, $settlingShortage, $details, $opening): array {
            if (DB::table('companies')->where('id', $company)->lockForUpdate()->value('id') === null
                || ! DB::table('warehouses')->where('company_id', $company)->where('id', $warehouse)->exists()
                || ! DB::table('products')->where('company_id', $company)->where('id', $product)->exists()) {
                throw new DomainException('Warehouse or product is outside the company.');
            }

            if (DB::table('stock_transfers')->where('company_id', $company)->where('operation_id', $operation)->exists()) {
                throw new DomainException('Stock operation was already used with different details.');
            }

            $previous = DB::table('stock_movements')->where('company_id', $company)->where('operation_id', $operation)->first();
            if ($previous !== null) {
                if ((int) $previous->warehouse_id !== $warehouse || (int) $previous->product_id !== $product
                    || (int) $previous->quantity !== $quantity || $previous->direction !== $direction
                    || $previous->loss_type !== ($details['loss_type'] ?? null) || (bool) $previous->is_opening !== $opening
                    || (isset($details['loss_type']) && ($previous->loss_reason !== $details['loss_reason'] || (int) $previous->loss_actor_id !== $details['loss_actor_id']))
                    || ($opening && ($previous->opening_note !== $details['opening_note'] || (int) $previous->opening_actor_id !== $details['opening_actor_id']))
                    || ($incoming && ! $receiptCost->isEqualTo((string) $previous->cost))) {
                    throw new DomainException('Stock operation was already used with different details.');
                }

                return ['id' => (int) $previous->id, 'cost' => (string) BigDecimal::of((string) $previous->cost)->toScale(6)];
            }

            if ($opening) {
                $scope = ['company_id' => $company, 'warehouse_id' => $warehouse, 'product_id' => $product];
                if (DB::table('stock_movements')->where($scope)->exists()
                    || DB::table('stock_shortage_requests')->where($scope)->where('decision', 'approved')->exists()) {
                    throw new DomainException('Opening stock requires a new warehouse product ledger.');
                }
            }

            $allocations = [];
            if ($incoming) {
                $cost = (string) $receiptCost;
            } else {
                if (! $settlingShortage && $this->availableQuantity($company, $warehouse, $product) < $quantity) {
                    throw new DomainException('Insufficient stock for FIFO allocation.');
                }
                $layers = DB::table('stock_movements as movement')->join('stock_layers as layer', 'layer.receipt_id', '=', 'movement.id')
                    ->where('movement.company_id', $company)->where('movement.warehouse_id', $warehouse)
                    ->where('movement.product_id', $product)->where('layer.remaining', '>', 0)
                    ->select(['movement.id', 'layer.remaining', 'layer.unit_cost'])->orderBy('movement.id')->cursor()
                    ->map(static fn (object $row): array => ['id' => (int) $row->id, 'remaining' => (int) $row->remaining, 'unit_cost' => (string) $row->unit_cost]);
                $allocation = FifoAllocation::consume($quantity, $layers);
                $cost = (string) BigDecimal::of($allocation['cost'])->toScale(6);
                $allocations = $allocation['lines'];
            }

            $id = DB::table('stock_movements')->insertGetId([
                'company_id' => $company, 'warehouse_id' => $warehouse, 'product_id' => $product,
                'operation_id' => $operation, 'direction' => $direction, 'quantity' => $quantity, 'cost' => $cost,
                'recorded_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ] + $details);

            if ($incoming) {
                DB::table('stock_layers')->insert(['receipt_id' => $id, 'remaining' => $quantity, 'unit_cost' => $unitCost]);
            }
            foreach ($allocations as $line) {
                DB::table('stock_layers')->where('receipt_id', $line['layer_id'])->decrement('remaining', $line['quantity']);
                DB::table('stock_allocations')->insert(['issue_id' => $id, 'receipt_id' => $line['layer_id'], 'quantity' => $line['quantity']]);
            }

            return ['id' => $id, 'cost' => $cost];
        }, attempts: 3);
    }
}
