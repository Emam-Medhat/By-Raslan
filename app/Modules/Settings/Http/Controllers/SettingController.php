<?php

namespace App\Modules\Settings\Http\Controllers;

use App\Modules\Organization\Models\Location;
use App\Modules\Settings\Models\Setting;
use App\Modules\Settings\Services\SettingsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SettingController
{
    public function __construct(private readonly SettingsService $settings)
    {
    }

    public function index(): View
    {
        $all = Setting::pluck('value', 'key')->all();
        $locs = Location::whereIn('type', ['dark', 'shop'])->orderBy('sort')->get();
        $fees = json_decode((string) ($all['online.delivery_fee'] ?? '{}'), true) ?: [];

        return view('settings.index', compact('all', 'locs', 'fees'));
    }

    public function update(Request $request): RedirectResponse
    {
        $request->validate([
            'min' => ['nullable', 'numeric', 'min:0'],
            'late' => ['nullable', 'integer', 'min:0'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $fees = [];
        foreach ($request->all() as $k => $v) {
            if (str_starts_with((string) $k, 'fee:') && trim((string) $v) !== '') {
                if (! is_numeric($v) || (float) $v < 0) {
                    return back()->withErrors(['delivery_fee' => 'قيمة التوصيل غير صحيحة'])->withInput();
                }
                $fees[substr((string) $k, 4)] = (float) $v;
            }
        }

        $this->settings->set('online.open', $request->boolean('open'));
        $this->settings->set('online.min_order', max(0, (float) $request->input('min', 0)));
        $this->settings->set('online.late_minutes', max(0, (int) $request->input('late', 45)));
        $this->settings->set('online.delivery_fee', $fees);
        $this->settings->set('online.weight_note', (string) $request->input('note', ''));
        $this->settings->set('app.test_mode', $request->boolean('test'));

        try { app(\App\Modules\Audit\Services\AuditService::class)->log('settings.update', 'settings', (string) 'online.open', null, ['open' => $request->boolean('open')]); } catch (\Throwable $e) {}
        return back()->with('status', 'تم حفظ الإعدادات');
    }
}