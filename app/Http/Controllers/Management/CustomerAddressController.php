<?php

namespace App\Http\Controllers\Management;

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Controller;
use App\Support\CustomerHistory;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class CustomerAddressController extends Controller
{
    public function __construct(private readonly CompanyAuthorization $authorization) {}

    public function index(Request $request, int $company, int $customer): View
    {
        $record = $this->customer($request, $company, $customer, 'customers.view');
        $addresses = $this->addresses($customer)->orderByDesc('id')->cursorPaginate(25);

        return view('management.customers.addresses', compact('company', 'customer', 'record', 'addresses'));
    }

    public function form(Request $request, int $company, int $customer, ?int $address = null): View
    {
        $record = $this->customer($request, $company, $customer, 'customers.update');
        $entry = $address === null ? null : $this->addresses($customer)->where('id', $address)->first();
        abort_if($address !== null && $entry === null, 404);

        return view('management.customers.address-form', compact('company', 'customer', 'record', 'entry'));
    }

    public function save(Request $request, int $company, int $customer, ?int $address = null): RedirectResponse
    {
        $this->customer($request, $company, $customer, 'customers.update');
        $query = $this->addresses($customer);
        if ($address !== null) {
            $query->where('id', $address);
            abort_unless($query->exists(), 404);
        }

        $values = $request->validate([
            'label' => ['required', 'string', 'max:80'],
            'province' => ['required', 'string', 'max:80'],
            'district' => ['required', 'string', 'max:80'],
            'delivery_region' => ['nullable', 'string', 'max:100'],
            'neighborhood' => ['nullable', 'string', 'max:120'],
            'street' => ['nullable', 'string', 'max:160'],
            'building' => ['nullable', 'string', 'max:30'],
            'unit' => ['nullable', 'string', 'max:30'],
            'directions' => ['nullable', 'string', 'max:2000'],
            'delivery_note' => ['nullable', 'string', 'max:2000'],
            'latitude' => ['required_with:longitude', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['required_with:latitude', 'nullable', 'numeric', 'between:-180,180'],
        ], [
            'required' => ':attribute alanı zorunludur.',
            'required_with' => 'Harita konumu için enlem ve boylam birlikte girilmelidir.',
            'numeric' => ':attribute sayı olmalıdır.',
            'between' => ':attribute :min ile :max arasında olmalıdır.',
            'max' => ':attribute en fazla :max karakter olabilir.',
        ], [
            'label' => 'Adres adı', 'province' => 'İl', 'district' => 'İlçe', 'neighborhood' => 'Mahalle',
            'street' => 'Cadde veya sokak', 'building' => 'Bina no', 'unit' => 'Daire no',
            'directions' => 'Adres tarifi', 'delivery_note' => 'Teslimat notu',
            'latitude' => 'Enlem', 'longitude' => 'Boylam',
        ]);
        foreach (['latitude', 'longitude'] as $coordinate) {
            if (isset($values[$coordinate])) {
                $values[$coordinate] = number_format((float) $values[$coordinate], 6, '.', '');
            }
        }

        DB::transaction(function () use ($request, $query, $customer, $address, $values): void {
            $previous = $address === null ? null : $query->lockForUpdate()->first();
            abort_if($address !== null && $previous === null, 404);
            $changes = [];
            foreach ($values as $field => $value) {
                $before = $previous?->{$field};
                if ($before !== null && in_array($field, ['latitude', 'longitude'], true)) {
                    $before = number_format((float) $before, 6, '.', '');
                }
                if ($before !== $value) {
                    $changes[$field] = ['from' => $before, 'to' => $value];
                }
            }

            if ($changes === []) {
                return;
            }

            $row = $values + ['updated_at' => now()];
            if ($address === null) {
                $addressId = $query->insertGetId($row + ['customer_id' => $customer, 'created_at' => now()]);
            } else {
                $query->update($row);
                $addressId = $address;
            }

            CustomerHistory::record($request->user(), $customer, $address === null ? 'created' : 'updated', $changes, $addressId);
        }, attempts: 3);

        return redirect()->route('customers.addresses.index', [$company, $customer])->with('status', 'Adres kaydedildi.');
    }

    private function customer(Request $request, int $company, int $customer, string $permission): object
    {
        $this->authorization->authorize($request->user(), $company, $permission);
        $record = DB::table('customers')->where('company_id', $company)->where('id', $customer)->first(['name']);
        abort_if($record === null, 404);

        return $record;
    }

    private function addresses(int $customer): Builder
    {
        return DB::table('customer_addresses')->where('customer_id', $customer);
    }
}
