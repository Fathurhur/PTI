<?php

namespace App\Services;

use App\Support\Xlsx;

/**
 * Service Pembuatan Nomor Surat Penetapan dan Ekspor CSV sesuai SRS (MR-07)
 * Format nomor: SP-TA/<periode>/<urut> (contoh: SP-TA/2026-1/001)
 */
class SuratPenetapanService
{
    /**
     * Menghasilkan nomor surat penetapan unik berformat SP-TA/<periode>/<urut>
     */
    public function generateNomorSurat(string $periodeKode, int $nomorUrut): string
    {
        $urutFormat = str_pad($nomorUrut, 3, '0', STR_PAD_LEFT);
        return "SP-TA/{$periodeKode}/{$urutFormat}";
    }

    /** Rekap beban dosen sebagai CSV: pemisah titik koma dan BOM, sesuai Excel berbahasa Indonesia. */
    public function exportRekapBebanCsv(array $daftarDosen): string
    {
        $output = fopen('php://temp', 'r+');
        fwrite($output, "\xEF\xBB\xBF");
        fputcsv($output, [
            'NIDN', 'Nama Dosen', 'Peminatan Utama', 'Kuota P1', 'Terisi P1', 'Sisa P1',
            'Kuota P2', 'Terisi P2', 'Sisa P2', 'Total Bimbingan', 'Status Menerima',
        ], ';', '"', '\\');
        foreach ($daftarDosen as $d) {
            fputcsv($output, $this->kolomRekap($d), ';', '"', '\\');
        }
        rewind($output);

        return stream_get_contents($output);
    }

    /** Rekap beban dosen sebagai Excel: berjudul, kolom dikelompokkan per peran, ada baris total. */
    public function exportRekapBebanXlsx(array $daftarDosen, string $namaPeriode): string
    {
        $h = fn ($t) => [$t, 'header'];
        $baris = [
            [['Rekap Beban Dosen Pembimbing TA', 'judul']],
            [["Periode {$namaPeriode} · Dicetak " . now()->format('d/m/Y H:i'), 'sub']],
            [],
            array_map($h, ['No', 'NIDN', 'Nama Dosen', 'Peminatan', 'Pembimbing 1', '', '', 'Pembimbing 2', '', '', 'Total Bimbingan', 'Status']),
            array_map($h, ['', '', '', '', 'Kuota', 'Terisi', 'Sisa', 'Kuota', 'Terisi', 'Sisa', '', '']),
        ];
        $total = array_fill(3, 7, 0);
        foreach (array_values($daftarDosen) as $i => $d) {
            $k = $this->kolomRekap($d);
            $sel = [[$i + 1, 'angka']];
            foreach ($k as $n => $v) {
                $sel[] = [$v, $n >= 3 && $n <= 9 ? 'angka' : 'teks'];
                if (isset($total[$n])) {
                    $total[$n] += $v;
                }
            }
            $baris[] = $sel;
        }
        $baris[] = [
            ['Total', 'total'], ['', 'total'], ['', 'total'], ['', 'total'],
            ...array_map(fn ($v) => [$v, 'total_angka'], array_values($total)),
            ['', 'total'],
        ];

        return Xlsx::tulis([[
            'nama'    => 'Rekap Beban',
            'baris'   => $baris,
            'lebar'   => [6, 14, 42, 16, 9, 9, 9, 9, 9, 9, 12, 18],
            'gabung'  => ['A4:A5', 'B4:B5', 'C4:C5', 'D4:D5', 'E4:G4', 'H4:J4', 'K4:K5', 'L4:L5'],
            'beku'    => 5,
            'lanskap' => true,
        ]]);
    }

    private function kolomRekap(array $d): array
    {
        return [
            (string) $d['nidn'],
            $d['nama'],
            $d['peminatan_utama'],
            $d['kuota_p1'],
            $d['terisi_p1'],
            max(0, $d['kuota_p1'] - $d['terisi_p1']),
            $d['kuota_p2'],
            $d['terisi_p2'],
            max(0, $d['kuota_p2'] - $d['terisi_p2']),
            $d['terisi_p1'] + $d['terisi_p2'],
            $d['menerima'] ? 'Menerima' : 'Tidak menerima',
        ];
    }
}

