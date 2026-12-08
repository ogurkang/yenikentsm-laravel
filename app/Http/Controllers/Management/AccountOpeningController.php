<?php

namespace App\Http\Controllers\Management;

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Controller;
use App\Support\BusinessDate;
use App\Support\CustomerAccount;
use App\Support\SupplierAccount;
use App\Support\Treasury;
use App\Support\XlsxImport;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AccountOpeningController extends Controller
{
    private const AMOUNT = 'regex:/^-?[0-9]{1,10}(?:[.,][0-9]{1,2})?$/D';

    public function __construct(private readonly CompanyAuthorization $authorization, private readonly SupplierAccount $supplierAccount,
        private readonly CustomerAccount $customerAccount, private readonly Treasury $treasury) {}

    public function corrections(Request $request, int $company, int $record, string $module = 'suppliers'): View
    {
        $this->authorize($request, $company, $module);
        $name = DB::table($module)->where(['company_id' => $company, 'id' => $record])->value('name');
        $hasOpening = $module === 'customers' ? $this->customerAccount->opening($company, $record)->exists() : $this->supplierAccount->hasOpening($company, $record);
        abort_if($name === null || ! $hasOpening, 404);
        $canRequest = $this->authorization->allows($request->user(), $company, $module.'.openings.correct');
        $canDecide = $this->authorization->allows($request->user(), $company, $module.'.openings.approve');
        $entries = $this->account($module)->corrections($company, $record)->select('correction.*')->orderByDesc('correction.id')->cursorPaginate(10);
        $operation = (string) Str::uuid();

        return view('management.suppliers.opening-corrections', compact('company', 'record', 'module', 'name', 'canRequest', 'canDecide', 'entries', 'operation'));
    }

    public function requestCorrection(Request $request, int $company, int $record, string $module = 'suppliers'): RedirectResponse
    {
        $this->authorize($request, $company, $module, 'openings.correct');
        $data = $request->validate(['operation' => ['required', 'uuid'], 'target' => ['required', self::AMOUNT], 'reason' => ['required', 'string', 'max:500']]);
        $this->account($module)->requestCorrection($company, $record, strtolower($data['operation']), $this->cents($data['target']), $data['reason'], $request->user());

        return redirect()->route($module.'.openings.corrections', [$company, $record])->with('status', 'Düzeltme onaya gönderildi.');
    }

    public function decide(Request $request, int $company, int $record, int $correction, string $module = 'suppliers'): RedirectResponse
    {
        $this->authorize($request, $company, $module, 'openings.approve');
        $user = $request->user();
        $owner = $this->authorization->authorizeManager($company, (int) $user->id);
        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'decision_reason' => ['nullable', 'required_if:decision,rejected', 'string', 'max:500'],
        ], ['decision_reason.required_if' => 'Ret gerekçesini yazın.']);
        if ($module === 'customers') {
            $this->customerAccount->decideCorrection($company, $record, $correction, $data['decision'], $data['decision_reason'] ?? null, $user, $owner);
        } else {
            $this->supplierAccount->decideCorrection($company, $record, $correction, $data['decision'], $data['decision_reason'] ?? null, $user, $owner, $this->treasury);
        }

        return redirect()->route($module.'.openings.corrections', [$company, $record])->with('status', 'Düzeltme kararı kaydedildi.');
    }

    public function import(Request $request, int $company, string $module = 'suppliers'): View
    {
        $this->authorize($request, $company, $module, 'openings.create');
        $preview = $request->session()->get($this->key($request, $company, $module));
        $page = max(1, min(10, $request->integer('page', 1)));
        $rows = $preview === null ? null : new LengthAwarePaginator(array_slice($preview['rows'], ($page - 1) * 10, 10),
            count($preview['rows']), 10, $page, ['path' => $request->url()]);

        $label = $this->label($module);

        return view('management.suppliers.opening-import', compact('company', 'preview', 'rows', 'module', 'label'));
    }

    public function template(Request $request, int $company, string $module = 'suppliers'): StreamedResponse
    {
        $this->authorize($request, $company, $module, 'openings.create');
        $header = $this->header($module);

        return response()->streamDownload(static function () use ($header): void {
            $output = fopen('php://output', 'w');
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, $header, ';', '"', '');
            fclose($output);
        }, $module === 'customers' ? 'musteri-acilis-sablonu.csv' : 'tedarikci-acilis-sablonu.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function preview(Request $request, int $company, string $module = 'suppliers'): RedirectResponse
    {
        $this->authorize($request, $company, $module, 'openings.create');
        $expected = $this->header($module);
        $key = $this->key($request, $company, $module);
        $request->session()->forget($key);
        $file = $request->validate(['file' => ['required', 'file', 'extensions:xlsx,csv', 'max:256']])['file'];
        $stream = strtolower($file->getClientOriginalExtension()) === 'xlsx'
            ? XlsxImport::csvStream($file->getRealPath(), $expected) : fopen($file->getRealPath(), 'rb');
        $rows = $seen = [];
        try {
            $offset = fread($stream, 3) === "\xEF\xBB\xBF" ? 3 : 0;
            fseek($stream, $offset);
            $delimiter = ';';
            $header = fgetcsv($stream, 0, $delimiter, '"', '');
            if (is_array($header) && count($header) === 1) {
                fseek($stream, $offset);
                $delimiter = ',';
                $header = fgetcsv($stream, 0, $delimiter, '"', '');
            }
            if ($header !== $expected) {
                throw ValidationException::withMessages(['file' => 'Şablondaki sütun başlıklarını kullanın.']);
            }
            for ($line = 2; ($values = fgetcsv($stream, 0, $delimiter, '"', '')) !== false; $line++) {
                if ($values === [null]) {
                    continue;
                }
                if (count($rows) >= 100) {
                    throw ValidationException::withMessages(['file' => 'Bir dosyada en fazla 100 kayıt yükleyin.']);
                }
                if (count($values) !== count($expected) || ! mb_check_encoding($values, 'UTF-8')) {
                    $rows[] = ['line' => $line, 'error' => 'Alan sayısı veya UTF-8 biçimi hatalı.'];

                    continue;
                }
                [$record, $side, $amount, $date, $reason] = array_map(static fn ($value): string => trim((string) $value), $values);
                $row = ['line' => $line, 'record' => $record, 'side' => mb_strtolower($side), 'amount' => $amount, 'date' => $date, 'reason' => $reason];
                $rows[] = $row + ['error' => $this->rowError($company, $module, $row, $seen), 'operation' => (string) Str::uuid()];
                $seen[(int) $record] = true;
            }
        } finally {
            fclose($stream);
        }
        if ($rows === []) {
            throw ValidationException::withMessages(['file' => 'Dosyada açılış satırı yok.']);
        }
        $request->session()->put($key, ['rows' => $rows, 'token' => (string) Str::uuid(),
            'errors' => count(array_filter($rows, static fn (array $row): bool => $row['error'] !== ''))]);

        return redirect()->route($module.'.openings.import', $company);
    }

    public function commit(Request $request, int $company, string $module = 'suppliers'): RedirectResponse
    {
        $this->authorize($request, $company, $module, 'openings.create');
        $key = $this->key($request, $company, $module);
        $preview = $request->session()->get($key);
        if ($preview === null || $preview['errors'] > 0 || $request->input('token') !== $preview['token']) {
            throw ValidationException::withMessages(['file' => 'Kaydetmeden önce hatasız bir önizleme oluşturun.']);
        }
        DB::transaction(function () use ($request, $company, $module, $preview): void {
            DB::table('companies')->where('id', $company)->lockForUpdate()->value('id');
            foreach ($preview['rows'] as $row) {
                $date = BusinessDate::normalize($row['date']);
                $cents = $this->cents($row['amount']) * ($row['side'] === 'borç' ? 1 : -1);
                try {
                    if ($module === 'customers') {
                        $this->customerAccount->recordOpening($company, (int) $row['record'], [
                            'operation_id' => $row['operation'], 'signed_cents' => $cents, 'opening_date' => $date, 'reason' => $row['reason'],
                        ], $request->user());
                    } else {
                        $this->supplierAccount->recordOpening($company, (int) $row['record'], $row['operation'],
                            $cents, $date, $row['reason'], $request->user(), $this->treasury);
                    }
                } catch (ValidationException $exception) {
                    throw ValidationException::withMessages(['file' => 'Satır '.$row['line'].' · '.$exception->getMessage()]);
                }
            }
        }, attempts: 3);
        $request->session()->forget($key);

        return redirect()->route($module.'.openings.import', $company)->with('status', count($preview['rows']).' açılış kaydı aktarıldı.');
    }

    private function rowError(int $company, string $module, array $row, array $seen): string
    {
        $error = BusinessDate::validator($row, [
            'record' => ['required', 'integer', 'min:1'], 'side' => ['required', 'in:borç,alacak'],
            'amount' => ['required', 'regex:/^[0-9]{1,10}(?:[.,][0-9]{1,2})?$/D'],
            'date' => ['required', BusinessDate::STORAGE_RULE, 'before_or_equal:'.now('Europe/Istanbul')->toDateString()],
            'reason' => ['required', 'string', 'max:500'],
        ], [], ['record' => $this->label($module).' Sıra No', 'side' => 'yön', 'amount' => 'tutar', 'date' => 'açılış tarihi', 'reason' => 'gerekçe'])->errors()->first();
        if ($error !== '') {
            return $error;
        }
        $record = (int) $row['record'];
        $date = BusinessDate::normalize($row['date']);
        if (isset($seen[$record])) {
            return 'Bu Sıra No dosyada birden fazla kez kullanılmış.';
        }
        if ($this->cents($row['amount']) === 0) {
            return 'Açılış tutarı sıfırdan büyük olmalıdır.';
        }
        if (! DB::table($module)->where(['company_id' => $company, 'id' => $record])->exists()) {
            return 'Bu firmaya ait geçerli bir Sıra No girin.';
        }
        try {
            if ($module === 'customers') {
                $this->customerAccount->validateOpening($company, $record, $date);
            } else {
                $this->supplierAccount->validateOpening($company, $record, $date, $this->treasury);
            }
        } catch (ValidationException $exception) {
            return $exception->getMessage();
        }

        return '';
    }

    private function authorize(Request $request, int $company, string $module, ?string $permission = null): void
    {
        abort_unless(in_array($module, ['suppliers', 'customers'], true), 404);
        foreach (array_filter(['view', 'account.view', $permission]) as $rule) {
            $this->authorization->authorize($request->user(), $company, $module.'.'.$rule);
        }
    }

    private function label(string $module): string
    {
        return $module === 'customers' ? 'Müşteri' : 'Tedarikçi';
    }

    private function header(string $module): array
    {
        return [$this->label($module).' Sıra No', 'Yön', 'Tutar', 'Açılış tarihi', 'Gerekçe'];
    }

    private function account(string $module): CustomerAccount|SupplierAccount
    {
        return $module === 'customers' ? $this->customerAccount : $this->supplierAccount;
    }

    private function cents(string $amount): int
    {
        return BigDecimal::of(str_replace(',', '.', $amount))->multipliedBy(100)->toBigInteger()->toInt();
    }

    private function key(Request $request, int $company, string $module): string
    {
        return 'account_openings.v2.'.$module.'.'.$company.'.'.$request->user()->id;
    }
}
