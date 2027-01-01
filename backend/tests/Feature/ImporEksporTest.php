<?php

namespace Tests\Feature;

use App\Models\Dosen;
use App\Models\KuotaDosen;
use App\Models\Mahasiswa;
use App\Models\User;
use App\Support\Xlsx;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** Ekspor rekap Excel, template impor, impor lewat template, dan login akun hasil impor. */
class ImporEksporTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;
    protected string $seeder = DatabaseSeeder::class;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::where('role', 'koordinator')->firstOrFail());
    }

    /** Unduh template asli lalu isi, persis seperti yang dilakukan koordinator. */
    protected function isiTemplate(string $jenis, array $data): UploadedFile
    {
        $judul = Xlsx::baca($this->get("/api/koordinator/impor/template/{$jenis}")->assertOk()->getContent())[1];

        return UploadedFile::fake()->createWithContent("{$jenis}.xlsx", Xlsx::tulis([
            ['nama' => 'Data', 'baris' => [$judul, ...$data], 'lebar' => array_fill(0, count($judul), 20)],
        ]));
    }

    protected function impor(UploadedFile $berkas, string $jenis = 'pengguna')
    {
        return $this->post("/api/koordinator/impor/{$jenis}", ['berkas' => $berkas], ['Accept' => 'application/json']);
    }

    protected function bisaLogin(string $identitas, string $sandi, string $peran): void
    {
        auth()->logout();
        $this->postJson('/api/login', ['identitas' => $identitas, 'kata_sandi' => $sandi, 'peran' => $peran])
            ->assertOk()->assertJsonPath('user.peran', $peran);
    }

    public function test_rekap_excel_rapi_dan_nidn_utuh(): void
    {
        $baris = Xlsx::baca($this->get('/api/koordinator/rekap.xlsx')->assertOk()->getContent());

        $this->assertSame('Nama Dosen', $baris[4][2]);
        $this->assertContains('0412038801', array_column($baris, 1));
        $this->assertSame('Total', end($baris)[0]);
        $this->assertCount(Dosen::count() + 5, $baris); // judul, periode, 2 baris header, total
    }

    public function test_template_kosong_tidak_menambah_akun(): void
    {
        $sebelum = User::count();
        foreach (['mahasiswa', 'dosen'] as $jenis) {
            $isi = $this->get("/api/koordinator/impor/template/{$jenis}")->getContent();
            $this->impor(UploadedFile::fake()->createWithContent('t.xlsx', $isi))->assertStatus(422);
        }
        $this->assertSame($sebelum, User::count());
        $this->getJson('/api/koordinator/impor/template/lain')->assertNotFound();
    }

    public function test_impor_mahasiswa_lewat_template_lalu_login(): void
    {
        $this->impor($this->isiTemplate('mahasiswa', [
            ['Budi Santoso', '1202230301', '2023', 'budi@kampus.ac.id', 'sandibudi1'],
            ['Salah NIM', 'abc', '2023', 'salah@kampus.ac.id', 'sandibudi1'],
        ]))->assertOk()->assertJsonPath('jumlah.mahasiswa', 1)->assertJsonPath('galat.0.baris', 3);

        $this->assertTrue(Mahasiswa::where('nim', '1202230301')->exists());
        $this->bisaLogin('1202230301', 'sandibudi1', 'mahasiswa');
    }

    public function test_impor_dosen_dapat_kuota_dan_bisa_login(): void
    {
        $this->impor($this->isiTemplate('dosen', [
            ['Dr. Siti Aminah, M.T.', '0415078901', 'siti@kampus.ac.id', 'sandisiti1', 'IoT', 'Computer Vision; Internet of Things (IoT)', 'Sensor, drone', 4, ''],
            ['Rudi Hartono, M.Kom.', 415078902, 'rudi@kampus.ac.id', 'sandirudi1', 'AI', '', '', '', ''], // nol depan hilang
        ]))->assertOk()->assertJsonPath('jumlah.dosen', 2)->assertJsonPath('galat', []);

        $siti = Dosen::where('nidn', '0415078901')->firstOrFail();
        $this->assertSame(['Computer Vision', 'Internet of Things (IoT)'], $siti->bidang_keahlian);
        $this->assertSame(['sensor', 'drone'], $siti->kata_kunci);
        $this->assertEquals(['1' => 4, '2' => 6], KuotaDosen::where('dosen_id', $siti->id)->pluck('kuota', 'peran')->all());
        $this->assertTrue(Dosen::where('nidn', '0415078902')->exists());
        $this->bisaLogin('0415078901', 'sandisiti1', 'dosen');
    }

    public function test_csv_lama_dengan_kolom_peran_tetap_jalan(): void
    {
        $csv = "\xEF\xBB\xBFperan;nama;email;kata_sandi;nim;angkatan;nidn;peminatan\r\n"
            . "mahasiswa;Ani Lestari;ani@kampus.ac.id;rahasia123;1202230302;2023;;\r\n\r\n"
            . "dosen;Dedi Kurnia;dedi@kampus.ac.id;rahasia123;;;412038899;Cyber\r\n";
        $this->impor(UploadedFile::fake()->createWithContent('data.csv', $csv))
            ->assertOk()->assertJsonPath('jumlah', ['mahasiswa' => 1, 'dosen' => 1]);
    }

    public function test_impor_arsip_excel_dan_berkas_rusak(): void
    {
        $this->impor($this->isiTemplate('arsip', [['Deteksi "Hama" Padi, Berbasis CNN', 2024, 'Abstrak', 'Perpustakaan']]), 'arsip')
            ->assertOk()->assertJsonPath('pesan', '1 judul arsip baru diimpor.');
        $this->assertDatabaseHas('arsip_judul', ['judul' => 'Deteksi "Hama" Padi, Berbasis CNN', 'tahun' => 2024]);

        $this->impor(UploadedFile::fake()->createWithContent('rusak.xlsx', "PK\x03\x04 bukan excel"))->assertStatus(422);
        $this->impor(UploadedFile::fake()->createWithContent('virus.exe', 'x'))->assertStatus(422);
    }

    public function test_tambah_dosen_mengembalikan_data_login(): void
    {
        $this->postJson('/api/koordinator/dosen', [
            'nama' => 'Dr. Rina Wati, M.T.', 'nidn' => '0420078801', 'email' => 'rina@kampus.ac.id', 'kata_sandi' => 'Ab3dEf9hJk',
            'peminatan_utama' => 'AI', 'bidang_keahlian' => ['Computer Vision'], 'kuota_p1' => 5, 'kuota_p2' => 5, 'menerima' => true,
        ])->assertCreated()->assertJsonPath('login.nidn', '0420078801')->assertJsonMissing(['kata_sandi' => 'Ab3dEf9hJk']);

        $this->bisaLogin('0420078801', 'Ab3dEf9hJk', 'dosen');
    }
}
