<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Modules\Catalog\Models\Item;
use App\Modules\Inventory\Services\StockService;
use App\Modules\Organization\Models\Location;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class StockController
{
    public function __construct(private readonly StockService $stock)
    {
    }

    public function index(Request $request): View
    {
        $all = $this->stock->balance();
        $page = max(1, (int) $request->input('page', 1));
        $perPage = 50;
        $balances = new \Illuminate\Pagination\LengthAwarePaginator(
            $all->slice(($page - 1) * $perPage, $perPage)->values(),
            $all->count(),
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()]
        );
        $items = Item::whereIn('id', $all->pluck('item_id')->unique())->get()->keyBy('id');
        $locations = Location::all()->keyBy('id');

        return view('stock.index', compact('balances', 'items', 'locations'));
    }

    public function adjust(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'item_id' => ['required', 'exists:items,id'],
            'location_id' => ['required', 'exists:locations,id'],
            'qty' => ['required', 'numeric'],
            'override' => ['sometimes', 'boolean'],
            'note' => ['nullable', 'string', 'max:255'],
        ], [
            'item_id.required' => 'اختر الصنف.',
            'item_id.exists' => 'الصنف المختار غير موجود.',
            'location_id.required' => 'اختر الموقع.',
            'location_id.exists' => 'الموقع المختار غير موجود.',
            'qty.required' => 'أدخل الكمية (موجبة للإضافة، سالبة للخصم).',
            'qty.numeric' => 'الكمية يجب أن تكون رقمًا.',
            'note.max' => 'السبب أطول من المسموح (255 حرف).',
        ], [
            'item_id' => 'الصنف',
            'location_id' => 'الموقع',
            'qty' => 'الكمية',
            'note' => 'السبب',
        ]);

        $qty = (float) $data['qty'];
        $note = trim((string) ($data['note'] ?? ''));
        $override = $request->boolean('override', false);

        if ($qty < 0) {
            $row = $this->stock->balance($data['location_id'])->where('item_id', $data['item_id'])->first();
            $balance = $row ? (float) $row['qty'] : 0;
            if ($balance + $qty < 0 && ! $override) {
                return back()->withErrors(['qty' => "الرصيد المتاح لهذا الصنف في الموقع هو {$balance} فقط؛ لا يمكن خصم أكثر من المتاح بدون تجاوز."])->withInput();
            }
        }

        $this->stock->adjust(
            (int) $data['item_id'],
            $data['location_id'],
            $qty,
            $note,
            auth()->id(),
        );

        try { app(\App\Modules\Audit\Services\AuditService::class)->log('stock.adjust', 'stock_moves', (string) $data["item_id"], null, ['location_id' => $data['location_id'], 'qty' => $qty, 'override' => $override, 'note' => $note]); } catch (\Throwable $e) {}
        return back()->with('status', 'تم تسجيل التسوية');
    }

    public function disposePage(): View
    {
        $locations = Location::whereIn('type', ['dark', 'shop', 'warehouse'])->orderBy('name')->get();

        return view('stock.dispose', compact('locations'));
    }

    public function export(StockService $stock)
    {
        $filename = 'stock-'.now()->format('Y-m-d').'.csv';
        $balances = $stock->balance();
        $items = Item::whereIn('id', $balances->pluck('item_id')->unique())->get()->keyBy('id');
        $locations = Location::all()->keyBy('id');

        return response()->streamDownload(function () use ($balances, $items, $locations) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['الصنف', 'الموقع', 'الرصيد']);
            foreach ($balances as $b) {
                fputcsv($out, [
                    $items[$b['item_id']]->name ?? $b['item_id'],
                    $locations[$b['location_id']]->name ?? $b['location_id'],
                    $b['qty'],
                ]);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function dispose(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'location_id' => ['required', 'exists:locations,id'],
            'kind' => ['required', 'in:waste,donate'],
            'boxes' => ['required', 'string'],
            'reason' => ['required', 'string', 'min:2', 'max:255'],
        ]);

        $permission = $data['kind'] === 'waste' ? 'stock.waste' : 'stock.donate';
        abort_unless($request->user()->hasPermission($permission), 403, 'لا تملك الصلاحية');

        $sns = array_values(array_filter(array_map('intval', preg_split('/[\s,،]+/u', $data['boxes'], -1, PREG_SPLIT_NO_EMPTY) ?: [])));

        try {
            $count = $this->stock->disposeBoxes($data['location_id'], $data['kind'], $sns, $data['reason'], auth()->id());
        } catch (\RuntimeException $e) {
            return back()->withErrors(['boxes' => $e->getMessage()]);
        }

        return back()->with('status', "تم تنفيذ العملية على {$count} علبة");
    }
}