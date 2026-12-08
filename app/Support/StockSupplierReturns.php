<?php

namespace App\Support;

use App\Authorization\CompanyAuthorization;
use App\Exceptions\PermissionDenied;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class StockSupplierReturns
{
    public function __construct(private readonly StockLedger $ledger, private readonly CompanyAuthorization $authorization) {}

    public function submit(int $company, int $warehouse, int $purchase, int $receipt, string $operation, int $quantity, string $reason, int $actor): void
    {
        $operation = strtolower($operation);
        DB::transaction(function () use ($company, $warehouse, $purchase, $receipt, $operation, $quantity, $reason, $actor): void {
            $this->lockPurchase($company, $warehouse, $purchase);
            $previous = DB::table('stock_supplier_returns')->where('purchase_id', $purchase)->where('operation_id', $operation)->first();
            if ($previous !== null) {
                if ((int) $previous->receipt_movement_id !== $receipt || (int) $previous->quantity !== $quantity
                    || $previous->reason !== $reason || (int) $previous->requested_by !== $actor) {
                    throw ValidationException::withMessages(['quantity' => 'Bu form farklı bilgilerle kaydedilmiş. Yeni iade için sayfayı yenileyin.']);
                }

                return;
            }

            $this->eligibleLine($purchase, $receipt, $quantity);
            DB::table('stock_supplier_returns')->insert([
                'purchase_id' => $purchase, 'receipt_movement_id' => $receipt, 'operation_id' => $operation,
                'quantity' => $quantity, 'reason' => $reason, 'requested_by' => $actor,
                'requested_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        }, attempts: 3);
    }

    public function decide(int $company, int $warehouse, int $purchase, int $id, string $decision, ?string $note, int $actor): void
    {
        DB::transaction(function () use ($company, $warehouse, $purchase, $id, $decision, $note, $actor): void {
            $this->lockPurchase($company, $warehouse, $purchase);
            $request = DB::table('stock_supplier_returns')->where('purchase_id', $purchase)->where('id', $id)->first();
            abort_if($request === null, 404);
            $owner = $this->authorization->authorizeManager($company, $actor);
            if ($decision === 'approved' && (int) $request->requested_by === $actor && ! $owner) {
                throw new PermissionDenied(false, 'Kendi iade talebinizi onaylayamazsınız. Başka bir yetkili yönetici incelemelidir.');
            }
            if ($request->decision !== null) {
                if ($request->decision === $decision && (int) $request->decided_by === $actor && $request->decision_reason === $note) {
                    return;
                }
                throw ValidationException::withMessages(['decision' => 'Bu iade için daha önce karar verildi.']);
            }

            $movementId = null;
            if ($decision === 'approved') {
                $quantity = (int) $request->quantity;
                $line = $this->eligibleLine($purchase, (int) $request->receipt_movement_id, $quantity);
                try {
                    $movement = $this->ledger->record($company, $warehouse, (int) $line->product_id, (string) Str::uuid(), $quantity);
                    $movementId = $movement['id'];
                } catch (DomainException $exception) {
                    if ($exception->getMessage() !== 'Insufficient stock for FIFO allocation.') {
                        throw $exception;
                    }
                    throw ValidationException::withMessages(['quantity' => 'İadeyi onaylamak için depoda yeterli stok yok.']);
                }
            }

            DB::table('stock_supplier_returns')->where('id', $id)->update([
                'decision' => $decision, 'decision_reason' => $note, 'decided_by' => $actor,
                'decided_at' => now('UTC')->format('Y-m-d H:i:s.u'), 'movement_id' => $movementId,
            ]);
        }, attempts: 3);
    }

    private function lockPurchase(int $company, int $warehouse, int $purchase): void
    {
        DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
        abort_unless(DB::table('stock_purchases')->where(['company_id' => $company, 'warehouse_id' => $warehouse, 'id' => $purchase])->exists(), 404);
    }

    private function eligibleLine(int $purchase, int $receipt, int $quantity): object
    {
        $line = DB::table('stock_purchase_lines as line')->join('stock_movements as movement', 'movement.id', '=', 'line.movement_id')
            ->where('line.purchase_id', $purchase)->where('line.movement_id', $receipt)->first(['movement.product_id', 'movement.quantity']);
        if ($line === null) {
            throw ValidationException::withMessages(['receipt_movement_id' => 'Bu alım belgesine ait bir ürün seçin.']);
        }
        $returned = DB::table('stock_supplier_returns')->where('purchase_id', $purchase)->where('receipt_movement_id', $receipt)
            ->where('decision', 'approved')->sum('quantity');
        if ($quantity > (int) $line->quantity - (int) $returned) {
            throw ValidationException::withMessages(['quantity' => 'İade adedi, alım kaleminin iade edilebilir miktarını aşıyor.']);
        }

        return $line;
    }
}
