<?php

namespace App\Http\Controllers\Management;

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class CompanyHistoryController extends Controller
{
    public function index(Request $request, int $company, CompanyAuthorization $authorization): View
    {
        $this->authorizeHistory($request, $company, $authorization);

        return view('management.history', [
            'company' => $company,
            'entries' => DB::table('company_history')->where('company_id', $company)
                ->orderByDesc('id')->cursorPaginate(25),
        ]);
    }

    public function data(Request $request, int $company, CompanyAuthorization $authorization): JsonResponse
    {
        $this->authorizeHistory($request, $company, $authorization);

        $columns = ['recorded_at', 'actor_name', 'previous_name', 'new_name'];
        $input = $request->validate([
            'draw' => ['required', 'integer', 'between:0,2147483647'],
            'start' => ['required', 'integer', 'between:0,2147483647'],
            'length' => ['required', 'integer', 'between:1,50'],
            'search' => ['sometimes', 'array'],
            'search.value' => ['nullable', 'string', 'max:100'],
            'order' => ['sometimes', 'array', 'max:1'],
            'order.*.column' => ['required', 'integer', 'between:0,3'],
            'order.*.dir' => ['required', 'in:asc,desc'],
            'columns' => ['sometimes', 'array', 'size:4'],
            'columns.*.data' => ['required', 'in:recorded_at,actor_name,previous_name,new_name'],
        ]);

        $rows = DB::table('company_history')->where('company_id', $company);
        $total = $rows->count();
        $term = $input['search']['value'] ?? '';

        if ($term !== '') {
            $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $rows->where(function ($query) use ($pattern): void {
                $query->whereRaw("actor_name LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("previous_name LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("new_name LIKE ? ESCAPE '!'", [$pattern]);
            });
        }

        $filtered = $term === '' ? $total : $rows->count();
        $order = $input['order'][0] ?? ['column' => 0, 'dir' => 'desc'];
        $page = $rows->orderBy($columns[(int) $order['column']], $order['dir'])
            ->orderBy('id', $order['dir'])
            ->offset((int) $input['start'])->limit((int) $input['length'])
            ->get($columns)->map(function (object $entry): object {
                $entry->recorded_at = Carbon::parse($entry->recorded_at, 'UTC')
                    ->setTimezone('Europe/Istanbul')->format('d.m.Y H:i:s');

                return $entry;
            });

        return response()->json([
            'draw' => (int) $input['draw'],
            'recordsTotal' => $total,
            'recordsFiltered' => $filtered,
            'data' => $page,
        ]);
    }

    public function rename(Request $request, int $company, CompanyAuthorization $authorization): RedirectResponse
    {
        $actor = $request->user();
        if (! $actor->isPlatformAdmin()) {
            $authorization->authorize($actor, $company, 'management.view');
            $authorization->authorize($actor, $company, 'management.rename');
        }
        $name = $request->validate(['name' => ['required', 'string', 'max:255']])['name'];

        DB::transaction(function () use ($company, $actor, $name): void {
            $record = DB::table('companies')->where('id', $company);
            $previousName = $record->lockForUpdate()->value('name');
            abort_if($previousName === null, 404);

            if ($previousName === $name) {
                return;
            }

            $record->update(['name' => $name]);
            DB::table('company_history')->insert([
                'company_id' => $company,
                'actor_id' => $actor->getKey(),
                'actor_name' => $actor->name,
                'previous_name' => $previousName,
                'new_name' => $name,
                'recorded_at' => now('UTC'),
            ]);
        }, attempts: 3);

        return redirect()->route('management.dashboard', $company)->with('status', 'Firma adı kaydedildi.');
    }

    private function authorizeHistory(Request $request, int $company, CompanyAuthorization $authorization): void
    {
        abort_unless(DB::table('companies')->where('id', $company)->exists(), 404);

        if (! $request->user()->isPlatformAdmin()) {
            $authorization->authorize($request->user(), $company, 'management.view');
        }
    }
}
