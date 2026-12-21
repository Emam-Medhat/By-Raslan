<?php

namespace App\Modules\Catalog\Http\Controllers;

use App\Modules\Catalog\Models\Family;
use App\Modules\Catalog\Models\Item;
use App\Modules\Catalog\Models\ItemBarcode;
use App\Modules\Catalog\Services\ItemService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use App\Modules\Audit\Services\AuditService;class ItemController
{
    public function __construct(private readonly ItemService $items)
    {
    }

    public function index(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));
        $arm = trim((string) $request->query('arm', ''));

        $items = Item::query()
            ->with(['family', 'barcodes'])
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($inner) use ($q) {
                    $inner->where('name', 'like', "%{$q}%")
                        ->orWhere('scale_plu', 'like', "%{$q}%")
                        ->orWhereHas('barcodes', fn ($b) => $b->where('code', 'like', "%{$q}%"));
                });
            })
            ->when($arm !== '', fn ($query) => $query->where('arm', $arm))
            ->orderBy('name')
            ->get();

        $families = Family::withCount('items')->orderBy('name')->get();

        return view('items.index', compact('items', 'families', 'q', 'arm'));
    }

    public function edit(Item $item): View
    {
        $families = Family::orderBy('name')->get();

        return view('items.edit', compact('item', 'families'));
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate($this->rules(), $this->messages(), $this->attributes());

        $barcodes = $this->barcodes($request);
        $this->assertUniqueBarcodes($barcodes);

        $item = $this->items->create($this->payload($request), $barcodes);

        try { app(AuditService::class)->log('item.create', 'items', (string) $item->id, null, ['name' => $item->name, 'kind' => $item->kind, 'unit' => $item->unit]); } catch (\Throwable $e) {}

        return redirect()->route('items.index')->with('status', 'تمت إضافة الصنف');
    }

    public function update(Request $request, Item $item): RedirectResponse
    {
        $request->validate($this->rules(), $this->messages(), $this->attributes());

        $barcodes = $this->barcodes($request);
        $this->assertUniqueBarcodes($barcodes, (int) $item->id);

        $item = $this->items->update($item, $this->payload($request), $barcodes);

        try { app(AuditService::class)->log('item.update', 'items', (string) $item->id, null, ['name' => $item->name, 'kind' => $item->kind, 'unit' => $item->unit]); } catch (\Throwable $e) {}

        return redirect()->route('items.index')->with('status', 'تم تحديث الصنف');
    }

    /** @return array<string, array<int, string>> */
    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'family_id' => ['nullable', 'exists:families,id'],
            'arm' => ['nullable', 'string', 'in:rostos,market,oricci'],
            'kind' => ['required', 'string', 'in:'.implode(',', array_keys(Item::KINDS))],
            'unit' => ['required', 'string', 'max:20'],
            'sold_by' => ['nullable', 'string', 'in:weight,piece'],
            'scale_plu' => ['nullable', 'string', 'regex:/^\d{1,6}$/'],
            'shelf_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'tags' => ['nullable', 'string', 'max:500'],
            'barcodes' => ['nullable', 'string', 'max:1000'],
            'barcodes.*' => ['nullable', 'string'],
            'active' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return [
            'name.required' => 'اكتب اسم الصنف.',
            'name.max' => 'اسم الصنف أطول من المسموح (150 حرف).',
            'family_id.exists' => 'العائلة المختارة غير موجودة.',
            'kind.required' => 'اختر نوع الصنف.',
            'kind.in' => 'نوع الصنف غير صحيح.',
            'arm.in' => 'الذراع المختارة غير صحيحة.',
            'unit.required' => 'اكتب وحدة البيع (مثال: كرتونة).',
            'unit.max' => 'الوحدة أطول من المسموح (20 حرف).',
            'sold_by.in' => 'طريقة البيع غير صحيحة.',
            'scale_plu.regex' => 'كود الميزان لازم يكون من رقم إلى 6 أرقام، من غير حروف أو رموز.',
            'shelf_days.required_if' => 'لصنف يباع بالوزن، مدة الصلاحية مطلوبة.',
            'shelf_days.integer' => 'مدة الصلاحية لازم تكون رقم أيام.',
            'shelf_days.min' => 'مدة الصلاحية لازم تكون يوم واحد أو أكثر.',
            'barcodes.max' => 'الباركود طويل جداً (الحد 1000 حرف).',
            'barcodes.unique' => 'الباركود :value مسجل بالفعل لصنف آخر؛ لازم يكون كل باركود لصنف واحد فقط.',
            'active.boolean' => 'قيمة «مفعّل» غير صحيحة.',
        ];
    }

    /** @return array<string, string> */
    private function attributes(): array
    {
        return [
            'name' => 'اسم الصنف',
            'family_id' => 'العائلة',
            'kind' => 'النوع',
            'arm' => 'الذراع',
            'unit' => 'الوحدة',
            'sold_by' => 'يباع بـ',
            'scale_plu' => 'PLU الميزان',
            'shelf_days' => 'مدة الصلاحية (يوم)',
            'tags' => 'الوسوم',
            'barcodes' => 'الباركود',
            'active' => 'مفعّل',
        ];
    }

    public function storeFamily(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'parent_id' => ['nullable', 'exists:families,id'],
            'arm' => ['nullable', 'string', 'in:rostos,market,oricci'],
            'tag' => ['nullable', 'string', 'max:60'],
        ]);

        $exists = Family::where('name', trim($data['name']))
            ->where('arm', $data['arm'] ?? null)
            ->exists();
        if ($exists) {
            return back()->withErrors(['name' => "العائلة «{$data['name']}» موجودة بالفعل لهذه الذراع؛ اسم العائلة لازم يكون فريد لكل ذراع."])->withInput();
        }

        Family::firstOrCreate(['name' => $data['name'], 'arm' => $data['arm'] ?? null], [
            'parent_id' => ! empty($data['parent_id']) ? $data['parent_id'] : null,
            'tag' => ! empty($data['tag']) ? ltrim(trim((string) $data['tag']), '#') : null,
        ]);

        try { app(AuditService::class)->log('family.create', 'families', null, null, ['name' => $data['name'], 'arm' => $data['arm'] ?? null]); } catch (\Throwable $e) {}

        return back()->with('status', 'تمت إضافة العائلة');
    }

    public function editFamily(Family $family): View
    {
        $families = Family::whereKeyNot($family->id)->orderBy('name')->get();
        $blocked = array_merge([$family->id], $this->familyDescendantIds((int) $family->id));

        return view('families.edit', compact('family', 'families', 'blocked'));
    }

    public function updateFamily(Request $request, Family $family): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'parent_id' => ['nullable', 'exists:families,id'],
            'arm' => ['nullable', 'string', 'in:rostos,market,oricci'],
            'tag' => ['nullable', 'string', 'max:60'],
        ]);

        $parentId = ! empty($data['parent_id']) ? $data['parent_id'] : null;

        if ($parentId === $family->id) {
            throw ValidationException::withMessages([
                'parent_id' => 'لا يمكن للعائلة أن تكون أباً لنفسها.',
            ]);
        }

        $descendants = $this->familyDescendantIds((int) $family->id);
        if ($parentId && in_array($parentId, $descendants, true)) {
            throw ValidationException::withMessages([
                'parent_id' => 'اختيار الأب سيؤدي إلى علاقة دائرية بين العائلات.',
            ]);
        }

        $dup = Family::where('name', trim($data['name']))
            ->where('arm', $data['arm'] ?? null)
            ->whereKeyNot($family->id)
            ->exists();
        if ($dup) {
            throw ValidationException::withMessages([
                'name' => "العائلة «{$data['name']}» موجودة بالفعل لهذه الذراع؛ اسم العائلة لازم يكون فريد لكل ذراع.",
            ]);
        }

        $family->update([
            'name' => $data['name'],
            'parent_id' => $parentId,
            'arm' => $data['arm'] ?? null,
            'tag' => ! empty($data['tag']) ? ltrim(trim((string) $data['tag']), '#') : null,
        ]);

        try { app(AuditService::class)->log('family.update', 'families', (string) $family->id, null, ['name' => $family->name, 'arm' => $family->arm]); } catch (\Throwable $e) {}

        return back()->with('status', 'تم تحديث العائلة');
    }

    /** @return list<int> */
    private function familyDescendantIds(int $familyId): array
    {
        $ids = [];
        $level = Family::where('parent_id', $familyId)->pluck('id')->all();

        while (! empty($level)) {
            $ids = array_merge($ids, $level);
            $level = Family::whereIn('parent_id', $level)->pluck('id')->all();
        }

        return array_unique($ids);
    }

    private function payload(Request $request): array
    {
        $tags = collect(preg_split('/[\s,،]+/u', (string) $request->input('tags', ''), -1, PREG_SPLIT_NO_EMPTY) ?: [])
            ->map(fn ($t) => ltrim(trim((string) $t), '#'))
            ->filter()
            ->unique()
            ->values()
            ->all();
        $unit = (string) $request->input('unit');
        $soldBy = $request->input('sold_by') ?: ($unit === 'قطعة' ? 'piece' : 'weight');
        return [
            'name' => $request->input('name'),
            'family_id' => $request->input('family_id') ?: null,
            'arm' => $request->input('arm') ?: null,
            'kind' => $request->input('kind'),
            'unit' => $unit,
            'sold_by' => $soldBy,
            'scale_plu' => $request->input('scale_plu') ?: null,
            'shelf_days' => $request->input('shelf_days') !== null && $request->input('shelf_days') !== '' ? (int) $request->input('shelf_days') : null,
            'tags' => $tags ?: null,
            'active' => $request->boolean('active', true),
        ];
    }

    /** @return list<string> */
    private function barcodes(Request $request): array
    {
        $raw = (string) $request->input('barcodes', '');

        return preg_split('/[\s,،|]+/u', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** Validate that every barcode is unique in item_barcodes (optionally excluding an item). */
    private function assertUniqueBarcodes(array $barcodes, ?int $exceptItemId = null): void
    {
        $barcodes = array_unique(array_filter(array_map('trim', $barcodes)));
        if ($barcodes === []) return;

        $query = ItemBarcode::query()->whereIn('code', $barcodes);
        if ($exceptItemId) {
            $query->where('item_id', '!=', $exceptItemId);
        }
        $taken = $query->pluck('code')->all();

        foreach ($taken as $code) {
            Validator::make([], [])->after(function () use ($code) {
                throw ValidationException::withMessages([
                    'barcodes' => "الباركود {$code} مسجل بالفعل لصنف آخر؛ لازم يكون كل باركود لصنف واحد فقط.",
                ]);
            })->validate();
        }
    }
}
