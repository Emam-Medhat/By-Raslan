<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Accounting\Models\Expense;
use App\Modules\Accounting\Models\ExpenseCategory;
use App\Modules\Accounting\Services\ExpenseService;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Organization\Models\Location;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ExpenseController
{
    public function __construct(private readonly ExpenseService $expenses)
    {
    }

    public function index(Request $request): View
    {
        $filters = $request->only(['status', 'category_id', 'location_id', 'date_from', 'date_to']);
        $q = Expense::with('category')->orderByDesc('id');
        if ($request->filled('status')) $q->where('status', $request->string('status')->toString());
        if ($request->filled('category_id')) $q->where('category_id', $request->input('category_id'));
        if ($request->filled('location_id')) $q->where('location_id', $request->input('location_id'));
        if ($request->filled('date_from')) $q->whereDate('day', '>=', $request->input('date_from'));
        if ($request->filled('date_to')) $q->whereDate('day', '<=', $request->input('date_to'));

        $expenses = $q->paginate(20)->withQueryString();
        $categories = ExpenseCategory::where('active', true)->orderBy('name')->get();
        $locations = Location::orderBy('name')->get();

        return view('accounts.expenses.index', compact('expenses', 'categories', 'locations', 'filters'));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'location_id' => ['required', 'exists:locations,id'],
            'category_id' => ['required', 'exists:expense_categories,id'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'paid_from' => ['required', 'in:cash,bank,shift'],
            'note' => ['nullable', 'string', 'max:255'],
            'day' => ['nullable', 'date'],
        ]);

        try {
            $expense = $this->expenses->add($request->user(), $data);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['expense' => $e->getMessage()]);
        }

        $msg = $expense->status === 'pending'
            ? 'تم تسجيل المصروف وهو في انتظار الاعتماد (المبلغ أكبر من السقف التلقائي).'
            : 'تم تسجيل المصروف واعتماده.';
        try { app(AuditService::class)->log('expense.create', 'expenses', (string) $expense->id, null, ['amount' => $expense->amount, 'status' => $expense->status]); } catch (\Throwable $e) {}
        return back()->with('status', $msg);
    }

    public function decide(Request $request, Expense $expense): RedirectResponse
    {
        $data = $request->validate([
            'approve' => ['required', 'boolean'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $this->expenses->decide($request->user(), $expense, $request->boolean('approve'), $data['note'] ?? null);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['expense' => $e->getMessage()]);
        }

        try { app(AuditService::class)->log('expense.decide', 'expenses', (string) $expense->id, null, ['approve' => $request->boolean('approve'), 'amount' => (float) $expense->amount]); } catch (\Throwable $e) {}

        return back()->with('status', 'تم تحديث المصروف');
    }

    public function storeCategory(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        ExpenseCategory::firstOrCreate(['name' => trim($data['name'])], ['active' => true]);
        return back()->with('status', 'تمت إضافة بند المصروف');
    }

    public function updateCategory(Request $request, ExpenseCategory $category): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $category->update(['name' => trim($data['name'])]);
        return back()->with('status', 'تم تعديل بند المصروف');
    }

    public function destroyCategory(ExpenseCategory $category): RedirectResponse
    {
        if ($category->expenses()->exists()) {
            $category->update(['active' => false]);
            return back()->with('status', 'تم إيقاف بند المصروف لأنه مستخدم في مصروفات سابقة');
        }
        $category->delete();
        return back()->with('status', 'تم حذف بند المصروف');
    }
}