@extends('layouts.app')
@section('title','تقرير المصنع')
@section('page-title','تقرير المصنع — الحجوزات')
@section('page-subtitle','تجميع كميات الحجوزات حسب الصنف ليوم محدد')
@section('content')
<div class="space-y-4">
    <form method="GET" class="ds-card p-4 flex gap-3 items-end flex-wrap">
        <div><label class="ds-label">تاريخ التقرير</label><input type="date" name="date" value="{{ $report['date'] }}" class="ds-input"></div>
        <button class="ds-btn ds-btn-secondary">عرض</button>
        @if($generated)<div class="text-xs text-slate-500">آخر توليد: {{ $generated['generated_at'] }}</div>@endif
    </form>

    <div class="ds-card p-5">
        <h3 class="font-bold mb-3">ملخص الأصناف</h3>
        <div class="ds-table-wrap"><div class="ds-table-scroll"><table class="ds-table">
            <thead><tr><th>الصنف</th><th>إجمالي الكمية</th><th>عدد الحجوزات</th><th>الفروع</th></tr></thead>
            <tbody>
            @forelse($report['items'] as $row)
                <tr>
                    <td class="font-semibold">{{ $row['name'] }}</td>
                    <td class="num font-bold">{{ number_format($row['total_qty'],3) }} {{ $row['unit'] }}</td>
                    <td class="num">{{ $row['reservations'] }}</td>
                    <td class="text-xs">@foreach($row['branches'] as $b=>$q)<div>{{ $b }}: {{ number_format($q,3) }}</div>@endforeach</td>
                </tr>
            @empty
                <tr><td colspan="4" class="ds-empty">لا توجد حجوزات لهذا اليوم</td></tr>
            @endforelse
            </tbody>
            @if(!empty($report['items']))
            <tfoot><tr><th>الإجمالي</th><th class="num">{{ number_format($report['total_qty'],3) }}</th><th colspan="2"></th></tr></tfoot>
            @endif
        </table></div></div>
    </div>

    <div class="ds-card p-5">
        <h3 class="font-bold mb-3">تفاصيل الحجوزات</h3>
        <div class="ds-table-wrap"><div class="ds-table-scroll"><table class="ds-table">
            <thead><tr><th>#</th><th>العميل</th><th>الفرع</th><th>الحالة</th><th>الأصناف</th><th>ملاحظات</th></tr></thead>
            <tbody>
            @forelse($report['reservations'] as $r)
                <tr>
                    <td>{{ $r->no ?? $r->id }}</td>
                    <td>{{ $r->customer_name ?? $r->customer?->name }}</td>
                    <td>{{ $r->location?->name ?? $r->location_id }}</td>
                    <td>{{ $r->status }}</td>
                    <td class="text-xs">@foreach($r->lines as $l)<div>{{ $l->item?->name }} — {{ number_format((float)$l->qty,3) }}</div>@endforeach</td>
                    <td>{{ $r->note ?? $r->notes ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="ds-empty">لا توجد حجوزات</td></tr>
            @endforelse
            </tbody>
        </table></div></div>
    </div>
</div>
@endsection
