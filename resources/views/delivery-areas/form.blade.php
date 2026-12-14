@extends('layouts.app')
@section('title', $area->exists ? 'تعديل منطقة' : 'إضافة منطقة')
@section('page-title', $area->exists ? 'تعديل منطقة التوصيل' : 'إضافة منطقة توصيل')
@section('content')
<div class="max-w-3xl space-y-4">
    @if($errors->any())<div class="ds-alert ds-alert-danger">{{ $errors->first() }}</div>@endif
    <form method="POST" action="{{ $area->exists ? route('delivery-areas.update',$area) : route('delivery-areas.store') }}" class="ds-card p-5 space-y-4">
        @csrf
        @if($area->exists) @method('PUT') @endif
        <div class="grid gap-4 sm:grid-cols-2">
            <div class="sm:col-span-2">
                <label class="ds-label">اسم المنطقة <span class="text-red-500">*</span></label>
                <input name="name" value="{{ old('name',$area->name) }}" class="ds-input" required placeholder="مثال: سموحة">
            </div>
            <div>
                <label class="ds-label">الفرع المسؤول <span class="text-red-500">*</span></label>
                <select name="location_id" class="ds-input" required>
                    <option value="">اختر الفرع</option>
                    @foreach($locations as $loc)
                        <option value="{{ $loc->id }}" @selected(old('location_id',$area->location_id)===$loc->id)>{{ $loc->name }} @unless($loc->active)(معطّل)@endunless</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="ds-label">رسوم التوصيل (ج.م)</label>
                <input type="number" min="0" step="0.01" name="delivery_fee" value="{{ old('delivery_fee',$area->delivery_fee) }}" class="ds-input">
            </div>
            <div>
                <label class="ds-label">الترتيب</label>
                <input type="number" min="0" name="sort" value="{{ old('sort',$area->sort) }}" class="ds-input">
            </div>
            <div class="flex items-center gap-2 pt-7">
                <input type="hidden" name="active" value="0">
                <label class="inline-flex items-center gap-2 text-sm font-semibold text-slate-700"><input type="checkbox" name="active" value="1" @checked(old('active',$area->active))> مفعّلة</label>
            </div>
            <div class="sm:col-span-2">
                <label class="ds-label">ملاحظات داخلية</label>
                <textarea name="notes" rows="3" class="ds-input">{{ old('notes',$area->notes) }}</textarea>
            </div>
        </div>
        <div class="flex items-center gap-2 pt-2 border-t border-slate-100">
            <button class="ds-btn ds-btn-primary">حفظ</button>
            <a href="{{ route('delivery-areas.index') }}" class="ds-btn ds-btn-secondary">رجوع</a>
        </div>
    </form>
</div>
@endsection
