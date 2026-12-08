<?php

namespace App\Http\Controllers\Management;

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Controller;
use App\Support\CustomerHistory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class CustomerController extends Controller
{
    public function __construct(private readonly CompanyAuthorization $authorization) {}

    public function index(Request $request, int $company): View
    {
        $this->authorization->authorize($request->user(), $company, 'customers.view');
        $customers = DB::table('customers')->where('company_id', $company)
            ->orderByDesc('id')->cursorPaginate(10);
        $canImportOpenings = $this->authorization->allows($request->user(), $company, 'customers.account.view')
            && $this->authorization->allows($request->user(), $company, 'customers.openings.create');

        $canViewDeposits = $this->authorization->allows($request->user(), $company, 'customers.deposits.view');
        $canViewOrders = $this->authorization->allows($request->user(), $company, 'customers.orders.view');

        return view('management.customers.index', compact('company', 'customers', 'canImportOpenings', 'canViewDeposits', 'canViewOrders'));
    }

    public function data(Request $request, int $company): JsonResponse
    {
        $this->authorization->authorize($request->user(), $company, 'customers.view');
        $fields = ['name', 'type', 'phone', 'group_name', 'active'];
        $input = $request->validate([
            'draw' => ['required', 'integer', 'between:0,2147483647'],
            'start' => ['required', 'integer', 'between:0,2147483647'],
            'length' => ['required', 'integer', 'between:1,10'],
            'search' => ['sometimes', 'array'],
            'search.value' => ['nullable', 'string', 'max:100'],
            'order' => ['sometimes', 'array', 'list', 'max:1'],
            'order.*.column' => ['required', 'integer', 'between:0,4'],
            'order.*.dir' => ['required', 'in:asc,desc'],
            'columns' => ['sometimes', 'array', 'list', 'size:6'],
            'columns.*.data' => ['required', 'in:name,type,phone,group_name,active,actions'],
        ]);

        $rows = DB::table('customers')->where('company_id', $company);
        $total = $rows->count();
        $term = $input['search']['value'] ?? '';

        if ($term !== '') {
            $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $rows->where(function ($query) use ($pattern): void {
                $query->whereRaw("name LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("phone LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("group_name LIKE ? ESCAPE '!'", [$pattern]);
            });
        }

        $filtered = $term === '' ? $total : $rows->count();
        $order = $input['order'][0] ?? null;
        if ($order !== null) {
            $rows->orderBy($fields[(int) $order['column']], $order['dir']);
        }

        $canViewAccount = $this->authorization->allows($request->user(), $company, 'customers.account.view');
        $canViewDeposits = $this->authorization->allows($request->user(), $company, 'customers.deposits.view');
        $canViewOrders = $this->authorization->allows($request->user(), $company, 'customers.orders.view');
        $data = $rows->orderByDesc('id')->offset((int) $input['start'])->limit((int) $input['length'])
            ->get([...$fields, 'id'])->map(fn (object $customer): array => [
                'name' => $customer->name,
                'type' => $customer->type === 'individual' ? 'Bireysel' : 'Kurumsal',
                'phone' => $customer->phone ?? '—',
                'group_name' => $customer->group_name ?? '—',
                'active' => $customer->active ? 'Etkin' : 'Pasif',
                'actions' => view('management.customers.actions', ['company' => $company, 'customer' => $customer, 'canViewAccount' => $canViewAccount, 'canViewDeposits' => $canViewDeposits, 'canViewOrders' => $canViewOrders])->render(),
            ]);

        return response()->json([
            'draw' => (int) $input['draw'],
            'recordsTotal' => $total,
            'recordsFiltered' => $filtered,
            'data' => $data,
        ]);
    }

    public function create(Request $request, int $company): View
    {
        $this->authorization->authorize($request->user(), $company, 'customers.create');

        return view('management.customers.form', ['company' => $company, 'customer' => null]);
    }

    public function store(Request $request, int $company): RedirectResponse
    {
        $this->authorization->authorize($request->user(), $company, 'customers.create');
        $data = $this->validated($request);
        DB::transaction(function () use ($request, $company, $data): void {
            $customer = DB::table('customers')->insertGetId($data + ['company_id' => $company, 'created_at' => now(), 'updated_at' => now()]);
            $changes = [];
            foreach ($data as $field => $value) {
                if ($value !== null) {
                    $changes[$field] = ['from' => null, 'to' => $value];
                }
            }
            CustomerHistory::record($request->user(), $customer, 'created', $changes);
        }, attempts: 3);

        return redirect()->route('customers.index', $company)->with('status', 'Müşteri eklendi.');
    }

    public function edit(Request $request, int $company, int $customer): View
    {
        $this->authorization->authorize($request->user(), $company, 'customers.update');
        $customer = DB::table('customers')->where('company_id', $company)->where('id', $customer)->first();
        abort_if($customer === null, 404);

        return view('management.customers.form', compact('company', 'customer'));
    }

    public function update(Request $request, int $company, int $customer): RedirectResponse
    {
        $this->authorization->authorize($request->user(), $company, 'customers.update');
        $query = DB::table('customers')->where('company_id', $company)->where('id', $customer);
        DB::transaction(function () use ($request, $query, $customer): void {
            $previous = $query->lockForUpdate()->first();
            abort_if($previous === null, 404);
            $data = $this->validated($request);
            $changes = [];
            foreach ($data as $field => $value) {
                $before = $field === 'active' ? (bool) $previous->active : $previous->{$field};
                if ($before !== $value) {
                    $changes[$field] = ['from' => $before, 'to' => $value];
                }
            }
            if ($changes === []) {
                return;
            }

            $query->update($data + ['updated_at' => now()]);
            $operation = isset($changes['active']) ? ($data['active'] ? 'reactivated' : 'deactivated') : 'updated';
            CustomerHistory::record($request->user(), $customer, $operation, $changes);
        }, attempts: 3);

        return redirect()->route('customers.index', $company)->with('status', 'Müşteri güncellendi.');
    }

    public function history(Request $request, int $company, int $customer): View
    {
        $this->authorization->authorize($request->user(), $company, 'customers.view');
        $name = DB::table('customers')->where('company_id', $company)->where('id', $customer)->value('name');
        abort_if($name === null, 404);
        $history = DB::table('customer_history')->where('customer_id', $customer);
        $address = $request->validate(['address' => ['sometimes', 'integer', 'min:1']])['address'] ?? null;
        if ($address !== null) {
            abort_unless(DB::table('customer_addresses')->where('customer_id', $customer)->where('id', $address)->exists(), 404);
            $history->where('address_id', $address);
        }
        $entries = $history->orderByDesc('id')->cursorPaginate(25)->withQueryString();
        $entries->through(function (object $entry): object {
            $entry->changes = json_decode($entry->changes, true, flags: JSON_THROW_ON_ERROR);

            return $entry;
        });

        return view('management.customers.history', compact('company', 'name', 'entries'));
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'type' => ['required', 'in:individual,corporate'],
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:25', 'regex:/^(?=.*[0-9])[+0-9() .-]+$/'],
            'group_name' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:4000'],
            'active' => ['required', 'boolean'],
        ], [
            'required' => ':attribute alanı zorunludur.',
            'phone.regex' => 'Geçerli bir telefon numarası girin.',
            'max' => ':attribute en fazla :max karakter olabilir.',
        ], ['type' => 'Müşteri türü', 'name' => 'Ad veya unvan', 'phone' => 'Telefon', 'group_name' => 'Müşteri grubu', 'notes' => 'Not', 'active' => 'Durum']);
        $data['active'] = (bool) $data['active'];

        return $data;
    }
}
