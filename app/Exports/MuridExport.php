<?php

namespace App\Exports;

use App\Models\Murid;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Illuminate\Support\Collection;

class MuridExport implements FromCollection, WithHeadings, WithStyles, ShouldAutoSize, WithTitle
{
    /** Kolom yang bisa dipilih (kunci => judul). Kolom "No" selalu tampil. */
    public const COLUMNS = [
        'nama'           => 'Nama',
        'tempat_lahir'   => 'Tempat Lahir',
        'jenis_kelamin'  => 'Jenis Kelamin',
        'tanggal_lahir'  => 'Tanggal Lahir',
        'tanggal_masuk'  => 'Tanggal Masuk',
        'kelas'          => 'Kelas',
        'status'         => 'Status',
        'nama_wali'      => 'Nama Wali',
        'hp_wali'        => 'No. HP Wali',
        'pekerjaan_wali' => 'Pekerjaan Wali',
        'alamat'         => 'Alamat',
    ];

    public const DEFAULT_EXCEL = ['nama', 'tempat_lahir', 'jenis_kelamin', 'tanggal_lahir', 'tanggal_masuk',
                                  'kelas', 'status', 'nama_wali', 'hp_wali', 'alamat'];

    public const DEFAULT_PDF = ['nama', 'jenis_kelamin', 'tanggal_lahir', 'kelas', 'status',
                                'nama_wali', 'hp_wali', 'pekerjaan_wali'];

    /** @var string[] */
    private array $columns;

    public function __construct(private array $filters = [], ?array $columns = null)
    {
        $this->columns = $columns ?: self::DEFAULT_EXCEL;
    }

    /** Saring input pengguna: hanya kunci valid, urutan mengikuti COLUMNS. */
    public static function sanitizeColumns(mixed $input, array $default = self::DEFAULT_EXCEL): array
    {
        if (!is_array($input)) {
            return $default;
        }
        $valid = array_values(array_filter(
            array_keys(self::COLUMNS),
            fn ($k) => in_array($k, $input, true)
        ));

        return $valid ?: $default;
    }

    public function collection(): Collection
    {
        $query = Murid::with(['waliMurid', 'kelasAktif.kelas'])
            ->when($this->filters['search'] ?? null, fn ($q, $v) => $q->where('nama', 'ilike', "%{$v}%"))
            ->when($this->filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when(in_array($this->filters['jenis_kelamin'] ?? null, ['L', 'P'], true), fn ($q) =>
                $q->where('jenis_kelamin', $this->filters['jenis_kelamin'])
            )
            ->when($this->filters['kelas_id'] ?? null, fn ($q, $v) =>
                $q->whereHas('kelasAktif', fn ($k) => $k->whereIn('kelas_id', (array) $v))
            )
            ->when($this->filters['usia_min'] ?? null, fn ($q, $v) =>
                $q->whereRaw("DATE_PART('year', AGE(CURRENT_DATE, tanggal_lahir)) >= ?", [$v])
            )
            ->when($this->filters['usia_max'] ?? null, fn ($q, $v) =>
                $q->whereRaw("DATE_PART('year', AGE(CURRENT_DATE, tanggal_lahir)) <= ?", [$v])
            )
            ->orderBy('nama')
            ->get();

        return $query->map(function (Murid $murid, int $index) {
            $waliUtama = $murid->waliMurid->firstWhere('is_primary', true)
                ?? $murid->waliMurid->first();

            $kelasNama = $murid->kelasAktif->map(fn ($mk) => $mk->kelas->nama)->join(', ');

            $semua = [
                'nama'           => $murid->nama,
                'tempat_lahir'   => $murid->tempat_lahir ?? '',
                'jenis_kelamin'  => $murid->jenis_kelamin === 'L' ? 'Laki-laki' : 'Perempuan',
                'tanggal_lahir'  => $murid->tanggal_lahir?->format('d/m/Y') ?? '',
                'tanggal_masuk'  => $murid->tanggal_masuk?->format('d/m/Y') ?? '',
                'kelas'          => $kelasNama,
                'status'         => ucfirst($murid->status),
                'nama_wali'      => $waliUtama?->nama ?? '',
                'hp_wali'        => $waliUtama ? implode(', ', $waliUtama->phones ?? []) : '',
                'pekerjaan_wali' => $waliUtama?->pekerjaan ?? '',
                'alamat'         => $murid->alamat ?? '',
            ];

            return ['no' => $index + 1] + array_intersect_key($semua, array_flip($this->columns));
        });
    }

    public function headings(): array
    {
        return array_merge(['No'], array_map(fn ($k) => self::COLUMNS[$k], $this->columns));
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => ['font' => ['bold' => true], 'fill' => [
                'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'E2E8F0'],
            ]],
        ];
    }

    public function title(): string
    {
        return 'Data Murid';
    }
}
