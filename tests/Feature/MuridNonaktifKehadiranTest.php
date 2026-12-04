<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\LaporanMusyawarah;
use App\Models\Murid;
use App\Models\Musyawarah;
use App\Models\Pertemuan;
use App\Models\User;
use App\Services\AbsensiService;
use App\Services\MuridService;
use App\Services\MusyawarahService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Murid yang keluar/nonaktif tidak boleh terus dicatat alpha, dan persentase kehadirannya di rekap
 * kelas & musyawarah hanya dihitung selama ia menjadi anggota kelas.
 *
 * Migrasi memakai SQL khusus PostgreSQL (DB_CONNECTION=pgsql DB_DATABASE=kbm_testing).
 */
class MuridNonaktifKehadiranTest extends TestCase
{
    use RefreshDatabase;

    private int $kelasId;
    private int $programId;
    private int $pengajarId;
    private int $adminId;
    private int $aktifId;
    private int $keluarId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminId = User::factory()->create(['role' => UserRole::SuperAdmin])->id;
        $userPengajar  = User::factory()->create(['role' => UserRole::Pengajar])->id;
        $now           = now();

        $this->programId = DB::table('program')->insertGetId([
            'nama' => 'Pengajian Rutin', 'jenis' => 'pengajian_rutin', 'is_aktif' => true,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->kelasId = DB::table('kelas')->insertGetId([
            'nama' => 'PAUD', 'is_aktif' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->pengajarId = DB::table('pengajar')->insertGetId([
            'user_id' => $userPengajar, 'jenis_kelamin' => 'P', 'tanggal_bergabung' => '2026-01-01',
            'is_aktif' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $this->aktifId  = $this->buatMurid('Aktif');
        $this->keluarId = $this->buatMurid('Keluar', keluar: '2026-10-12');

        // 4 sesi Oktober: dua sebelum/pada 12 Okt, dua sesudahnya
        foreach (['2026-10-05', '2026-10-12', '2026-10-19', '2026-10-26'] as $tgl) {
            $p = $this->buatSesi($tgl);
            $this->absen($p, $this->aktifId, 'hadir');
            if ($tgl <= '2026-10-12') {
                $this->absen($p, $this->keluarId, $tgl === '2026-10-05' ? 'hadir' : 'izin');
            }
        }
    }

    private function buatMurid(string $nama, ?string $keluar = null): int
    {
        $now = now();
        $id  = DB::table('murid')->insertGetId([
            'nama' => $nama, 'jenis_kelamin' => 'P', 'tanggal_lahir' => '2020-01-01',
            'status' => $keluar ? 'nonaktif' : 'aktif', 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('murid_kelas')->insert([
            'murid_id' => $id, 'kelas_id' => $this->kelasId, 'tahun_ajaran' => '2026/2027',
            'tanggal_masuk' => '2026-09-11', 'tanggal_keluar' => $keluar, 'status' => 'aktif',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        return $id;
    }

    private function buatSesi(string $tanggal, string $status = 'selesai'): int
    {
        return DB::table('pertemuan')->insertGetId([
            'program_id' => $this->programId, 'kelas_id' => $this->kelasId, 'pengajar_id' => $this->pengajarId,
            'tanggal' => $tanggal, 'jam_mulai' => '16:00', 'status' => $status,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function absen(int $pertemuanId, int $muridId, string $status): void
    {
        DB::table('absensi_murid')->insert([
            'pertemuan_id' => $pertemuanId, 'murid_id' => $muridId, 'status' => $status,
            'dicatat_oleh' => $this->adminId, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_menonaktifkan_murid_menutup_keanggotaan_kelas_dan_tidak_dicatat_di_sesi_baru(): void
    {
        $murid = Murid::find($this->aktifId);
        app(MuridService::class)->update($murid, ['status' => 'nonaktif']);

        $this->assertSame(
            now()->toDateString(),
            DB::table('murid_kelas')->where('murid_id', $this->aktifId)->value('tanggal_keluar'),
        );

        $sesiBaru = Pertemuan::find($this->buatSesi(now()->toDateString(), 'berlangsung'));
        $this->assertFalse(app(AbsensiService::class)->pesertaSesi($sesiBaru)->contains($this->aktifId));
    }

    public function test_mengubah_data_lain_murid_aktif_tidak_menutup_keanggotaan(): void
    {
        app(MuridService::class)->update(Murid::find($this->aktifId), ['nama' => 'Aktif Baru']);

        $this->assertNull(DB::table('murid_kelas')->where('murid_id', $this->aktifId)->value('tanggal_keluar'));
    }

    public function test_rekap_kelas_hanya_menghitung_pertemuan_sampai_tanggal_keluar(): void
    {
        $pertemuan = Pertemuan::where('kelas_id', $this->kelasId)->get(['id', 'tanggal']);
        $rekap     = app(AbsensiService::class)->rekapKehadiranPerMurid($this->kelasId, $pertemuan);

        $this->assertSame(2, $rekap[$this->keluarId]['total_pertemuan']);
        $this->assertEquals(50.0, $rekap[$this->keluarId]['persentase']);
        $this->assertSame('2026-10-12', $rekap[$this->keluarId]['tanggal_keluar']);

        $this->assertSame(4, $rekap[$this->aktifId]['total_pertemuan']);
        $this->assertNull($rekap[$this->aktifId]['tanggal_keluar']);
    }

    public function test_absensi_setelah_tanggal_keluar_tidak_membuat_persentase_lebih_dari_100(): void
    {
        $sesi19 = Pertemuan::where('tanggal', '2026-10-19')->value('id');
        $this->absen($sesi19, $this->keluarId, 'hadir');

        $pertemuan = Pertemuan::where('kelas_id', $this->kelasId)->get(['id', 'tanggal']);
        $rekap     = app(AbsensiService::class)->rekapKehadiranPerMurid($this->kelasId, $pertemuan);

        $this->assertSame(3, $rekap[$this->keluarId]['total_pertemuan']);
        $this->assertLessThanOrEqual(100, $rekap[$this->keluarId]['persentase']);
    }

    public function test_musyawarah_memakai_anggota_kelas_pada_bulan_laporan(): void
    {
        $oktober  = Musyawarah::create(['tanggal' => '2026-11-01', 'bulan' => 10, 'tahun' => 2026, 'created_by' => $this->adminId]);
        $november = Musyawarah::create(['tanggal' => '2026-12-01', 'bulan' => 11, 'tahun' => 2026, 'created_by' => $this->adminId]);
        foreach (['2026-11-02', '2026-11-09'] as $tgl) {
            $this->absen($this->buatSesi($tgl), $this->aktifId, 'hadir');
        }

        $service = app(MusyawarahService::class);
        $service->generate($oktober);
        $service->generate($november);

        // Oktober: murid yang keluar 12 Okt tetap dihitung (50%), rata-rata (100 + 50) / 2
        $lapOkt = LaporanMusyawarah::where('musyawarah_id', $oktober->id)->first();
        $this->assertSame(2, $lapOkt->snapshot_jumlah_murid);
        $this->assertEquals(75.0, $lapOkt->snapshot_kehadiran_persen);
        $this->assertStringContainsString('Keluar (50', $lapOkt->kendala_murid_auto);
        $this->assertStringContainsString('keluar dari kelas 12 Oktober 2026', $lapOkt->kendala_murid_auto);

        // November: murid yang sudah keluar tidak dihitung sama sekali
        $lapNov = LaporanMusyawarah::where('musyawarah_id', $november->id)->first();
        $this->assertSame(1, $lapNov->snapshot_jumlah_murid);
        $this->assertEquals(100.0, $lapNov->snapshot_kehadiran_persen);
        $this->assertNull($lapNov->kendala_murid_auto);
    }
}
