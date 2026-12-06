<?php

namespace App\Accounting\Backups;

use App\Enerjisa\Models\Member;
use Illuminate\Support\Facades\DB;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;

class Workbook
{
    public function create(Member $member, string $path): void
    {
        $options = new Options;
        $options->setTempFolder(dirname($path));
        $options->DEFAULT_ROW_STYLE = (new Style)->setFontName('Calibri')->setFontSize(10)->setShouldWrapText();
        $writer = new Writer($options);
        $writer->openToFile($path);
        try {
            DB::transaction(function () use ($member, $writer) {
                // All tabs describe the same database snapshot, including balances.
                if (DB::getDriverName() === 'pgsql' && DB::transactionLevel() === 1) {
                    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                }
                $this->write($member, $writer);
            });
        } finally {
            $writer->close();
        }
    }

    private function sheet(Writer $writer, string $name, array $headers, iterable $rows, array $moneyColumns = [], bool $first = false): void
    {
        $sheet = $first ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
        $sheet->setName($name);
        $widths = [];
        foreach ($headers as $index => $label) {
            $widths[$index] = in_array($label, ['Açıklama', 'Not', 'Adres', 'Alıcı adres']) ? ($name === 'Özet' ? 90 : 48) : (str_contains($label, 'posta') ? 32 : 22);
            $sheet->setColumnWidth($widths[$index], $index + 1);
        }
        $sheet->setSheetView((new SheetView)->setFreezeRow(2));
        $header = (new Style)->setFontBold()->setBackgroundColor('E8EDF3')->setFontColor('243347');
        $headerRow = new Row(array_map(fn ($v) => new StringCell($v, null), $headers), $header);
        $headerRow->setHeight(30);
        $writer->addRow($headerRow);
        $number = (new Style)->setFormat('#,##0.00;[Red]-#,##0.00');
        $count = 1;
        foreach ($rows as $values) {
            $cells = [];
            foreach ($values as $index => $value) {
                // User text is always literal, never an Excel formula or external link.
                $cells[] = is_string($value) ? new StringCell($value, null) : Cell::fromValue($value, in_array($index, $moneyColumns, true) ? $number : null);
            }
            $lines = 1;
            foreach ($values as $index => $value) {
                if (is_string($value)) {
                    foreach (explode("\n", $value) as $line) {
                        $lines = max($lines, (int) ceil(mb_strlen($line) / max(1, $widths[$index] - 3)));
                    }
                }
            }
            $row = new Row($cells);
            $row->setHeight(min(409, max(15, $lines * 14)));
            $writer->addRow($row);
            $count++;
        }
        $sheet->setAutoFilter(new AutoFilter(0, 1, count($headers) - 1, $count));
    }

    private function status(object $row): string
    {
        return ! empty($row->deleted_at) ? 'Silindi' : (! empty($row->redlined_at) ? 'Kırmızı kalem' : 'Aktif');
    }

    private function json(?string $json): string
    {
        return implode(', ', json_decode($json ?? '[]', true) ?: []);
    }

    private function write(Member $member, Writer $writer): void
    {
        $query = fn ($table) => DB::table('accounting_'.$table)->where('member_id', $member->id);
        $branches = $query('branches')->pluck('name', 'id');
        $branch = fn ($id) => $branches[$id] ?? 'Ana Şube';
        $contacts = $query('directory')->get()->keyBy('id');
        $balances = $query('entries')->whereNull('deleted_at')->whereNotNull('directory_id')
            ->select('directory_id', 'currency')->selectRaw("SUM(CASE WHEN type IN ('receivable','payment') THEN amount WHEN type IN ('receipt','debt') THEN -amount ELSE 0 END) AS net")
            ->groupBy('directory_id', 'currency')->get();
        $totals = [];
        foreach ($balances as $balance) {
            $contact = $contacts->get($balance->directory_id);
            if ($contact && ! $contact->deleted_at && ! $contact->redlined_at) {
                $totals[$balance->currency] = ($totals[$balance->currency] ?? 0) + (int) $balance->net;
            }
        }
        $summary = [['Hesap sahibi', $member->name, null, null], ['E-posta', $member->email, null, null],
            ['Yedek tarihi (İstanbul)', now('Europe/Istanbul')->format('d.m.Y H:i'), null, null],
            ['Kapsam', 'Tüm şubeler; silinen kayıtlar durumlarıyla korunur.', null, null],
            ['Cari hesaplama', 'Alacak + ödeme − tahsilat − borç. Gelir/gider cari dışıdır.', null, null],
            ['Genel toplam', 'Silinen ve kırmızı kalemli kişiler dahil değildir. Para birimleri toplanmaz.', null, null],
            ['Tutarlar', 'Excel görünümü 2 basamak; kayıtların mevcut hassasiyeti korunur. Altın birimi gramdır.', null, null]];
        foreach ($totals as $currency => $net) {
            $summary[] = ['Genel cari toplam', $net > 0 ? 'Net alacak' : ($net < 0 ? 'Net borç' : 'Hesaplar kapalı'), $currency, abs($net) / 10000];
        }
        $this->sheet($writer, 'Özet', ['Bilgi', 'Açıklama', 'Para birimi', 'Tutar'], $summary, [3], true);
        $this->sheet($writer, 'Şubeler', ['Şube no', 'Şube adı'], $branches->map(fn ($name, $id) => [$id, $name]));
        $this->sheet($writer, 'Kişiler ve kurumlar', ['Kayıt no', 'Şube', 'Ad / unvan', 'Tür', 'Durum', 'E-posta', 'Telefon', 'Vergi no', 'Vergi dairesi', 'Adres', 'Etiketler', 'Silinme tarihi'],
            $contacts->map(fn ($c) => [$c->id, $branch($c->branch_id), $c->name, $c->kind === 'company' ? 'Kurum' : 'Kişi', $this->status($c), $c->email, $c->phone, $c->tax_number, $c->tax_office, $c->address, $this->json($c->tags), $c->deleted_at]));
        $this->sheet($writer, 'Cari bakiyeler', ['Kişi no', 'Şube', 'Ad / unvan', 'Durum', 'Para birimi', 'Net bakiye', 'Bakiye türü', 'Genel cariye dahil'],
            $balances->map(function ($b) use ($contacts, $branch) {
                $c = $contacts->get($b->directory_id);

                return [$b->directory_id, $branch($c?->branch_id), $c?->name, $c ? $this->status($c) : 'Kayıt yok', $b->currency, (int) $b->net / 10000, $b->net > 0 ? 'Alacak' : ($b->net < 0 ? 'Borç' : 'Kapalı'), $c && ! $c->deleted_at && ! $c->redlined_at ? 'Evet' : 'Hayır'];
            }), [5]);
        $types = ['receivable' => 'Alacak', 'debt' => 'Borç', 'receipt' => 'Tahsilat', 'payment' => 'Ödeme', 'income' => 'Gelir', 'expense' => 'Gider'];
        $rows = (function () use ($query, $contacts, $branch, $types) {
            foreach ($query('entries')->orderBy('id')->cursor() as $e) {
                $c = $contacts->get($e->directory_id);
                $effect = in_array($e->type, ['receivable', 'payment']) ? $e->amount : (in_array($e->type, ['debt', 'receipt']) ? -$e->amount : 0);
                yield [$e->id, $branch($e->branch_id), $e->directory_id, $c?->name ?? $e->person, $types[$e->type] ?? $e->type, $e->date, $e->due, $e->currency, $e->amount / 10000, $effect / 10000, $e->note, $this->json($e->tags), $this->status($e), $e->deleted_at];
            }
        })();
        $this->sheet($writer, 'İşlemler', ['İşlem no', 'Şube', 'Kişi no', 'Kişi / kurum', 'İşlem türü', 'Tarih', 'Vade', 'Para birimi', 'Tutar / gram', 'Cari etkisi (silinmeden önce)', 'Açıklama', 'Etiketler', 'Durum', 'Silinme tarihi'], $rows, [8, 9]);
        $rows = (function () use ($query, $branch) {
            foreach ($query('catalog')->orderBy('id')->cursor() as $p) {
                yield [$p->id, $branch($p->branch_id), $p->name, $p->kind === 'product' ? 'Ürün' : 'Hizmet', $p->unit, $p->price / 10000, $p->currency, $p->description];
            }
        })();
        $this->sheet($writer, 'Ürün ve hizmetler', ['Ürün no', 'Şube', 'Ad', 'Tür', 'Birim', 'Birim fiyat', 'Para birimi', 'Açıklama'], $rows, [5]);
        $rows = (function () use ($query, $branch) {
            foreach ($query('quotes')->orderBy('id')->cursor() as $q) {
                $sender = json_decode($q->sender ?? '{}', true);
                $recipient = json_decode($q->recipient ?? '{}', true);
                yield [$q->id, $branch($q->branch_id), $q->directory_id, $q->person, $q->currency, $q->total / 10000, $q->status, $q->valid_until, $q->note, $this->status($q), $q->created_at, $sender['name'] ?? '', $recipient['email'] ?? '', $recipient['address'] ?? ''];
            }
        })();
        $this->sheet($writer, 'Teklifler', ['Teklif no', 'Şube', 'Kişi no', 'Alıcı', 'Para birimi', 'Toplam', 'Teklif durumu', 'Geçerlilik tarihi', 'Not', 'Kayıt durumu', 'Oluşturulma tarihi', 'Gönderen firma', 'Alıcı e-posta', 'Alıcı adres'], $rows, [5]);
        $rows = (function () use ($query, $branch) {
            foreach ($query('quotes')->orderBy('id')->cursor() as $q) {
                foreach (json_decode($q->items, true) ?: [] as $item) {
                    yield [$q->id, $branch($q->branch_id), $item['catalog_id'] ?? null, $item['description'] ?? '', $item['quantity'] ?? 0, $item['unit'] ?? 'adet', (float) ($item['price'] ?? 0), ($item['subtotal'] ?? 0) / 10000, $q->currency, $this->status($q)];
                }
            }
        })();
        $this->sheet($writer, 'Teklif kalemleri', ['Teklif no', 'Şube', 'Ürün no', 'Ürün / hizmet', 'Miktar', 'Birim', 'Birim fiyat', 'Toplam', 'Para birimi', 'Kayıt durumu'], $rows, [6, 7]);
    }
}
