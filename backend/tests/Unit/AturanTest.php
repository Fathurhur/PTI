<?php

namespace Tests\Unit;

use App\Support\Aturan;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AturanTest extends TestCase
{
    private function lolos(array $aturan, mixed $nilai): bool
    {
        return Validator::make(['x' => $nilai], ['x' => $aturan])->passes();
    }

    public static function namaOrang(): array
    {
        return [
            'gelar lengkap'   => ['Dr. Helmy Widyantara, S.Kom., M.Eng.', true],
            'nama biasa'      => ['Budi Santoso', true],
            'apostrof'        => ["Ahmad D'Souza", true],
            'angka murni'     => ['98786553434567', false],
            'huruf dan angka' => ['Budi123', false],
            'simbol'          => ["';][;';][", false],
            'diawali simbol'  => ['.Budi', false],
        ];
    }

    #[DataProvider('namaOrang')]
    public function test_nama_orang(string $nilai, bool $diharapkan): void
    {
        $this->assertSame($diharapkan, $this->lolos([Aturan::namaOrang()], $nilai));
    }

    public static function teks(): array
    {
        return [
            'judul normal'      => ['Sistem Peringatan Dini Banjir Rob Berbasis LoRaWAN', true],
            'ada angka & simbol' => ['IoT 4.0 & AI untuk pertanian', true],
            'angka murni'       => ['978564556789008765', false],
            'campuran simbol'   => ["0987756432334567890-=[];'./;][;'./;[p-p0987", false],
            'terlalu sedikit huruf' => ['abc 123456789', false],
        ];
    }

    #[DataProvider('teks')]
    public function test_teks_bermakna(string $nilai, bool $diharapkan): void
    {
        $this->assertSame($diharapkan, $this->lolos([Aturan::teks('Judul', 5)], $nilai));
    }

    public static function kataKunci(): array
    {
        return [
            'normal'      => ['machine learning', true],
            'simbol pemrograman' => ['C++ / C#', true],
            'angka murni' => ['9087875644657', false],
            'simbol'      => ["';][;';][", false],
            'satu huruf'  => ['a', false],
        ];
    }

    #[DataProvider('kataKunci')]
    public function test_kata_kunci(string $nilai, bool $diharapkan): void
    {
        $this->assertSame($diharapkan, $this->lolos([Aturan::kataKunci()], $nilai));
    }

    public static function email(): array
    {
        return [
            'normal'        => ['budi@mahasiswa.test', true],
            'kampus'        => ['dosen@telkomuniversity.ac.id', true],
            'domain angka'  => ['jkmhfgfdse@57676', false],
            'tanpa titik'   => ['budi@localhost', false],
            'bukan email'   => ['budi', false],
        ];
    }

    #[DataProvider('email')]
    public function test_email(string $nilai, bool $diharapkan): void
    {
        $this->assertSame($diharapkan, $this->lolos(Aturan::email(), $nilai));
    }
}
