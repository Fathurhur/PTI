<?php

namespace App\Support;

use Closure;

/**
 * Aturan validasi isi input yang dipakai bersama oleh semua controller.
 * Aturan bawaan Laravel (string, max) hanya memeriksa tipe dan panjang, sehingga
 * "98786553434567" atau "';][;';][" lolos. Kelas ini memeriksa ISI teksnya.
 */
final class Aturan
{
    /** Nama orang: diawali huruf; hanya huruf, spasi, dan tanda . , ' - (gelar seperti "Dr. A, S.Kom., M.T"). */
    public static function namaOrang(string $label = 'Nama'): Closure
    {
        return function ($atribut, $nilai, $gagal) use ($label) {
            if (is_string($nilai) && !preg_match("/^\pL[\pL\s.,'’\-]*$/u", $nilai)) {
                $gagal("{$label} hanya boleh berisi huruf, spasi, dan tanda . , ' - (tanpa angka atau simbol lain).");
            }
        };
    }

    /**
     * Teks bebas (judul, deskripsi, abstrak, alasan): harus memuat minimal $minHuruf huruf
     * dan hurufnya minimal setengah dari semua karakter non-spasi, jadi angka murni
     * atau tumpukan simbol ditolak, sedangkan "IoT 4.0 & AI" tetap sah.
     */
    public static function teks(string $label, int $minHuruf = 5): Closure
    {
        return function ($atribut, $nilai, $gagal) use ($label, $minHuruf) {
            if (!is_string($nilai)) {
                return;
            }
            $padat = preg_replace('/\s+/u', '', $nilai);
            $total = mb_strlen($padat);
            $huruf = preg_match_all('/\pL/u', $padat);

            if ($total === 0) {
                return; // kosong ditangani aturan required/nullable
            }
            if ($huruf < $minHuruf || $huruf / $total < 0.5) {
                $gagal("{$label} harus berupa teks yang bermakna (minimal {$minHuruf} huruf, bukan hanya angka atau simbol).");
            }
        };
    }

    /** Satu kata kunci keahlian: 2–50 karakter, memuat huruf, hanya huruf/angka/spasi dan & / ( ) . + # -. */
    public static function kataKunci(): Closure
    {
        return function ($atribut, $nilai, $gagal) {
            if (!is_string($nilai)) {
                return;
            }
            $panjang = mb_strlen(trim($nilai));
            if ($panjang < 2 || $panjang > 50
                || !preg_match('/^[\pL\pN\s&\/().+#\-]+$/u', $nilai)
                || !preg_match('/\pL/u', $nilai)) {
                $gagal("Kata kunci \"{$nilai}\" tidak valid: 2–50 karakter, harus memuat huruf, dan tanpa simbol aneh.");
            }
        };
    }

    /** Email wajib punya domain dengan titik dan akhiran huruf, mis. nama@kampus.ac.id (menolak "a@57676"). */
    public static function email(): array
    {
        return [
            'email:filter',
            function ($atribut, $nilai, $gagal) {
                if (is_string($nilai) && !preg_match('/^[^@\s]+@[^@\s]+\.[A-Za-z]{2,}$/', $nilai)) {
                    $gagal('Format email tidak valid, domain harus lengkap, misalnya nama@kampus.ac.id.');
                }
            },
        ];
    }

    /** Daftar bidang keahlian baku (sama dengan BIDANG di js/data.js). */
    public const BIDANG = [
        'Internet of Things (IoT)',
        'Embedded System & Otomasi',
        'Kecerdasan Buatan & Machine Learning',
        'Computer Vision',
        'Data Science & Statistik',
        'Jaringan & Keamanan Siber',
        'Tata Kelola TI & Manajemen Proyek',
    ];
}
