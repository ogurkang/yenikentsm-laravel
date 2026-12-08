<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class EmptyPackageStock
{
    public function locations(int $company): Collection
    {
        $warehouses = DB::table('warehouses')->where('company_id', $company)->orderBy('name')->pluck('name', 'id');
        $vehicles = DB::table('vehicles')->where('company_id', $company)->orderBy('plate')->pluck('plate', 'id');

        return $warehouses->mapWithKeys(fn (string $name, int $id): array => ['warehouse:'.$id => 'Depo · '.$name])
            ->merge($vehicles->mapWithKeys(fn (string $plate, int $id): array => ['vehicle:'.$id => 'Araç · '.$plate]));
    }

    public function createVehicle(int $company, string $plate): void
    {
        $plate = strtoupper(str_replace([' ', '-'], '', $plate));
        if (! preg_match('/^[0-9]{2}[A-Z]{1,3}[0-9]{2,5}$/D', $plate)) {
            throw ValidationException::withMessages(['plate' => 'Plakayı 54 AB 123 gibi girin.']);
        }

        DB::transaction(function () use ($company, $plate): void {
            $this->lockCompany($company);
            if (DB::table('vehicles')->where(['company_id' => $company, 'plate' => $plate])->exists()) {
                throw ValidationException::withMessages(['plate' => 'Bu plaka zaten kayıtlı.']);
            }

            DB::table('vehicles')->insert(['company_id' => $company, 'plate' => $plate]);
        }, attempts: 3);
    }

    public function balances(int $company, string $location): Builder
    {
        return DB::query()->fromSub($this->ledger($company, $location), 'entry')
            ->join('deposit_packages as package', 'package.id', '=', 'entry.package_id')
            ->select('package.id as package_id', 'package.name as package_name')
            ->selectRaw("SUM(CASE WHEN entry.package_condition = 'intact' THEN entry.signed_quantity ELSE 0 END) AS intact_quantity")
            ->selectRaw("SUM(CASE WHEN entry.package_condition = 'damaged' THEN entry.signed_quantity ELSE 0 END) AS damaged_quantity")
            ->groupBy('package.id', 'package.name')
            ->havingRaw('SUM(entry.signed_quantity) > 0');
    }

    public function history(int $company, string $location): Builder
    {
        return DB::query()->fromSub($this->ledger($company, $location), 'entry')
            ->join('deposit_packages as package', 'package.id', '=', 'entry.package_id')
            ->select('entry.*', 'package.name as package_name');
    }

    public function record(int $company, ?string $from, string $to, int $package, string $condition,
        int $quantity, string $operation, ?string $reason, User $actor): void
    {
        if (! Str::isUuid($operation) || ! in_array($condition, ['intact', 'damaged'], true) || $quantity < 1 || $quantity > 1000000 || ($from === null && blank($reason))) {
            throw ValidationException::withMessages(['quantity' => 'Ambalaj durumunu, adedi ve açılış için dayanağı girin.']);
        }

        DB::transaction(function () use ($company, $from, $to, $package, $condition, $quantity, $operation, $reason, $actor): void {
            $this->lockCompany($company);
            abort_unless(DB::table('deposit_packages')->where(['company_id' => $company, 'id' => $package])->exists(), 404);
            $source = $from === null ? null : $this->resolve($company, $from);
            $destination = $this->resolve($company, $to);
            if ($source === $destination) {
                throw ValidationException::withMessages(['destination' => 'Kaynak ve hedef konum farklı olmalıdır.']);
            }

            $values = [
                'company_id' => $company, 'deposit_package_id' => $package, 'operation_id' => strtolower($operation),
                'kind' => $source === null ? 'opening' : 'transfer', 'package_condition' => $condition, 'quantity' => $quantity,
                'from_warehouse_id' => $source !== null && $source['kind'] === 'warehouse' ? $source['id'] : null,
                'from_vehicle_id' => $source !== null && $source['kind'] === 'vehicle' ? $source['id'] : null,
                'to_warehouse_id' => $destination['kind'] === 'warehouse' ? $destination['id'] : null,
                'to_vehicle_id' => $destination['kind'] === 'vehicle' ? $destination['id'] : null,
                'reason' => $reason, 'actor_id' => $actor->id,
            ];
            $existing = DB::table('empty_package_movements')->where(['company_id' => $company, 'operation_id' => $values['operation_id']]);
            if ((clone $existing)->exists()) {
                if (! $existing->where($values)->exists()) {
                    throw ValidationException::withMessages(['operation' => 'Bu form farklı bilgilerle kaydedilmiş. Yeni işlem için sayfayı yenileyin.']);
                }

                return;
            }

            $entries = DB::query()->fromSub($this->ledger($company, $from ?? $to), 'entry')
                ->where(['package_id' => $package, 'package_condition' => $condition]);
            if ($source === null && $entries->exists()) {
                throw ValidationException::withMessages(['location' => 'Bu konumda seçilen ambalaj ve durum için hareket var. Açılış kaydı ilk hareket olmalıdır.']);
            }
            if ($source !== null && (int) $entries->sum('signed_quantity') < $quantity) {
                throw ValidationException::withMessages(['quantity' => 'Kaynak konumda seçilen durumda yeterli boş ambalaj yok.']);
            }

            DB::table('empty_package_movements')->insert($values + [
                'actor_name' => $actor->name, 'recorded_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        }, attempts: 3);
    }

    private function ledger(int $company, string $location): Builder
    {
        ['kind' => $kind, 'id' => $id] = $this->locationKey($location);
        $incoming = $this->movementEntries($company, 'to', $kind, $id);
        $outgoing = $this->movementEntries($company, 'from', $kind, $id);
        $entries = $incoming->unionAll($outgoing);

        if ($kind === 'warehouse') {
            $receipts = DB::table('deposit_returns as receipt')->join('users as actor', 'actor.id', '=', 'receipt.received_by')
                ->where(['receipt.company_id' => $company, 'receipt.warehouse_id' => $id])
                ->selectRaw("receipt.id AS event_id, 'receipt' AS event_kind, receipt.deposit_package_id AS package_id,
                    CASE WHEN receipt.damaged = 1 THEN 'damaged' ELSE 'intact' END AS package_condition,
                    receipt.quantity AS signed_quantity, receipt.recorded_at, receipt.received_on AS effective_date,
                    actor.name AS actor_name, receipt.reason, NULL AS warehouse_name, NULL AS vehicle_plate");

            $entries->unionAll($receipts);
        }

        return $entries;
    }

    private function movementEntries(int $company, string $direction, string $kind, int $id): Builder
    {
        $counterpart = $direction === 'to' ? 'from' : 'to';
        $quantity = $direction === 'to' ? 'CAST(movement.quantity AS SIGNED)' : '-CAST(movement.quantity AS SIGNED)';

        return DB::table('empty_package_movements as movement')
            ->leftJoin('warehouses as counterpart_warehouse', 'counterpart_warehouse.id', '=', 'movement.'.$counterpart.'_warehouse_id')
            ->leftJoin('vehicles as counterpart_vehicle', 'counterpart_vehicle.id', '=', 'movement.'.$counterpart.'_vehicle_id')
            ->where(['movement.company_id' => $company, 'movement.'.$direction.'_'.$kind.'_id' => $id])
            ->selectRaw("movement.id AS event_id, movement.kind AS event_kind, movement.deposit_package_id AS package_id,
                movement.package_condition, {$quantity} AS signed_quantity, movement.recorded_at, NULL AS effective_date, movement.actor_name,
                movement.reason, counterpart_warehouse.name AS warehouse_name, counterpart_vehicle.plate AS vehicle_plate");
    }

    /** @return array{kind: string, id: int} */
    private function resolve(int $company, string $location): array
    {
        ['kind' => $kind, 'id' => $id] = $this->locationKey($location);
        $table = $kind === 'warehouse' ? 'warehouses' : 'vehicles';
        abort_unless(DB::table($table)->where(['company_id' => $company, 'id' => $id])->exists(), 404);

        return ['kind' => $kind, 'id' => $id];
    }

    /** @return array{kind: string, id: int} */
    private function locationKey(string $location): array
    {
        abort_unless(preg_match('/^(warehouse|vehicle):([1-9][0-9]{0,17})$/D', $location, $match) === 1, 404);

        return ['kind' => $match[1], 'id' => (int) $match[2]];
    }

    private function lockCompany(int $company): void
    {
        abort_if(DB::table('companies')->where('id', $company)->lockForUpdate()->value('id') === null, 404);
    }
}
