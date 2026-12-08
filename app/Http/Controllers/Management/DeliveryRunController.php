<?php

namespace App\Http\Controllers\Management;

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class DeliveryRunController extends Controller
{
    public function __construct(private readonly CompanyAuthorization $authorization) {}

    public function index(Request $request, int $company): View
    {
        $this->authorization->authorize($request->user(), $company, 'delivery_runs.view');
        $orders = DB::table('orders')->whereColumn('delivery_run_id', 'run.id')->selectRaw('COUNT(*)');
        $capacity = DB::table('orders')->join('order_lines as line', 'line.order_id', '=', 'orders.id')->join('products as product', 'product.id', '=', 'line.product_id')
            ->whereColumn('orders.delivery_run_id', 'run.id')->selectRaw('COALESCE(SUM(line.quantity * product.volume_liters), 0)');
        $weight = DB::table('orders')->join('order_lines as line', 'line.order_id', '=', 'orders.id')->join('products as product', 'product.id', '=', 'line.product_id')
            ->whereColumn('orders.delivery_run_id', 'run.id')->selectRaw('COALESCE(SUM(line.quantity * product.weight_kg), 0)');
        $runs = DB::table('delivery_runs as run')->join('vehicles as vehicle', 'vehicle.id', '=', 'run.vehicle_id')
            ->where('run.company_id', $company)->orderByDesc('run.service_date')->orderByDesc('run.id')
            ->select('run.*', 'vehicle.plate', 'vehicle.max_volume_liters', 'vehicle.max_weight_kg')->selectSub($orders, 'order_count')->selectSub($capacity, 'capacity_used_liters')->selectSub($weight, 'weight_used_kg')->cursorPaginate(15);
        $distributors = $this->distributors($company, $runs->getCollection()->pluck('id')->all());
        $orderSummary = DB::table('orders')->where('company_id', $company)->whereIn('delivery_run_id', $runs->getCollection()->pluck('id')->all())
            ->select('delivery_run_id', 'delivery_status', DB::raw('COUNT(*) as total'))->groupBy('delivery_run_id', 'delivery_status')->get()->groupBy('delivery_run_id');
        $failedOrders = DB::table('orders')->join('customers', 'customers.id', '=', 'orders.customer_id')->where('orders.company_id', $company)
            ->whereIn('orders.delivery_run_id', $runs->getCollection()->pluck('id')->all())->where('orders.delivery_status', 'failed')->orderByDesc('orders.delivery_attempted_at')
            ->get(['orders.delivery_run_id', 'orders.id', 'orders.delivery_failure_reason', 'orders.delivery_attempted_at', 'customers.name']);

        return view('management.delivery-runs.index', compact('company', 'runs', 'distributors', 'orderSummary', 'failedOrders'));
    }

    public function form(Request $request, int $company, ?int $deliveryRun = null): View
    {
        $this->authorization->authorize($request->user(), $company, $deliveryRun === null ? 'delivery_runs.create' : 'delivery_runs.update');
        $entry = $deliveryRun === null ? null : DB::table('delivery_runs')->where(['company_id' => $company, 'id' => $deliveryRun])->first();
        abort_if($deliveryRun !== null && $entry === null, 404);
        if ($entry !== null) {
            $entry->start_time = substr((string) $entry->start_time, 0, 5);
            $entry->end_time = substr((string) $entry->end_time, 0, 5);
        }
        $vehicles = DB::table('vehicles')->where('company_id', $company)->where('active', true)->orderBy('plate')->get();
        $availableDistributors = $this->availableDistributors($company);
        $distributorAvailabilities = DB::table('distributor_availabilities')->where('company_id', $company)->get()->keyBy('user_id');
        $selectedDistributors = $entry === null ? [] : DB::table('delivery_run_distributors')->where('delivery_run_id', $entry->id)->pluck('user_id')->all();
        $availableOrders = DB::table('orders')->join('customers', 'customers.id', '=', 'orders.customer_id')
            ->where('orders.company_id', $company)->where('orders.status', 'accepted')->where(function ($query) use ($deliveryRun): void {
                $query->whereNull('orders.delivery_run_id')->when($deliveryRun !== null, fn ($query) => $query->orWhere('orders.delivery_run_id', $deliveryRun));
            })->orderBy('orders.delivery_sequence')->orderBy('orders.id')->get(['orders.id', 'customers.name', 'orders.preferred_date', 'orders.delivery_status', 'orders.delivery_run_id', 'orders.delivery_sequence', 'orders.delivery_address']);
        $selectedOrders = $entry === null ? [] : DB::table('orders')->where('delivery_run_id', $entry->id)->orderBy('delivery_sequence')->orderBy('id')->pluck('id')->all();

        return view('management.delivery-runs.form', compact('company', 'entry', 'vehicles', 'availableDistributors', 'distributorAvailabilities', 'selectedDistributors', 'availableOrders', 'selectedOrders'));
    }

    public function save(Request $request, int $company, ?int $deliveryRun = null): RedirectResponse
    {
        $this->authorization->authorize($request->user(), $company, $deliveryRun === null ? 'delivery_runs.create' : 'delivery_runs.update');
        $data = $request->validate([
            'vehicle_id' => ['required', 'integer'], 'service_date' => ['required', 'date_format:Y-m-d'], 'title' => ['required', 'string', 'max:120'], 'delivery_region' => ['nullable', 'string', 'max:100'],
            'start_time' => ['nullable', 'date_format:H:i'], 'end_time' => ['nullable', 'date_format:H:i'], 'status' => ['required', 'in:draft,published,cancelled'],
            'note' => ['nullable', 'string', 'max:500'], 'distributors' => ['nullable', 'array', 'max:10'], 'distributors.*' => ['integer', 'distinct'],
            'availability' => ['nullable', 'array'], 'availability.*.working_days' => ['nullable', 'array'], 'availability.*.working_days.*' => ['integer', 'between:1,7'],
            'availability.*.working_start' => ['nullable', 'date_format:H:i'], 'availability.*.working_end' => ['nullable', 'date_format:H:i'], 'availability.*.active' => ['nullable', 'boolean'],
            'orders' => ['nullable', 'array', 'max:100'], 'orders.*' => ['integer', 'distinct'], 'order_sequence' => ['nullable', 'array'], 'order_sequence.*' => ['integer', 'min:1', 'max:1000'],
        ], [
            'start_time.date_format' => 'Başlangıç saatini seçiniz veya SS:DD biçiminde belirtiniz.',
            'end_time.date_format' => 'Bitiş saatini seçiniz veya SS:DD biçiminde belirtiniz.',
            'end_time.after' => 'Bitiş saati başlangıç saatinden sonra olmalı.',
            'order_sequence.*.integer' => 'Sipariş sırası tam sayı olmalı.',
            'order_sequence.*.min' => 'Sipariş sırası en az 1 olmalı.',
            'order_sequence.*.max' => 'Sipariş sırası 1000 değerinden büyük olamaz.',
            'orders.*.integer' => 'Sipariş seçimi geçersiz.',
            'orders.*.distinct' => 'Aynı sipariş birden fazla seçilemez.',
        ]);
        $vehicle = DB::table('vehicles')->where(['id' => $data['vehicle_id'], 'company_id' => $company, 'active' => true])->first();
        if ($vehicle === null) {
            throw ValidationException::withMessages(['vehicle_id' => 'Etkin bir araç seçin.']);
        }
        if (($data['start_time'] ?? null) !== null && ($data['end_time'] ?? null) !== null && $data['end_time'] <= $data['start_time']) {
            throw ValidationException::withMessages(['end_time' => 'Bitiş saati başlangıç saatinden sonra olmalı.']);
        }
        $workingDays = $vehicle->working_days === null ? [] : json_decode($vehicle->working_days, true, 7, JSON_THROW_ON_ERROR);
        $serviceDay = Carbon::createFromFormat('Y-m-d', $data['service_date']);
        if ($workingDays !== [] && ! in_array($serviceDay->dayOfWeekIso, $workingDays, true)) {
            throw ValidationException::withMessages(['service_date' => 'Seçilen araç bu gün çalışmıyor.']);
        }
        if (($data['start_time'] ?? null) !== null && $vehicle->working_start !== null && $data['start_time'] < substr($vehicle->working_start, 0, 5)) {
            throw ValidationException::withMessages(['start_time' => 'Sefer başlangıcı aracın çalışma saatinden önce olamaz.']);
        }
        if (($data['end_time'] ?? null) !== null && $vehicle->working_end !== null && $data['end_time'] > substr($vehicle->working_end, 0, 5)) {
            throw ValidationException::withMessages(['end_time' => 'Sefer bitişi aracın çalışma saatinden sonra olamaz.']);
        }
        $selectedIds = array_map('intval', $data['distributors'] ?? []);
        if (array_diff($selectedIds, $this->availableDistributors($company)->pluck('id')->all()) !== []) {
            throw ValidationException::withMessages(['distributors' => 'Yalnızca aktif dağıtıcılar seçilebilir.']);
        }
        $availability = $data['availability'] ?? [];
        foreach ($selectedIds as $distributorId) {
            $schedule = $availability[$distributorId] ?? null;
            if ($schedule === null || ! filter_var($schedule['active'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                continue;
            }
            $days = array_map('intval', $schedule['working_days'] ?? []);
            if ($days !== [] && ! in_array($serviceDay->dayOfWeekIso, $days, true)) {
                throw ValidationException::withMessages(['distributors' => 'Seçilen dağıtıcılardan biri bu tarihte uygun değil.']);
            }
            if (($schedule['working_start'] ?? null) !== null && ($data['start_time'] ?? null) !== null && $data['start_time'] < $schedule['working_start']) {
                throw ValidationException::withMessages(['start_time' => 'Seçilen dağıtıcılardan biri sefer başlangıç saatinde uygun değil.']);
            }
            if (($schedule['working_end'] ?? null) !== null && ($data['end_time'] ?? null) !== null && $data['end_time'] > $schedule['working_end']) {
                throw ValidationException::withMessages(['end_time' => 'Seçilen dağıtıcılardan biri sefer bitiş saatinde uygun değil.']);
            }
        }
        $selectedOrders = array_map('intval', $data['orders'] ?? []);
        $sequence = array_map('intval', $data['order_sequence'] ?? []);
        $selectedSequence = array_values(array_filter(array_map(static fn (int $order): ?int => $sequence[$order] ?? null, $selectedOrders)));
        if (count($selectedSequence) !== count(array_unique($selectedSequence))) {
            throw ValidationException::withMessages(['order_sequence' => 'Sefer sıraları birbirinden farklı olmalı.']);
        }
        $validOrderRows = DB::table('orders')->where('company_id', $company)->where('status', 'accepted')->where(function ($query) use ($deliveryRun): void {
            $query->whereNull('delivery_run_id')->when($deliveryRun !== null, fn ($query) => $query->orWhere('delivery_run_id', $deliveryRun));
        })->whereIn('id', $selectedOrders)->get(['id', 'delivery_address']);
        if ($validOrderRows->count() !== count($selectedOrders)) {
            throw ValidationException::withMessages(['orders' => 'Yalnızca bu firmaya ait açık siparişler seçilebilir.']);
        }
        if (($data['delivery_region'] ?? null) !== null) {
            foreach ($validOrderRows as $orderRow) {
                $address = $orderRow->delivery_address === null ? null : json_decode($orderRow->delivery_address, true, 8, JSON_THROW_ON_ERROR);
                if (($address['delivery_region'] ?? null) !== $data['delivery_region']) {
                    throw ValidationException::withMessages(['orders' => 'Seçilen siparişlerden biri sefer bölgesiyle eşleşmiyor.']);
                }
            }
        }
        $payload = collect($data)->except(['distributors', 'orders', 'order_sequence', 'availability'])->all() + ['company_id' => $company, 'actor_id' => $request->user()->id, 'actor_name' => $request->user()->name];
        DB::transaction(function () use ($deliveryRun, $company, $payload, $selectedIds, $selectedOrders, $sequence, $availability): void {
            if ($deliveryRun === null) {
                $deliveryRun = DB::table('delivery_runs')->insertGetId($payload + ['created_at' => now(), 'updated_at' => now()]);
            } else {
                abort_if(DB::table('delivery_runs')->where(['company_id' => $company, 'id' => $deliveryRun])->update($payload + ['updated_at' => now()]) === 0, 404);
            }
            DB::table('delivery_run_distributors')->where('delivery_run_id', $deliveryRun)->delete();
            if ($selectedIds !== []) {
                DB::table('delivery_run_distributors')->insert(array_map(fn (int $userId): array => ['delivery_run_id' => $deliveryRun, 'user_id' => $userId], $selectedIds));
            }
            foreach ($selectedIds as $userId) {
                if (! array_key_exists($userId, $availability)) {
                    continue;
                }
                $schedule = $availability[$userId];
                DB::table('distributor_availabilities')->updateOrInsert(
                    ['company_id' => $company, 'user_id' => $userId],
                    ['working_days' => json_encode(array_map('intval', $schedule['working_days'] ?? [])), 'working_start' => $schedule['working_start'] ?? null, 'working_end' => $schedule['working_end'] ?? null, 'active' => (bool) ($schedule['active'] ?? false), 'updated_at' => now(), 'created_at' => now()]
                );
            }
            DB::table('orders')->where(['company_id' => $company, 'delivery_run_id' => $deliveryRun])->update(['delivery_run_id' => null, 'delivery_sequence' => null, 'delivery_status' => 'unassigned']);
            foreach ($selectedOrders as $position => $orderId) {
                DB::table('orders')->where(['company_id' => $company, 'id' => $orderId])->update(['delivery_run_id' => $deliveryRun, 'delivery_sequence' => $sequence[$orderId] ?? $position + 1, 'delivery_status' => 'planned']);
            }
        });

        return redirect()->route('delivery_runs.index', $company)->with('status', 'Sefer planı kaydedildi.');
    }

    public function distributorRuns(Request $request, int $company): View
    {
        $this->authorization->authorize($request->user(), $company, 'delivery_runs.distributor.view');
        $runs = DB::table('delivery_runs as run')->join('delivery_run_distributors as assignment', 'assignment.delivery_run_id', '=', 'run.id')
            ->join('vehicles as vehicle', 'vehicle.id', '=', 'run.vehicle_id')->where('run.company_id', $company)->where('assignment.user_id', $request->user()->id)
            ->whereIn('run.status', ['published', 'in_progress'])->orderBy('run.service_date')->orderBy('run.id')->select('run.*', 'vehicle.plate')->get();
        $orders = DB::table('orders')->join('customers', 'customers.id', '=', 'orders.customer_id')->join('delivery_run_distributors as assignment', 'assignment.delivery_run_id', '=', 'orders.delivery_run_id')
            ->where('orders.company_id', $company)->where('assignment.user_id', $request->user()->id)->whereIn('orders.delivery_status', ['planned', 'out_for_delivery', 'failed'])
            ->orderBy('orders.id')->get(['orders.id', 'orders.delivery_run_id', 'orders.delivery_status', 'orders.delivery_failure_reason', 'customers.name']);

        return view('management.delivery-runs.distributor', compact('company', 'runs', 'orders'));
    }

    public function updateDistributorOrder(Request $request, int $company, int $order): RedirectResponse
    {
        $this->authorization->authorize($request->user(), $company, 'delivery_runs.distributor.update');
        $data = $request->validate(['delivery_status' => ['required', 'in:out_for_delivery,failed'], 'delivery_failure_reason' => ['nullable', 'string', 'max:500']]);
        if ($data['delivery_status'] === 'failed' && blank($data['delivery_failure_reason'] ?? null)) {
            throw ValidationException::withMessages(['delivery_failure_reason' => 'Teslim edilememe nedeni zorunludur.']);
        }
        $assigned = DB::table('orders')->join('delivery_run_distributors as assignment', 'assignment.delivery_run_id', '=', 'orders.delivery_run_id')
            ->where('orders.company_id', $company)->where('orders.id', $order)->where('assignment.user_id', $request->user()->id)->whereIn('orders.delivery_status', ['planned', 'out_for_delivery', 'failed'])->exists();
        abort_unless($assigned, 404);
        DB::table('orders')->where(['company_id' => $company, 'id' => $order])->update([
            'delivery_status' => $data['delivery_status'], 'delivery_failure_reason' => $data['delivery_status'] === 'failed' ? $data['delivery_failure_reason'] : null,
            'delivery_attempt_actor_id' => $request->user()->id, 'delivery_attempt_actor_name' => $request->user()->name, 'delivery_attempted_at' => now('UTC'),
        ]);

        return redirect()->route('delivery_runs.distributor', $company)->with('status', 'Teslimat durumu kaydedildi.');
    }

    public function start(Request $request, int $company, int $deliveryRun): RedirectResponse
    {
        $this->authorization->authorize($request->user(), $company, 'delivery_runs.update');
        $run = DB::table('delivery_runs')->where(['company_id' => $company, 'id' => $deliveryRun])->first();
        abort_if($run === null, 404);
        if ($run->status !== 'published') {
            throw ValidationException::withMessages(['status' => 'Yalnızca yayınlanmış sefer başlatılabilir.']);
        }

        DB::table('delivery_runs')->where('id', $deliveryRun)->update(['status' => 'in_progress', 'started_at' => now(), 'updated_at' => now()]);

        return redirect()->route('delivery_runs.index', $company)->with('status', 'Sefer başlatıldı.');
    }

    public function complete(Request $request, int $company, int $deliveryRun): RedirectResponse
    {
        $this->authorization->authorize($request->user(), $company, 'delivery_runs.update');
        $run = DB::table('delivery_runs')->where(['company_id' => $company, 'id' => $deliveryRun])->first();
        abort_if($run === null, 404);
        if ($run->status !== 'in_progress') {
            throw ValidationException::withMessages(['status' => 'Yalnızca devam eden sefer tamamlanabilir.']);
        }
        $pending = DB::table('orders')->where('delivery_run_id', $deliveryRun)->whereIn('delivery_status', ['planned', 'out_for_delivery'])->count();
        if ($pending > 0) {
            throw ValidationException::withMessages(['status' => 'Seferde teslimatı tamamlanmamış siparişler var.']);
        }

        DB::table('delivery_runs')->where('id', $deliveryRun)->update(['status' => 'completed', 'completed_at' => now(), 'updated_at' => now()]);

        return redirect()->route('delivery_runs.index', $company)->with('status', 'Sefer tamamlandı.');
    }

    public function cancel(Request $request, int $company, int $deliveryRun): RedirectResponse
    {
        $this->authorization->authorize($request->user(), $company, 'delivery_runs.update');
        $run = DB::table('delivery_runs')->where(['company_id' => $company, 'id' => $deliveryRun])->first();
        abort_if($run === null, 404);
        if (in_array($run->status, ['in_progress', 'completed', 'cancelled'], true)) {
            throw ValidationException::withMessages(['status' => 'Bu durumdaki sefer iptal edilemez.']);
        }

        DB::transaction(function () use ($deliveryRun): void {
            DB::table('delivery_runs')->where('id', $deliveryRun)->update(['status' => 'cancelled', 'updated_at' => now()]);
            DB::table('orders')->where('delivery_run_id', $deliveryRun)->update(['delivery_run_id' => null, 'delivery_sequence' => null, 'delivery_status' => 'unassigned']);
        });

        return redirect()->route('delivery_runs.index', $company)->with('status', 'Sefer iptal edildi ve siparişler serbest bırakıldı.');
    }

    private function availableDistributors(int $company): Collection
    {
        return DB::table('users')->join('company_memberships as membership', 'membership.user_id', '=', 'users.id')
            ->join('company_profile_assignments as assignment', function ($join) use ($company): void {
                $join->on('assignment.user_id', '=', 'users.id')->where('assignment.company_id', $company);
            })
            ->join('permission_profiles as profile', 'profile.id', '=', 'assignment.profile_id')->where('membership.company_id', $company)->where('membership.active', true)
            ->where('profile.role', 'distributor')->select('users.id', 'users.name')->distinct()->orderBy('users.name')->get();
    }

    private function distributors(int $company, array $runIds): Collection
    {
        if ($runIds === []) {
            return collect();
        }

        return DB::table('delivery_run_distributors as selected')->join('users', 'users.id', '=', 'selected.user_id')->join('delivery_runs as run', 'run.id', '=', 'selected.delivery_run_id')
            ->where('run.company_id', $company)->whereIn('selected.delivery_run_id', $runIds)->select('selected.delivery_run_id', 'users.name')->orderBy('users.name')->get()->groupBy('delivery_run_id');
    }
}
