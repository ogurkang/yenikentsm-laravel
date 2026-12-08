<?php

namespace App\Http\Controllers\Management;

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class VehicleController extends Controller
{
    public function __construct(private readonly CompanyAuthorization $authorization) {}

    public function index(Request $request, int $company): View
    {
        $this->authorization->authorize($request->user(), $company, 'vehicles.view');
        $vehicles = DB::table('vehicles')->where('company_id', $company)->orderByDesc('id')->cursorPaginate(10);

        return view('management.vehicles.index', compact('company', 'vehicles'));
    }

    public function form(Request $request, int $company, ?int $vehicle = null): View
    {
        $this->authorization->authorize($request->user(), $company, $vehicle === null ? 'vehicles.create' : 'vehicles.update');
        $entry = $vehicle === null ? null : DB::table('vehicles')->where(['company_id' => $company, 'id' => $vehicle])->first();
        abort_if($vehicle !== null && $entry === null, 404);

        return view('management.vehicles.form', compact('company', 'entry'));
    }

    public function save(Request $request, int $company, ?int $vehicle = null): RedirectResponse
    {
        $this->authorization->authorize($request->user(), $company, $vehicle === null ? 'vehicles.create' : 'vehicles.update');
        $data = $request->validate([
            'plate' => ['required', 'string', 'max:16', 'regex:/^[0-9]{2}[A-Za-z]{1,3}[0-9]{2,5}$/D'],
            'brand' => ['nullable', 'string', 'max:100'], 'model' => ['nullable', 'string', 'max:100'],
            'current_km' => ['nullable', 'integer', 'min:0', 'max:4294967295'],
            'maintenance_due' => ['nullable', 'date_format:Y-m-d'], 'inspection_due' => ['nullable', 'date_format:Y-m-d'],
            'max_volume_liters' => ['nullable', 'numeric', 'gt:0', 'max:9999999.999'],
            'max_weight_kg' => ['nullable', 'numeric', 'gt:0', 'max:9999999.999'], 'active' => ['required', 'boolean'],
            'working_days' => ['nullable', 'array', 'max:7'], 'working_days.*' => ['integer', 'between:1,7', 'distinct'],
            'working_start' => ['nullable', 'date_format:H:i'], 'working_end' => ['nullable', 'date_format:H:i', 'after:working_start'],
        ], [
            'plate.regex' => 'Plakayı 54AB123 biçiminde girin.', 'working_start.date_format' => 'Çalışma başlangıç saatini SS:DD biçiminde seçin.',
            'working_end.date_format' => 'Çalışma bitiş saatini SS:DD biçiminde seçin.', 'working_end.after' => 'Çalışma bitiş saati başlangıçtan sonra olmalı.',
        ]);
        $data['plate'] = strtoupper($data['plate']);
        $data['active'] = (bool) $data['active'];
        $data['working_days'] = isset($data['working_days']) ? json_encode(array_map('intval', $data['working_days']), JSON_THROW_ON_ERROR) : null;
        $query = DB::table('vehicles')->where('company_id', $company);
        if ($vehicle !== null) {
            $query->where('id', $vehicle);
            abort_unless($query->exists(), 404);
        }
        $duplicate = DB::table('vehicles')->where(['company_id' => $company, 'plate' => $data['plate']])
            ->when($vehicle !== null, fn ($builder) => $builder->where('id', '!=', $vehicle))->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['plate' => 'Bu plaka zaten kayıtlı.']);
        }
        $vehicle === null ? $query->insert($data + ['company_id' => $company]) : $query->update($data);

        return redirect()->route('vehicles.index', $company)->with('status', 'Araç kaydedildi.');
    }
}
