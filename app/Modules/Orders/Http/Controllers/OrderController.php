<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Modules\Catalog\Models\Item;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Orders\Models\DeliveryArea;
use App\Modules\Orders\Models\Driver;
use App\Modules\Orders\Models\OnlineOrder;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Organization\Models\Location;
use App\Modules\Sales\Models\ShiftCollection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class OrderController
{
    public function __construct(
        private readonly OrderService $orders,
        private readonly NotificationService $notifications,
    ) {}

    public function index(): View
    {
        $status = request('status');
        $orders = OnlineOrder::with(['customer','deliveryArea'])->when($status, fn ($q) => $q->where('status', $status))
            ->orderByDesc('id')->paginate(20);
        return view('orders.index', compact('orders'));
    }

    public function show(OnlineOrder $order): View
    {
        $order->load(['lines.item', 'boxes', 'customer', 'driverRecord', 'deliveryArea']);
        $drivers = Driver::forLocation($order->location_id)->get();
        $collections = ShiftCollection::with('user')->where('order_id', $order->id)->orderByDesc('id')->get();
        return view('orders.show', compact('order', 'drivers', 'collections'));
    }

    public function create(): View
    {
        $branches = Location::whereIn('type', ['dark', 'shop'])->where('active', true)->orderBy('sort')->get();
        $items = Item::where('active', true)->orderBy('name')->get(['id', 'name', 'unit']);
        $deliveryAreas = DeliveryArea::with('location')->active()->orderBy('sort')->orderBy('name')->get();
        return view('orders.create', compact('branches', 'items', 'deliveryAreas'));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:20'],
            'name' => ['required', 'string', 'max:120'],
            'address' => ['required', 'string', 'max:255'],
            'area' => ['nullable', 'string', 'max:120'],
            'delivery_area_id' => ['nullable', 'integer', 'exists:delivery_areas,id'],
            'location_id' => ['nullable', 'exists:locations,id'],
            'delivery_fee' => ['nullable', 'numeric', 'min:0'],
            'pay_method' => ['nullable', 'in:cash,card,instapay,wallet'],
            'note' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.item_id' => ['required', 'exists:items,id'],
            'lines.*.qty' => ['required', 'numeric', 'min:0', 'max:50'],
        ]);

        $lines = collect($data['lines'])->filter(fn ($l) => (float) $l['qty'] > 0)
            ->map(fn ($l) => ['item_id' => (int) $l['item_id'], 'qty' => (float) $l['qty']])->values()->all();
        if ($lines === []) return back()->withErrors(['lines' => 'اختر صنفًا واحدًا على الأقل وحدد الكمية'])->withInput();
        if (count($lines) > 40) return back()->withErrors(['lines' => 'الحد الأقصى 40 صنف في الطلب الواحد'])->withInput();

        try {
            $order = $this->orders->createStaffOrder([...$data, 'lines' => $lines, 'channel' => 'phone'], $request->user()->id);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['order' => $e->getMessage()])->withInput();
        }

        return redirect()->route('orders.show', $order)->with('status', 'تم إنشاء الطلب #' . $order->no);
    }

    public function status(Request $request, OnlineOrder $order): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:accepted,preparing,ready,out,delivered,cancelled'],
            'driver' => ['nullable', 'string', 'max:120'],
            'driver_id' => ['nullable', 'integer', 'exists:drivers,id'],
            'reason' => ['nullable', 'string', 'max:255'],
            'confirm' => ['nullable', 'boolean'],
        ]);
        if ($data['status'] === 'cancelled') {
            abort_unless($request->user()->hasPermission('orders.cancel'), 403, 'الإلغاء محتاج صلاحية');
            if (empty($data['reason'])) {
                return back()->withErrors(['reason' => 'اكتب سبب الإلغاء قبل تأكيده.'])->withInput();
            }
        } else {
            abort_unless($request->user()->hasPermission('orders.handle'), 403, 'لا تملك صلاحية تعديل الطلب');
        }
        try {
            $this->orders->setStatus($order, $data['status'], $data['driver'] ?? null, $data['reason'] ?? null, $request->user()->id, isset($data['driver_id']) ? (int) $data['driver_id'] : null);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['order' => $e->getMessage()]);
        }
        $this->notifications->orderStatus($order->fresh());
        return back()->with('status', 'تم تحديث حالة الطلب');
    }

    public function scan(Request $request, OnlineOrder $order): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string'], 'qty' => ['nullable', 'numeric']]);
        try {
            $name = $this->orders->scan($order, $data['code'], isset($data['qty']) ? (float) $data['qty'] : null);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['scan' => $e->getMessage()]);
        }
        return back()->with('status', 'تم تحضير: ' . $name);
    }

    public function unscan(Request $request, OnlineOrder $order): RedirectResponse
    {
        $data = $request->validate(['box_sn' => ['required', 'integer']]);
        try { $this->orders->unscan($order, (int) $data['box_sn']); }
        catch (\RuntimeException $e) { return back()->withErrors(['scan' => $e->getMessage()]); }
        return back()->with('status', 'تم إلغاء تحضير العلبة');
    }

    public function deliver(Request $request, OnlineOrder $order): RedirectResponse
    {
        try { $result = $this->orders->deliver($order, $request->user()->id); }
        catch (\RuntimeException $e) { return back()->withErrors(['order' => $e->getMessage()]); }
        $this->notifications->orderStatus($order->fresh());
        return back()->with('status', "تم التسليم — الإجمالي {$result['total']} ج.م");
    }

    public function receive(Request $request, OnlineOrder $order): RedirectResponse
    {
        $data = $request->validate(['amount' => ['nullable', 'numeric', 'min:0.01'], 'method' => ['nullable', 'in:cash,card,instapay,wallet']]);
        try {
            $result = $this->orders->receive($order, $request->user()->id, isset($data['amount']) ? (float) $data['amount'] : null, $data['method'] ?? 'cash');
        } catch (\RuntimeException $e) { return back()->withErrors(['order' => $e->getMessage()]); }
        $this->notifications->orderStatus($order->fresh());
        $msg = "تم الاستلام — الإجمالي {$result['total']} ج.م";
        if ($result['collected'] > 0) $msg .= " — تم تحصيل {$result['collected']} ج.م";
        if ($result['debt'] > 0) $msg .= " — متبقي {$result['debt']} ج.م";
        return back()->with('status', $msg);
    }
}
