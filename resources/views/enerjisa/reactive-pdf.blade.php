<!DOCTYPE html>
<html lang="tr"><head><meta charset="utf-8"><title>Reaktif enerji analizi</title>
<style>
@page { margin: 26px 28px 35px; }
body { font-family: 'DejaVu Sans', sans-serif; font-size: 9px; color: #243347; }
h1 { font-size: 20px; margin: 0 0 8px; } p { margin: 5px 0; }
.meta { background: #edf3f6; padding: 12px; margin: 12px 0; }
table { width: 100%; border-collapse: collapse; table-layout: fixed; }
th { background: #e8edf3; text-align: left; } th, td { padding: 6px; border: 1px solid #dce3e9; overflow-wrap: break-word; }
thead { display: table-header-group; } tr { page-break-inside: avoid; }
.number { text-align: right; } .alert { color: #a63828; font-weight: bold; } .muted { color: #607080; } .note { margin: 12px 0; }
</style></head><body>
<h1>Reaktif enerji analizi</h1><p>ReaktifRadar · {{ now('Europe/Istanbul')->format('d.m.Y H:i') }} (İstanbul)</p>
<div class="meta"><p><strong>Tesisat sahibi:</strong> {{ $owner ?: 'Bilgi bulunmuyor' }}</p>
<p><strong>Tesisat:</strong> {{ $filters['installation'] }} · <strong>Sayaç:</strong> {{ $filters['meter'] }}</p>
<p><strong>Tarih aralığı:</strong> {{ $filters['start'] }} – {{ $filters['end'] }} · {{ ['hourly' => 'Saatlik', 'daily' => 'Günlük', 'monthly' => 'Aylık'][$filters['period']] }}</p>
<p><strong>Filtre:</strong> {{ ['all' => 'Tüm dönemler', 'alert' => 'Yalnızca eşik aşımı', 'invalid' => 'Hesaplanamayanlar'][$filters['status']] }} · <strong>Çıktıdaki dönem:</strong> {{ count($exportRows) }}</p>
<p>Son ölçüm: {{ $lastReading?->time->format('d.m.Y H:i') ?? 'Yok' }}</p></div>
<p class="note">Endüktif eşik: %20 · Kapasitif eşik: %15. Sınıra eşit değerler aşım sayılmaz. Oran = reaktif endeks farkı ÷ aktif endeks farkı × 100. “—” hesaplanamayan değeri belirtir.</p>
<table><thead><tr><th style="width:22%">Dönem / durum</th><th style="width:20%">Ölçüm aralığı</th><th>Aktif fark<br>kWh</th><th>Endüktif fark<br>kVArh</th><th>Kapasitif fark<br>kVArh</th><th>Endüktif<br>%</th><th>Kapasitif<br>%</th></tr></thead><tbody>
@forelse($exportRows as $row)
<tr><td><strong>{{ $row['label'] }}</strong><br><span class="{{ $row['status'] === 'alert' ? 'alert' : 'muted' }}">{{ $row['message'] }}</span>@if($row['partial'])<br>Kısmi dönem
@endif</td>
<td>{{ $row['first']?->time->format('d.m.Y H:i') ?? 'Başlangıç kaydı yok' }}<br>{{ $row['last']?->time->format('d.m.Y H:i') ?? 'Bitiş kaydı yok' }}</td>
@foreach(['activeDelta', 'inductiveDelta', 'capacitiveDelta', 'inductiveRatio', 'capacitiveRatio'] as $field)
<td class="number {{ ($field === 'inductiveRatio' && $row['inductiveAlert']) || ($field === 'capacitiveRatio' && $row['capacitiveAlert']) ? 'alert' : '' }}">{{ $row[$field] !== null ? number_format((float) $row[$field], 3, ',', '.') : '—' }}</td>
@endforeach</tr>
@empty<tr><td colspan="7">Bu filtreye uyan dönem yok.</td></tr>@endforelse
</tbody></table>
</body></html>
