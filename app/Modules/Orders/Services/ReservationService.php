<?php

namespace App\Modules\Orders\Services;

use App\Modules\Orders\Models\Customer;
use App\Modules\Orders\Models\CustomerAddress;
use App\Modules\Orders\Models\OnlineOrder;
use App\Modules\Orders\Models\Reservation;
use App\Modules\Orders\Models\ReservationLine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class ReservationService
{
    public function __construct(
        private readonly OrderService $orders,
        private readonly DeliveryAreaService $areas,
    ) {}

    public function create(array $data, string $userId): Reservation
    {
        return DB::transaction(function () use ($data, $userId) {
            $resolved = $this->resolveAreaAndBranch($data);
            $customer = $this->upsertCustomer($data, $resolved);
            $address = $this->upsertAddress($customer, $data, $resolved);

            $payload = $this->reservationPayload($data, $resolved, $customer, $address, $userId);
            $reservation = Reservation::create($payload);
            $this->syncLines($reservation, $data['lines']);
            return $reservation->fresh(['lines.item', 'customer', 'location', 'deliveryArea']);
        });
    }

    public function update(Reservation $reservation, array $data, string $userId): Reservation
    {
        return DB::transaction(function () use ($reservation, $data, $userId) {
            $reservation = Reservation::where('id', $reservation->id)->lockForUpdate()->firstOrFail();
            if ($reservation->status === 'converted') {
                throw new \RuntimeException('لا يمكن تعديل حجز تم تحويله لأوردر.');
            }

            $resolved = $this->resolveAreaAndBranch($data);
            $customer = $this->upsertCustomer($data, $resolved);
            $address = $this->upsertAddress($customer, $data, $resolved);

            $payload = $this->reservationPayload($data, $resolved, $customer, $address, $userId, $reservation);
            $reservation->update($payload);
            $this->syncLines($reservation, $data['lines'], true);
            return $reservation->fresh(['lines.item', 'customer', 'location', 'deliveryArea']);
        });
    }

    public function confirm(Reservation $reservation, string $userId): Reservation
    {
        $reservation = Reservation::where('id', $reservation->id)->lockForUpdate()->firstOrFail();
        if (! in_array($reservation->status, ['pending', 'confirmed'], true)) {
            throw new \RuntimeException('لا يمكن تأكيد هذا الحجز.');
        }
        $updates = ['status' => 'confirmed'];
        if (Schema::hasColumn('reservations', 'confirmed_by')) $updates['confirmed_by'] = $userId;
        if (Schema::hasColumn('reservations', 'confirmed_at')) $updates['confirmed_at'] = now();
        $reservation->update($updates);
        return $reservation->fresh();
    }

    public function convert(Reservation $reservation, string $userId): OnlineOrder
    {
        return DB::transaction(function () use ($reservation, $userId) {
            $reservation = Reservation::where('id', $reservation->id)->lockForUpdate()->with(['lines', 'customer'])->firstOrFail();

            $existingId = $reservation->converted_order_id ?? $reservation->online_order_id;
            if ($reservation->status === 'converted' && $existingId) {
                return OnlineOrder::findOrFail($existingId);
            }
            if ($reservation->status === 'cancelled') {
                throw new \RuntimeException('الحجز ملغي ولا يمكن تحويله.');
            }

            $resolved = $this->resolveAreaAndBranch([
                'delivery_area_id' => $reservation->delivery_area_id,
                'area' => $reservation->area ?? $reservation->customer?->area,
                'location_id' => $reservation->location_id,
                'delivery_fee' => $reservation->delivery_fee,
                'phone' => $reservation->customer_phone ?? $reservation->customer?->phone,
                'name' => $reservation->customer_name ?? $reservation->customer?->name,
                'address' => $reservation->customer_address ?? $reservation->customer?->address,
            ]);

            $customer = $reservation->customer ?: $this->upsertCustomer([
                'phone' => $reservation->customer_phone,
                'name' => $reservation->customer_name,
                'address' => $reservation->customer_address,
            ], $resolved);

            $order = $this->orders->createStaffOrder([
                'phone' => $customer->phone,
                'name' => $customer->name,
                'address' => $reservation->customer_address ?: $customer->address ?: '',
                'area' => $resolved['area'],
                'delivery_area_id' => $resolved['delivery_area_id'],
                'location_id' => $resolved['location_id'],
                'delivery_fee' => $reservation->delivery_fee ?? $resolved['delivery_fee'],
                'pay_method' => $reservation->pay_method ?: 'cash',
                'note' => $this->conversionNote($reservation),
                'reservation_id' => $reservation->id,
                'lines' => $reservation->lines->map(fn ($l) => ['item_id' => (int) $l->item_id, 'qty' => (float) $l->qty])->all(),
            ], $userId);

            $updates = ['status' => 'converted', 'converted_at' => now()];
            if (Schema::hasColumn('reservations', 'converted_order_id')) $updates['converted_order_id'] = $order->id;
            if (Schema::hasColumn('reservations', 'online_order_id')) $updates['online_order_id'] = $order->id;
            if (Schema::hasColumn('reservations', 'confirmed_by')) $updates['confirmed_by'] = $userId;
            if (Schema::hasColumn('reservations', 'confirmed_at')) $updates['confirmed_at'] = $reservation->confirmed_at ?? now();
            $reservation->update($updates);

            return $order;
        });
    }

    public function cancel(Reservation $reservation): void
    {
        $reservation = Reservation::where('id', $reservation->id)->lockForUpdate()->firstOrFail();
        if ($reservation->status === 'converted') throw new \RuntimeException('لا يمكن إلغاء حجز تم تحويله لأوردر.');
        if ($reservation->status === 'cancelled') return;
        $reservation->update(['status' => 'cancelled']);
    }

    public function convertDueToday(): array
    {
        $converted = []; $failed = [];
        $dateCol = Schema::hasColumn('reservations', 'reservation_date') ? 'reservation_date' : 'scheduled_for';
        $due = Reservation::where('status', 'pending')->whereDate($dateCol, today())->orderBy('id')->get();
        foreach ($due as $reservation) {
            try {
                $order = $this->convert($reservation, 'system');
                $converted[] = ['reservation_id' => $reservation->id, 'order_no' => $order->no];
            } catch (\Throwable $e) {
                $failed[$reservation->id] = $e->getMessage();
                Log::warning('فشل تحويل حجز تلقائي', ['reservation_id' => $reservation->id, 'error' => $e->getMessage()]);
            }
        }
        Log::info('تحويل الحجوزات التلقائي', ['date' => today()->toDateString(), 'converted' => count($converted), 'failed' => count($failed)]);
        return ['converted' => $converted, 'failed' => $failed];
    }

    public function factoryReport(string $date): array
    {
        $day = Carbon::parse($date)->startOfDay();
        $dateCol = Schema::hasColumn('reservations', 'reservation_date') ? 'reservation_date' : 'scheduled_for';
        $reservations = Reservation::with(['customer', 'lines.item', 'location'])
            ->whereDate($dateCol, $day)
            ->whereIn('status', ['pending', 'confirmed', 'converted'])
            ->orderBy('location_id')->orderBy('id')->get();

        $items = [];
        foreach ($reservations as $reservation) {
            foreach ($reservation->lines as $line) {
                $id = (int) $line->item_id;
                $items[$id] ??= [
                    'item_id' => $id,
                    'name' => $line->item?->name ?? ('صنف #' . $id),
                    'unit' => $line->item?->unit ?? '',
                    'total_qty' => 0.0,
                    'reservations' => 0,
                    'branches' => [],
                ];
                $items[$id]['total_qty'] = round($items[$id]['total_qty'] + (float) $line->qty, 3);
                $items[$id]['reservations']++;
                $branch = $reservation->location?->name ?? $reservation->location_id;
                $items[$id]['branches'][$branch] = round(($items[$id]['branches'][$branch] ?? 0) + (float) $line->qty, 3);
            }
        }
        usort($items, fn ($a, $b) => strcmp($a['name'], $b['name']));
        return [
            'date' => $day->toDateString(),
            'items' => $items,
            'reservations' => $reservations,
            'total_qty' => round(array_sum(array_column($items, 'total_qty')), 3),
        ];
    }

    public function generateFactoryReportForTomorrow(): array
    {
        $report = $this->factoryReport(today()->addDay()->toDateString());
        DB::table('factory_reports')->updateOrInsert(
            ['date' => $report['date']],
            ['payload' => json_encode($report, JSON_UNESCAPED_UNICODE), 'updated_at' => now(), 'created_at' => now()]
        );
        Log::info('تقرير المصنع لحجوزات الغد', ['date' => $report['date'], 'items' => count($report['items']), 'reservations' => $report['reservations']->count()]);
        return $report;
    }

    public function lastGeneratedFactoryReport(?string $date): ?array
    {
        $row = DB::table('factory_reports')->where('date', $date ?? today()->addDay()->toDateString())->first();
        return $row ? ['generated_at' => $row->updated_at, 'payload' => json_decode($row->payload, true)] : null;
    }

    private function resolveAreaAndBranch(array $data): array
    {
        $requestedLocation = $data['location_id'] ?? null;
        $resolved = $this->areas->resolve(
            isset($data['delivery_area_id']) && $data['delivery_area_id'] !== '' ? (int) $data['delivery_area_id'] : null,
            $data['area'] ?? null,
            $requestedLocation ?: null,
            true
        );

        if (! $resolved['location_id']) {
            if (! empty($data['area'])) {
                throw new \RuntimeException('المنطقة دي مش مربوطة بفرع — اختار الفرع بنفسك أو اربط المنطقة بفرع من إدارة المناطق.');
            }
            throw new \RuntimeException('اختر منطقة مربوطة بفرع أو اختر الفرع يدويًا.');
        }
        if (array_key_exists('delivery_fee', $data) && $data['delivery_fee'] !== null && $data['delivery_fee'] !== '') {
            $resolved['delivery_fee'] = round(max(0, (float) $data['delivery_fee']), 2);
        }
        return $resolved;
    }

    private function upsertCustomer(array $data, array $resolved): Customer
    {
        $phone = preg_replace('/\D+/', '', (string) ($data['phone'] ?? $data['customer_phone'] ?? ''));
        if (strlen($phone) < 8) throw new \RuntimeException('رقم موبايل العميل غير صحيح.');
        $name = trim((string) ($data['name'] ?? $data['customer_name'] ?? ''));
        $address = trim((string) ($data['address'] ?? $data['customer_address'] ?? ''));
        if ($name === '' || $address === '') throw new \RuntimeException('اسم العميل والعنوان مطلوبان.');

        return Customer::updateOrCreate(
            ['phone' => $phone],
            ['name' => $name, 'address' => $address, 'area' => $resolved['area']]
        );
    }

    private function upsertAddress(Customer $customer, array $data, array $resolved): CustomerAddress
    {
        $addressText = trim((string) ($data['address'] ?? $data['customer_address'] ?? ''));
        $attrs = [
            'customer_id' => $customer->id,
            'address' => $addressText,
        ];
        $values = [
            'label' => 'حجز',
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

    private function reservationPayload(array $data, array $resolved, Customer $customer, CustomerAddress $address, string $userId, ?Reservation $existing = null): array
    {
        $date = Carbon::parse($data['reservation_date'] ?? $data['scheduled_for'])->toDateString();
        $payload = [
            'customer_id' => $customer->id,
            'location_id' => $resolved['location_id'],
            'status' => $existing?->status ?? 'pending',
            'created_by' => $existing?->created_by ?? $userId,
        ];

        if (Schema::hasColumn('reservations', 'no')) {
            $payload['no'] = $existing?->no ?? ((int) max(7000, (int) Reservation::max('no')) + 1);
        }
        if (Schema::hasColumn('reservations', 'reservation_date')) $payload['reservation_date'] = $date;
        if (Schema::hasColumn('reservations', 'scheduled_for')) $payload['scheduled_for'] = $date;
        if (Schema::hasColumn('reservations', 'customer_name')) $payload['customer_name'] = $customer->name;
        if (Schema::hasColumn('reservations', 'customer_phone')) $payload['customer_phone'] = $customer->phone;
        if (Schema::hasColumn('reservations', 'customer_address')) $payload['customer_address'] = $data['address'];
        if (Schema::hasColumn('reservations', 'area')) $payload['area'] = $resolved['area'];
        if (Schema::hasColumn('reservations', 'delivery_area_id')) $payload['delivery_area_id'] = $resolved['delivery_area_id'];
        if (Schema::hasColumn('reservations', 'address_id')) $payload['address_id'] = $address->id;
        if (Schema::hasColumn('reservations', 'note')) $payload['note'] = $data['note'] ?? null;
        if (Schema::hasColumn('reservations', 'notes')) $payload['notes'] = $data['note'] ?? null;
        if (Schema::hasColumn('reservations', 'delivery_fee')) $payload['delivery_fee'] = $resolved['delivery_fee'];
        if (Schema::hasColumn('reservations', 'pay_method')) $payload['pay_method'] = $data['pay_method'] ?? 'cash';
        return $payload;
    }

    private function syncLines(Reservation $reservation, array $lines, bool $replace = false): void
    {
        if ($replace) $reservation->lines()->delete();
        $i = 0;
        foreach ($lines as $line) {
            $i++;
            $qty = (float) ($line['qty'] ?? 0);
            if ($qty <= 0) continue;
            $attrs = [
                'reservation_id' => $reservation->id,
                'item_id' => (int) $line['item_id'],
                'qty' => $qty,
            ];
            if (Schema::hasColumn('reservation_lines', 'line')) $attrs['line'] = $i;
            if (Schema::hasColumn('reservation_lines', 'unit_price')) $attrs['unit_price'] = $line['unit_price'] ?? null;
            if (Schema::hasColumn('reservation_lines', 'note')) $attrs['note'] = $line['note'] ?? null;
            ReservationLine::create($attrs);
        }
    }

    private function conversionNote(Reservation $reservation): ?string
    {
        $note = $reservation->note ?? $reservation->notes;
        $prefix = 'تم إنشاؤه من الحجز #' . ($reservation->no ?? $reservation->id);
        return $note ? ($prefix . ' - ' . $note) : $prefix;
    }
}
