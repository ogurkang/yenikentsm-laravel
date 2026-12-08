<?php

namespace App\Http\Controllers\Management;

use App\Authorization\CompanyAuthorization;
use App\Http\Controllers\Controller;
use App\Support\Deposits;
use App\Support\EmptyPackageStock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class EmptyPackageStockController extends Controller
{
    public function __construct(private readonly CompanyAuthorization $authorization, private readonly EmptyPackageStock $stock) {}

    public function index(Request $request, int $company, Deposits $deposits): View
    {
        $this->authorization->authorize($request->user(), $company, 'empty_packages.view');
        $locations = $this->stock->locations($company);
        $location = $request->query('location', $locations->keys()->first());
        abort_if($location !== null && (! is_string($location) || ! $locations->has($location)), 404);
        $tab = $request->query('tab') === 'history' ? 'history' : 'balances';
        $entries = match (true) {
            $location === null => null,
            $tab === 'history' => $this->stock->history($company, $location)
                ->orderByDesc('recorded_at')->orderByDesc('event_kind')->orderByDesc('event_id')->cursorPaginate(10)->withQueryString(),
            default => $this->stock->balances($company, $location)
                ->orderBy('package_name')->orderBy('package_id')->cursorPaginate(10)->withQueryString(),
        };

        $user = $request->user();
        $canCreateVehicle = $this->authorization->allows($user, $company, 'empty_packages.vehicles.create');
        $canOpen = $this->authorization->allows($user, $company, 'empty_packages.openings.create');
        $canTransfer = $this->authorization->allows($user, $company, 'empty_packages.transfers.create');
        $packages = ($canOpen || $canTransfer) ? $deposits->packages($company)->orderBy('name')->get(['id', 'name']) : collect();

        return view('management.stock.empty-packages', compact('company', 'locations', 'location', 'tab', 'entries',
            'canCreateVehicle', 'canOpen', 'canTransfer', 'packages'));
    }

    public function vehicle(Request $request, int $company): RedirectResponse
    {
        $this->authorization->authorize($request->user(), $company, 'empty_packages.view');
        $this->authorization->authorize($request->user(), $company, 'empty_packages.vehicles.create');
        $data = $request->validateWithBag('vehicle', ['plate' => ['required', 'string', 'max:24']]);
        try {
            $this->stock->createVehicle($company, $data['plate']);
        } catch (ValidationException $exception) {
            throw $exception->errorBag('vehicle');
        }

        return redirect()->route('empty_packages.index', $company)->with('status', 'Araç eklendi.');
    }

    public function movement(Request $request, int $company): RedirectResponse
    {
        $this->authorization->authorize($request->user(), $company, 'empty_packages.view');
        $kind = $request->validate(['kind' => ['required', 'in:opening,transfer']])['kind'];
        $opening = $kind === 'opening';
        $this->authorization->authorize($request->user(), $company, $opening ? 'empty_packages.openings.create' : 'empty_packages.transfers.create');
        $data = $request->validateWithBag($kind, [
            'location' => ['required', 'string', 'max:26'],
            'destination' => ['exclude_if:kind,opening', 'required', 'string', 'max:26', 'different:location'],
            'package_id' => ['required', 'integer', 'min:1'],
            'condition' => ['required', 'in:intact,damaged'],
            'quantity' => ['required', 'integer', 'between:1,1000000'],
            'operation' => ['required', 'uuid'],
            'reason' => ['nullable', 'required_if:kind,opening', 'string', 'max:500'],
        ], ['reason.required_if' => 'Açılış stokunun dayanağını yazın.', 'destination.different' => 'Kaynak ve hedef konum farklı olmalıdır.']);

        try {
            $this->stock->record($company, $opening ? null : $data['location'], $opening ? $data['location'] : $data['destination'],
                (int) $data['package_id'], $data['condition'], (int) $data['quantity'], $data['operation'], $data['reason'] ?? null, $request->user());
        } catch (ValidationException $exception) {
            throw $exception->errorBag($kind);
        }

        return redirect()->route('empty_packages.index', [$company, 'location' => $data['location']])
            ->with('status', $opening ? 'Açılış stoku kaydedildi.' : 'Transfer kaydedildi.');
    }
}
