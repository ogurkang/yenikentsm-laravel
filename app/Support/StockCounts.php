<?php

namespace App\Support;

use App\Authorization\CompanyAuthorization;
use App\Exceptions\PermissionDenied;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class StockCounts
{
    public function __construct(private readonly StockLedger $ledger, private readonly CompanyAuthorization $authorization) {}

    public function submit(int $company, int $warehouse, int $product, string $operation, int $quantity, ?string $reason, int $actor): void
    {
        $operation = strtolower($operation);
        DB::transaction(function () use ($company, $warehouse, $product, $operation, $quantity, $reason, $actor): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $previous = DB::table('stock_counts')->where('company_id', $company)->where('operation_id', $operation)->first();
            if ($previous !== null) {
                if ((int) $previous->warehouse_id !== $warehouse || (int) $previous->product_id !== $product
                    || (int) $previous->counted_quantity !== $quantity || $previous->reason !== $reason || (int) $previous->counted_by !== $actor) {
                    throw ValidationException::withMessages(['counted_quantity' => 'Bu sayım farklı bilgilerle kaydedilmiş. Yeni sayım için sayfayı yenileyin.']);
                }

                return;
            }

            $expected = $this->ledger->availableQuantity($company, $warehouse, $product);
            if ($expected !== $quantity && $reason === null) {
                throw ValidationException::withMessages(['reason' => 'Sayım farkı için gerekçe yazın.']);
            }
            if (abs($quantity - $expected) > 1_000_000_000) {
                throw ValidationException::withMessages(['counted_quantity' => 'Sayım farkı tek harekette kaydedilebilecek miktarı aşıyor.']);
            }

            DB::table('stock_counts')->insert($this->snapshot($company, $warehouse, $product) + [
                'company_id' => $company, 'warehouse_id' => $warehouse, 'product_id' => $product,
                'operation_id' => $operation, 'counted_quantity' => $quantity, 'expected_quantity' => $expected,
                'reason' => $reason, 'counted_by' => $actor, 'counted_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        }, attempts: 3);
    }

    public function decide(int $company, int $warehouse, int $id, string $decision, ?string $note, ?string $unitCost, int $actor): void
    {
        DB::transaction(function () use ($company, $warehouse, $id, $decision, $note, $unitCost, $actor): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $count = DB::table('stock_counts')->where('company_id', $company)->where('warehouse_id', $warehouse)->where('id', $id)->first();
            abort_if($count === null, 404);
            $owner = $this->authorization->authorizeManager($company, $actor);
            $approving = $decision === 'approved';
            if ($approving && (int) $count->counted_by === $actor && ! $owner) {
                throw new PermissionDenied(false, 'Kendi sayım farkınızı onaylayamazsınız. Başka bir yetkili yönetici incelemelidir.');
            }
            $difference = (int) $count->counted_quantity - (int) $count->expected_quantity;
            if ($difference === 0) {
                throw ValidationException::withMessages(['decision' => 'Farksız sayım için karar gerekmiyor.']);
            }
            $cost = $approving && $difference > 0 && $unitCost !== null ? (string) BigDecimal::of($unitCost)->toScale(6) : null;
            if ($count->decision !== null) {
                if ($count->decision === $decision && (int) $count->decided_by === $actor && $count->decision_reason === $note
                    && ($cost === null ? $count->adjustment_unit_cost === null : BigDecimal::of($cost)->isEqualTo((string) $count->adjustment_unit_cost))) {
                    return;
                }
                throw ValidationException::withMessages(['decision' => 'Bu sayım için daha önce karar verildi.']);
            }

            $movementId = null;
            if ($approving) {
                $product = (int) $count->product_id;
                $snapshot = $this->snapshot($company, $warehouse, $product);
                if ((int) $count->last_movement_id !== $snapshot['last_movement_id'] || (int) $count->approved_shortages !== $snapshot['approved_shortages']) {
                    throw ValidationException::withMessages(['decision' => 'Sayım kaydedildikten sonra stok hareketi veya eksi stok onayı oluştu. Yeni bir sayım kaydedin.']);
                }
                if ($difference > 0 && $cost === null) {
                    throw ValidationException::withMessages(['unit_cost' => 'Sayım fazlasını stoka almak için birim maliyet girin.']);
                }
                $movement = $this->ledger->record($company, $warehouse, $product, (string) Str::uuid(), abs($difference), $cost);
                $movementId = $movement['id'];
            }

            DB::table('stock_counts')->where('id', $id)->update([
                'decision' => $decision, 'decision_reason' => $note, 'decided_by' => $actor,
                'decided_at' => now('UTC')->format('Y-m-d H:i:s.u'), 'movement_id' => $movementId, 'adjustment_unit_cost' => $cost,
            ]);
        }, attempts: 3);
    }

    /** @return array{last_movement_id: int, approved_shortages: int} */
    private function snapshot(int $company, int $warehouse, int $product): array
    {
        $scope = ['company_id' => $company, 'warehouse_id' => $warehouse, 'product_id' => $product];

        return [
            'last_movement_id' => (int) DB::table('stock_movements')->where($scope)->max('id'),
            'approved_shortages' => DB::table('stock_shortage_requests')->where($scope)->where('decision', 'approved')->count(),
        ];
    }
}
