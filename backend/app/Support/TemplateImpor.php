<?php

namespace App\Support;

/** Isi template Excel untuk impor mahasiswa, dosen, dan arsip judul: lembar "Data" (diisi) dan "Petunjuk". */
final class TemplateImpor
{
    /** @param string[] $peminatan daftar nama peminatan di database */
    public static function lembar(string $jenis, array $peminatan): array
    {
        // kolom: [judul, wajib, lebar, keterangan, contoh]
        $kolom = match ($jenis) {
            'mahasiswa' => [
                ['Nama Lengkap', true, 34, 'Hanya huruf, spasi, dan tanda . , \' -', 'Budi Santoso'],
                ['NIM', true, 18, 'Angka 5 sampai 15 digit, belum terdaftar. Dipakai untuk login.', '1202230301'],
                ['Angkatan', true, 12, 'Tahun 4 digit.', '2023'],
                ['Email', true, 36, 'Email lengkap, belum terdaftar. Bisa dipakai untuk login.', 'budi@student.kampus.ac.id'],
                ['Kata Sandi', true, 20, 'Minimal 8 karakter. Ini kata sandi untuk login pertama.', 'sandi-budi-01'],
            ],
            'dosen' => [
                ['Nama Lengkap', true, 38, 'Nama beserta gelar.', 'Dr. Siti Aminah, S.Kom., M.T.'],
                ['NIDN', true, 16, 'Tepat 10 digit, belum terdaftar. Dipakai untuk login.', '0415078901'],
                ['Email', true, 34, 'Email lengkap, belum terdaftar. Bisa dipakai untuk login.', 'siti.aminah@kampus.ac.id'],
                ['Kata Sandi', true, 20, 'Minimal 8 karakter. Ini kata sandi untuk login pertama.', 'sandi-siti-01'],
                ['Peminatan', true, 18, 'Pilih dari daftar: ' . implode(', ', $peminatan) . '.', $peminatan[0] ?? 'IoT'],
                ['Bidang Keahlian', false, 44, 'Boleh lebih dari satu, pisahkan dengan titik koma. Pilihan: ' . implode('; ', Aturan::BIDANG) . '.', 'Internet of Things (IoT); Computer Vision'],
                ['Kata Kunci', false, 36, 'Maksimal 10, pisahkan dengan koma.', 'sensor, smart farming'],
                ['Kuota Pembimbing 1', false, 21, 'Angka 0 sampai 20. Kosong = kuota bawaan periode aktif.', '6'],
                ['Kuota Pembimbing 2', false, 21, 'Angka 0 sampai 20. Kosong = kuota bawaan periode aktif.', '6'],
            ],
            'arsip' => [
                ['Judul', true, 70, 'Judul skripsi, maksimal 200 karakter.', 'Klasifikasi Penyakit Daun Padi Menggunakan CNN'],
                ['Tahun', true, 12, 'Tahun 4 digit.', '2025'],
                ['Abstrak', false, 70, 'Membuat pemeriksaan kemiripan lebih akurat.', 'Penelitian ini membangun model ...'],
                ['Sumber', false, 24, 'Asal data.', 'Perpustakaan'],
            ],
        };

        $petunjuk = [
            [["Petunjuk impor {$jenis}", 'judul']],
            [['Isi data di lembar "Data" mulai baris ke-2. Jangan mengubah baris judul kolom. Lembar ini tidak ikut diimpor.', 'sub']],
            [],
            [['Kolom', 'header'], ['Wajib', 'header'], ['Aturan pengisian', 'header'], ['Contoh', 'header']],
        ];
        foreach ($kolom as [$judul, $wajib, , $ket, $contoh]) {
            $petunjuk[] = [[$judul, 'catatan'], [$wajib ? 'Ya' : 'Opsional', 'catatan'], [$ket, 'catatan'], [$contoh, 'catatan']];
        }

        return [
            [
                'nama'       => 'Data',
                'baris'      => [array_map(fn ($k) => [$k[0], $k[1] ? 'wajib' : 'opsional'], $kolom)],
                'lebar'      => array_column($kolom, 2),
                'gaya_kolom' => 'input', // format teks supaya angka 0 di depan NIDN tidak hilang
                'beku'       => 1,
                'garis'      => true,
                'lanskap'    => true,
                'pilihan'    => $jenis === 'dosen' ? ['E2:E1000' => $peminatan] : [],
            ],
            ['nama' => 'Petunjuk', 'baris' => $petunjuk, 'lebar' => [22, 11, 62, 42], 'lanskap' => true],
        ];
    }
}
