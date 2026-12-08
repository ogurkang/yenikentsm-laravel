<?php

namespace App\Support;

use App\Exceptions\PermissionDenied;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PosRefunds
{
    public function __construct(private readonly Treasury $treasury) {}

    public function forReceipt(int $company, int $receipt): Builder
    {
        return DB::table('pos_refunds')->where(['company_id' => $company, 'customer_pos_receipt_id' => $receipt]);
    }

    public static function confirmedCollections(): Builder
    {
        return DB::table('pos_refunds as refund')->join('customer_pos_receipts as receipt', 'receipt.id', '=', 'refund.customer_pos_receipt_id')
            ->whereNotNull('refund.confirmed_on')->select('receipt.customer_collection_id');
    }

    public function request(int $company, int $receipt, string $operation, string $reason, User $actor): void
    {
        DB::transaction(function () use ($company, $receipt, $operation, $reason, $actor): void {
            $this->lockCompany($company);
            abort_unless(DB::table('customer_pos_receipts')->where(['company_id' => $company, 'id' => $receipt])->exists(), 404);
            $previous = DB::table('pos_refunds')->where(['company_id' => $company, 'operation_id' => $operation])->first();
            if ($previous !== null) {
                if ((int) $previous->customer_pos_receipt_id !== $receipt || (int) $previous->requested_by !== (int) $actor->id || $previous->reason !== $reason) {
                    throw ValidationException::withMessages(['operation' => 'Bu form farklı bilgilerle kaydedilmiş.']);
                }

                return;
            }
            if ($this->forReceipt($company, $receipt)->where(fn (Builder $query) => $query->whereNull('decision')->orWhere('decision', 'approved'))->exists()
                || OrderProductPosRefunds::activeReceipt($company, $receipt)->exists()) {
                throw ValidationException::withMessages(['receipt' => 'Bu tahsilat için açık veya tamamlanmış iade kaydı var.']);
            }
            $this->forReceipt($company, $receipt)->insert([
                'company_id' => $company, 'customer_pos_receipt_id' => $receipt, 'operation_id' => $operation,
                'reason' => $reason, 'requested_by' => $actor->id, 'requester_name' => $actor->name, 'requested_at' => $this->timestamp(),
            ]);
        }, attempts: 3);
    }

    public function decide(int $company, int $receipt, int $refund, string $decision, ?string $reason, User $actor, bool $owner): void
    {
        DB::transaction(function () use ($company, $receipt, $refund, $decision, $reason, $actor, $owner): void {
            $this->lockCompany($company);
            $query = $this->forReceipt($company, $receipt)->where('id', $refund);
            $entry = $query->first();
            abort_if($entry === null, 404);
            if ($decision === 'approved' && (int) $entry->requested_by === (int) $actor->id && ! $owner) {
                throw new PermissionDenied(false, 'Kendi POS iade talebinizi onaylayamazsınız. Başka bir yetkili yönetici incelemelidir.');
            }
            if ($entry->decision !== null) {
                if ($entry->decision === $decision && (int) $entry->decided_by === (int) $actor->id && $entry->decision_reason === $reason) {
                    return;
                }
                throw ValidationException::withMessages(['decision' => 'Bu iade talebi için karar zaten kaydedildi.']);
            }
            $query->update(['decision' => $decision, 'decision_reason' => $reason, 'decided_by' => $actor->id,
                'reviewer_name' => $actor->name, 'decided_at' => $this->timestamp()]);
        }, attempts: 3);
    }

    public function confirm(int $company, int $receipt, int $refund, string $date, string $reference, User $actor): void
    {
        DB::transaction(function () use ($company, $receipt, $refund, $date, $reference, $actor): void {
            $this->lockCompany($company);
            $query = $this->forReceipt($company, $receipt)->where('id', $refund);
            $entry = $query->first();
            abort_if($entry === null, 404);
            if ($entry->confirmed_at !== null) {
                if ($entry->confirmed_on === $date && $entry->provider_reference === $reference && (int) $entry->confirmed_by === (int) $actor->id) {
                    return;
                }
                throw ValidationException::withMessages(['provider_reference' => 'Bu iade için sağlayıcı teyidi zaten kaydedildi.']);
            }
            if ($entry->decision !== 'approved') {
                throw ValidationException::withMessages(['provider_reference' => 'Sağlayıcı teyidi için yönetici onayı gerekir.']);
            }
            if ($date < Carbon::parse($entry->decided_at, 'UTC')->setTimezone('Europe/Istanbul')->toDateString()) {
                throw ValidationException::withMessages(['confirmed_on' => 'Sağlayıcı teyidi yönetici onayından önce olamaz.']);
            }
            if (OrderProductPosRefunds::referenceUsed($company, $reference)) {
                throw ValidationException::withMessages(['provider_reference' => 'Bu sağlayıcı referansı daha önce kullanıldı.']);
            }

            $collectionDate = DB::table('customer_pos_receipts as pos')->join('customer_collections as entry', 'entry.id', '=', 'pos.customer_collection_id')
                ->where('pos.id', $receipt)->value('entry.collection_date');
            $settlement = DB::table('pos_settlements')->where('customer_pos_receipt_id', $receipt)->first();
            if ($date < $collectionDate || ($settlement !== null && $date < $settlement->settled_on)) {
                throw ValidationException::withMessages(['confirmed_on' => 'İade tarihi tahsilat veya kayıtlı banka geçişinden önce olamaz.']);
            }
            if ($settlement === null) {
                $this->treasury->ensureOpen($company, $date);
            } else {
                $this->treasury->ensureAccountOpen($company, (int) $settlement->bank_account_id, $date);
            }

            $query->update(['bank_account_id' => $settlement?->bank_account_id, 'confirmed_on' => $date, 'provider_reference' => $reference,
                'confirmed_by' => $actor->id, 'confirmer_name' => $actor->name, 'confirmed_at' => $this->timestamp()]);
        }, attempts: 3);
    }

    private function lockCompany(int $company): void
    {
        DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
    }

    private function timestamp(): string
    {
        return now('UTC')->format('Y-m-d H:i:s.u');
    }
}
