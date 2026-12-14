@extends('layouts.app')
@php $isEdit = $reservation->exists; @endphp
@section('title', $isEdit ? 'تعديل حجز' : 'حجز جديد')
@section('page-title', $isEdit ? 'تعديل الحجز #'.($reservation->no ?? $reservation->id) : 'حجز جديد')
@section('content')
<div class="space-y-4" x-data="reservationForm()">
    @if($errors->any())<div class="ds-alert ds-alert-danger">@foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>@endif
    <form method="POST" action="{{ $isEdit ? route('reservations.update',$reservation) : route('reservations.store') }}" class="space-y-4">
        @csrf
        @if($isEdit) @method('PUT') @endif
        <div class="ds-card p-5 grid gap-4 sm:grid-cols-2">
            <div>
                <label class="ds-label">تاريخ الحجز *</label>
                <input type="date" name="reservation_date" value="{{ old('reservation_date', ($reservation->reservation_date?->toDateString() ?? $reservation->scheduled_for?->toDateString() ?? now()->addDay()->toDateString())) }}" required class="ds-input">
            </div>
            <div>
                <label class="ds-label">رقم موبايل العميل *</label>
                <input name="phone" value="{{ old('phone', $reservation->customer_phone ?? $reservation->customer?->phone) }}" required class="ds-input" dir="ltr" placeholder="01xxxxxxxxx">
            </div>
            <div>
                <label class="ds-label">اسم العميل *</label>
                <input name="name" value="{{ old('name', $reservation->customer_name ?? $reservation->customer?->name) }}" required class="ds-input">
            </div>
            <div>
                <label class="ds-label">العنوان *</label>
                <input name="address" value="{{ old('address', $reservation->customer_address ?? $reservation->customer?->address) }}" required class="ds-input">
            </div>
            <div>
                <label class="ds-label">المنطقة</label>
                <select name="delivery_area_id" class="ds-input" x-model="deliveryAreaId" @change="onAreaChange()">
                    <option value="">— اختر المنطقة —</option>
                    @foreach($deliveryAreas as $area)
                        <option value="{{ $area->id }}" data-location="{{ $area->location_id }}" data-fee="{{ $area->delivery_fee }}" @selected((string)old('delivery_area_id',$reservation->delivery_area_id)===(string)$area->id)>
                            {{ $area->name }} — {{ $area->location?->name }}
                        </option>
                    @endforeach
                </select>
                <input type="hidden" name="area" x-model="areaName" value="{{ old('area', $reservation->area ?? $reservation->deliveryArea?->name) }}">
                <p class="text-xs text-slate-400 mt-1">اختيار المنطقة يحدد الفرع ورسوم التوصيل تلقائيًا.</p>
            </div>
            <div>
                <label class="ds-label">الفرع</label>
                <select name="location_id" class="ds-input" x-model="locationId">
                    <option value="">— تلقائي من المنطقة —</option>
                    @foreach($branches as $branch)
                        <option value="{{ $branch->id }}" @selected(old('location_id',$reservation->location_id)===$branch->id)>{{ $branch->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="ds-label">رسوم التوصيل (ج.م)</label>
                <input name="delivery_fee" type="number" step="0.01" min="0" x-model="deliveryFee" value="{{ old('delivery_fee', $reservation->delivery_fee) }}" class="ds-input" placeholder="افتراضي من المنطقة/الفرع">
            </div>
            <div>
                <label class="ds-label">طريقة الدفع</label>
                <select name="pay_method" class="ds-input">
                    @foreach(['cash'=>'كاش','instapay'=>'إنستا باي','card'=>'فيزا/محفظة','wallet'=>'محفظة'] as $k=>$v)
                        <option value="{{ $k }}" @selected(old('pay_method',$reservation->pay_method ?? 'cash')===$k)>{{ $v }}</option>
                    @endforeach
                </select>
            </div>
            <div class="sm:col-span-2">
                <label class="ds-label">ملاحظات</label>
                <textarea name="note" class="ds-input" rows="2">{{ old('note', $reservation->note ?? $reservation->notes) }}</textarea>
            </div>
        </div>

        <div class="ds-card p-5">
            <div class="flex items-center justify-between mb-3"><h3 class="font-bold">الأصناف</h3><button type="button" class="ds-btn ds-btn-sm ds-btn-secondary" @click="addLine()">+ صنف</button></div>
            <template x-for="(line,i) in lines" :key="i">
                <div class="grid gap-2 sm:grid-cols-12 mb-2">
                    <div class="sm:col-span-6">
                        <select class="ds-input" :name="`lines[${i}][item_id]`" x-model="line.item_id" required>
                            <option value="">اختر الصنف</option>
                            @foreach($items as $item)<option value="{{ $item->id }}">{{ $item->name }} ({{ $item->unit }})</option>@endforeach
                        </select>
                    </div>
                    <div class="sm:col-span-2"><input class="ds-input" type="number" step="0.001" min="0.001" :name="`lines[${i}][qty]`" x-model="line.qty" required></div>
                    <div class="sm:col-span-3"><input class="ds-input" :name="`lines[${i}][note]`" x-model="line.note" placeholder="ملاحظة"></div>
                    <div class="sm:col-span-1"><button type="button" class="ds-btn ds-btn-sm ds-btn-danger w-full" @click="removeLine(i)">×</button></div>
                </div>
            </template>
        </div>

        <div class="flex gap-2">
            <button class="ds-btn ds-btn-primary">{{ $isEdit ? 'حفظ التعديلات' : 'إنشاء الحجز' }}</button>
            <a href="{{ $isEdit ? route('reservations.show',$reservation) : route('reservations.index') }}" class="ds-btn ds-btn-secondary">رجوع</a>
        </div>
    </form>
</div>
<script>
function reservationForm(){
    const oldLines = @json(old('lines'));
    const existing = @json($reservation->exists ? $reservation->lines->map(fn($l)=>['item_id'=>$l->item_id,'qty'=>(float)$l->qty,'note'=>$l->note])->values() : []);
    const initialLines = Array.isArray(oldLines) ? Object.values(oldLines) : (existing.length ? existing : [{item_id:'',qty:1,note:''}]);
    return {
        deliveryAreaId: @json((string)old('delivery_area_id',$reservation->delivery_area_id ?? '')),
        locationId: @json((string)old('location_id',$reservation->location_id ?? '')),
        deliveryFee: @json(old('delivery_fee',$reservation->delivery_fee)),
        areaName: @json(old('area',$reservation->area ?? $reservation->deliveryArea?->name ?? '')),
        lines: initialLines.map(l=>({item_id:String(l.item_id||''), qty:l.qty||1, note:l.note||''})),
        addLine(){ this.lines.push({item_id:'',qty:1,note:''}); },
        removeLine(i){ if(this.lines.length>1) this.lines.splice(i,1); },
        onAreaChange(){
            const el = this.$root.querySelector(`select[name=delivery_area_id] option[value="${this.deliveryAreaId}"]`);
            if(!el) return;
            this.locationId = el.dataset.location || this.locationId;
            this.areaName = el.textContent.split('—')[0].trim();
            if(!this.deliveryFee) this.deliveryFee = el.dataset.fee || '';
        }
    }
}
</script>
@endsection
