<?php

namespace App\Modules\Orders\Services;

use App\Modules\Catalog\Models\Item;
use App\Modules\Catalog\Models\Price;
use App\Modules\Inventory\Models\Box;
use App\Modules\Inventory\Models\StockMove;
use App\Modules\Orders\Models\Customer;
use App\Modules\Orders\Models\CustomerAddress;
use App\Modules\Orders\Models\Driver;
use App\Modules\Orders\Models\OnlineOrder;
use App\Modules\Orders\Models\OnlineOrderBox;
use App\Modules\Orders\Models\OnlineOrderLine;
use App\Modules\Organization\Models\Location;
use App\Modules\Sales\Models\Shift;
use App\Modules\Sales\Models\ShiftCollection;
use App\Modules\Sales\Services\PosService;
use App\Modules\Settings\Services\SettingsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class OrderService
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly PosService $pos,
        private readonly DeliveryAreaService $areas,
    ) {}

    /** @return array<int,array<string,mixed>> */
    public function branches(): array
    {
        $fees = $this->settings->json('online.delivery_fee');
        $min = $this->settings->float('online.min_order');
        $open = $this->settings->bool('online.open', true);

        return Location::whereIn('type', ['dark', 'shop'])->where('active', true)->orderBy('sort')->get()
            ->map(fn (Location $l) => [
                'id' => $l->id,
                'name' => $l->name,
                'fee' => (float) ($fees[$l->id] ?? 0),
                'min_order' => $min,
                'open' => $open,
            ])->all();
    }

    /** @return array<int,array<string,mixed>> */
    public function menu(string $location): array
    {
        return Price::query()
            ->join('items', 'items.id', '=', 'prices.item_id')
            ->leftJoin('families', 'families.id', '=', 'items.family_id')
            ->where('prices.location_id', $location)
            ->where('prices.channel', 'app')
            ->where('items.active', true)
            ->select('items.id as item_id', 'items.name', 'items.unit', 'items.sold_by', 'items.arm', 'prices.price', 'families.name as family', 'families.name as brand')
            ->orderBy('families.name')
            ->orderBy('items.name')
            ->get()->map(fn ($r) => [
                'item_id' => (int) $r->item_id,
                'name' => $r->name,
                'unit' => $r->unit,
                'arm' => $r->arm,
                'family' => $r->family,
                'brand' => $r->brand ?? 'أخرى',
                'sold_by' => in_array($r->sold_by, ['piece', 'weight'], true) ? $r->sold_by : (($r->unit === 'قطعة') ? 'piece' : 'weight'),
                'price' => (float) $r->price,
                'available' => 9999,
            ])->all();
    }

    /** @param list<array{item_id:int,qty:float}> $lines @return array{no:int,token:string,est_total:float} */
    public function placeOrder(array $data): array
    {
        // Rate limiting: max 5 orders per hour per phone (matches Next.js reference)
        $phone = $this->normalizePhone($data['phone'] ?? '');
        $throttleKey = 'order_place:' . $phone;
        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            throw new \RuntimeException('طلبات كثيرة. حاول بعد ' . ceil($seconds / 60) . ' دقيقة');
        }

        if (! $this->settings->bool('online.open', true)) {
            throw new \RuntimeException('الطلبات أونلاين مقفولة دلوقتي');
        }

        $this->assertCustomerInput($data, $phone);

        $lines = collect($data['lines'] ?? [])->filter(fn ($l) => (float) ($l['qty'] ?? 0) > 0)->values()->all();
        if ($lines === []) throw new \RuntimeException('السلة فاضية');
        if (count($lines) > 40) throw new \RuntimeException('الحد الأقصى 40 صنف في الطلب الواحد');

        $resolved = $this->resolveBranchAndArea($data, allowManualWithoutArea: false);
        $location = $resolved['location_id'];
        if (! $location) throw new \RuntimeException('اختار الفرع');

        $active = OnlineOrder::whereHas('customer', fn ($q) => $q->where('phone', $phone))
            ->whereIn('status', ['new', 'accepted', 'preparing'])->count();
        if ($active >= 3) throw new \RuntimeException('عندك طلبات لسه بتتحضر — كلمنا');

        return DB::transaction(function () use ($data, $phone, $lines, $resolved, $throttleKey) {
            $location = $resolved['location_id'];
            $customer = Customer::updateOrCreate(
                ['phone' => $phone],
                ['name' => trim((string) $data['name']), 'address' => trim((string) $data['address']), 'area' => $resolved['area']]
            );
            $address = $this->upsertCustomerAddress($customer, $data, $resolved);
            $fee = array_key_exists('delivery_fee', $data) && $data['delivery_fee'] !== null && $data['delivery_fee'] !== ''
                ? round(max(0, (float) $data['delivery_fee']), 2)
                : (float) $resolved['delivery_fee'];

            $order = OnlineOrder::create($this->orderPayload([
                'customer_id' => $customer->id,
                'address_id' => $address->id,
                'delivery_area_id' => $resolved['delivery_area_id'],
                'area' => $resolved['area'],
                'location_id' => $location,
                'channel' => $data['channel'] ?? 'web',
                'status' => 'new',
                'address' => trim((string) $data['address']),
                'note' => $data['note'] ?? null,
                'pay_method' => $data['pay'] ?? $data['pay_method'] ?? 'cash',
                'delivery_fee' => $fee,
                'est_total' => 0,
            ]));

            $est = $this->createLines($order, $lines, $location);
            $min = $this->settings->float('online.min_order');
            if ($est < $min) throw new \RuntimeException('أقل طلب ' . $min . ' ج');

            $order->update(['est_total' => round($est, 2)]);
            $result = ['no' => $order->no, 'token' => $order->token, 'est_total' => round($est + $fee, 2)];

            RateLimiter::hit($throttleKey, 300);

            return $result;
        });
    }

    /** @param list<array{item_id:int,qty:float}> $lines */
    public function createStaffOrder(array $data, string $userId): OnlineOrder
    {
        $phone = $this->normalizePhone($data['phone'] ?? '');
        $this->assertCustomerInput($data, $phone);

        $lines = collect($data['lines'] ?? [])->filter(fn ($l) => (float) ($l['qty'] ?? 0) > 0)->values()->all();
        if ($lines === []) throw new \RuntimeException('السلة فاضية');
        if (count($lines) > 40) throw new \RuntimeException('الحد الأقصى 40 صنف في الطلب الواحد');

        $payMethod = $data['pay_method'] ?? 'cash';
        if (! in_array($payMethod, ['cash', 'card', 'instapay', 'wallet'], true)) throw new \RuntimeException('طريقة الدفع مش صحيحة');

        $resolved = $this->resolveBranchAndArea($data, allowManualWithoutArea: true);
        $location = $resolved['location_id'];

        return DB::transaction(function () use ($data, $phone, $lines, $resolved, $payMethod, $userId) {
            $location = $resolved['location_id'];
            $customer = Customer::updateOrCreate(
                ['phone' => $phone],
                ['name' => trim((string) $data['name']), 'address' => trim((string) $data['address']), 'area' => $resolved['area']]
            );
            $address = $this->upsertCustomerAddress($customer, $data, $resolved);
            $fee = array_key_exists('delivery_fee', $data) && $data['delivery_fee'] !== null && $data['delivery_fee'] !== ''
                ? round(max(0, (float) $data['delivery_fee']), 2)
                : (float) $resolved['delivery_fee'];

            $order = OnlineOrder::create($this->orderPayload([
                'customer_id' => $customer->id,
                'address_id' => $address->id,
                'delivery_area_id' => $resolved['delivery_area_id'],
                'area' => $resolved['area'],
                'location_id' => $location,
                'channel' => $data['channel'] ?? 'phone',
                'status' => 'new',
                'address' => trim((string) $data['address']),
                'note' => $data['note'] ?? null,
                'pay_method' => $payMethod,
                'delivery_fee' => $fee,
                'est_total' => 0,
                'handled_by' => $userId,
                'reservation_id' => $data['reservation_id'] ?? null,
            ]));

            $est = $this->createLines($order, $lines, $location);
            $order->update(['est_total' => round($est, 2)]);
            return $order->fresh();
        });
    }

    /** @return array{delivery_area_id:int|null,area:?string,location_id:string,delivery_fee:float,source:string} */
    public function resolveBranchAndArea(array $data, bool $allowManualWithoutArea = true): array
    {
        $resolved = $this->areas->resolve(
            isset($data['delivery_area_id']) && $data['delivery_area_id'] !== '' ? (int) $data['delivery_area_id'] : null,
            $data['area'] ?? null,
            ! empty($data['location_id']) ? (string) $data['location_id'] : null,
            $allowManualWithoutArea
        );

        if ($resolved['location_id']) return $resolved;

        // Backward compat: area text might exist on a customer address.
        $area = trim((string) ($data['area'] ?? ''));
        if ($area !== '') {
            $address = CustomerAddress::where('area', $area)
                ->whereNotNull('location_id')->where('active', true)
                ->orderByDesc('is_default')->orderByDesc('id')->first();
            if ($address) {
                return [
                    'delivery_area_id' => $address->delivery_area_id ? (int) $address->delivery_area_id : null,
                    'area' => $area,
                    'location_id' => (string) $address->location_id,
                    'delivery_fee' => $this->areas->fallbackFee((string) $address->location_id),
                    'source' => 'customer_address',
                ];
            }
        }

        throw new \RuntimeException('المنطقة دي مش مربوطة بفرع — اختار الفرع بنفسك أو أضف المنطقة لربطها بفرع.');
    }

    /** BC for old callers. */
    public function resolveBranch(array $data): string
    {
        return $this->resolveBranchAndArea($data, true)['location_id'];
    }

    private function normalizePhone($phone): string
    {
        $phone = preg_replace('/\D+/', '', (string) $phone);
        if (strlen($phone) < 10 || strlen($phone) > 13) throw new \RuntimeException('رقم الموبايل مش صحيح');
        return $phone;
    }

    private function assertCustomerInput(array $data, string $phone): void
    {
        if (trim((string) ($data['name'] ?? '')) === '' || trim((string) ($data['address'] ?? '')) === '') {
            throw new \RuntimeException('اكتب الاسم والعنوان');
        }
    }

    private function upsertCustomerAddress(Customer $customer, array $data, array $resolved): CustomerAddress
    {
        $addrText = trim((string) $data['address']);
        $attrs = ['customer_id' => $customer->id, 'address' => $addrText];
        $values = [
            'label' => $data['address_label'] ?? 'البيت',
            'area' => $resolved['area'],
            'location_id' => $resolved['location_id'],
            'is_default' => ! CustomerAddress::where('customer_id', $customer->id)->exists(),
            'active' => true,
        ];
        if (Schema::hasColumn('customer_addresses', 'delivery_area_id')) {
            $values['delivery_area_id'] = $resolved['delivery_area_id'];
        }
        return CustomerAddress::updateOrCreate($attrs, $values);
    }

    private function orderPayload(array $payload): array
    {
        $payload['no'] = (int) max(9000, (int) OnlineOrder::max('no')) + 1;
        $payload['token'] = Str::random(40);
        $allowed = Schema::getColumnListing('online_orders');
        return array_intersect_key($payload, array_flip($allowed));
    }

    private function createLines(OnlineOrder $order, array $lines, string $location): float
    {
        $est = 0.0; $index = 0;
        foreach ($lines as $line) {
            $qty = (float) ($line['qty'] ?? 0);
            if ($qty <= 0) continue;
            $index++;
            if ($qty > 50) throw new \RuntimeException('الكمية مش صحيحة');
            $price = Price::where('item_id', (int) $line['item_id'])
                ->where('location_id', $location)->where('channel', 'app')->value('price');
            if ($price === null) throw new \RuntimeException('صنف مش متاح في الفرع ده');
            OnlineOrderLine::create([
                'order_id' => $order->id,
                'line' => $index,
                'item_id' => (int) $line['item_id'],
                'qty' => $qty,
                'unit_price' => (float) $price,
                'prepared' => 0,
            ]);
            $est += round($qty * (float) $price, 2);
        }
        if ($index === 0) throw new \RuntimeException('السلة فاضية');
        return $est;
    }

    /** @return array{0:int|null,1:string|null} */
    public function resolveDriver(?int $driverId, ?string $driverName, string $locationId): array
    {
        if ($driverId !== null) {
            $driver = Driver::where('id', $driverId)->where('active', true)->first();
            if (! $driver || $driver->location_id !== $locationId) throw new \RuntimeException('الطيار مش مربوط بالفرع ده');
            return [(int) $driver->id, $driver->name];
        }
        $name = trim((string) $driverName);
        return [null, $name === '' ? null : $name];
    }

    public function track(string $token): OnlineOrder
    {
        return OnlineOrder::with(['lines.item', 'customer'])->where('token', $token)->firstOrFail();
    }

    public function setStatus(OnlineOrder $order, string $status, ?string $driver, ?string $reason, string $userId, ?int $driverId = null): void
    {
        $order = OnlineOrder::where('id', $order->id)->lockForUpdate()->firstOrFail();
        $oldStatus = $order->status;
        if ($status === 'cancelled') {
            if (in_array($order->status, ['delivered', 'cancelled'], true)) throw new \RuntimeException('الطلب اتقفل');
            if (trim((string) $reason) === '') throw new \RuntimeException('اكتب سبب الإلغاء');
            // Mark boxes removed and release them back to stock
            $boxSns = OnlineOrderBox::where('order_id', $order->id)->where('removed', false)->pluck('box_sn');
            OnlineOrderBox::where('order_id', $order->id)->where('removed', false)->update(['removed' => true, 'active_box' => null]);
            Box::whereIn('sn', $boxSns)->update(['status' => 'stock']);
            $order->update(['status' => 'cancelled', 'cancel_reason' => $reason, 'handled_by' => $userId]);
            try { app(\App\Modules\Audit\Services\AuditService::class)->log('order.cancel', 'online_orders', (string) $order->id, ['status' => $oldStatus], ['status' => 'cancelled', 'cancel_reason' => $reason], $userId); } catch (\Throwable $e) {}
            return;
        }
        if ($status === 'accepted' && $order->status === 'new') {
            $order->update(['status' => 'accepted', 'accepted_at' => now(), 'handled_by' => $userId]);
            try { app(\App\Modules\Audit\Services\AuditService::class)->log('order.accept', 'online_orders', (string) $order->id, ['status' => $oldStatus], ['status' => 'accepted'], $userId); } catch (\Throwable $e) {}
            return;
        }
        if ($status === 'preparing' && $order->status === 'accepted') {
            $order->update(['status' => 'preparing', 'handled_by' => $userId]);
            try { app(\App\Modules\Audit\Services\AuditService::class)->log('order.prepare', 'online_orders', (string) $order->id, ['status' => $oldStatus], ['status' => 'preparing'], $userId); } catch (\Throwable $e) {}
            return;
        }
        if ($status === 'ready' && in_array($order->status, ['accepted', 'preparing'], true)) {
            $hasBoxes = OnlineOrderBox::where('order_id', $order->id)->where('removed', false)->exists();
            $hasPrepared = OnlineOrderLine::where('order_id', $order->id)->where('prepared', '>', 0)->exists();
            if (! $hasBoxes && ! $hasPrepared) {
                throw new \RuntimeException('امسح العلب أو سجّل كميات محضرة قبل تحديد الطلب كجاهز');
            }
            $order->update(['status' => 'ready', 'ready_at' => now()]);
            try { app(\App\Modules\Audit\Services\AuditService::class)->log('order.ready', 'online_orders', (string) $order->id, ['status' => $oldStatus], ['status' => 'ready'], $userId); } catch (\Throwable $e) {}
            return;
        }
        if ($status === 'out' && $order->status === 'ready') {
            [$resolvedDriverId, $resolvedDriver] = $this->resolveDriver($driverId, $driver, $order->location_id);
            if (! $resolvedDriver) throw new \RuntimeException('اختار الطيار قبل خروج الطلب');
            $payload = ['status' => 'out', 'driver' => $resolvedDriver, 'out_at' => now(), 'handled_by' => $userId];
            if ($order->ready_at === null) $payload['ready_at'] = now();
            if (Schema::hasColumn('online_orders', 'driver_id')) $payload['driver_id'] = $resolvedDriverId;
            $order->update($payload);
            try { app(\App\Modules\Audit\Services\AuditService::class)->log('order.out', 'online_orders', (string) $order->id, ['status' => $oldStatus], ['status' => 'out', 'driver' => $resolvedDriver], $userId); } catch (\Throwable $e) {}
            return;
        }
        if ($status === 'delivered' && $order->status === 'out') {
            $this->deliver($order, $userId);
            return;
        }
        if ($status === $order->status) {
            return;
        }
        throw new \RuntimeException('هذا الانتقال غير مسموح: '.$order->status.' → '.$status);
    }

    public function scan(OnlineOrder $order, string $code, ?float $qty): string
    {
        $order = OnlineOrder::where('id', $order->id)->lockForUpdate()->firstOrFail();
        if (! in_array($order->status, ['accepted', 'preparing'], true)) throw new \RuntimeException('الطلب مش في وضع التحضير');

        $boxQ = Box::where('sn', trim($code));
        if (Schema::hasColumn('boxes','active')) $boxQ->where('active', true);
        $box = $boxQ->first();
        if (! $box) throw new \RuntimeException('العلبة مش موجودة');
        if ($box->location_id !== $order->location_id) throw new \RuntimeException('العلبة مش في فرع الطلب');
        // Original pos_lookup() requires box status = 'stock' only.
        if ($box->status !== 'stock') throw new \RuntimeException('العلبة مش متاحة للتحضير');

        $line = OnlineOrderLine::where('order_id', $order->id)->where('item_id', $box->item_id)->first();
        if (! $line) throw new \RuntimeException('الصنف ده مش في الطلب');
        $remaining = (float) $line->qty - (float) $line->prepared;
        if ($remaining <= 0) throw new \RuntimeException('الصنف ده اتجهز كامل');

        $boxRemaining = $box->weight ?? $remaining;
        $take = $qty !== null && $qty > 0 ? min($qty, (float) $boxRemaining) : min($remaining, (float) $boxRemaining);
        $take = round($take, 3);
        if ($take <= 0) throw new \RuntimeException('الكمية مش صحيحة');

        OnlineOrderBox::create([
            'order_id' => $order->id, 'box_sn' => $box->sn, 'line' => $line->line, 'qty' => $take,
            'removed' => false, 'at' => now(), 'active_box' => $box->sn,
        ]);
        $box->update(['status' => 'reserved']);
        $line->update(['prepared' => round((float) $line->prepared + $take, 3)]);
        // Box status stays 'stock' until delivery (matches original order_scan which
        // does not change box status; box becomes 'sold' only on deliver).
        if ($order->status === 'accepted') $order->update(['status' => 'preparing']);
        try { app(\App\Modules\Audit\Services\AuditService::class)->log('order.scan', 'online_order_boxes', (string) $box->sn, null, ['order_id' => $order->id, 'box_sn' => $box->sn, 'qty' => $take, 'line' => $line->line], $userId); } catch (\Throwable $e) {}
        return $box->item?->name ?? 'صنف';
    }

    public function unscan(OnlineOrder $order, int $boxSn): void
    {
        $order = OnlineOrder::where('id', $order->id)->lockForUpdate()->firstOrFail();
        if (! in_array($order->status, ['accepted', 'preparing'], true)) throw new \RuntimeException('مينفعش تلغي التحضير دلوقتي');
        $row = OnlineOrderBox::where('order_id', $order->id)->where('box_sn', $boxSn)->where('removed', false)->first();
        if (! $row) throw new \RuntimeException('العلبة مش محضرة');
        $row->update(['removed' => true, 'active_box' => null]);
        OnlineOrderLine::where('order_id', $order->id)->where('line', $row->line)->decrement('prepared', (float) $row->qty);
        Box::where('sn', $row->box_sn)->update(['status' => 'stock']);
    }

    public function deliver(OnlineOrder $order, ?string $userId = null): array
    {
        $order = OnlineOrder::where('id', $order->id)->lockForUpdate()->firstOrFail();
        $userId = $userId ?: (auth()->id() ?? (string) $order->handled_by ?: 'system');
        if ($order->status === 'delivered') {
            $total = round((float) ($order->total ?? $order->est_total ?? 0), 2);
            $collected = (float) \App\Modules\Sales\Models\ShiftCollection::where('order_id', $order->id)->sum('amount');
            return ['order_no' => $order->no, 'subtotal' => round((float) ($order->subtotal ?? 0), 2), 'delivery_fee' => (float) $order->delivery_fee, 'total' => $total, 'collected' => round($collected, 2), 'debt' => round(max(0, $total - $collected), 2)];
        }
        if ($order->status !== 'out') throw new \RuntimeException('لازم الطلب يكون "خرج للتوصيل" ومعه طيار قبل التسليم');

        $lines = OnlineOrderLine::where('order_id', $order->id)->get();
        $actual = 0.0;
        foreach ($lines as $l) {
            $effQty = (float) $l->prepared > 0 ? (float) $l->prepared : (float) $l->qty;
            $actual += round($effQty * (float) $l->unit_price, 2);
        }
        $total = round($actual + (float) $order->delivery_fee, 2);

        $boxes = OnlineOrderBox::where('order_id', $order->id)->where('removed', false)->get();
        foreach ($boxes as $ob) {
            $box = Box::where('sn', $ob->box_sn)->lockForUpdate()->first();
            if (! $box) continue;
            // Original order_deliver() requires box status = 'stock' and raises
            // exception if not available.
            if (! in_array($box->status, ['stock', 'reserved'], true)) {
                throw new \RuntimeException("العلبة #{$ob->box_sn} مش متاحة للتسليم");
            }
            $box->update(['status' => 'sold', 'sold_at' => now(), 'sale_id' => null]);
            StockMove::create([
                'item_id' => $box->item_id,
                'location_id' => $box->location_id,
                'qty' => -round((float) $box->weight, 3),
                'kind' => 'sale',
                'reason' => 'توصيل طلب أونلاين #' . $order->no,
                'ref' => 'W' . $order->no,
                'box_sn' => $box->sn,
                'by' => $userId,
                'at' => now(),
            ]);
        }

        // Non-box lines: remaining prepared qty not covered by scanned boxes
        foreach ($lines as $l) {
            $scannedQty = (float) $boxes->where('line', $l->line)->where('removed', false)->sum('qty');
            $remainingQty = round(max(0, (float) $l->prepared - $scannedQty), 3);
            if ($remainingQty > 0) {
                $item = Item::find($l->item_id);
                StockMove::create([
                    'item_id' => $l->item_id,
                    'location_id' => $order->location_id,
                    'qty' => -$remainingQty,
                    'kind' => 'sale',
                    'reason' => 'توصيل طلب أونلاين #' . $order->no . ' (بدون علبة)',
                    'ref' => 'W' . $order->no,
                    'box_sn' => null,
                    'unit_cost' => $item ? (float) $item->cost : null,
                    'by' => $userId,
                    'at' => now(),
                ]);
            }
        }

        $order->update([
            'status' => 'delivered', 'delivered_at' => now(), 'subtotal' => round($actual, 2), 'total' => $total,
            'paid' => true,
        ]);
        try { app(\App\Modules\Audit\Services\AuditService::class)->log('order.deliver', 'online_orders', (string) $order->id, ['status' => 'out'], ['status' => 'delivered', 'total' => $total, 'subtotal' => round($actual, 2)], $userId); } catch (\Throwable $e) {}

        $result = ['order_no' => $order->no, 'subtotal' => round($actual, 2), 'delivery_fee' => (float) $order->delivery_fee, 'total' => $total, 'collected' => 0.0, 'debt' => 0.0];
        if ($order->pay_method === 'cash') {
            $this->collectCash($order->fresh(), $total, 'cash', $userId, 'تحصيل طلب #' . $order->no);
            $result['collected'] = $total;
        }
        return $result;
    }

    public function receive(OnlineOrder $order, string $userId, ?float $amount = null, string $method = 'cash'): array
    {
        $order = OnlineOrder::where('id', $order->id)->lockForUpdate()->firstOrFail();
        if ($order->status === 'delivered') throw new \RuntimeException('الطلب متسلّم ومحصل بالفعل');
        if ($order->status !== 'out') throw new \RuntimeException('الطلب مش خارج للتوصيل');

        $lines = OnlineOrderLine::where('order_id', $order->id)->get();
        $actual = 0.0;
        foreach ($lines as $l) {
            $effQty = (float) $l->prepared > 0 ? (float) $l->prepared : (float) $l->qty;
            $actual += round($effQty * (float) $l->unit_price, 2);
        }
        $total = round($actual + (float) $order->delivery_fee, 2);
        $amount = $amount ?? $total;
        $amount = round((float) $amount, 2);
        if ($amount <= 0 || $amount > $total) throw new \RuntimeException('مبلغ التحصيل مش صحيح — الإجمالي ' . number_format($total, 2) . ' ج');

        $deliverResult = $this->deliver($order->fresh(), $userId);
        $order = OnlineOrder::findOrFail($order->id);
        $collected = (float) ($deliverResult['collected'] ?? 0);
        $debt = round(max(0, $total - $collected), 2);
        if ($collected <= 0 && $amount > 0) {
            $collected = $this->collectCash($order, $amount, $method, $userId, 'تحصيل طلب #'.$order->no);
            $debt = round(max(0, $total - $collected), 2);
            $order->update(['paid' => $debt <= 0.0001]);
        }
        return ['order_no' => $order->no, 'subtotal' => round($actual, 2), 'delivery_fee' => (float) $order->delivery_fee, 'total' => $total, 'collected' => $collected, 'debt' => $debt];
    }

    private function collectCash(OnlineOrder $order, float $amount, string $method, string $userId, string $note): float
    {
        $shiftQ = Shift::query()->where('status', 'open');
        $shiftQ->where(function ($q) use ($userId, $order) {
            $q->where('cashier', $userId)->orWhere('open_cashier', $userId);
            $q->orWhere('location_id', $order->location_id);
        });
        $shift = $shiftQ->latest('id')->first();
        if (! $shift) throw new \RuntimeException('افتح وردية الأول قبل التحصيل');
        if (! in_array($method, ['cash', 'card', 'wallet', 'instapay'], true)) throw new \RuntimeException('طريقة التحصيل مش صحيحة');
        if ($amount <= 0) return 0.0;
        $shift = Shift::where('id', $shift->id)->lockForUpdate()->firstOrFail();
        $payload = [
            'shift_id' => $shift->id,
            'order_id' => $order->id,
            'user_id' => $userId,
            'amount' => round($amount, 2),
            'method' => $method === 'instapay' ? 'instapay' : $method,
            'note' => $note,
            'collected_at' => now(),
        ];
        $cols = Schema::getColumnListing('shift_collections');
        if (in_array('user_id', $cols, true) && !\App\Models\User::where('id', $userId)->exists()) {
            $fallback = $shift->cashier ?: $shift->open_cashier ?: $order->handled_by;
            if ($fallback && \App\Models\User::where('id', $fallback)->exists()) $payload['user_id'] = $fallback;
            else unset($payload['user_id']);
        }
        $payload = array_intersect_key($payload, array_flip($cols));
        if (in_array('location_id', $cols, true)) $payload['location_id'] = $order->location_id;
        $line = ShiftCollection::create($payload);
        $ledger = is_array($shift->cash_ledger) ? $shift->cash_ledger : [];
        $ledger[] = ['type' => 'order_collect', 'amount' => round($amount, 2), 'method' => $method, 'ref' => $line->id, 'order_no' => $order->no, 'note' => $note, 'at' => now()->toIso8601String()];
        $shift->update(['cash_ledger' => $ledger]);
        return (float) $line->amount;
    }

    public function unpaidOrdersForUser(string $userId)
    {
        return OnlineOrder::with('customer')->where('handled_by', $userId)->where('status', 'delivered')->where('pay_method', 'cash')->where('paid', false)->orderByDesc('id')->get();
    }

    public function driverCustody(string $userId): array
    {
        $orders = $this->unpaidOrdersForUser($userId);
        $collected = (float) ShiftCollection::where('user_id', $userId)->whereIn('order_id', $orders->pluck('id'))->sum('amount');
        $total = (float) $orders->sum(fn ($o) => (float) $o->total);
        return ['orders' => $orders, 'count' => $orders->count(), 'total' => round($total, 2), 'collected' => round($collected, 2), 'remaining' => round(max(0, $total - $collected), 2)];
    }

    public function totalDriverCustody(): float
    {
        $ids = OnlineOrder::where('status', 'delivered')->where('pay_method', 'cash')->where('paid', false)->pluck('id');
        $total = (float) OnlineOrder::whereIn('id', $ids)->sum('total');
        $collected = (float) ShiftCollection::whereIn('order_id', $ids)->sum('amount');
        return round(max(0, $total - $collected), 2);
    }
}
