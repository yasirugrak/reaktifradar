<?php

namespace App\Accounting\Backups;

use App\Enerjisa\Models\Member;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class Dispatcher
{
    public function run(): int
    {
        Files::prune();
        if (! config('accounting_backups.enabled')) {
            return 0;
        }
        // A crashed/ambiguous send must never be automatically resent.
        DB::table('accounting_backup_deliveries')->where('status', 'sending')->where('updated_at', '<', now()->subHours(2))
            ->update(['status' => 'unknown', 'error' => 'Gönderim tamamlanması doğrulanamadı. E-posta kutunuzu kontrol edin.', 'updated_at' => now()]);
        $sent = 0;
        foreach (DB::table('accounting_backup_schedules')->where('enabled', true)->where('next_send_at', '<=', now())->orderBy('id')->get() as $candidate) {
            $lock = Cache::lock('accounting-backup-'.$candidate->member_id, 3600);
            if (! $lock->get()) {
                continue;
            }
            $path = null;
            try {
                $claim = DB::transaction(function () use ($candidate) {
                    $schedule = DB::table('accounting_backup_schedules')->where('id', $candidate->id)->lockForUpdate()->first();
                    if (! $schedule || ! $schedule->enabled || ! $schedule->next_send_at || CarbonImmutable::parse($schedule->next_send_at)->isFuture()) {
                        return null;
                    }
                    $member = Member::with('account')->find($schedule->member_id);
                    if (! $member || ! $member->is_active || ! $member->account?->is_active) {
                        return null;
                    }
                    $slot = CarbonImmutable::parse($schedule->next_send_at);
                    $next = Timing::next($schedule, $slot);
                    while ($next->lessThanOrEqualTo(now())) {
                        $next = Timing::next($schedule, $next);
                    }
                    DB::table('accounting_backup_schedules')->where('id', $schedule->id)->update(['next_send_at' => $next, 'updated_at' => now()]);
                    $inserted = DB::table('accounting_backup_deliveries')->insertOrIgnore(['schedule_id' => $schedule->id, 'scheduled_at' => $slot, 'recipient' => $member->email, 'status' => 'sending', 'created_at' => now(), 'updated_at' => now()]);
                    if (! $inserted) {
                        return null;
                    }
                    $delivery = DB::table('accounting_backup_deliveries')->where('schedule_id', $schedule->id)->where('scheduled_at', $slot)->value('id');

                    return [$member, $delivery];
                });
                if (! $claim) {
                    continue;
                }
                [$member,$delivery] = $claim;
                try {
                    $path = Files::path();
                    app(Workbook::class)->create($member, $path);
                    if (filesize($path) > config('accounting_backups.max_attachment_bytes')) {
                        DB::table('accounting_backup_deliveries')->where('id', $delivery)->update(['status' => 'failed', 'error' => 'Excel dosyası e-posta eki sınırını (18 MB) aştı. Yedekler ekranından indirebilirsiniz.', 'updated_at' => now()]);

                        continue;
                    }
                    app(Sender::class)->send($member->email, $path);
                    DB::table('accounting_backup_deliveries')->where('id', $delivery)->update(['status' => 'sent', 'sent_at' => now(), 'updated_at' => now()]);
                    $sent++;
                } catch (\Throwable $exception) {
                    // Transport errors can contain credentials or user data; store only a safe message.
                    DB::table('accounting_backup_deliveries')->where('id', $delivery)->update(['status' => 'failed', 'error' => 'Yedek hazırlanamadı veya e-posta teslimi doğrulanamadı. E-posta kutunuzu ve gönderim ayarlarını kontrol edin.', 'updated_at' => now()]);
                }
            } finally {
                if ($path && is_file($path)) {
                    unlink($path);
                }
                $lock->release();
            }
        }

        return $sent;
    }
}
