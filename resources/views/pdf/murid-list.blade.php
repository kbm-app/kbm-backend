<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
@include('pdf.partials.font')
<style>
  @page { margin: 15mm 18mm 24mm 18mm; }
  * { box-sizing: border-box; }
  body, h1, h2 { margin: 0; padding: 0; }
  body { font-family: 'Poppins', 'DejaVu Sans', sans-serif; font-size: 10px; color: #1e293b; }

  .header { text-align: center; padding-bottom: 12px; border-bottom: 2px solid #334155; margin-bottom: 10px; }
  .header h1 { font-size: 15px; font-weight: bold; letter-spacing: 0.5px; }
  .header h2 { font-size: 11px; font-weight: normal; color: #475569; margin-top: 2px; }

  .meta { display: flex; justify-content: space-between; margin-bottom: 10px; font-size: 9px; color: #64748b; }

  .filter-info { font-size: 9px; color: #475569; margin-bottom: 8px; }
  .filter-info span { background: #f1f5f9; padding: 2px 6px; border-radius: 3px; margin-right: 4px; }

  table { width: 100%; border-collapse: collapse; }
  thead tr { background-color: #334155; color: #f8fafc; }
  thead th { padding: 6px 7px; text-align: left; font-size: 9px; font-weight: bold; letter-spacing: 0.3px; }
  tbody tr:nth-child(even) { background-color: #f8fafc; }
  tbody tr:nth-child(odd) { background-color: #ffffff; }
  tbody td { padding: 5px 7px; border-bottom: 1px solid #e2e8f0; vertical-align: top; }

  .wali-line { margin-bottom: 4px; }
  .wali-line:last-child { margin-bottom: 0; }
  .wali-empty { color: #94a3b8; }

  .badge { display: inline-block; padding: 1px 6px; border-radius: 10px; font-size: 8px; font-weight: bold; }
  .badge-aktif     { background: #dcfce7; color: #166534; }
  .badge-nonaktif  { background: #fee2e2; color: #991b1b; }
  .badge-alumni    { background: #dbeafe; color: #1e40af; }
  .badge-pindah    { background: #fef9c3; color: #854d0e; }

  .footer { position: fixed; bottom: -14mm; width: 100%; border-top: 1px solid #e2e8f0; padding-top: 5px; display: flex; justify-content: space-between; font-size: 8px; color: #94a3b8; }
  .page-number:after { content: counter(page) " / " counter(pages); }
</style>
</head>
<body>

@php
  $hubunganLabel = [
    'ayah'      => 'Ayah',
    'ibu'       => 'Ibu',
    'kakak'     => 'Kakak',
    'nenek'     => 'Nenek',
    'kakek'     => 'Kakek',
    'wali_lain' => 'Wali Lain',
  ];

  $isValidPhone = function ($phone) {
      $digits = preg_replace('/\D/', '', (string) $phone);
      return (bool) preg_match('/^(0|62)8[0-9]{7,12}$/', $digits);
  };
@endphp

<div class="header">
  <h1>DAFTAR MURID</h1>
</div>

<div class="meta">
  <span>Dicetak oleh: {{ $cetakOleh }}</span>
  <span>Tanggal cetak: {{ now()->translatedFormat('d F Y, H:i') }}</span>
</div>

@if(count($filterLabel) > 0)
<div class="filter-info">
  Filter:
  @foreach($filterLabel as $label)
    <span>{{ $label }}</span>
  @endforeach
</div>
@endif

@php
  $judul = [
    'nama' => 'Nama', 'tempat_lahir' => 'Tempat Lahir', 'jenis_kelamin' => 'Jenis Kelamin',
    'tanggal_lahir' => 'Tgl Lahir', 'tanggal_masuk' => 'Tgl Masuk', 'kelas' => 'Kelas',
    'status' => 'Status', 'nama_wali' => 'Nama Wali', 'hp_wali' => 'No. HP Wali',
    'pekerjaan_wali' => 'Pekerjaan Wali', 'alamat' => 'Alamat',
  ];
  $kolom = $kolom ?? array_keys($judul);
  $perWali = ['nama_wali', 'hp_wali', 'pekerjaan_wali'];
@endphp

<table>
  <thead>
    <tr>
      <th style="width:28px">No</th>
      @foreach($kolom as $k)
        <th>{{ $judul[$k] }}</th>
      @endforeach
    </tr>
  </thead>
  <tbody>
    @forelse($murid as $i => $m)
    <tr>
      <td>{{ $i + 1 }}</td>
      @foreach($kolom as $k)
      <td>
        @switch($k)
          @case('nama') {{ $m->nama }} @break
          @case('tempat_lahir') {{ $m->tempat_lahir ?: '-' }} @break
          @case('jenis_kelamin') {{ $m->jenis_kelamin === 'L' ? 'Laki-laki' : 'Perempuan' }} @break
          @case('tanggal_lahir') {{ $m->tanggal_lahir?->format('d/m/Y') }} @break
          @case('tanggal_masuk') {{ $m->tanggal_masuk?->format('d/m/Y') }} @break
          @case('kelas') {{ $m->kelasAktif->map(fn($mk) => $mk->kelas->nama)->join(', ') ?: '-' }} @break
          @case('status') <span class="badge badge-{{ $m->status }}">{{ ucfirst($m->status) }}</span> @break
          @case('alamat') {{ $m->alamat ?: '-' }} @break
          @default
            @forelse($m->waliMurid as $wali)
              @if($k === 'nama_wali')
                <div class="wali-line">{{ $wali->nama }} ({{ $hubunganLabel[$wali->hubungan] ?? $wali->hubungan }})</div>
              @elseif($k === 'hp_wali')
                @php $validPhones = collect($wali->phones ?? [])->filter($isValidPhone)->values(); @endphp
                <div class="wali-line">{{ $validPhones->isNotEmpty() ? $validPhones->join(', ') : 'Tidak memiliki nomor HP' }}</div>
              @else
                <div class="wali-line">{{ $wali->pekerjaan ?: '-' }}</div>
              @endif
            @empty
              <span class="wali-empty">-</span>
            @endforelse
        @endswitch
      </td>
      @endforeach
    </tr>
    @empty
    <tr>
      <td colspan="{{ count($kolom) + 1 }}" style="text-align:center; color:#94a3b8; padding:20px">Tidak ada data</td>
    </tr>
    @endforelse
  </tbody>
</table>

<div class="footer">
  <span>Total: {{ $murid->count() }} murid</span>
  <span>Halaman <span class="page-number"></span></span>
</div>

</body>
</html>
