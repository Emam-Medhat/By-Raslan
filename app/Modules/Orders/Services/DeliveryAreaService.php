<?php

namespace App\Modules\Orders\Services;

use App\Modules\Orders\Models\CustomerAddress;
use App\Modules\Orders\Models\DeliveryArea;
use App\Modules\Organization\Models\Location;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DeliveryAreaService
{
    public function list(array $filters = []): LengthAwarePaginator
    {
        return DeliveryArea::query()
            ->with('location')
            ->when($filters['q'] ?? null, fn ($q, $v) => $q->where('name', 'like', '%' . trim($v) . '%'))
            ->when($filters['location_id'] ?? null, fn ($q, $v) => $q->where('location_id', $v))
            ->when(isset($filters['active']) && $filters['active'] !== '', fn ($q) => $q->where('active', (bool) $filters['active']))
            ->orderBy('sort')->orderBy('name')
            ->paginate(25)->withQueryString();
    }

    public function activeForBranch(?string $locationId = null): Collection
    {
        return DeliveryArea::query()->active()
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->orderBy('sort')->orderBy('name')->get();
    }

    public function save(array $data, ?DeliveryArea $area = null): DeliveryArea
    {
        $name = trim((string) $data['name']);
        $norm = DeliveryArea::norm($name);
        $locationId = (string) $data['location_id'];
        $location = Location::where('id', $locationId)->whereIn('type', ['dark', 'shop'])->where('active', true)->first();
        if (! $location) {
            throw new \RuntimeException('الفرع المختار غير موجود أو غير نشط.');
        }

        $existing = DeliveryArea::where('name_norm', $norm)->when($area, fn ($q) => $q->where('id', '!=', $area->id))->first();
        if ($existing) {
            throw new \RuntimeException('اسم المنطقة مكرر بالفعل.');
        }

        return DB::transaction(function () use ($data, $area, $name, $norm, $locationId) {
            $payload = [
                'name' => $name,
                'name_norm' => $norm,
                'location_id' => $locationId,
                'delivery_fee' => round(max(0, (float) ($data['delivery_fee'] ?? 0)), 2),
                'active' => (bool) ($data['active'] ?? true),
                'sort' => (int) ($data['sort'] ?? 0),
                'notes' => $data['notes'] ?? null,
            ];

            if ($area) {
                $area->update($payload);
                $area = $area->fresh();
            } else {
                $area = DeliveryArea::create($payload);
            }

            $this->syncLinkedAddresses($area);
            return $area;
        });
    }

    public function delete(DeliveryArea $area): void
    {
        $hasLinks = CustomerAddress::where('delivery_area_id', $area->id)->exists()
            || DB::table('online_orders')->where('delivery_area_id', $area->id)->exists()
            || DB::table('reservations')->where('delivery_area_id', $area->id)->exists();
        if ($hasLinks) {
            throw new \RuntimeException('لا يمكن حذف منطقة مرتبطة بعملاء/طلبات/حجوزات. عطّلها بدلًا من الحذف.');
        }
        $area->delete();
    }

    /**
     * Resolve selected/typed area into canonical area + branch.
     * @return array{delivery_area_id:int|null,area:?string,location_id:?string,delivery_fee:float,source:string}
     */
    public function resolve(?int $deliveryAreaId, ?string $areaName, ?string $requestedLocationId, bool $allowManualBranch = true): array
    {
        $areaName = $areaName !== null ? trim($areaName) : null;
        if ($areaName === '') $areaName = null;

        $area = null;
        if ($deliveryAreaId) {
            $area = DeliveryArea::with('location')->find($deliveryAreaId);
            if (! $area) throw new \RuntimeException('المنطقة المختارة غير موجودة.');
        } elseif ($areaName) {
            $area = DeliveryArea::with('location')->where('name_norm', DeliveryArea::norm($areaName))->first();
        }

        if ($area) {
            if (! $area->active) {
                throw new \RuntimeException('المنطقة المختارة غير مفعّلة. فعّلها أو اختر منطقة أخرى.');
            }
            $location = $area->location;
            if (! $location || ! $location->active || ! in_array($location->type, ['dark', 'shop'], true)) {
                throw new \RuntimeException('الفرع المرتبط بالمنطقة غير متاح. حدّث ربط المنطقة أولًا.');
            }
            return [
                'delivery_area_id' => (int) $area->id,
                'area' => $area->name,
                'location_id' => $location->id,
                'delivery_fee' => (float) $area->delivery_fee,
                'source' => 'delivery_area',
            ];
        }

        // No managed delivery area matched; allow manual branch only when business rule permits.
        $locationId = $requestedLocationId ? trim($requestedLocationId) : null;
        if ($locationId) {
            $ok = Location::where('id', $locationId)->whereIn('type', ['dark', 'shop'])->where('active', true)->exists();
            if (! $ok) throw new \RuntimeException('الفرع المختار غير موجود أو غير نشط.');
            $fee = $this->fallbackFee($locationId);
            return [
                'delivery_area_id' => null,
                'area' => $areaName,
                'location_id' => $locationId,
                'delivery_fee' => $fee,
                'source' => 'manual_branch',
            ];
        }

        if ($areaName && ! $allowManualBranch) {
            throw new \RuntimeException('المنطقة دي مش مربوطة بفرع — اختار منطقة من القائمة أو اربطها بفرع.');
        }
        if ($areaName) {
            throw new \RuntimeException('المنطقة دي مش مربوطة بفرع — اختار الفرع بنفسك أو أضف المنطقة لربطها بفرع.');
        }

        return ['delivery_area_id' => null, 'area' => null, 'location_id' => null, 'delivery_fee' => 0.0, 'source' => 'none'];
    }

    public function fallbackFee(string $locationId): float
    {
        $row = DB::table('settings')->where('key', 'online.delivery_fee')->value('value');
        $fees = is_string($row) ? (json_decode($row, true) ?: []) : [];
        return (float) ($fees[$locationId] ?? 0);
    }

    private function syncLinkedAddresses(DeliveryArea $area): void
    {
        CustomerAddress::where('delivery_area_id', $area->id)->update([
            'area' => $area->name,
            'location_id' => $area->location_id,
        ]);
    }
}
