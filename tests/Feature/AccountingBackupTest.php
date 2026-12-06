<?php

namespace Tests\Feature;

use App\Accounting\Backups\Dispatcher;
use App\Accounting\Backups\Files;
use App\Accounting\Backups\Sender;
use App\Accounting\Backups\Timing;
use App\Accounting\Backups\Workbook;
use App\Enerjisa\Models\Account;
use App\Enerjisa\Models\Member;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

class AccountingBackupTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $email = 'backup@example.test'): Member
    {
        Http::fake(['*' => Http::response('', 503)]);
        $account = Account::create(['name' => 'Yedek Test']);
        $member = Member::create(['account_id' => $account->id, 'name' => 'Test Kullanıcı', 'email' => $email, 'password' => 'Password12345']);
        $this->actingAs($member, 'enerjisa');

        return $member;
    }

    private function settings(array $changes = []): array
    {
        return array_replace(['enabled' => 1, 'frequency' => 'weekly', 'send_time' => '09:00', 'weekday' => 1, 'monthday' => 31, 'interval_days' => 3], $changes);
    }

    private function read(string $path): array
    {
        $reader = new Reader;
        $reader->open($path);
        $sheets = [];
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $rows = [];
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = $row->toArray();
                }$sheets[$sheet->getName()] = $rows;
            }
        } finally {
            $reader->close();
        }

        return $sheets;
    }

    public function test_calendar_timing_handles_month_end_timezone_and_custom_intervals(): void
    {
        $settings = (object) $this->settings(['frequency' => 'monthly']);
        $next = Timing::next($settings, CarbonImmutable::parse('2028-01-31 09:00', 'Europe/Istanbul'));
        $this->assertSame('2028-02-29 09:00', $next->format('Y-m-d H:i'));
        $this->assertSame('2028-03-31 09:00', Timing::next($settings, $next)->format('Y-m-d H:i'));
        $settings = (object) $this->settings(['frequency' => 'daily', 'send_time' => '00:30']);
        $this->assertSame('2027-01-01 00:30', Timing::next($settings, CarbonImmutable::parse('2026-12-31 21:10', 'UTC'))->format('Y-m-d H:i'));
        $settings = (object) $this->settings(['frequency' => 'custom']);
        $this->assertSame('2026-12-08 09:00', Timing::next($settings, CarbonImmutable::parse('2026-12-05 09:00', 'Europe/Istanbul'))->format('Y-m-d H:i'));
    }

    public function test_settings_are_member_owned_and_unchanged_save_does_not_postpone_schedule(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00', 'Europe/Istanbul'));
        $first = $this->member();
        $this->post('/muhasebe/yedekler', $this->settings() + ['member_id' => 999, 'email' => 'attacker@example.test'])->assertSessionHasNoErrors();
        $schedule = DB::table('accounting_backup_schedules')->where('member_id', $first->id)->first();
        $this->assertSame('2026-12-07 09:00', CarbonImmutable::parse($schedule->next_send_at)->timezone('Europe/Istanbul')->format('Y-m-d H:i'));
        $this->travel(1)->days();
        $this->post('/muhasebe/yedekler', $this->settings())->assertSessionHasNoErrors();
        $this->assertDatabaseHas('accounting_backup_schedules', ['id' => $schedule->id, 'next_send_at' => $schedule->next_send_at]);
        $second = $this->member('other-backup@example.test');
        $this->get('/muhasebe/yedekler')->assertOk()->assertViewHas('settings', null);
        $this->post('/muhasebe/yedekler', $this->settings(['enabled' => 0]))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('accounting_backup_schedules', ['member_id' => $second->id, 'enabled' => false, 'next_send_at' => null]);
        $this->assertDatabaseHas('accounting_backup_schedules', ['member_id' => $first->id, 'enabled' => true]);
        $this->post('/muhasebe/yedekler', $this->settings(['interval_days' => 0]))->assertSessionHasErrors('interval_days');
    }

    public function test_workbook_has_all_branches_literal_text_and_correct_active_totals(): void
    {
        $member = $this->member();
        $this->get('/muhasebe/yedekler')->assertOk();
        $main = DB::table('accounting_branches')->where('member_id', $member->id)->value('id');
        $branch = DB::table('accounting_branches')->insertGetId(['member_id' => $member->id, 'name' => 'İkinci Şube']);
        foreach ([[$main, 'Aktif', null, null, 1000000], [$branch, '=HYPERLINK("https://example.test")', now(), null, 2000000], [$main, 'Silinen', null, now(), 3000000]] as [$branchId,$name,$redline,$deleted,$amount]) {
            $id = DB::table('accounting_directory')->insertGetId(['member_id' => $member->id, 'branch_id' => $branchId, 'name' => $name, 'normalized_name' => $name, 'kind' => 'person', 'redlined_at' => $redline, 'deleted_at' => $deleted]);
            DB::table('accounting_entries')->insert(['member_id' => $member->id, 'branch_id' => $branchId, 'directory_id' => $id, 'person' => $name, 'type' => 'receivable', 'currency' => 'TRY', 'amount' => $amount, 'date' => '2026-12-05', 'deleted_at' => $deleted]);
        }
        DB::table('accounting_catalog')->insert(['member_id' => $member->id, 'branch_id' => $branch, 'name' => 'Bakım', 'normalized_name' => 'bakım', 'kind' => 'service', 'unit' => 'adet', 'price' => 123456, 'currency' => 'EUR']);
        DB::table('accounting_quotes')->insert(['member_id' => $member->id, 'branch_id' => $branch, 'person' => 'Aktif', 'currency' => 'TRY', 'items' => json_encode([['description' => 'Bakım', 'quantity' => 2, 'price' => '12.3456', 'subtotal' => 246912]]), 'total' => 246912]);
        $other = $this->member('hidden-backup@example.test');
        DB::table('accounting_directory')->insert(['member_id' => $other->id, 'name' => 'Gizli kişi', 'normalized_name' => 'gizli kişi', 'kind' => 'person']);
        $path = Files::path();
        try {
            app(Workbook::class)->create($member, $path);
            $sheets = $this->read($path);
            $this->assertCount(8, $sheets);
            $this->assertCount(4, $sheets['İşlemler']);
            $this->assertSame(100, $sheets['Özet'][8][3]);
            $this->assertSame('İkinci Şube', $sheets['Ürün ve hizmetler'][1][1]);
            $this->assertEquals(12.3456, $sheets['Ürün ve hizmetler'][1][5]);
            $this->assertEquals(24.6912, $sheets['Teklif kalemleri'][1][7]);
            $this->assertStringContainsString('=HYPERLINK', json_encode($sheets, JSON_UNESCAPED_UNICODE));
            $this->assertStringNotContainsString('Gizli kişi', json_encode($sheets, JSON_UNESCAPED_UNICODE));
            $zip = new \ZipArchive;
            $zip->open($path);
            $this->assertStringNotContainsString('<f>', $zip->getFromName('xl/worksheets/sheet3.xml'));
            $zip->close();
        } finally {
            unlink($path);
        }
    }

    public function test_scheduler_sends_once_to_owner_cleans_attachment_and_records_failure(): void
    {
        config(['accounting_backups.enabled' => true]);
        $this->travelTo(CarbonImmutable::parse('2026-12-05 08:00', 'Europe/Istanbul'));
        $member = $this->member();
        $this->post('/muhasebe/yedekler', $this->settings(['frequency' => 'daily']))->assertSessionHasNoErrors();
        $paths = [];
        $this->mock(Sender::class)->shouldReceive('send')->once()->andReturnUsing(function ($email, $path) use ($member, &$paths) {
            $this->assertSame($member->email, $email);
            $this->assertCount(8, $this->read($path));
            $paths[] = $path;
        });
        $this->assertSame(0, app(Dispatcher::class)->run());
        $this->travel(1)->hours();
        $this->assertSame(1, app(Dispatcher::class)->run());
        $this->assertSame(0, app(Dispatcher::class)->run());
        $this->assertFileDoesNotExist($paths[0]);
        $this->assertDatabaseHas('accounting_backup_deliveries', ['status' => 'sent', 'recipient' => $member->email]);
        $this->travel(1)->days();
        $this->mock(Sender::class)->shouldReceive('send')->once()->andThrow(new \RuntimeException('SMTP secret'));
        $this->assertSame(0, app(Dispatcher::class)->run());
        $this->assertSame(0, app(Dispatcher::class)->run());
        $this->assertDatabaseCount('accounting_backup_deliveries', 2);
        $this->assertStringNotContainsString('SMTP secret', DB::table('accounting_backup_deliveries')->where('status', 'failed')->value('error'));
        $this->post('/muhasebe/yedekler', $this->settings(['enabled' => 0, 'frequency' => 'daily']));
        $this->travel(1)->days();
        $this->assertSame(0, app(Dispatcher::class)->run());
    }

    public function test_download_uses_authenticated_member_and_returns_xlsx(): void
    {
        $this->get('/muhasebe/yedekler/indir')->assertRedirect('/panel/login');
        $member = $this->member();
        $response = $this->get('/muhasebe/yedekler/indir?member_id=999')->assertOk()->assertDownload();
        $path = $response->baseResponse->getFile()->getPathname();
        try {
            $sheets = $this->read($path);
            $this->assertSame($member->email, $sheets['Özet'][2][1]);
        } finally {
            unlink($path);
        }
    }

    public function test_oversized_attachment_is_not_sent_and_inactive_members_are_skipped(): void
    {
        config(['accounting_backups.enabled' => true, 'accounting_backups.max_attachment_bytes' => 1]);
        $this->travelTo(CarbonImmutable::parse('2026-12-05 08:00', 'Europe/Istanbul'));
        $member = $this->member();
        $this->post('/muhasebe/yedekler', $this->settings(['frequency' => 'daily']))->assertSessionHasNoErrors();
        $this->mock(Sender::class)->shouldNotReceive('send');
        $this->travel(1)->hours();
        $this->assertSame(0, app(Dispatcher::class)->run());
        $this->assertDatabaseHas('accounting_backup_deliveries', ['status' => 'failed']);
        $this->assertStringContainsString('18 MB', DB::table('accounting_backup_deliveries')->value('error'));
        $member->update(['is_active' => false]);
        $this->travel(1)->days();
        $this->assertSame(0, app(Dispatcher::class)->run());
        $this->assertDatabaseCount('accounting_backup_deliveries', 1);
    }

    public function test_mail_contains_real_excel_attachment(): void
    {
        config(['accounting_backups.mailer' => 'array', 'mail.mailers.array' => ['transport' => 'array'], 'mail.from.address' => 'backup-sender@example.test', 'mail.from.name' => 'Hesapça']);
        $member = $this->member();
        $path = Files::path();
        try {
            app(Workbook::class)->create($member, $path);
            app(Sender::class)->send($member->email, $path);
            $mail = Mail::mailer('array')->getSymfonyTransport()->messages()->first()->getOriginalMessage();
            $this->assertSame($member->email, $mail->getTo()[0]->getAddress());
            $this->assertCount(1, $mail->getAttachments());
            $this->assertStringEndsWith('.xlsx', $mail->getAttachments()[0]->getFilename());
        } finally {
            unlink($path);
        }
    }
}
