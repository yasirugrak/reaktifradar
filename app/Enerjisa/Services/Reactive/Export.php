<?php

namespace App\Enerjisa\Services\Reactive;

use Dompdf\Dompdf;
use Dompdf\Options as PdfOptions;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class Export
{
    public function pdf(array $data): Response
    {
        $pdf = new Dompdf(new PdfOptions(['defaultFont' => 'DejaVu Sans', 'isRemoteEnabled' => false, 'isPhpEnabled' => false]));
        $pdf->setPaper('A4', 'landscape');
        $pdf->loadHtml(view('enerjisa.reactive-pdf', $data)->render(), 'UTF-8');
        $pdf->render();
        $pdf->getCanvas()->page_text(740, 575, '{PAGE_NUM} / {PAGE_COUNT}', null, 8);

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="enerjisa-reaktif-analiz.pdf"',
            'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function xlsx(array $data): StreamedResponse
    {
        return response()->streamDownload(function () use ($data): void {
            $writer = new Writer;
            $writer->openToFile('php://output');
            try {
                $header = (new Style)->setFontBold()->setBackgroundColor('E8EDF3')->setShouldWrapText();
                $writer->getCurrentSheet()->setName('Rapor bilgileri');
                $writer->getCurrentSheet()->setColumnWidth(30, 1);
                $writer->getCurrentSheet()->setColumnWidth(65, 2);
                foreach ([
                    ['Reaktif enerji analizi', 'ReaktifRadar'],
                    ['Tesisat sahibi', $data['owner'] ?? ''],
                    ['Tesisat', $data['filters']['installation']], ['Sayaç', $data['filters']['meter']],
                    ['Başlangıç', $data['filters']['start']], ['Bitiş', $data['filters']['end']],
                    ['Dönem', ['hourly' => 'Saatlik', 'daily' => 'Günlük', 'monthly' => 'Aylık'][$data['filters']['period']]],
                    ['Durum filtresi', ['all' => 'Tüm dönemler', 'alert' => 'Yalnızca eşik aşımı', 'invalid' => 'Hesaplanamayanlar'][$data['filters']['status']]],
                    ['Dışa aktarılan dönem', count($data['exportRows'])],
                    ['Endüktif eşik (%)', 20], ['Kapasitif eşik (%)', 15],
                    ['Oluşturulma (İstanbul)', now('Europe/Istanbul')->format('d.m.Y H:i')],
                    ['Not', 'Boş sayısal hücreler hesaplanamayan değerlerdir. Oranlar yüzde puanıdır.'],
                ] as $values) {
                    $writer->addRow($this->row($values));
                }
                $sheet = $writer->addNewSheetAndMakeItCurrent();
                $sheet->setName('Dönemler');
                $sheet->setSheetView((new SheetView)->setFreezeRow(2));
                $sheet->setColumnWidth(24, ...range(1, 14));
                $writer->addRow($this->row(['Tesisat', 'Sayaç', 'Dönem', 'İlk ölçüm', 'Son ölçüm', 'Aktif fark (kWh)', 'Endüktif fark (kVArh)', 'Kapasitif fark (kVArh)', 'Endüktif (%)', 'Kapasitif (%)', 'Endüktif eşik aşımı', 'Kapasitif eşik aşımı', 'Durum', 'Kısmi dönem'], $header));
                foreach ($data['exportRows'] as $row) {
                    $numbers = array_map(fn ($key) => $row[$key] === null ? null : (float) $row[$key], ['activeDelta', 'inductiveDelta', 'capacitiveDelta', 'inductiveRatio', 'capacitiveRatio']);
                    $writer->addRow($this->row([
                        $data['filters']['installation'], $data['filters']['meter'], $row['label'],
                        $row['first']?->time->format('d.m.Y H:i:s'), $row['last']?->time->format('d.m.Y H:i:s'),
                        ...$numbers, $row['inductiveAlert'] ? 'Evet' : 'Hayır', $row['capacitiveAlert'] ? 'Evet' : 'Hayır',
                        $row['message'], $row['partial'] ? 'Evet' : 'Hayır',
                    ]));
                }
            } finally {
                $writer->close();
            }
        }, 'enerjisa-reaktif-analiz.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function row(array $values, ?Style $style = null): Row
    {
        return new Row(array_map(fn ($value) => is_string($value)
            ? new StringCell($value, null)
            : Cell::fromValue($value, is_float($value) ? (new Style)->setFormat('0.000') : null), $values), $style);
    }
}
