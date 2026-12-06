<?php

namespace App\Accounting\Backups;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class Controller
{
    public function index()
    {
        $member = Auth::guard('enerjisa')->user();
        $settings = DB::table('accounting_backup_schedules')->where('member_id', $member->id)->first();
        $history = DB::table('accounting_backup_deliveries')->where('schedule_id', $settings?->id)->orderByDesc('id')->limit(20)->get();

        return view('accounting.backups', compact('member', 'settings', 'history'));
    }

    public function save(Request $request)
    {
        $data = $request->validate(['enabled' => 'required|boolean', 'frequency' => 'required|in:daily,weekly,monthly,custom', 'send_time' => 'required|date_format:H:i',
            'weekday' => 'required|integer|min:1|max:7', 'monthday' => 'required|integer|min:1|max:31', 'interval_days' => 'required|integer|min:1|max:365']);
        $member = Auth::guard('enerjisa')->user();
        $lock = Cache::lock('accounting-backup-'.$member->id, 3600);
        if (! $lock->get()) {
            return back()->withErrors(['backup' => 'Yedek şu anda hazırlanıyor. Kısa süre sonra tekrar deneyin.']);
        }
        try {
            $current = DB::table('accounting_backup_schedules')->where('member_id', $member->id)->first();
            $changed = ! $current || ! $current->enabled;
            foreach (['frequency', 'send_time', 'weekday', 'monthday', 'interval_days'] as $key) {
                if ($current && (string) $current->$key !== (string) $data[$key]) {
                    $changed = true;
                }
            }
            $data['next_send_at'] = $data['enabled'] ? ($changed ? Timing::next((object) $data, CarbonImmutable::now('Europe/Istanbul')) : $current->next_send_at) : null;
            DB::table('accounting_backup_schedules')->updateOrInsert(['member_id' => $member->id], $data + ['created_at' => $current?->created_at ?? now(), 'updated_at' => now()]);
        } finally {
            $lock->release();
        }

        return back()->with('success', $data['enabled'] ? 'Excel yedekleme planınız kaydedildi.' : 'Otomatik Excel yedekleri durduruldu.');
    }

    public function download()
    {
        $path = Files::path();
        try {
            app(Workbook::class)->create(Auth::guard('enerjisa')->user(), $path);
        } catch (\Throwable $exception) {
            if (is_file($path)) {
                unlink($path);
            } throw $exception;
        }

        return response()->download($path, 'Hesapca-'.now('Europe/Istanbul')->format('Y-m-d-His').'.xlsx', ['Cache-Control' => 'private, no-store'])->deleteFileAfterSend(true);
    }
}
