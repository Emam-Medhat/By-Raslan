@extends('layouts.app')

@section('title', 'تعديل وردية #'.$shift->id)
@section('page-title', 'تعديل وردية #'.$shift->id)

@section('content')
<div class="mx-auto max-w-2xl space-y-4">
    @if($errors->any())
        <div class="ds-alert ds-alert-danger">
            @foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach
        </div>
    @endif

    <div class="ds-card p-5">
        <form method="POST" action="{{ route('shifts.update', $shift) }}" class="space-y-4">
            @csrf
            @method('PUT')

            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label class="ds-label">الموقع</label>
                    <input class="ds-input bg-slate-50" value="{{ $shift->location?->name ?? $shift->location_id }}" disabled>
                </div>
                <div>
                    <label class="ds-label">الكاشير</label>
                    <input class="ds-input bg-slate-50" value="{{ $shift->cashierUser?->name ?? $shift->cashier }}" disabled>
                </div>
            </div>

            <div>
                <label class="ds-label">ملاحظات</label>
                <textarea name="notes" class="ds-input" rows="4" placeholder="ملاحظات الوردية">{{ old('notes', $shift->notes ?? $shift->close_notes) }}</textarea>
            </div>

            <div class="flex items-center gap-2">
                <button class="ds-btn ds-btn-primary">حفظ</button>
                <a href="{{ route('shifts.show', $shift) }}" class="ds-btn ds-btn-secondary">إلغاء</a>
            </div>
        </form>
    </div>
</div>
@endsection
