<?php

namespace App\Support;

use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class StockPurchases
{
    public function __construct(private readonly StockLedger $ledger) {}

    /**
     * @param  array{supplier_id: int, operation: string, document_number: string, document_date: string, due_date: ?string}  $document
     * @param  list<array{product_id: int, quantity: int, unit_price: string, unit_discount: string, unit_extra_cost: string}>  $lines
     */
    public function record(int $company, int $warehouse, array $document, array $lines, User $actor): int
    {
        $operation = strtolower($document['operation']);
        $hash = hash('sha256', json_encode([$warehouse, $document, $lines, $actor->getKey()], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($company, $warehouse, $document, $lines, $actor, $operation, $hash): int {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $purchases = DB::table('stock_purchases')->where('company_id', $company);
            $previous = (clone $purchases)->where('operation_id', $operation)->first();
            if ($previous !== null) {
                if ($previous->request_hash !== $hash) {
                    throw ValidationException::withMessages(['document_number' => 'Bu form farklı bilgilerle kaydedilmiş. Yeni alım için sayfayı yenileyin.']);
                }

                return (int) $previous->id;
            }
            $supplier = $document['supplier_id'];
            $number = $document['document_number'];
            if (! DB::table('suppliers')->where('company_id', $company)->where('id', $supplier)->where('active', true)->exists()) {
                throw ValidationException::withMessages(['supplier_id' => 'Bu firmaya ait etkin bir tedarikçi seçin.']);
            }
            if ((clone $purchases)->where('supplier_id', $supplier)->where('document_number', $number)->exists()) {
                throw ValidationException::withMessages(['document_number' => 'Bu belge numarası tedarikçi için zaten kayıtlı.']);
            }

            $purchase = DB::table('stock_purchases')->insertGetId([
                'company_id' => $company, 'warehouse_id' => $warehouse, 'supplier_id' => $supplier,
                'operation_id' => $operation, 'document_number' => $number, 'document_date' => $document['document_date'],
                'due_date' => $document['due_date'], 'request_hash' => $hash, 'actor_id' => $actor->getKey(),
                'actor_name' => $actor->name, 'recorded_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
            $products = DB::table('products')->where('company_id', $company)->where('supplier_id', $supplier)->where('active', true)
                ->whereIn('id', array_column($lines, 'product_id'))->pluck('vat_rate', 'id');
            foreach ($lines as $index => $line) {
                $product = $line['product_id'];
                if (! $products->has($product)) {
                    throw ValidationException::withMessages(["lines.{$index}.product_id" => 'Ürün etkin olmalı ve seçilen tedarikçiye ait olmalıdır.']);
                }
                $cost = BigDecimal::of($line['unit_price'])->minus($line['unit_discount']);
                if ($cost->isNegative()) {
                    throw ValidationException::withMessages(["lines.{$index}.unit_discount" => 'Birim iskonto, birim fiyatı aşamaz.']);
                }
                $cost = $cost->plus($line['unit_extra_cost'])->toScale(6);
                if ($cost->isGreaterThan('999999.999999')) {
                    throw ValidationException::withMessages(["lines.{$index}.unit_extra_cost" => 'Hesaplanan birim maliyet desteklenen sınırı aşıyor.']);
                }
                $movement = $this->ledger->record($company, $warehouse, $product, (string) Str::uuid(), $line['quantity'], (string) $cost);
                DB::table('stock_purchase_lines')->insert([
                    'purchase_id' => $purchase, 'movement_id' => $movement['id'], 'unit_price' => $line['unit_price'],
                    'unit_discount' => $line['unit_discount'], 'unit_extra_cost' => $line['unit_extra_cost'], 'vat_rate' => $products[$product],
                ]);
            }

            return $purchase;
        }, attempts: 3);
    }
}
