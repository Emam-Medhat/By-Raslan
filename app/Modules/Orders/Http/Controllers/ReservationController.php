<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Modules\Catalog\Models\Item;
use App\Modules\Orders\Models\DeliveryArea;
use App\Modules\Orders\Models\Reservation;
use App\Modules\Orders\Services\ReservationService;
use App\Modules\Organization\Models\Location;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ReservationController
{
    public function __construct(private readonly ReservationService $service) {}

    public function index(Request $request): View
    {
        $data = $request->validate([
            'date' => ['nullable', 'date'],
            'status' => ['nullable', 'in:pending,confirmed,converted,cancelled'],
            'location_id' => ['nullable', 'exists:locations,id'],
        ]);

        $reservations = Reservation::with(['customer', 'location', 'convertedOrder', 'deliveryArea'])
            ->when($data['date'] ?? null, fn ($q, $d) => $q->whereDate($this->dateColumn(), $d))
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($data['location_id'] ?? null, fn ($q, $l) => $q->where('location_id', $l))
            ->orderByDesc($this->dateColumn())->orderByDesc('id')
            ->paginate(20)->withQueryString();

        $branches = Location::whereIn('type', ['dark', 'shop'])->where('active', true)->orderBy('sort')->orderBy('name')->get();
        $deliveryAreas = DeliveryArea::with('location')->active()->orderBy('sort')->orderBy('name')->get();

        return view('reservations.index', compact('reservations', 'branches', 'deliveryAreas'));
    }

    public function create(): View
    {
        return view('reservations.create', $this->formData(new Reservation()));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validatePayload($request);
        try {
            $reservation = $this->service->create($data, $request->user()->id);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['reservation' => $e->getMessage()])->withInput();
        }
        return redirect()->route('reservations.show', $reservation)->with('status', 'تم إنشاء الحجز #' . $reservation->no . '.');
    }

    public function show(Reservation $reservation): View
    {
        $reservation->load(['customer', 'lines.item', 'location', 'convertedOrder', 'deliveryArea']);
        return view('reservations.show', compact('reservation'));
    }

    public function edit(Reservation $reservation): View
    {
        if ($reservation->status === 'converted') {
            return redirect()->route('reservations.show', $reservation)->withErrors(['reservation' => 'لا يمكن تعديل حجز تم تحويله لأوردر.']);
        }
        $reservation->load(['lines.item', 'customer']);
        return view('reservations.create', $this->formData($reservation));
    }

    public function update(Request $request, Reservation $reservation): RedirectResponse
    {
        $data = $this->validatePayload($request);
        try {
            $this->service->update($reservation, $data, $request->user()->id);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['reservation' => $e->getMessage()])->withInput();
        }
        return redirect()->route('reservations.show', $reservation)->with('status', 'تم تحديث الحجز.');
    }

    public function confirm(Reservation $reservation): RedirectResponse
    {
        try {
            $this->service->confirm($reservation, auth()->id());
        } catch (\RuntimeException $e) {
            return back()->withErrors(['reservation' => $e->getMessage()]);
        }
        try { app(AuditService::class)->log('reservation.confirm', 'reservations', (string) $reservation->id, null, ['no' => $reservation->no, 'status' => 'confirmed']); } catch (\Throwable $e) {}
        return back()->with('status', 'تم تأكيد الحجز.');
    }

    public function convert(Reservation $reservation): RedirectResponse
    {
        try {
            $order = $this->service->convert($reservation, auth()->id());
        } catch (\RuntimeException $e) {
            return back()->withErrors(['reservation' => $e->getMessage()]);
        }
        try { app(AuditService::class)->log('reservation.convert', 'reservations', (string) $reservation->id, null, ['no' => $reservation->no, 'order_no' => $order->no]); } catch (\Throwable $e) {}
        return redirect()->route('orders.show', $order)->with('status', 'تم تحويل الحجز إلى أوردر #' . $order->no . '.');
    }

    public function cancel(Reservation $reservation): RedirectResponse
    {
        try {
            $this->service->cancel($reservation);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['reservation' => $e->getMessage()]);
        }
        try { app(AuditService::class)->log('reservation.cancel', 'reservations', (string) $reservation->id, null, ['no' => $reservation->no, 'status' => 'cancelled']); } catch (\Throwable $e) {}
        return back()->with('status', 'تم إلغاء الحجز.');
    }

    public function factoryReport(Request $request): View
    {
        $data = $request->validate(['date' => ['nullable', 'date']]);
        $date = $data['date'] ?? today()->addDay()->toDateString();
        $report = $this->service->factoryReport($date);
        $generated = $this->service->lastGeneratedFactoryReport($date);
        return view('reports.factory-reservations', compact('report', 'generated'));
    }

    private function formData(Reservation $reservation): array
    {
        $branches = Location::whereIn('type', ['dark', 'shop'])->where('active', true)->orderBy('sort')->orderBy('name')->get();
        $items = Item::where('active', true)->orderBy('name')->get(['id', 'name', 'unit']);
        $deliveryAreas = DeliveryArea::with('location')->active()->orderBy('sort')->orderBy('name')->get();
        return compact('reservation', 'branches', 'items', 'deliveryAreas');
    }

    private function validatePayload(Request $request): array
    {
        $data = $request->validate([
            'reservation_date' => ['required', 'date'],
            'phone' => ['required', 'string', 'max:20'],
            'name' => ['required', 'string', 'max:120'],
            'address' => ['required', 'string', 'max:255'],
            'area' => ['nullable', 'string', 'max:120'],
            'delivery_area_id' => ['nullable', 'integer', 'exists:delivery_areas,id'],
            'location_id' => ['nullable', 'string', 'exists:locations,id'],
            'delivery_fee' => ['nullable', 'numeric', 'min:0'],
            'pay_method' => ['nullable', 'in:cash,card,instapay,wallet'],
            'note' => ['nullable', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'min:1', 'max:60'],
            'lines.*.item_id' => ['required', 'integer', 'exists:items,id'],
            'lines.*.qty' => ['required', 'numeric', 'min:0.001', 'max:9999'],
            'lines.*.note' => ['nullable', 'string', 'max:255'],
        ]);

        $data['pay_method'] = $data['pay_method'] ?? 'cash';
        $data['lines'] = collect($data['lines'])
            ->filter(fn ($l) => (float) ($l['qty'] ?? 0) > 0)
            ->map(fn ($l) => [
                'item_id' => (int) $l['item_id'],
                'qty' => (float) $l['qty'],
                'note' => $l['note'] ?? null,
            ])->values()->all();

        if ($data['lines'] === []) {
            throw \Illuminate\Validation\ValidationException::withMessages(['lines' => 'أضف صنفًا واحدًا على الأقل بكمية أكبر من صفر.']);
        }

        return $data;
    }

    private function dateColumn(): string
    {
        return \Illuminate\Support\Facades\Schema::hasColumn('reservations', 'reservation_date') ? 'reservation_date' : 'scheduled_for';
    }
}
