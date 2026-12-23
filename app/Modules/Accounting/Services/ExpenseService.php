<?php

namespace App\Modules\Accounting\Services;

use App\Models\User;
use App\Modules\Accounting\Models\Expense;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Sales\Models\Shift;
use Illuminate\Support\Facades\DB;

class ExpenseService
{
    /** أقصى مبلغ يُعتمد تلقائياً دون حاجة لموافقة (حتى للمالك). */
    public const MAX_AUTO_APPROVE = 100000.00;

    public function __construct(private readonly AuditService $audit)
    {
    }
    public function add(User $user, array $data): Expense
    {
        $amount = (float) $data['amount'];

        if ($amount <= 0) {
            throw new \RuntimeException('اكتب مبلغاً صحيحاً');
        }

        $status = 'ok';
        $limit = $user->permissionLimit('acc.post');
        if ($limit !== null && $amount > $limit) {
            $status = 'pending';
        }
        // سقف اعتماد تلقائي صارم: المبالغ الكبيرة تحتاج موافقة صريحة حتى للمالك.
        if ($amount > self::MAX_AUTO_APPROVE) {
            $status = 'pending';
        }

        $shiftId = null;
        if (($data['paid_from'] ?? 'cash') === 'shift') {
            $shift = Shift::where('cashier', $user->id)->where('status', 'open')->lockForUpdate()->first();
            if (! $shift) {
                throw new \RuntimeException('مفيش وردية مفتوحة باسمك');
            }
            if ($shift->location_id !== $data['location_id']) {
                throw new \RuntimeException('مصروف الدرج لازم يكون من فرع الوردية');
            }
            $shiftId = $shift->id;
        }

        $expense = Expense::create([
            'no' => (int) max(5000, (int) Expense::max('no')) + 1,
            'day' => $data['day'] ?? now()->toDateString(),
            'location_id' => $data['location_id'],
            'category_id' => $data['category_id'],
            'amount' => $amount,
            'paid_from' => $data['paid_from'] ?? 'cash',
            'shift_id' => $shiftId,
            'note' => $data['note'] ?? null,
            'photo' => $data['photo'] ?? null,
            'status' => $status,
            'by' => $user->id,
            'at' => now(),
        ]);

        $this->audit->log('expense.add', 'expenses', (string) $expense->id, null, ['amount' => $expense->amount, 'status' => $status]);

        return $expense;
    }

    /** رصيد النقدية المتاح في موقع (مغلقات + وروديّة مفتوحة). */
    private function availableCash(string $locationId): float
    {
        $closed = (float) Shift::where('location_id', $locationId)->where('status', 'closed')
            ->sum(DB::raw('COALESCE(counted_cash,0) - COALESCE(expenses_total,0)'));
        $open = (float) Shift::where('location_id', $locationId)->where('status', 'open')
            ->sum(DB::raw('COALESCE(opening_cash,0) + COALESCE(counted_cash,0) - COALESCE(expenses_total,0)'));
        return round($closed + $open, 2);
    }

    public function decide(User $user, Expense $expense, bool $approve, ?string $note): void
    {
        if ($expense->status !== 'pending') {
            throw new \RuntimeException('المصروف ده مش مستني موافقة');
        }

        // Creator cannot approve their own expense (no self-approval).
        if ((string) $expense->by === (string) $user->id) {
            throw new \RuntimeException('لا يمكن اعتماد مصروف أنشأه نفس الشخص');
        }

        $limit = $user->permissionLimit('acc.approve');
        if ($approve && $limit !== null && (float) $expense->amount > $limit) {
            throw new \RuntimeException('المبلغ أكبر من حد موافقتك');
        }

        if ($approve) {
            // فحص رصيد النقدية فقط عند السداد من خزنة الوردية، حيث يُ tracked الرصيد هناك.
            if (($expense->paid_from ?? 'cash') === 'shift') {
                $available = $this->availableCash($expense->location_id);
                if ((float) $expense->amount > $available) {
                    throw new \RuntimeException('رصيد النقدية في هذا الفرع غير كافٍ لتغطية المصروف');
                }
            }
        }

        $expense->update([
            'status' => $approve ? 'ok' : 'rejected',
            'decided_by' => $user->id,
            'decided_at' => now(),
            'decision_note' => $note,
        ]);

        $this->audit->log('expense.decide', 'expenses', (string) $expense->id, null, ['approve' => $approve, 'amount' => (float) $expense->amount]);
    }
}