<?php

namespace App\Services;

use App\Events\PertemuanSelesai;
use App\Models\AbsensiMurid;
use App\Models\AbsensiPengajar;
use App\Models\Jadwal;
use App\Models\Kelas;
use App\Models\Libur;
use App\Models\Murid;
use App\Models\MuridKelas;
use App\Models\Pertemuan;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AbsensiService
{
    public function bukaSesi(array $data, int $pencatatId): Pertemuan
    {
        if (!empty($data['jadwal_id'])) {
            $this->pastikanJadwalCocok(Jadwal::findOrFail($data['jadwal_id']), $data);

            $sudahAda = Pertemuan::where('jadwal_id', $data['jadwal_id'])
                ->where('tanggal', $data['tanggal'])
                ->whereIn('status', ['berlangsung', 'selesai'])
                ->exists();

            if ($sudahAda) {
                throw ValidationException::withMessages([
                    'jadwal_id' => 'Jadwal ini sudah memiliki sesi pada tanggal tersebut.',
                ]);
            }

            // Sesi tanpa jadwal (mis. sesi pengganti) tetap boleh dibuka di hari libur
            $libur = Libur::untukSesi((int) $data['kelas_id'], (int) $data['jadwal_id'], $data['tanggal'])->first();
            if ($libur) {
                throw ValidationException::withMessages([
                    'tanggal' => "Jadwal ini diliburkan pada tanggal tersebut ({$libur->keterangan}). Hapus liburnya dulu bila sesi tetap diadakan.",
                ]);
            }
        }

        $pengajarIds = array_values(array_unique($data['pengajar_ids']));
        unset($data['pengajar_ids']);
        Kelas::findOrFail($data['kelas_id'])->pastikanPengajarKelas($pengajarIds);
        $data['pengajar_id'] = $pengajarIds[0];

        return DB::transaction(function () use ($data, $pengajarIds, $pencatatId) {
            $pertemuan = Pertemuan::create($data);

            // Buat draft absensi untuk semua peserta sesi (default alpha)
            $muridIds = $this->pesertaSesi($pertemuan);

            $now = now();
            $drafts = $muridIds->map(fn ($muridId) => [
                'pertemuan_id' => $pertemuan->id,
                'murid_id'     => $muridId,
                'status'       => 'alpha',
                // User yang membuka sesi (bukan ID pengajar — kolom ini merujuk ke tabel users)
                'dicatat_oleh' => $pencatatId,
                'created_at'   => $now,
                'updated_at'   => $now,
            ])->values()->all();

            if (!empty($drafts)) {
                AbsensiMurid::insert($drafts);
            }

            // Absensi pengajar default hadir untuk setiap pengajar yang bertugas
            foreach ($pengajarIds as $pengajarId) {
                AbsensiPengajar::create([
                    'pertemuan_id' => $pertemuan->id,
                    'pengajar_id'  => $pengajarId,
                    'status'       => 'hadir',
                ]);
            }

            return $pertemuan->load(['kelas', 'program', 'pengajar.user', 'absensiMurid.murid', 'absensiPengajar']);
        });
    }

    /**
     * Tanggal sesi harus sesuai jadwal yang dipilih: kelas sama, hari sama, masih dalam masa
     * berlaku, dan untuk jadwal bulanan jatuh di minggu ke- yang benar. Sesi di luar jadwal
     * (mis. sesi pengganti) dibuka tanpa memilih jadwal.
     */
    public function pastikanJadwalCocok(Jadwal $jadwal, array $data): void
    {
        $hariList = ['senin', 'selasa', 'rabu', 'kamis', 'jumat', 'sabtu', 'minggu'];
        $tanggal  = Carbon::parse($data['tanggal'])->startOfDay();
        $hari     = $hariList[$tanggal->dayOfWeekIso - 1];

        $error = match (true) {
            $jadwal->kelas_id !== null && $jadwal->kelas_id !== (int) $data['kelas_id']
                => 'Jadwal yang dipilih bukan milik kelas ini.',
            $jadwal->hari !== $hari
                => sprintf('Jadwal ini untuk hari %s, sedangkan tanggal yang dipilih hari %s.', ucfirst($jadwal->hari), ucfirst($hari)),
            // Minggu ke- dihitung sama seperti "Jadwal Minggu Ini": ceil(tanggal / 7)
            $jadwal->frekuensi === 'bulanan' && (int) ceil($tanggal->day / 7) !== $jadwal->minggu_ke
                => sprintf('Jadwal ini hanya pada %s minggu ke-%d setiap bulan.', ucfirst($jadwal->hari), $jadwal->minggu_ke),
            $tanggal->lt($jadwal->mulai_berlaku)
                || ($jadwal->selesai_berlaku && $tanggal->gt($jadwal->selesai_berlaku))
                => 'Tanggal yang dipilih di luar masa berlaku jadwal ini.',
            default => null,
        };

        if ($error) {
            throw ValidationException::withMessages(['tanggal' => $error]);
        }
    }

    /**
     * Jadwal aktif untuk kelas (dan program, bila diberikan) pada tanggal tertentu: hari sama,
     * minggu ke- cocok untuk jadwal bulanan, masih berlaku, dan belum dipakai sesi LAIN di tanggal itu.
     * Jadwal khusus kelas diutamakan dibanding jadwal umum (kelas_id null).
     *
     * @return \Illuminate\Support\Collection<int, Jadwal>
     */
    public function kandidatJadwal(int $kelasId, ?int $programId, string $tanggal, ?int $kecualiPertemuanId = null)
    {
        $hariList = ['senin', 'selasa', 'rabu', 'kamis', 'jumat', 'sabtu', 'minggu'];
        $tgl      = Carbon::parse($tanggal)->startOfDay();
        $hari     = $hariList[$tgl->dayOfWeekIso - 1];
        $mingguKe = (int) ceil($tgl->day / 7);

        return Jadwal::query()
            ->when($programId, fn ($q) => $q->where('program_id', $programId))
            ->where(fn ($q) => $q->whereNull('kelas_id')->orWhere('kelas_id', $kelasId))
            ->where('hari', $hari)
            ->where(function ($q) use ($mingguKe) {
                $q->where('frekuensi', 'mingguan')
                  ->orWhere(fn ($q2) => $q2->where('frekuensi', 'bulanan')->where('minggu_ke', $mingguKe));
            })
            ->where('mulai_berlaku', '<=', $tgl->toDateString())
            ->where(fn ($q) => $q->whereNull('selesai_berlaku')->orWhere('selesai_berlaku', '>=', $tgl->toDateString()))
            ->orderByDesc('kelas_id')
            ->get()
            ->filter(fn (Jadwal $j) => ! Pertemuan::where('jadwal_id', $j->id)
                ->where('tanggal', $tgl->toDateString())
                ->when($kecualiPertemuanId, fn ($q) => $q->where('id', '!=', $kecualiPertemuanId))
                ->whereIn('status', ['berlangsung', 'selesai'])
                ->exists())
            ->values();
    }

    /**
     * Tentukan jadwal untuk sesi yang BELUM punya jadwal_id (dipakai Asisten AI), hanya berdasarkan
     * tanggal/kelas/program — jam boleh belum diketahui. Bila ada beberapa kandidat, dipilih yang
     * jam mulainya sama dengan $jamMulai; jika tetap ambigu dikembalikan null (jangan menebak).
     */
    public function cariJadwalUntukTanggal(int $kelasId, ?int $programId, string $tanggal, ?string $jamMulai = null): ?Jadwal
    {
        $kandidat = $this->kandidatJadwal($kelasId, $programId, $tanggal);

        if ($kandidat->count() === 1) {
            return $kandidat->first();
        }

        if ($kandidat->count() > 1 && $jamMulai) {
            $cocok = $kandidat->filter(fn (Jadwal $j) => substr((string) $j->jam_mulai, 0, 5) === substr($jamMulai, 0, 5));

            return $cocok->count() === 1 ? $cocok->first() : null;
        }

        return null;
    }

    /**
     * Cari jadwal aktif yang cocok untuk pertemuan berdasarkan tanggal, kelas, program, dan jam.
     * Mengembalikan Jadwal jika ada yang cocok, atau null jika tidak ada (sesi di luar jadwal).
     */
    public function cariJadwalCocok(Pertemuan $pertemuan, string $jamMulai, ?string $jamSelesai = null): ?Jadwal
    {
        $tanggal = Carbon::parse($pertemuan->tanggal)->startOfDay();

        $kandidat = $this->kandidatJadwal(
            (int) $pertemuan->kelas_id,
            $pertemuan->program_id ? (int) $pertemuan->program_id : null,
            $tanggal->toDateString(),
            $pertemuan->id,
        );

        if ($kandidat->isEmpty()) {
            return null;
        }

        $jamMulaiClean   = substr($jamMulai, 0, 5);
        $jamSelesaiClean = $jamSelesai ? substr($jamSelesai, 0, 5) : null;

        // 1. Prioritas 1: Cocok persis jam mulai DAN jam selesai
        if ($jamSelesaiClean) {
            $cocokPersis = $kandidat->first(function (Jadwal $j) use ($jamMulaiClean, $jamSelesaiClean) {
                return substr($j->jam_mulai, 0, 5) === $jamMulaiClean
                    && substr((string) $j->jam_selesai, 0, 5) === $jamSelesaiClean;
            });

            if ($cocokPersis) {
                return $cocokPersis;
            }
        }

        // 2. Prioritas 2: Jika pertemuan saat ini sudah terhubung ke jadwal kandidat dan jam mulainya masih cocok
        if ($pertemuan->jadwal_id) {
            $jadwalSekarang = $kandidat->firstWhere('id', $pertemuan->jadwal_id);
            if ($jadwalSekarang && substr($jadwalSekarang->jam_mulai, 0, 5) === $jamMulaiClean) {
                return $jadwalSekarang;
            }
        }

        // 3. Prioritas 3: Jadwal kandidat yang cocok jam mulainya
        $cocokJamMulai = $kandidat->filter(function (Jadwal $j) use ($jamMulaiClean) {
            return substr($j->jam_mulai, 0, 5) === $jamMulaiClean;
        });

        if ($cocokJamMulai->count() === 1) {
            return $cocokJamMulai->first();
        }

        if ($cocokJamMulai->count() > 1) {
            if ($jamSelesaiClean) {
                return $cocokJamMulai->sortBy(function (Jadwal $j) use ($jamSelesaiClean) {
                    return abs(strtotime(substr((string) $j->jam_selesai, 0, 5)) - strtotime($jamSelesaiClean));
                })->first();
            }
            return $cocokJamMulai->first();
        }

        return null;
    }

    /**
     * Tentukan dan sinkronkan jadwal_id saat sesi diperbarui:
     * - Jika jadwal_id diberikan secara eksplisit, divalidasi kecocokannya.
     * - Jika jam mulai/selesai diubah, dicari jadwal yang cocok secara otomatis (atau dilepas jika di luar jadwal).
     */
    public function sinkronJadwalPertemuan(Pertemuan $pertemuan, array &$data): void
    {
        $jamMulaiBaru   = $data['jam_mulai'] ?? substr($pertemuan->jam_mulai, 0, 5);
        $jamSelesaiBaru = $data['jam_selesai'] ?? ($pertemuan->jam_selesai ? substr((string) $pertemuan->jam_selesai, 0, 5) : null);

        // Kasus 1: jadwal_id dikirim eksplisit
        if (array_key_exists('jadwal_id', $data)) {
            if (!empty($data['jadwal_id'])) {
                $jadwal = Jadwal::findOrFail($data['jadwal_id']);
                $this->pastikanJadwalCocok($jadwal, [
                    'tanggal'  => $pertemuan->tanggal->toDateString(),
                    'kelas_id' => $pertemuan->kelas_id,
                ]);

                if ($jadwal->program_id !== $pertemuan->program_id) {
                    throw ValidationException::withMessages([
                        'jadwal_id' => 'Jadwal yang dipilih untuk program yang berbeda.',
                    ]);
                }

                $sudahDipakai = Pertemuan::where('jadwal_id', $jadwal->id)
                    ->where('tanggal', $pertemuan->tanggal->toDateString())
                    ->where('id', '!=', $pertemuan->id)
                    ->whereIn('status', ['berlangsung', 'selesai'])
                    ->exists();

                if ($sudahDipakai) {
                    throw ValidationException::withMessages([
                        'jadwal_id' => 'Jadwal ini sudah digunakan oleh sesi lain pada tanggal tersebut.',
                    ]);
                }

                // Jika jam mulai diubah dan tidak sesuai dengan jadwal yang dipilih, re-evaluasi jadwal yang cocok
                if (isset($data['jam_mulai']) && substr($jadwal->jam_mulai, 0, 5) !== substr($jamMulaiBaru, 0, 5)) {
                    $jadwalCocok = $this->cariJadwalCocok($pertemuan, $jamMulaiBaru, $jamSelesaiBaru);
                    $data['jadwal_id'] = $jadwalCocok?->id;
                } else {
                    $data['jadwal_id'] = $jadwal->id;
                }
            } else {
                $data['jadwal_id'] = null;
            }
            return;
        }

        // Kasus 2: jadwal_id tidak dikirim, tetapi jam mulai atau jam selesai diubah
        if (isset($data['jam_mulai']) || isset($data['jam_selesai'])) {
            $jadwalCocok = $this->cariJadwalCocok($pertemuan, $jamMulaiBaru, $jamSelesaiBaru);
            $data['jadwal_id'] = $jadwalCocok?->id;
        }
    }

    public function inputAbsensiBulk(Pertemuan $pertemuan, array $absensiData, int $pencatatId): void
    {
        if ($pertemuan->status !== 'berlangsung') {
            throw ValidationException::withMessages([
                'status' => 'Absensi hanya bisa diisi pada sesi yang sedang berlangsung.',
            ]);
        }

        $now = now();
        $upsertData = collect($absensiData)->map(fn ($item) => [
            'pertemuan_id' => $pertemuan->id,
            'murid_id'     => $item['murid_id'],
            'status'       => $item['status'],
            'catatan'      => $item['keterangan'] ?? null,
            'dicatat_oleh' => $pencatatId,
            'created_at'   => $now,
            'updated_at'   => $now,
        ])->all();

        AbsensiMurid::upsert(
            $upsertData,
            ['pertemuan_id', 'murid_id'],
            ['status', 'catatan', 'dicatat_oleh', 'updated_at']
        );
    }

    /**
     * @param  bool  $kirimNotifikasi  false bila pemanggil ingin memicu PertemuanSelesai sendiri
     *                                 (mis. setelah transaksi commit) atau tidak sama sekali
     */
    public function tutupSesi(Pertemuan $pertemuan, string $jamSelesai, bool $kirimNotifikasi = true): Pertemuan
    {
        if ($pertemuan->status !== 'berlangsung') {
            throw ValidationException::withMessages([
                'status' => 'Sesi ini tidak sedang berlangsung.',
            ]);
        }

        if ($jamSelesai <= substr($pertemuan->jam_mulai, 0, 5)) {
            throw ValidationException::withMessages([
                'jam_selesai' => 'Jam selesai harus setelah jam mulai (' . substr($pertemuan->jam_mulai, 0, 5) . ').',
            ]);
        }

        // Validasi semua peserta sesi sudah punya absensi (murid yang didaftarkan setelah sesi
        // dibuka belum punya baris absensi → tambahkan dulu lewat "Perbarui daftar murid")
        $belumAda = $this->pesertaSesi($pertemuan)->diff($pertemuan->absensiMurid()->pluck('murid_id'));

        if ($belumAda->isNotEmpty()) {
            throw ValidationException::withMessages([
                'absensi' => "Ada {$belumAda->count()} murid yang belum ada di daftar absensi. Klik \"Perbarui daftar murid\" lalu isi statusnya.",
            ]);
        }

        $pertemuan->update([
            'status'      => 'selesai',
            'jam_selesai' => $jamSelesai,
        ]);

        if ($kirimNotifikasi) {
            event(new PertemuanSelesai($pertemuan));
        }

        return $pertemuan->fresh(['kelas', 'program', 'pengajar.user', 'absensiMurid.murid', 'absensiPengajar']);
    }

    /**
     * Peserta sebuah sesi: murid aktif di kelasnya yang sudah bergabung pada tanggal sesi
     * (tanggal bergabung kosong dianggap sudah bergabung).
     */
    public function pesertaSesi(Pertemuan $pertemuan): Collection
    {
        return MuridKelas::where('kelas_id', $pertemuan->kelas_id)
            ->where('status', 'aktif')
            ->whereNull('tanggal_keluar')
            ->whereHas('murid', fn ($q) => $q->where(fn ($q) => $q
                ->whereNull('tanggal_masuk')
                ->orWhere('tanggal_masuk', '<=', $pertemuan->tanggal->toDateString())))
            ->pluck('murid_id')
            ->unique()
            ->values();
    }

    /**
     * Tambahkan peserta sesi yang belum ada di daftar absensi (mis. murid baru didaftarkan setelah
     * sesi dibuka) dengan status awal alpha. Absensi yang sudah terisi tidak diubah sama sekali.
     *
     * @return Collection<int, string> nama murid yang ditambahkan
     */
    public function sinkronMurid(Pertemuan $pertemuan, int $pencatatId): Collection
    {
        $baru = $this->pesertaSesi($pertemuan)->diff($pertemuan->absensiMurid()->pluck('murid_id'))->values();

        if ($baru->isNotEmpty()) {
            $now = now();
            AbsensiMurid::insertOrIgnore($baru->map(fn ($muridId) => [
                'pertemuan_id' => $pertemuan->id,
                'murid_id'     => $muridId,
                'status'       => 'alpha',
                'dicatat_oleh' => $pencatatId,
                'created_at'   => $now,
                'updated_at'   => $now,
            ])->all());
        }

        return Murid::whereIn('id', $baru)->orderBy('nama')->pluck('nama');
    }

    /**
     * Rekap kehadiran per murid di satu kelas untuk sekumpulan pertemuan (mis. satu bulan).
     * Untuk tiap murid, pertemuan dihitung sejak absensi pertamanya di kelas itu, agar murid yang
     * baru bergabung tidak dianggap absen di pertemuan sebelum ia masuk, dan hanya sampai tanggal
     * keluarnya bila ia sudah tidak menjadi anggota kelas (nonaktif, pindah, naik kelas). Murid
     * tanpa absensi sama sekali di kelas itu dihitung terhadap seluruh pertemuan.
     *
     * @param  Collection<int, Pertemuan>  $pertemuan  pertemuan periode (butuh id & tanggal)
     * @param  Collection<int, int>|null  $muridIds  batasi ke murid tertentu (mis. murid aktif); null = murid yang punya absensi
     * @return Collection<int, array> per murid_id
     */
    public function rekapKehadiranPerMurid(int $kelasId, Collection $pertemuan, ?Collection $muridIds = null): Collection
    {
        $absensi = AbsensiMurid::whereIn('pertemuan_id', $pertemuan->pluck('id'))
            ->when($muridIds, fn ($q) => $q->whereIn('murid_id', $muridIds))
            ->get(['pertemuan_id', 'murid_id', 'status'])
            ->groupBy('murid_id');

        $ids = ($muridIds ?? $absensi->keys())->values();

        $mulai = AbsensiMurid::join('pertemuan', 'pertemuan.id', '=', 'absensi_murid.pertemuan_id')
            ->where('pertemuan.kelas_id', $kelasId)
            ->whereIn('absensi_murid.murid_id', $ids)
            ->groupBy('absensi_murid.murid_id')
            ->selectRaw('absensi_murid.murid_id, min(pertemuan.tanggal) as mulai')
            ->pluck('mulai', 'murid_id');

        $sampai = $this->batasAkhirKeanggotaan($kelasId, $ids);
        $nama   = Murid::withTrashed()->whereIn('id', $ids)->pluck('nama', 'id');

        return $ids->mapWithKeys(function ($muridId) use ($absensi, $mulai, $sampai, $nama, $pertemuan) {
            $counts = $absensi->get($muridId, collect())->countBy('status');
            $hadir  = ($counts['hadir'] ?? 0) + ($counts['terlambat'] ?? 0);
            $sejak  = $mulai->get($muridId) ? substr($mulai->get($muridId), 0, 10) : null;
            $hingga = $sampai->get($muridId);
            $total  = $pertemuan->filter(function ($p) use ($sejak, $hingga) {
                $tgl = $p->tanggal->toDateString();
                return (! $sejak || $tgl >= $sejak) && (! $hingga || $tgl <= $hingga);
            })->count();

            return [$muridId => [
                'murid_id'        => $muridId,
                'nama'            => $nama->get($muridId),
                'tanggal_keluar'  => $hingga,
                'hadir'           => $counts['hadir'] ?? 0,
                'terlambat'       => $counts['terlambat'] ?? 0,
                'izin'            => $counts['izin'] ?? 0,
                'sakit'           => $counts['sakit'] ?? 0,
                'alpha'           => $counts['alpha'] ?? 0,
                'total_pertemuan' => $total,
                'persentase'      => $total > 0 ? round(($hadir / $total) * 100, 1) : 0,
            ]];
        });
    }

    /**
     * Tanggal terakhir murid tercatat sebagai anggota kelas, untuk murid yang sudah keluar
     * (nonaktif, pindah, naik kelas, dihapus). Murid yang masih anggota aktif tidak punya batas.
     * Bila ada absensi setelah tanggal keluar, batasnya ikut mundur ke absensi terakhir itu
     * agar persentase tidak melebihi 100%.
     *
     * @return Collection<int, string> murid_id => Y-m-d
     */
    public function batasAkhirKeanggotaan(int $kelasId, Collection $muridIds): Collection
    {
        if ($muridIds->isEmpty()) {
            return collect();
        }

        $keluar = MuridKelas::where('kelas_id', $kelasId)
            ->whereIn('murid_id', $muridIds)
            ->get(['murid_id', 'tanggal_keluar'])
            ->groupBy('murid_id')
            ->reject(fn ($rows) => $rows->contains(fn ($r) => $r->tanggal_keluar === null))
            ->map(fn ($rows) => $rows->max(fn ($r) => $r->tanggal_keluar->toDateString()));

        if ($keluar->isEmpty()) {
            return $keluar;
        }

        $absensiTerakhir = AbsensiMurid::join('pertemuan', 'pertemuan.id', '=', 'absensi_murid.pertemuan_id')
            ->where('pertemuan.kelas_id', $kelasId)
            ->whereIn('absensi_murid.murid_id', $keluar->keys())
            ->groupBy('absensi_murid.murid_id')
            ->selectRaw('absensi_murid.murid_id, max(pertemuan.tanggal) as akhir')
            ->pluck('akhir', 'murid_id');

        return $keluar->map(function ($tgl, $muridId) use ($absensiTerakhir) {
            $akhir = $absensiTerakhir->get($muridId) ? substr($absensiTerakhir->get($muridId), 0, 10) : null;
            return $akhir && $akhir > $tgl ? $akhir : $tgl;
        });
    }

    public function hitungPersentaseKehadiran(int $muridId, int $bulan, int $tahun): float
    {
        $pertemuanIds = Pertemuan::selesai()
            ->whereHas('absensiMurid', fn ($q) => $q->where('murid_id', $muridId))
            ->whereMonth('tanggal', $bulan)
            ->whereYear('tanggal', $tahun)
            ->pluck('id');

        $total = $pertemuanIds->count();
        if ($total === 0) {
            return 0.0;
        }

        $hadir = AbsensiMurid::whereIn('pertemuan_id', $pertemuanIds)
            ->where('murid_id', $muridId)
            ->whereIn('status', ['hadir', 'terlambat'])
            ->count();

        return round(($hadir / $total) * 100, 1);
    }
}
