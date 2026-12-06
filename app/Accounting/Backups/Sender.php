<?php

namespace App\Accounting\Backups;

use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;

class Sender
{
    public function send(string $email, string $path): void
    {
        $mailer = config('accounting_backups.mailer');
        // Never write private financial attachments into the log mail transport.
        if (in_array(config('mail.mailers.'.$mailer.'.transport'), ['log', 'array']) && ! app()->environment('testing')) {
            throw new \RuntimeException('Gerçek e-posta taşıyıcısı yapılandırılmalı.');
        }
        Mail::mailer($mailer)->raw("Muhasebe verilerinizin Excel yedeği ektedir.\n\nTüm şubeler; cari hesaplar, işlemler, ürün ve hizmetler, teklifler ve teklif kalemleri ayrı sayfalardadır. Silinen ve kırmızı kalemli kayıtların durumu belirtilir. Genel toplam yalnızca aktif cari hesapları kapsar.\n\nGönderim sıklığını Hesapça > Excel yedekleri ekranından değiştirebilirsiniz.", function (Message $message) use ($email, $path) {
            $message->to($email)->subject('Hesapça · Muhasebe Excel yedeğiniz')
                ->attach($path, ['as' => 'Hesapca-'.now('Europe/Istanbul')->format('Y-m-d-His').'.xlsx', 'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
        });
    }
}
