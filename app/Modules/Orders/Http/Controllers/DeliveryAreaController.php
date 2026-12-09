<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Modules\Orders\Models\DeliveryArea;
use App\Modules\Orders\Services\DeliveryAreaService;
use App\Modules\Organization\Models\Location;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DeliveryAreaController
{
    public function __construct(private readonly DeliveryAreaService $service) {}

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'location_id' => ['nullable', 'string', 'max:64'],
            'active' => ['nullable', 'in:0,1'],
        ]);
        $areas = $this->service->list($filters);
        $locations = Location::whereIn('type', ['dark', 'shop'])->orderBy('sort')->orderBy('name')->get();
        return view('delivery-areas.index', compact('areas', 'locations', 'filters'));
    }

    public function create(): View
    {
        $locations = Location::whereIn('type', ['dark', 'shop'])->where('active', true)->orderBy('sort')->orderBy('name')->get();
        $area = new DeliveryArea(['active' => true, 'delivery_fee' => 0, 'sort' => 0]);
        return view('delivery-areas.form', compact('area', 'locations'));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validateData($request);
        try {
            $area = $this->service->save($data);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['delivery_area' => $e->getMessage()])->withInput();
        }
        return redirect()->route('delivery-areas.index')->with('status', 'تم إضافة المنطقة: ' . $area->name);
    }

    public function edit(DeliveryArea $deliveryArea): View
    {
        $locations = Location::whereIn('type', ['dark', 'shop'])->orderBy('sort')->orderBy('name')->get();
        $area = $deliveryArea;
        return view('delivery-areas.form', compact('area', 'locations'));
    }

    public function update(Request $request, DeliveryArea $deliveryArea): RedirectResponse
    {
        $data = $this->validateData($request);
        try {
            $this->service->save($data, $deliveryArea);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['delivery_area' => $e->getMessage()])->withInput();
        }
        return redirect()->route('delivery-areas.index')->with('status', 'تم تحديث المنطقة.');
    }

    public function toggle(DeliveryArea $deliveryArea): RedirectResponse
    {
        try {
            $this->service->save([
                'name' => $deliveryArea->name,
                'location_id' => $deliveryArea->location_id,
                'delivery_fee' => $deliveryArea->delivery_fee,
                'active' => ! $deliveryArea->active,
                'sort' => $deliveryArea->sort,
                'notes' => $deliveryArea->notes,
            ], $deliveryArea);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['delivery_area' => $e->getMessage()]);
        }
        return back()->with('status', $deliveryArea->fresh()->active ? 'تم تفعيل المنطقة.' : 'تم تعطيل المنطقة.');
    }

    public function destroy(DeliveryArea $deliveryArea): RedirectResponse
    {
        try {
            $this->service->delete($deliveryArea);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['delivery_area' => $e->getMessage()]);
        }
        return back()->with('status', 'تم حذف المنطقة.');
    }

    private function validateData(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'location_id' => ['required', 'string', 'exists:locations,id'],
            'delivery_fee' => ['nullable', 'numeric', 'min:0'],
            'active' => ['nullable', 'boolean'],
            'sort' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]) + ['active' => $request->boolean('active')];
    }
}
