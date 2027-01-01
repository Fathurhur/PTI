<?php

namespace Tests\Feature;

use App\Models\LogAktivitas;
use App\Models\Mahasiswa;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** MR-08: ganti kata sandi sendiri dan reset oleh koordinator. */
class KataSandiTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;
    protected string $seeder = DatabaseSeeder::class;

    protected function mhs(): User
    {
        return Mahasiswa::where('nim', '1202230013')->firstOrFail()->user;
    }

    protected function koordinator(): User
    {
        return User::where('role', 'koordinator')->firstOrFail();
    }

    protected function ganti(string $lama, string $baru, ?string $ulang = null)
    {
        return $this->putJson('/api/saya/kata-sandi', [
            'kata_sandi_lama' => $lama, 'kata_sandi_baru' => $baru, 'kata_sandi_baru_confirmation' => $ulang ?? $baru,
        ]);
    }

    public function test_ganti_kata_sandi_untuk_semua_peran(): void
    {
        $this->ganti('rahasia123', 'sandibaru1')->assertStatus(401);
        foreach ([$this->mhs(), User::where('role', 'dosen')->first(), $this->koordinator()] as $user) {
            $this->actingAs($user)->ganti('rahasia123', 'sandibaru1')->assertOk();
            $this->assertTrue(Hash::check('sandibaru1', $user->fresh()->password));
        }
    }

    public function test_ganti_ditolak_bila_isian_salah(): void
    {
        $this->actingAs($this->mhs());
        $this->ganti('salahsekali', 'sandibaru1')->assertStatus(422)->assertJsonPath('pesan', 'Kata sandi lama salah.');
        $this->ganti('rahasia123', 'pendek')->assertStatus(422);
        $this->ganti('rahasia123', 'sandibaru1', 'sandibaru2')->assertStatus(422);
        $this->ganti('rahasia123', 'rahasia123')->assertStatus(422);
        $this->assertTrue(Hash::check('rahasia123', $this->mhs()->password));
    }

    public function test_reset_oleh_koordinator_dan_sesi_lama_dikeluarkan(): void
    {
        config(['session.driver' => 'database']);
        $mhs = $this->mhs();
        DB::table('sessions')->insert(['id' => 'sesi-lama', 'user_id' => $mhs->id, 'payload' => '', 'last_activity' => time()]);

        $sandi = $this->actingAs($this->koordinator())->postJson("/api/koordinator/pengguna/{$mhs->id}/reset-sandi")
            ->assertOk()->assertJsonPath('pengguna.nomor', '1202230013')->json('kata_sandi');

        $this->assertSame(10, strlen($sandi));
        $this->assertTrue(Hash::check($sandi, $mhs->fresh()->password));
        $this->assertDatabaseMissing('sessions', ['id' => 'sesi-lama']);
        $this->assertStringNotContainsString($sandi, json_encode(LogAktivitas::latest('id')->first()));
    }

    public function test_reset_hanya_untuk_koordinator_dan_bukan_akun_koordinator(): void
    {
        $koor = $this->koordinator();
        foreach ([$this->mhs(), User::where('role', 'dosen')->first()] as $user) {
            $this->actingAs($user)->postJson("/api/koordinator/pengguna/{$koor->id}/reset-sandi")->assertStatus(403);
            $this->actingAs($user)->getJson('/api/koordinator/pengguna')->assertStatus(403);
        }
        $this->actingAs($koor)->postJson("/api/koordinator/pengguna/{$koor->id}/reset-sandi")->assertStatus(422);
    }

    public function test_daftar_pengguna_bisa_dicari_tanpa_koordinator(): void
    {
        $this->actingAs($this->koordinator());
        $this->getJson('/api/koordinator/pengguna?cari=1202230013')->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('pengguna.0.peran', 'mahasiswa')->assertJsonMissingPath('pengguna.0.password');
        $this->getJson('/api/koordinator/pengguna?cari=koordinator')->assertJsonPath('total', 0);
        $this->getJson('/api/koordinator/pengguna?cari=%25')->assertJsonPath('total', 0);
    }
}
