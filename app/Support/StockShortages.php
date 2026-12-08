<?php

namespace App\Support;

use App\Authorization\CompanyAuthorization;
use App\Exceptions\PermissionDenied;
use DomainException;
use Illuminate\Support\Facades\DB;

final class StockShortages
{
    public function __construct(private readonly StockLedger $ledger, private readonly CompanyAuthorization $authorization) {}

    public function submit(int $company, int $warehouse, int $product, string $operation, int $quantity, string $reason, int $actor): void
    {
        $operation = strtolower($operation);
        DB::transaction(function () use ($company, $warehouse, $product, $operation, $quantity, $reason, $actor): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $previous = DB::table('stock_shortage_requests')->where('company_id', $company)->where('operation_id', $operation)->first();
            if ($previous !== null) {
                if ((int) $previous->warehouse_id !== $warehouse || (int) $previous->product_id !== $product
                    || (int) $previous->quantity !== $quantity || $previous->reason !== $reason || (int) $previous->requested_by !== $actor) {
                    throw new DomainException('Bu istek daha önce farklı bilgilerle gönderildi. Yeni talep için sayfayı yenileyin.');
                }

                return;
            }
            if ($this->ledger->availableQuantity($company, $warehouse, $product) >= $quantity) {
                throw new DomainException('Yeterli stok var. Normal stok çıkışı kaydedebilirsiniz.');
            }

            DB::table('stock_shortage_requests')->insert([
                'company_id' => $company, 'warehouse_id' => $warehouse, 'product_id' => $product,
                'operation_id' => $operation, 'quantity' => $quantity, 'reason' => $reason,
                'requested_by' => $actor, 'requested_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        }, attempts: 3);
    }

    public function decide(int $company, int $id, string $decision, int $actor): void
    {
        DB::transaction(function () use ($company, $id, $decision, $actor): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $shortage = DB::table('stock_shortage_requests')->where('company_id', $company)->where('id', $id)->first();
            abort_if($shortage === null, 404);
            $owner = $this->authorization->authorizeManager($company, $actor);
            if ($decision === 'approved' && (int) $shortage->requested_by === $actor && ! $owner) {
                throw new PermissionDenied(false, 'Kendi eksi stok talebinizi onaylayamazsınız. Başka bir yetkili yönetici incelemelidir.');
            }
            if ($shortage->decision !== null) {
                if ($shortage->decision !== $decision || (int) $shortage->decided_by !== $actor) {
                    throw new DomainException('Bu talep için daha önce karar verildi.');
                }

                return;
            }

            DB::table('stock_shortage_requests')->where('id', $id)->update([
                'decision' => $decision, 'decided_by' => $actor, 'decided_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        }, attempts: 3);
    }
}
