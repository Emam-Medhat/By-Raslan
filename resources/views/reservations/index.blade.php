@extends('layouts.app')
@section('title','الحجوزات')
@section('page-title','الحجوزات')
@section('page-subtitle','إدارة الحجوزات وربطها بالمناطق والفروع وتحويلها لأوردرات')
@section('page-actions')
<a href="{{ route('reservations.create') }}" class="ds-btn ds-btn-primary"><x-icon name="plus" size="16"/> حجز جديد</a>
<a href="{{ route('reports.factory-reservations') }}" class="ds-btn ds-btn-secondary"><x-icon name="factory" size="16"/> تقرير المصنع</a>
@endsection
@section('content')
<div class="space-y-4">
    @if(session('status'))<div class="ds-alert ds-alert-success">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="ds-alert ds-alert-danger">{{ $errors->first() }}</div>@endif

    <form method="GET" class="ds-card p-4 grid gap-3 md:grid-cols-4">
        <div><label class="ds-label">التاريخ</label><input type="date" name="date" value="{{ request('date') }}" class="ds-input"></div>
        <div><label class="ds-label">الحالة</label>
            <select name="status" class="ds-input">
                <option value="">الكل</option>
                @foreach(['pending'=>'معلق','confirmed'=>'مؤكد','converted'=>'اتحول لأوردر','cancelled'=>'ملغي'] as $k=>$v)
                    <option value="{{ $k }}" @selected(request('status')===$k)>{{ $v }}</option>
                @endforeach
            </select>
        </div>
        <div><label class="ds-label">الفرع</label><select name="location_id" class="ds-input"><option value="">كل الفروع</option>@foreach($branches as $b)<option value="{{ $b->id }}" @selected(request('location_id')===$b->id)>{{ $b->name }}</option>@endforeach</select></div>
        <div class="flex items-end gap-2"><button class="ds-btn ds-btn-secondary">فلترة</button><a href="{{ route('reservations.index') }}" class="ds-btn ds-btn-ghost">مسح</a></div>
    </form>

    <div class="ds-table-wrap"><div class="ds-table-scroll">
        <table class="ds-table">
            <thead><tr><th>#</th><th>التاريخ</th><th>العميل</th><th>المنطقة/الفرع</th><th>الحالة</th><th>الأوردر</th><th>إجراءات</th></tr></thead>
            <tbody>
            @forelse($reservations as $r)
                @php $date = $r->reservation_date?->toDateString() ?? $r->scheduled_for?->toDateString(); @endphp
                <tr>
                    <td class="num font-bold">{{ $r->no ?? $r->id }}</td>
                    <td>{{ $date }}</td>
                    <td><div class="font-semibold">{{ $r->customer_name ?? $r->customer?->name }}</div><div class="text-xs text-slate-500" dir="ltr">{{ $r->customer_phone ?? $r->customer?->phone }}</div></td>
                    <td><div>{{ $r->area ?? $r->deliveryArea?->name ?? '—' }}</div><div class="text-xs text-slate-500">{{ $r->location?->name ?? $r->location_id }}</div></td>
                    <td>
                        <span class="ds-badge {{ $r->status==='converted'?'ds-badge-success':($r->status==='cancelled'?'ds-badge-danger':($r->status==='confirmed'?'ds-badge-accent':'ds-badge-warning')) }}">
                            {{ ['pending'=>'معلق','confirmed'=>'مؤكد','converted'=>'اتحول لأوردر','cancelled'=>'ملغي'][$r->status] ?? $r->status }}
                        </span>
                    </td>
                    <td>@if($r->convertedOrder || $r->onlineOrder)<a href="{{ route('orders.show', $r->converted_order_id ?? $r->online_order_id) }}" class="ds-link">#{{ ($r->convertedOrder ?? $r->onlineOrder)?->no }}</a>@else — @endif</td>
                    <td>
                        <div class="flex gap-1.5 flex-wrap">
                            <a href="{{ route('reservations.show',$r) }}" class="ds-btn ds-btn-sm ds-btn-secondary">فتح</a>
                            @if(in_array($r->status,['pending','confirmed']))
                                <a href="{{ route('reservations.edit',$r) }}" class="ds-btn ds-btn-sm ds-btn-ghost">تعديل</a>
                            @endif
                        </div>
                    </td>
                </tr>
            @empty
                <tr><td colspan="7"><x-ui.empty-state icon="calendar-clock" title="لا توجد حجوزات" description="أنشئ حجزًا جديدًا وسيتم ربطه بالمنطقة والفرع." /></td></tr>
            @endforelse
            </tbody>
        </table>
    </div></div>
    <div>{{ $reservations->links() }}</div>
</div>
@endsection
