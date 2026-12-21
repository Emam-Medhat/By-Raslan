<?php

namespace App\Modules\Purchasing\Http\Controllers;

use App\Modules\Purchasing\Models\ReceiptLine;
use App\Modules\Purchasing\Models\Supplier;
use App\Modules\Purchasing\Models\SupplierPayment;
use App\Modules\Purchasing\Services\PurchasingService;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class SupplierController
{
    public function __construct(private readonly PurchasingService $purchasing)
    {
    }

    public function index(): View
    {
        $suppliers = Supplier::orderBy('name')->get();

        $balances = [];
        foreach ($suppliers as $supplier) {
            $purchases = (float) ReceiptLine::query()
                ->join('receipts', 'receipts.id', '=', 'receipt_lines.receipt_id')
                ->where('receipts.supplier_id', $supplier->id)
                ->sum(DB::raw('receipt_lines.accepted * receipt_lines.price'));

            $paid = (float) SupplierPayment::where('supplier_id', $supplier->id)->sum('amount');

            $balances[$supplier->id] = [
                'purchases' => $purchases,
                'paid' => $paid,
                'balance' => round($purchases - $paid, 2),
            ];
        }

        return view('purchasing.suppliers.index', compact('suppliers', 'balances'));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^(010|011|012|015)[0-9]{8}$/'],
            'terms' => ['nullable', 'string', 'max:120'],
        ]);

        $supplier = Supplier::create($data + ['active' => true]);

        try { app(AuditService::class)->log('supplier.create', 'suppliers', (string) $supplier->id, null, ['name' => $supplier->name, 'phone' => $supplier->phone]); } catch (\Throwable $e) {}

        return back()->with('status', 'تمت إضافة المورد');
    }

    public function update(Request $request, Supplier $supplier): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^(010|011|012|015)[0-9]{8}$/'],
            'terms' => ['nullable', 'string', 'max:120'],
            'active' => ['nullable', 'boolean'],
        ]);

        $supplier->update([
            'name' => $data['name'],
            'phone' => $data['phone'] ?? null,
            'terms' => $data['terms'] ?? null,
            'active' => $request->boolean('active', $supplier->active),
        ]);

        try { app(AuditService::class)->log('supplier.update', 'suppliers', (string) $supplier->id, null, ['name' => $supplier->name, 'active' => $supplier->active]); } catch (\Throwable $e) {}

        return back()->with('status', 'تم تحديث المورد');
    }

    public function toggle(Supplier $supplier): RedirectResponse
    {
        $supplier->update(['active' => ! $supplier->active]);

        try { app(AuditService::class)->log('supplier.toggle', 'suppliers', (string) $supplier->id, null, ['active' => $supplier->active]); } catch (\Throwable $e) {}

        return back()->with('status', $supplier->active ? 'تم التفعيل' : 'تم التعطيل');
    }

    public function pay(Request $request, Supplier $supplier): RedirectResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'method' => ['required', 'in:cash,bank,check,instapay'],
            'ref' => ['required', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $purchases = (float) ReceiptLine::query()
            ->join('receipts', 'receipts.id', '=', 'receipt_lines.receipt_id')
            ->where('receipts.supplier_id', $supplier->id)
            ->sum(DB::raw('receipt_lines.accepted * receipt_lines.price'));
        $paid = (float) SupplierPayment::where('supplier_id', $supplier->id)->sum('amount');
        $balance = round($purchases - $paid, 2);
        $override = $request->boolean('override', false);

        if ((float) $data['amount'] > $balance && ! $override) {
            return back()->withErrors(['payment' => "لا يمكن دفع أكثر من رصيد المورد (رصيده الحالي {$balance} جنيه) بدون تجاوز."])->withInput();
        }

        try {
            $this->purchasing->paySupplier(
                $request->user(),
                $supplier->id,
                (float) $data['amount'],
                $data['method'],
                $data['ref'],
                $data['note'] ?? null,
            );
        } catch (\RuntimeException $e) {
            return back()->withErrors(['payment' => $e->getMessage()]);
        }

        try { app(\App\Modules\Audit\Services\AuditService::class)->log('supplier.pay', 'suppliers', (string) $supplier->id, null, ['amount' => (float) $data['amount'], 'method' => $data['method']]); } catch (\Throwable $e) {}
        return back()->with('status', 'تم تسجيل الدفعة');
    }
}