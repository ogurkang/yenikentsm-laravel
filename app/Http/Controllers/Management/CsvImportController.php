<?php

namespace App\Http\Controllers\Management;

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Controller;
use App\Support\CustomerHistory;
use App\Support\XlsxImport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class CsvImportController extends Controller
{
    private const CUSTOMER_HEADER = ['Tür', 'Ad veya unvan', 'Telefon', 'Müşteri grubu', 'Not'];

    private const SUPPLIER_HEADER = ['Ad veya unvan', 'Telefon', 'Vade (gün)', 'Not'];

    private const PRODUCT_COLUMNS = ['name' => 'Ürün adı', 'supplier_id' => 'Tedarikçi Sıra No', 'brand' => 'Marka', 'category' => 'Kategori', 'subcategory' => 'Alt kategori', 'packaging' => 'Ambalaj', 'volume_liters' => 'Hacim (litre)', 'weight_kg' => 'Ağırlık (kg)', 'units_per_pack' => 'Paket içi adet', 'vat_rate' => 'KDV (%)', 'description' => 'Açıklama'];

    public function __construct(private readonly CompanyAuthorization $authorization) {}

    public function show(Request $request, int $company, string $module = 'customers'): View
    {
        $this->authorization->authorize($request->user(), $company, $module.'.view');

        return view('management.customers.import', ['company' => $company, 'module' => $module, 'productColumns' => self::PRODUCT_COLUMNS, 'preview' => $request->session()->get($this->key($request, $company, $module))]);
    }

    public function template(Request $request, int $company, string $module = 'customers'): StreamedResponse
    {
        $this->authorization->authorize($request->user(), $company, $module.'.view');

        $updating = $request->query('mode') === 'update';
        $this->authorizeImport($request, $company, $module, $updating);
        $header = $this->header($module, $updating);

        return response()->streamDownload(function () use ($header): void {
            $output = fopen('php://output', 'w');
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, $header, ';', '"', '');
            fclose($output);
        }, match ($module) {
            'products' => 'urun-sablonu.csv', 'suppliers' => 'tedarikci-sablonu.csv', default => 'musteri-sablonu.csv'
        }, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function preview(Request $request, int $company, string $module = 'customers'): RedirectResponse
    {
        $this->authorization->authorize($request->user(), $company, $module.'.view');
        $updating = $request->input('mode') === 'update';
        $this->authorizeImport($request, $company, $module, $updating);
        $expectedHeader = $this->header($module, $updating);

        $key = $this->key($request, $company, $module);
        $request->session()->forget($key);
        $file = $request->validate(['file' => ['required', 'file', 'extensions:csv,xlsx', 'max:256']])['file'];
        $stream = strtolower($file->getClientOriginalExtension()) === 'xlsx'
            ? XlsxImport::csvStream($file->getRealPath(), $expectedHeader)
            : fopen($file->getRealPath(), 'rb');
        $rows = [];
        $seen = [];

        try {
            $headerOffset = fread($stream, 3) === "\xEF\xBB\xBF" ? 3 : 0;
            fseek($stream, $headerOffset);
            $delimiter = ';';
            $header = fgetcsv($stream, 0, $delimiter, '"', '');
            if (is_array($header) && count($header) === 1) {
                fseek($stream, $headerOffset);
                $delimiter = ',';
                $header = fgetcsv($stream, 0, $delimiter, '"', '');
            }
            if ($header !== $expectedHeader) {
                throw ValidationException::withMessages(['file' => 'İndirilen şablonun başlıklarını kullanın.']);
            }

            for ($line = 2; ($values = fgetcsv($stream, 0, $delimiter, '"', '')) !== false; $line++) {
                if ($values === [null]) {
                    continue;
                }
                if (count($rows) >= 100) {
                    throw ValidationException::withMessages(['file' => 'Bir dosyada en fazla 100 kayıt yükleyin.']);
                }
                if (count($values) !== count($expectedHeader) || ! mb_check_encoding($values, 'UTF-8')) {
                    $rows[] = ['line' => $line, 'error' => 'Alan sayısını ve UTF-8 dosya biçimini kontrol edin.'];

                    continue;
                }

                $values = array_map(static fn ($value) => trim((string) $value), $values);
                $target = null;
                if ($updating) {
                    $number = array_shift($values);
                    if (ctype_digit($number) && (int) $number > 0) {
                        $target = DB::table($module)->where('company_id', $company)->where('id', $number)->first();
                    }
                    if ($target === null) {
                        $rows[] = ['line' => $line, 'error' => 'Bu firmada geçerli bir Sıra No girin.'];

                        continue;
                    }
                    if (isset($seen['id:'.$target->id])) {
                        $rows[] = ['line' => $line, 'error' => 'Sıra No dosyada birden fazla kez kullanılmış.'];

                        continue;
                    }
                    $seen['id:'.$target->id] = true;
                }

                if ($module === 'products') {
                    $row = array_combine(array_keys(self::PRODUCT_COLUMNS), $values);
                    $display = $row;
                    $row = array_map(static fn (string $value): ?string => $value === '' ? null : $value, $row);
                    foreach (['volume_liters', 'weight_kg', 'vat_rate'] as $decimal) {
                        if ($row[$decimal] !== null) {
                            $row[$decimal] = str_replace(',', '.', $row[$decimal]);
                        }
                    }
                    $error = Validator::make($row, [
                        'name' => ['required', 'string', 'max:255'],
                        'supplier_id' => ['required', 'integer', 'min:1'],
                        'brand' => ['nullable', 'string', 'max:100'],
                        'category' => ['nullable', 'string', 'max:100'],
                        'subcategory' => ['nullable', 'string', 'max:100'],
                        'packaging' => ['nullable', 'string', 'max:80'],
                        'volume_liters' => ['nullable', 'numeric', 'decimal:0,3', 'between:0.001,9999999.999'],
                        'weight_kg' => ['nullable', 'numeric', 'decimal:0,3', 'between:0.001,9999999.999'],
                        'units_per_pack' => ['required', 'integer', 'between:1,1000000'],
                        'vat_rate' => ['required', 'numeric', 'decimal:0,2', 'between:0,100'],
                        'description' => ['nullable', 'string', 'max:4000'],
                    ], [], self::PRODUCT_COLUMNS)->errors()->first();
                    if ($error === '' && ! $this->supplierAvailable($company, (int) $row['supplier_id'])) {
                        $error = 'Tedarikçi bu firmaya ait ve etkin olmalıdır.';
                    }
                    $identity = mb_strtolower($display['name']);
                    if ($error === '' && (isset($seen[$identity]) || $this->exists($company, $row, $module, $target?->id))) {
                        $error = 'Aynı adla ürün kaydı zaten var.';
                    }
                    $seen[$identity] = true;
                    $rows[] = ['line' => $line, 'target' => $target === null ? null : (array) $target, 'display' => $display, 'error' => $error]
                        + ($error === '' ? ['data' => $row + ['active' => true, 'store_visible' => false]] : []);

                    continue;
                }

                $isSupplier = $module === 'suppliers';
                [$type, $name, $phone, $group, $notes] = $isSupplier ? ['', ...$values] : $values;
                $row = [
                    'type' => match (mb_strtolower($type)) {
                        'bireysel' => 'individual', 'kurumsal' => 'corporate', default => null,
                    },
                    'name' => $name,
                    'phone' => $phone === '' ? null : $phone,
                    'group_name' => $group === '' ? null : $group, 'notes' => $notes === '' ? null : $notes,
                    'active' => true,
                ];
                if ($isSupplier) {
                    unset($row['type'], $row['group_name']);
                    $row['payment_term_days'] = $group === '' ? null : $group;
                }

                $rules = [
                    'type' => ['required'],
                    'name' => ['required', 'string', 'max:255'],
                    'phone' => ['nullable', 'string', 'max:25', 'regex:/^(?=.*[0-9])[+0-9() .-]+$/'],
                    'group_name' => ['nullable', 'string', 'max:100'],
                    'notes' => ['nullable', 'string', 'max:4000'],
                ];
                if ($isSupplier) {
                    unset($rules['type'], $rules['group_name']);
                    $rules['payment_term_days'] = ['nullable', 'integer', 'between:0,65535'];
                }

                $validator = Validator::make($row, $rules, [], ['type' => 'Müşteri türü (Bireysel veya Kurumsal)', 'name' => 'Ad veya unvan', 'phone' => 'Telefon', 'group_name' => 'Grup', 'notes' => 'Not', 'payment_term_days' => 'Vade (gün)']);
                $identity = ($row['type'] ?? '').'|'.mb_strtolower($name);
                $error = $validator->errors()->first();
                if ($error === '' && (isset($seen[$identity]) || $this->exists($company, $row, $module, $target?->id))) {
                    $error = $isSupplier ? 'Aynı ad/unvanla tedarikçi kaydı zaten var.' : 'Aynı tür ve ad/unvanla kayıt zaten var.';
                }
                $seen[$identity] = true;
                $rows[] = [
                    'line' => $line,
                    'name' => $name,
                    'target' => $target === null ? null : (array) $target,
                    'display' => ['type' => $type, 'phone' => $phone, 'group_name' => $group, 'notes' => $notes],
                    'error' => $error,
                ] + ($error === '' ? ['data' => $row] : []);
            }
        } finally {
            fclose($stream);
        }

        if ($rows === []) {
            throw ValidationException::withMessages(['file' => 'Dosyada kayıt bulunamadı.']);
        }

        $request->session()->put($key, ['token' => bin2hex(random_bytes(24)), 'rows' => $rows, 'updating' => $updating]);

        return redirect()->route($module.'.import.show', $company);
    }

    public function commit(Request $request, int $company, string $module = 'customers'): RedirectResponse
    {
        $this->authorization->authorize($request->user(), $company, $module.'.view');
        $key = $this->key($request, $company, $module);
        $preview = $request->session()->get($key);
        if ($preview === null || ! hash_equals($preview['token'], (string) $request->string('token'))) {
            throw ValidationException::withMessages(['file' => 'Dosyayı yeniden önizleyin.']);
        }
        $this->authorizeImport($request, $company, $module, $preview['updating'] ?? false);
        $rows = collect($preview['rows']);
        if ($rows->contains(fn (array $row): bool => $row['error'] !== '')) {
            throw ValidationException::withMessages(['file' => 'Hatalı satırları düzeltip dosyayı yeniden yükleyin.']);
        }

        DB::transaction(function () use ($company, $rows, $request, $module): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->first();
            foreach ($rows as $entry) {
                $data = $entry['data'];
                $target = $entry['target'] ?? null;
                if ($this->exists($company, $data, $module, $target['id'] ?? null)) {
                    throw ValidationException::withMessages(['file' => $entry['line'].'. kayıtta tekrar bulundu. Dosyayı yeniden önizleyin.']);
                }

                if ($module === 'products' && ! $this->supplierAvailable($company, (int) $data['supplier_id'], true)) {
                    throw ValidationException::withMessages(['file' => $entry['line'].'. kaydın tedarikçisi artık seçilemiyor. Dosyayı yeniden önizleyin.']);
                }

                if ($target !== null) {
                    $query = DB::table($module)->where('company_id', $company)->where('id', $target['id']);
                    $record = $query->lockForUpdate()->first();
                    if ($record === null || (array) $record !== $target) {
                        throw ValidationException::withMessages(['file' => $entry['line'].'. kayıt önizlemeden sonra değişti. Dosyayı yeniden önizleyin.']);
                    }

                    unset($data['active'], $data['store_visible']);
                    $changes = [];
                    foreach ($data as $field => $value) {
                        if ((string) $record->{$field} !== (string) $value || ($record->{$field} === null) !== ($value === null)) {
                            $changes[$field] = ['from' => $record->{$field}, 'to' => $value];
                        }
                    }
                    if ($changes !== []) {
                        $query->update($data + ['updated_at' => now()]);
                        if ($module === 'customers') {
                            CustomerHistory::record($request->user(), $target['id'], 'updated', $changes);
                        }
                    }

                    continue;
                }

                $id = DB::table($module)->insertGetId($data + ['company_id' => $company, 'created_at' => now(), 'updated_at' => now()]);
                $changes = array_map(fn ($value): array => ['from' => null, 'to' => $value], array_filter($data, fn ($value): bool => $value !== null));
                if ($module === 'customers') {
                    CustomerHistory::record($request->user(), $id, 'created', $changes);
                }
            }
        }, attempts: 3);
        $request->session()->forget($key);

        return redirect()->route($module.'.index', $company)->with('status', $rows->count().' kayıt aktarıldı.');
    }

    private function header(string $module, bool $updating): array
    {
        $columns = match ($module) {
            'products' => array_values(self::PRODUCT_COLUMNS), 'suppliers' => self::SUPPLIER_HEADER, default => self::CUSTOMER_HEADER
        };

        return $updating ? ['Sıra No', ...$columns] : $columns;
    }

    private function supplierAvailable(int $company, int $supplier, bool $lock = false): bool
    {
        $query = DB::table('suppliers')->where('company_id', $company)->where('id', $supplier)->where('active', true);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->value('id') !== null;
    }

    private function exists(int $company, array $row, string $module, ?int $except = null): bool
    {
        $query = DB::table($module)->where('company_id', $company)->where('name', $row['name']);
        if ($module === 'customers') {
            $query->where('type', $row['type']);
        }

        if ($except !== null) {
            $query->where('id', '<>', $except);
        }

        return $query->exists();
    }

    private function authorizeImport(Request $request, int $company, string $module, bool $updating = false): void
    {
        foreach ([$module.'.view', $module.($updating ? '.update' : '.create')] as $permission) {
            $this->authorization->authorize($request->user(), $company, $permission);
        }
    }

    private function key(Request $request, int $company, string $module): string
    {
        return match ($module) {
            'products' => 'product_import_', 'suppliers' => 'supplier_import_', default => 'customer_import_'
        }.$company.'_'.$request->user()->id;
    }
}
