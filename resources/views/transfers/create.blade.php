@extends('layouts.app')

@section('title', 'تحويل جديد')
@section('page-title', 'تحويل جديد')

@section('content')
<div class="max-w-2xl bg-white border border-slate-200 rounded-2xl p-6">
    <form method="POST" action="{{ route('transfers.store') }}" class="space-y-4">
        @csrf
        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <label class="block text-sm font-semibold mb-1">من موقع</label>
                <select name="from_loc" required class="w-full ds-input @error('from_loc') !border-red-400 @enderror">
                    <option value="">— اختر موقع المصدر —</option>
                    @foreach ($locations as $location)
                        <option value="{{ $location->id }}" @selected(old('from_loc') == $location->id)>{{ $location->name }}</option>
                    @endforeach
                </select>
                @error('from_loc')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
            </div>
            <div>
                <label class="block text-sm font-semibold mb-1">إلى موقع</label>
                <select name="to_loc" required class="w-full ds-input @error('to_loc') !border-red-400 @enderror">
                    <option value="">— اختر موقع الوجهة —</option>
                    @foreach ($locations as $location)
                        <option value="{{ $location->id }}" @selected(old('to_loc') == $location->id)>{{ $location->name }}</option>
                    @endforeach
                </select>
                @error('to_loc')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
            </div>
        </div>
        <div>
            <label class="block text-sm font-semibold mb-1">أرقام العلب (امسح أو افصل بفاصلة)</label>
            <textarea name="boxes" rows="3" class="w-full ds-input" dir="ltr"></textarea>
        </div>
        <div class="grid gap-4 sm:grid-cols-2">
            <input name="reason" placeholder="السبب" class="ds-input">
            <input name="note" placeholder="ملاحظة" class="ds-input">
        </div>
        <button class="ds-btn ds-btn-primary rounded-lg px-5 py-2 font-bold">إرسال</button>
    </form>
</div>
@endsection