@extends('layouts.app')
@php $date = $reservation->reservation_date?->toDateString() ?? $reservation->scheduled_for?->toDateString(); @endphp
@section('title','حجز #'.($reservation->no ?? $reservation->id))
@section('page-title','حجز #'.($reservation->no ?? $reservation->id))
@section('page-actions')
@if(in_array($reservation->status,['pending','confirmed']))
<a href="{{ route('reservations.edit',$reservation) }}" class="ds-btn ds-btn-secondary">تعديل</a>
@endif
<a href="{{ route('reservations.index') }}" class="ds-btn ds-btn-ghost">رجوع</a>
@endsection
@section('content')
<div class="space-y-4">
    @if(session('status'))<div class="ds-alert ds-alert-success">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="ds-alert ds-alert-danger">{{ $errors->first() }}</div>@endif

    <div class="ds-card p-5 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        <div><div class="text-xs text-slate-500">العميل</div><div class="font-bold">{{ $reservation->customer_name ?? $reservation->customer?->name }}</div><div class="text-sm" dir="ltr">{{ $reservation->customer_phone ?? $reservation->customer?->phone }}</div></div>
        <div><div class="text-xs text-slate-500">العنوان</div><div class="font-semibold">{{ $reservation->customer_address ?? $reservation->customer?->address }}</div><div class="text-sm text-slate-500">{{ $reservation->area ?? $reservation->deliveryArea?->name }}</div></div>
        <div><div class="text-xs text-slate-500">الفرع</div><div class="font-bold">{{ $reservation->location?->name ?? $reservation->location_id }}</div></div>
        <div><div class="text-xs text-slate-500">تاريخ الحجز</div><div class="font-bold">{{ $date }}</div></div>
        <div><div class="text-xs text-slate-500">الحالة</div><div><span class="ds-badge {{ $reservation->status==='converted'?'ds-badge-success':($reservation->status==='cancelled'?'ds-badge-danger':($reservation->status==='confirmed'?'ds-badge-accent':'ds-badge-warning')) }}">{{ ['pending'=>'معلق','confirmed'=>'مؤكد','converted'=>'اتحول لأوردر','cancelled'=>'ملغي'][$reservation->status] ?? $reservation->status }}</span></div></div>
        <div><div class="text-xs text-slate-500">الدفع / التوصيل</div><div class="font-bold">{{ $reservation->pay_method ?? 'cash' }} — {{ number_format((float)($reservation->delivery_fee ?? 0),2) }} ج.م</div></div>
        @if($reservation->note || $reservation->notes)
        <div class="sm:col-span-2 lg:col-span-3"><div class="text-xs text-slate-500">ملاحظات</div><div>{{ $reservation->note ?? $reservation->notes }}</div></div>
        @endif
        @if($reservation->converted_order_id || $reservation->online_order_id)
        <div class="sm:col-span-2 lg:col-span-3"><div class="text-xs text-slate-500">الأوردر الناتج</div><a class="ds-link font-bold" href="{{ route('orders.show', $reservation->converted_order_id ?? $reservation->online_order_id) }}">#{{ ($reservation->convertedOrder ?? $reservation->onlineOrder)?->no }}</a></div>
        @endif
    </div>

    <div class="ds-card p-5">
        <h3 class="font-bold mb-3">الأصناف</h3>
        <div class="ds-table-wrap"><div class="ds-table-scroll"><table class="ds-table"><thead><tr><th>الصنف</th><th>الكمية</th><th>ملاحظة</th></tr></thead><tbody>
            @foreach($reservation->lines as $line)
                <tr><td>{{ $line->item?->name }}</td><td class="num">{{ number_format((float)$line->qty,3) }}</td><td>{{ $line->note ?? '—' }}</td></tr>
            @endforeach
        </tbody></table></div></div>
    </div>

    @if(in_array($reservation->status,['pending','confirmed']))
    <div class="flex gap-2 flex-wrap">
        <form method="POST" action="{{ route('reservations.confirm',$reservation) }}" onsubmit="return confirm('تأكيد الحجز #{{ $reservation->no ?? $reservation->id }}؟');">
            @csrf
            <button class="ds-btn ds-btn-secondary" onclick="this.disabled=true; this.innerText='جارٍ التأكيد...';">تأكيد</button>
        </form>
        <form method="POST" action="{{ route('reservations.convert',$reservation) }}" onsubmit="return confirm('تحويل الحجز #{{ $reservation->no ?? $reservation->id }} إلى أوردر؟');">
            @csrf
            <button class="ds-btn ds-btn-primary" onclick="this.disabled=true; this.innerText='جارٍ التحويل...';">تحويل لأوردر</button>
        </form>
        <form method="POST" action="{{ route('reservations.cancel',$reservation) }}" onsubmit="return confirm('إلغاء الحجز #{{ $reservation->no ?? $reservation->id }}؟');">
            @csrf
            <button class="ds-btn ds-btn-danger" onclick="this.disabled=true; this.innerText='جارٍ الإلغاء...';">إلغاء</button>
        </form>
    </div>
    @elseif(in_array($reservation->status,['converted','cancelled']))
    <div class="text-xs text-slate-400 mt-3">لا توجد إجراءات متاحة على هذه الحالة.</div>
    @endif
</div>
@endsection
