@extends('layouts.app')

@section('title', 'تعديل العائلة')
@section('page-title', 'تعديل العائلة')

@section('content')
<div class="max-w-xl bg-white border border-slate-200 rounded-2xl p-6">
    <form method="POST" action="{{ route('families.update', $family) }}" class="space-y-4">
        @csrf
        @method('PUT')
        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <label class="block text-sm font-semibold mb-1">اسم العائلة <span class="text-red-500">*</span></label>
                <input name="name" value="{{ old('name', $family->name) }}" class="w-full ds-input" required>
                @error('name') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
            </div>
            <div>
                <label class="block text-sm font-semibold mb-1">تحت العائلة</label>
                <select name="parent_id" class="w-full ds-input">
                    <option value="" @selected(old('parent_id', $family->parent_id ?? null) === null)>— رئيسية —</option>
                    @foreach ($families as $f)
                        @php $disabled = in_array($f->id, $blocked ?? []); @endphp
                        <option value="{{ $f->id }}" {{ $disabled ? 'disabled' : '' }} @selected(old('parent_id', $family->parent_id ?? null) == $f->id)>{{ $f->name }}</option>
                    @endforeach
                </select>
                @error('parent_id') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
            </div>
            <div>
                <label class="block text-sm font-semibold mb-1">الذراع</label>
                <select name="arm" class="w-full ds-input">
                    <option value="" @selected(old('arm', $family->arm ?? null) === null)>— كل الذراع —</option>
                    <option value="rostos" @selected(old('arm', $family->arm ?? null) === 'rostos')>روستوز</option>
                    <option value="market" @selected(old('arm', $family->arm ?? null) === 'market')>رسلان ماركت</option>
                    <option value="oricci" @selected(old('arm', $family->arm ?? null) === 'oricci')>تودزي</option>
                </select>
                @error('arm') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
            </div>
            <div>
                <label class="block text-sm font-semibold mb-1">هاشتاج العائلة</label>
                <input name="tag" value="{{ old('tag', $family->tag ?? null) }}" class="w-full ds-input" placeholder="مثال: #طازج">
                @error('tag') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
            </div>
        </div>
        <div class="flex gap-3">
            <button class="ds-btn ds-btn-primary rounded-lg px-5 py-2 font-bold">حفظ</button>
            <a href="{{ route('items.index') }}" class="text-slate-600 px-4 py-2">إلغاء</a>
        </div>
    </form>
</div>
@endsection
