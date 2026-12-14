@extends('layouts.app')

@section('title', 'أمر توريد #'.$order->no)
@section('page-title', 'أمر التوريد #'.$order->no)

@section('content')
<div class="space-y-4">
    <div class="ds-card p-5 grid gap-2 sm:grid-cols-4">
        <div><div class="text-xs text-slate-500">المورد</div><div class="font-semibold">{{ $order->supplier?->name }}</div></div>
        <div><div class="text-xs text-slate-500">الحالة</div><div class="font-semibold">{{ $order->status }}</div></div>
        <div><div class="text-xs text-slate-500">المتوقع</div><div class="font-semibold">{{ $order->expected ?? '—' }}</div></div>
        <div><div class="text-xs text-slate-500">ملاحظة</div><div class="font-semibold">{{ $order->note ?? '—' }}</div></div>
    </div>

    @if (session('override_violations'))
        <div class="bg-amber-50 border border-amber-200 rounded-xl p-4 space-y-2">
            <div class="font-bold text-amber-800">مخالفات تحتاج تجاوز</div>
            @foreach (session('override_violations', []) as $v)<div class="text-sm text-amber-800">• {{ $v }}</div>@endforeach
            <form method="POST" action="{{ route('purchasing.requestOverride', $order) }}" class="space-y-2 mt-2">
                @csrf
                @foreach (session('override_violations', []) as $v)<input type="hidden" name="violations[]" value="{{ $v }}">@endforeach
                <input type="hidden" name="value" value="{{ session('override_value', 0) }}">
                <label class="block text-sm">سبب طلب التجاوز<input name="reason" required minlength="5" class="mt-1 w-full ds-input"></label>
                <div class="flex gap-2">
                    <button class="ds-btn bg-amber-600 text-white hover:bg-amber-700 rounded-lg px-4 py-2 font-bold">اطلب تجاوز</button>
                    <a href="{{ route('purchasing.receive.page', $order) }}" class="ds-btn ds-btn-secondary">فتح صفحة الاستلام</a>
                </div>
            </form>
        </div>
    @endif

    @if (in_array($order->status, ['open', 'partial']))
        @can('purchase.edit')
            <div class="ds-card p-5 flex items-center justify-between gap-3">
                <div>
                    <div class="font-semibold">استلام البضاعة</div>
                    <div class="text-sm text-slate-500">استخدم صفحة الاستلام لإدخال الأوزان وفحص الجودة وطلب/استخدام التجاوز عند الحاجة.</div>
                </div>
                <a href="{{ route('purchasing.receive.page', $order) }}" class="ds-btn ds-btn-accent">فتح صفحة الاستلام</a>
            </div>
        @endcan
    @endif

    <div class="ds-card overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-slate-50/80 text-slate-500"><tr><th class="text-right px-4 py-3">الصنف</th><th class="text-right px-4 py-3">الكمية</th><th class="text-right px-4 py-3">المستلم</th><th class="text-right px-4 py-3">السعر</th><th class="text-right px-4 py-3">الإجمالي</th></tr></thead>
            <tbody class="divide-y divide-slate-100">
                @php($poTotal = 0)
                @foreach ($order->lines as $line)
                    @php($lineTotal = (float) $line->qty * (float) $line->price)
                    @php($poTotal += $lineTotal)
                    <tr>
                        <td class="px-4 py-3">{{ $line->item?->name }}</td>
                        <td class="px-4 py-3 num">{{ $line->qty }}</td>
                        <td class="px-4 py-3 num">{{ $line->received }}</td>
                        <td class="px-4 py-3 num">{{ number_format((float) $line->price, 2) }}</td>
                        <td class="px-4 py-3 num">{{ number_format($lineTotal, 2) }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot><tr class="font-bold"><td colspan="4" class="px-4 py-3">إجمالي الأمر</td><td class="px-4 py-3 num">{{ number_format($poTotal, 2) }}</td></tr></tfoot>
        </table>
    </div>

    <div class="ds-card p-5">
        @if (in_array($order->status, ['open', 'partial']))
            @can('purchase.edit')
                <form method="POST" action="{{ route('purchasing.cancel', $order) }}">
                    @csrf
                    <button class="text-rose-600 underline text-sm">إلغاء أمر التوريد</button>
                </form>
            @endcan
        @endif
    </div>
</div>
@endsection