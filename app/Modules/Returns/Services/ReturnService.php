<?php

namespace App\Modules\Returns\Services;

use App\Modules\Inventory\Models\Box;
use App\Modules\Inventory\Models\StockMove;
use App\Modules\Returns\Models\SalesReturn;
use App\Modules\Returns\Models\SalesReturnLine;
use App\Modules\Sales\Models\Sale;
use App\Modules\Sales\Models\Shift;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ReturnService
{
    /**
     * @param array<int,array{sale_line_id?:int,line_ids?:array,destination?:string,location_id?:string}> $selections
     */
    public function request(Sale $sale, ?string $reason, ?string $by, array $selections = []): SalesReturn
    {
        return DB::transaction(function () use ($sale, $reason, $by, $selections) {
            $sale->loadMissing('lines');
            if ($selections === []) {
                foreach ($sale->lines as $l) {
                    $selections[] = ['sale_line_id' => $l->id, 'destination' => 'stock', 'location_id' => $sale->location_id];
                }
            }

            $selectedIds = collect($selections)->pluck('sale_line_id')->map(fn ($v) => (int) $v)->filter()->values()->all();
            if ($selectedIds === []) throw new \RuntimeException('اختر صنفًا أو طبقًا واحدًا على الأقل للإرجاع.');
            if (count($selectedIds) !== count(array_unique($selectedIds))) {
                throw new \RuntimeException('تم اختيار نفس الصنف أكثر من مرة.');
            }

            $lines = $sale->lines->whereIn('id', $selectedIds)->keyBy('id');
            if ($lines->count() !== count($selectedIds)) {
                throw new \RuntimeException('بعض الأصناف المختارة لا تتبع الفاتورة.');
            }

            $already = SalesReturnLine::whereIn('sale_line_id', $selectedIds)
                ->whereHas('salesReturn', fn ($q) => $q->whereIn('status', ['pending', 'approved']))
                ->exists();
            if ($already) throw new \RuntimeException('بعض الأصناف المختارة تم إرجاعها بالفعل أو قيد مراجعة.');

            $destinations = collect($selections)->pluck('destination')->filter()->unique()->values();
            $destination = $destinations->count() === 1 ? $destinations->first() : 'mixed';
            $destLoc = collect($selections)->pluck('location_id')->filter()->first() ?: $sale->location_id;

            $payload = [
                'no' => (int) max(8000, (int) SalesReturn::max('no')) + 1,
                'sale_id' => $sale->id,
                'location_id' => $sale->location_id,
                'status' => 'pending',
                'reason' => $reason,
                'by' => $by,
                'at' => now(),
                'subtotal' => 0,
                'total' => 0,
            ];
            $cols = Schema::getColumnListing('sales_returns');
            if (in_array('destination', $cols, true)) $payload['destination'] = $destination;
            if (in_array('destination_location_id', $cols, true)) $payload['destination_location_id'] = $destLoc;
            if (in_array('refund_method', $cols, true)) $payload['refund_method'] = 'cash';
            $return = SalesReturn::create(array_intersect_key($payload, array_flip($cols)));

            $sub = 0.0;
            foreach ($selections as $sel) {
                $line = $lines->get((int) ($sel['sale_line_id'] ?? 0));
                if (! $line) continue;
                $dest = in_array($sel['destination'] ?? 'stock', ['stock', 'waste', 'donation', 'donated'], true) ? $sel['destination'] : 'stock';
                if ($dest === 'donated') $dest = 'donation';
                $lineLocation = $sel['location_id'] ?? $sale->location_id;
                $linePayload = [
                    'return_id' => $return->id,
                    'sale_line_id' => $line->id,
                    'item_id' => $line->item_id,
                    'box_sn' => $line->box_sn,
                    'qty' => $line->qty,
                    'unit_price' => $line->unit_price,
                    'total' => $line->total,
                ];
                $lineCols = Schema::getColumnListing('sales_return_lines');
                if (in_array('destination', $lineCols, true)) $linePayload['destination'] = $dest;
                if (in_array('destination_location_id', $lineCols, true)) $linePayload['destination_location_id'] = $lineLocation;
                SalesReturnLine::create(array_intersect_key($linePayload, array_flip($lineCols)));
                $sub += (float) $line->total;
            }
            $sub = round($sub, 2);

            // الاسترداد يتناسب مع المبلغ المدفوع فعلياً (بعد الخصم)، لا الإجمالى قبل الخصم.
            $saleSubtotal = (float) ($sale->subtotal ?? 0);
            $salePaid = (float) ($sale->paid_cash ?? 0) + (float) ($sale->paid_card ?? 0) - (float) ($sale->change ?? 0);
            if ($salePaid <= 0) {
                $salePaid = (float) ($sale->total ?? 0);
            }
            $refund = $saleSubtotal > 0 ? round(($sub / $saleSubtotal) * $salePaid, 2) : $sub;

            $updates = ['subtotal' => $sub, 'total' => $sub];
            $cols = Schema::getColumnListing('sales_returns');
            if (in_array('refund_amount', $cols, true)) {
                $method = $return->refund_method ?? 'cash';
                $updates['refund_amount'] = $method === 'none' ? 0.0 : $refund;
            }
            $return->update(array_intersect_key($updates, array_flip($cols)));
            return $return->fresh(['lines']);
        });
    }

    public function approve(SalesReturn $return, ?string $by): void
    {
        DB::transaction(function () use ($return, $by) {
            $return = SalesReturn::where('id', $return->id)->lockForUpdate()->with('lines')->firstOrFail();
            if ($return->status !== 'pending') throw new \RuntimeException('المرتجع ده مش مستني موافقة');

            $shiftId = null;
            if ($by) {
                $shiftId = Shift::where(function ($q) use ($by) {
                    $q->where('cashier', $by)->orWhere('open_cashier', $by);
                })->where('location_id', $return->location_id)->where('status', 'open')->value('id');
            }

            foreach ($return->lines as $line) {
                $dest = $line->destination ?: ($return->destination ?: 'stock');
                if ($dest === 'donated') $dest = 'donation';
                if ($dest === 'mixed') $dest = 'stock';
                $destLocation = $line->destination_location_id ?: $return->destination_location_id ?: $return->location_id;

                if ($line->box_sn !== null) {
                    $box = Box::where('sn', $line->box_sn)->lockForUpdate()->first();
                    if (! $box) continue;
                    $this->applyBoxDestination($box, $dest, $return, $by, $destLocation, $shiftId);
                } else {
                    $kind = $dest === 'waste' ? 'waste' : ($dest === 'donation' ? 'donate' : 'return');
                    $loc = $dest === 'donation' ? 'donate' : $destLocation;
                    $qty = $dest === 'waste' ? 0 : abs((float) $line->qty);
                    StockMove::create([
                        'item_id' => $line->item_id, 'location_id' => $loc, 'qty' => $qty,
                        'kind' => $kind, 'reason' => $return->reason ?: 'مرتجع #' . $return->no,
                        'ref' => 'R' . $return->no, 'by' => $by, 'shift_id' => $shiftId,
                    ]);
                }
            }

            $updates = ['status' => 'approved', 'decided_by' => $by, 'decided_at' => now()];
            $cols = Schema::getColumnListing('sales_returns');
            if (in_array('shift_id', $cols, true)) $updates['shift_id'] = $shiftId;
            // لا يتم overwriting refund_amount إذا تم حسابه بالفعل في مرحلة الإنشاء
            $method = $return->refund_method ?? 'cash';
            $refund = (float) ($return->refund_amount ?? 0);
            if (in_array('refund_amount', $cols, true) && empty($return->refund_amount)) {
                $refund = $method === 'none' ? 0.0 : (float) $return->total;
                $updates['refund_amount'] = $refund;
            }
            $return->update(array_intersect_key($updates, array_flip($cols)));

            // Record cash refund in shift ledger for expected cash calculation
            if ($refund > 0 && $method === 'cash' && $shiftId && Schema::hasColumn('shifts','cash_ledger')) {
                $shift = Shift::where('id', $shiftId)->lockForUpdate()->first();
                if ($shift) {
                    $ledger = is_array($shift->cash_ledger) ? $shift->cash_ledger : [];
                    $ledger[] = ['type'=>'return_refund','amount'=>round($refund,2),'method'=>'cash','ref'=>$return->id,'at'=>now()->toIso8601String()];
                    $shift->update(['cash_ledger' => $ledger]);
                }
            }
        });
    }

    private function applyBoxDestination(Box $box, string $dest, SalesReturn $return, ?string $by, string $locationId, ?int $shiftId): void
    {
        if ($dest === 'stock') {
            $box->update(['status' => 'stock', 'location_id' => $locationId, 'sale_id' => null, 'sold_at' => null, 'returned_at' => now()]);
            StockMove::create([
                'item_id' => $box->item_id, 'location_id' => $locationId,
                'qty' => abs((float) ($box->weight ?? $box->remaining ?? 0)),
                'kind' => 'return', 'ref' => 'R' . $return->no, 'box_sn' => $box->sn,
                'by' => $by, 'shift_id' => $shiftId,
            ]);
            return;
        }

        if ($dest === 'waste') {
            $box->update(['status' => 'waste', 'location_id' => $locationId, 'returned_at' => now()]);
            StockMove::create([
                'item_id' => $box->item_id, 'location_id' => $locationId, 'qty' => 0,
                'kind' => 'waste', 'reason' => $return->reason ?: 'مرتجع هالك',
                'ref' => 'R' . $return->no, 'box_sn' => $box->sn, 'by' => $by, 'shift_id' => $shiftId,
            ]);
            return;
        }

        $box->update(['status' => 'donated', 'location_id' => 'donate', 'returned_at' => now()]);
        StockMove::create([
            'item_id' => $box->item_id, 'location_id' => 'donate',
            'qty' => abs((float) ($box->weight ?? $box->remaining ?? 0)),
            'kind' => 'donate', 'reason' => $return->reason ?: 'مرتجع تبرع',
            'ref' => 'R' . $return->no, 'box_sn' => $box->sn, 'by' => $by, 'shift_id' => $shiftId,
        ]);
    }

    public function reject(SalesReturn $return, ?string $by): void
    {
        if ($return->status !== 'pending') throw new \RuntimeException('المرتجع ده مش مستني موافقة');
        $return->update(['status' => 'rejected', 'decided_by' => $by, 'decided_at' => now()]);
    }
}
