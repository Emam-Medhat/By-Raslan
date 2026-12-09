@extends('layouts.app')
@section('title','مناطق التوصيل')
@section('page-title','مناطق التوصيل')
@section('page-subtitle','ربط كل منطقة بفرع وتحديد رسوم التوصيل')
@section('page-actions')
<a href="{{ route('delivery-areas.create') }}" class="ds-btn ds-btn-primary"><x-icon name="plus" size="16"/> إضافة منطقة</a>
@endsection
@section('content')
<div class="space-y-5">
    @if(session('status'))<div class="ds-alert ds-alert-success">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="ds-alert ds-alert-danger">{{ $errors->first() }}</div>@endif

    <form method="GET" class="ds-card p-4 grid gap-3 md:grid-cols-4">
        <div><label class="ds-label">بحث</label><input name="q" value="{{ $filters['q'] ?? '' }}" class="ds-input" placeholder="اسم المنطقة"></div>
        <div><label class="ds-label">الفرع</label><select name="location_id" class="ds-input"><option value="">كل الفروع</option>@foreach($locations as $loc)<option value="{{ $loc->id }}" @selected(($filters['location_id'] ?? '')===$loc->id)>{{ $loc->name }}</option>@endforeach</select></div>
        <div><label class="ds-label">الحالة</label><select name="active" class="ds-input"><option value="">الكل</option><option value="1" @selected(($filters['active'] ?? '')==='1')>مفعّل</option><option value="0" @selected(($filters['active'] ?? '')==='0')>معطّل</option></select></div>
        <div class="flex items-end gap-2"><button class="ds-btn ds-btn-secondary">فلترة</button><a href="{{ route('delivery-areas.index') }}" class="ds-btn ds-btn-ghost">مسح</a></div>
    </form>

    <div class="ds-table-wrap">
        <div class="ds-table-scroll">
            <table class="ds-table">
                <thead><tr><th>المنطقة</th><th>الفرع</th><th>رسوم التوصيل</th><th>الحالة</th><th>ترتيب</th><th>إجراءات</th></tr></thead>
                <tbody>
                @forelse($areas as $area)
                    <tr>
                        <td class="font-bold text-primary-800">{{ $area->name }}</td>
                        <td>{{ $area->location?->name ?? $area->location_id }}</td>
                        <td class="num">{{ number_format((float)$area->delivery_fee,2) }} ج.م</td>
                        <td><span class="ds-badge {{ $area->active ? 'ds-badge-success':'ds-badge-danger' }}">{{ $area->active ? 'مفعّل':'معطّل' }}</span></td>
                        <td class="num">{{ $area->sort }}</td>
                        <td>
                            <div class="flex items-center gap-1.5 flex-wrap">
                                <a href="{{ route('delivery-areas.edit',$area) }}" class="ds-btn ds-btn-sm ds-btn-secondary">تعديل</a>
                                <form method="POST" action="{{ route('delivery-areas.toggle',$area) }}" class="inline">@csrf
                                    <button class="ds-btn ds-btn-sm ds-btn-ghost">{{ $area->active ? 'تعطيل':'تفعيل' }}</button>
                                </form>
                                <form method="POST" action="{{ route('delivery-areas.destroy',$area) }}" class="inline" onsubmit="return confirm('حذف المنطقة؟ لن يتم الحذف إذا كانت مرتبطة ببيانات.')">@csrf @method('DELETE')
                                    <button class="ds-btn ds-btn-sm ds-btn-ghost text-red-600">حذف</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6"><x-ui.empty-state icon="map-pin" title="لا توجد مناطق" description="أضف مناطق التوصيل واربطها بالفروع." /></td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
    <div>{{ $areas->links() }}</div>
</div>
@endsection
