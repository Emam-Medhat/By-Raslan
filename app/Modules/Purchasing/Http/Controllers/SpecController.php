<?php

namespace App\Modules\Purchasing\Http\Controllers;

use App\Modules\Catalog\Models\Item;
use App\Modules\Purchasing\Models\ItemSpecVersion;
use App\Modules\Purchasing\Services\SpecService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SpecController
{
    public function __construct(private readonly SpecService $specs)
    {
    }

    public function index(): View
    {
        $items = Item::orderBy('name')->get();
        $versions = ItemSpecVersion::with('item')->orderByDesc('id')->take(50)->get();

        return view('purchasing.specs.index', compact('items', 'versions'));
    }

    public function show(Item $item): View
    {
        $versions = ItemSpecVersion::where('item_id', $item->id)->orderByDesc('version')->get();
        $current = $versions->first();

        return view('purchasing.specs.show', compact('item', 'versions', 'current'));
    }

    public function save(Request $request, Item $item): RedirectResponse
    {
        $data = $request->validate([
            'checks' => ['nullable', 'array'],
            'checks.*' => ['nullable', 'string'],
            'certs' => ['nullable', 'array'],
            'certs.*' => ['nullable', 'string'],
            'checks_text' => ['nullable', 'string'],
            'certs_text' => ['nullable', 'string'],
            'temp_max' => ['nullable', 'numeric'],
            'min_shelf_days' => ['nullable', 'integer', 'min:0'],
        ]);

        $normalize = function ($arr, $text) {
            $lines = is_array($arr) ? $arr : [];
            if (is_string($text) && trim($text) !== '') {
                $lines = array_merge($lines, preg_split('/\R/u', $text) ?: []);
            }
            $out = [];
            foreach ($lines as $line) {
                foreach (preg_split('/\R/u', (string) $line) ?: [] as $part) {
                    $part = trim($part);
                    if ($part !== '') {
                        $out[] = $part;
                    }
                }
            }
            return array_values(array_unique($out));
        };

        $checks = $normalize($data['checks'] ?? [], $data['checks_text'] ?? null);
        $certs = $normalize($data['certs'] ?? [], $data['certs_text'] ?? null);

        $snapshot = array_filter([
            'checks' => array_map(fn ($t) => ['t' => $t], $checks),
            'certs' => array_map(fn ($n) => ['n' => $n], $certs),
            'temp_max' => isset($data['temp_max']) && $data['temp_max'] !== '' ? (float) $data['temp_max'] : null,
            'min_shelf_days' => isset($data['min_shelf_days']) && $data['min_shelf_days'] !== '' ? (int) $data['min_shelf_days'] : null,
        ], fn ($v) => $v !== null && $v !== []);

        if ($snapshot === []) {
            return back()->withErrors(['checks' => 'لازم تحدد معيارًا واحدًا على الأقل (فحص أو شهادة أو درجة حرارة أو حد أدنى للصلاحية).'])->withInput();
        }

        $this->specs->saveVersion($item->id, $snapshot, $request->user()->id);

        return back()->with('status', 'تم حفظ نسخة المواصفة واعتمادها');
    }
}