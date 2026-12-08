<?php

namespace App\Support;

use App\Exceptions\PermissionDenied;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class TreasuryCashCounts
{
    public function __construct(private readonly Treasury $treasury) {}

    public function entries(int $company, int $account): Builder
    {
        return DB::table('treasury_cash_counts')->where(['company_id' => $company, 'account_id' => $account]);
    }

    public function record(int $company, int $account, string $operation, string $date, int $counted, ?string $reason, User $actor): void
    {
        DB::transaction(function () use ($company, $account, $operation, $date, $counted, $reason, $actor): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $this->cashAccount($company, $account);
            $previous = DB::table('treasury_cash_counts')->where(['company_id' => $company, 'operation_id' => $operation])->first();
            if ($previous !== null) {
                if ((int) $previous->account_id !== $account || $previous->count_date !== $date || (int) $previous->counted_cents !== $counted
                    || $previous->reason !== $reason || (int) $previous->requested_by !== (int) $actor->id) {
                    throw ValidationException::withMessages(['counted' => 'Bu form farklı bilgilerle kaydedilmiş. Yeni sayım için sayfayı yenileyin.']);
                }

                return;
            }
            $this->treasury->ensureOpen($company, $date);
            if ($this->entries($company, $account)->whereNull('decision')->exists()) {
                throw ValidationException::withMessages(['counted' => 'Yeni sayımdan önce onay bekleyen sayımı sonuçlandırın.']);
            }
            $opening = $this->treasury->statement($company, $account)->where('kind', 'opening')->value('movement_date');
            if ($opening !== null && $date < $opening) {
                throw ValidationException::withMessages(['count_date' => 'Sayım tarihi kasa açılışından önce olamaz.']);
            }
            $snapshot = $this->snapshot($company, $account, $date);
            $matched = (int) $snapshot->total === $counted;
            if (! $matched && $reason === null) {
                throw ValidationException::withMessages(['reason' => 'Kasa farkı için gerekçe yazın.']);
            }
            DB::table('treasury_cash_counts')->insert([
                'company_id' => $company, 'account_id' => $account, 'operation_id' => $operation, 'count_date' => $date,
                'expected_cents' => (int) $snapshot->total, 'counted_cents' => $counted, 'entry_count' => (int) $snapshot->entries,
                'reason' => $reason, 'decision' => $matched ? 'matched' : null,
                'requested_by' => $actor->id, 'requester_name' => $actor->name, 'requested_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        }, attempts: 3);
    }

    public function decide(int $company, int $account, int $id, string $decision, ?string $note, User $actor, bool $owner): void
    {
        DB::transaction(function () use ($company, $account, $id, $decision, $note, $actor, $owner): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            $query = $this->entries($company, $account)->where('id', $id);
            $entry = $query->first();
            abort_if($entry === null, 404);
            if ($decision === 'approved' && (int) $entry->requested_by === (int) $actor->id && ! $owner) {
                throw new PermissionDenied(false, 'Kendi kasa farkı talebinizi onaylayamazsınız. Başka bir yetkili yönetici incelemelidir.');
            }
            if ($entry->decision !== null) {
                if ($entry->decision === $decision && (int) $entry->decided_by === (int) $actor->id && $entry->decision_reason === $note) {
                    return;
                }
                throw ValidationException::withMessages(['decision' => 'Bu sayım için daha önce karar verildi.']);
            }
            if ($decision === 'approved') {
                $this->treasury->ensureOpen($company, $entry->count_date);
                $snapshot = $this->snapshot($company, $account, $entry->count_date);
                if ((int) $snapshot->entries !== (int) $entry->entry_count || (int) $snapshot->total !== (int) $entry->expected_cents) {
                    throw ValidationException::withMessages(['decision' => 'Sayım tarihindeki hesap hareketleri değişti. Talebi gerekçeyle reddedip yeniden sayım kaydedin.']);
                }
            }
            $query->update([
                'decision' => $decision, 'decision_reason' => $note, 'decided_by' => $actor->id,
                'reviewer_name' => $actor->name, 'decided_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        }, attempts: 3);
    }

    public function cashAccount(int $company, int $account): object
    {
        $fund = $this->treasury->accounts($company)->where(['id' => $account, 'method' => 'cash'])->first();
        abort_if($fund === null, 404);

        return $fund;
    }

    private function snapshot(int $company, int $account, string $date): object
    {
        return $this->treasury->statement($company, $account)->where('movement_date', '<=', $date)
            ->selectRaw('COUNT(*) AS entries, COALESCE(SUM(signed_cents), 0) AS total')->first();
    }
}
