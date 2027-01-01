<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Pembaca dan penulis berkas Excel (.xlsx) sederhana tanpa paket tambahan dan tanpa ekstensi zip,
 * supaya jalan sama di XAMPP, Laragon, dan Azure. Dipakai untuk ekspor rekap, template impor, dan impor data.
 */
final class Xlsx
{
    /** Nama gaya sel => indeks pada cellXfs di gaya(). */
    private const GAYA = [
        'biasa' => 0, 'judul' => 1, 'sub' => 2, 'header' => 3, 'teks' => 4, 'angka' => 5,
        'total' => 6, 'total_angka' => 7, 'input' => 8, 'wajib' => 9, 'opsional' => 10, 'catatan' => 11,
    ];

    /** Batas ukuran satu bagian setelah diekstrak, mencegah berkas zip yang sengaja dibuat meledak. */
    private const MAKS_EKSTRAK = 20 * 1024 * 1024;

    // ---------------------------------------------------------
    // Menulis
    // ---------------------------------------------------------

    /**
     * @param array $lembar daftar lembar: nama, baris (sel = nilai atau [nilai, gaya]), lebar,
     *                      dan opsional: gaya_kolom, gabung, beku, pilihan [rentang => daftar], lanskap
     */
    public static function tulis(array $lembar): string
    {
        $jenis = $buku = $relasi = '';
        $berkas = [];
        foreach (array_values($lembar) as $i => $l) {
            $n = $i + 1;
            $jenis .= "<Override PartName=\"/xl/worksheets/sheet{$n}.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
            $buku .= '<sheet name="' . self::aman($l['nama']) . "\" sheetId=\"{$n}\" r:id=\"rId{$n}\"/>";
            $relasi .= "<Relationship Id=\"rId{$n}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet{$n}.xml\"/>";
            $berkas["xl/worksheets/sheet{$n}.xml"] = self::xmlLembar($l);
        }
        $n = count($lembar) + 1;
        $awal = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';

        return self::zip([
            '[Content_Types].xml' => $awal . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' . $jenis . '</Types>',
            '_rels/.rels' => $awal . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => $awal . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' . $buku . '</sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => $awal . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $relasi . "<Relationship Id=\"rId{$n}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles\" Target=\"styles.xml\"/></Relationships>",
            'xl/styles.xml' => $awal . self::xmlGaya(),
        ] + $berkas);
    }

    private static function xmlLembar(array $l): string
    {
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr><sheetViews><sheetView workbookViewId="0" showGridLines="' . (empty($l['garis']) ? 0 : 1) . '">';
        if ($beku = $l['beku'] ?? 0) {
            $x .= "<pane ySplit=\"{$beku}\" topLeftCell=\"A" . ($beku + 1) . '" activePane="bottomLeft" state="frozen"/>';
        }
        $x .= '</sheetView></sheetViews><sheetFormatPr defaultRowHeight="15"/><cols>';
        foreach ($l['lebar'] as $i => $lebar) {
            $k = $i + 1;
            $gaya = isset($l['gaya_kolom']) ? ' style="' . self::GAYA[$l['gaya_kolom']] . '"' : '';
            $x .= "<col min=\"{$k}\" max=\"{$k}\" width=\"{$lebar}\"{$gaya} customWidth=\"1\"/>";
        }
        $x .= '</cols><sheetData>';
        foreach ($l['baris'] as $b => $baris) {
            $no = $b + 1;
            $x .= "<row r=\"{$no}\">";
            foreach ($baris as $k => $sel) {
                [$nilai, $gaya] = is_array($sel) ? $sel : [$sel, 'biasa'];
                $ref = self::huruf($k) . $no;
                $s = self::GAYA[$gaya];
                if ($nilai === null || $nilai === '') {
                    $x .= "<c r=\"{$ref}\" s=\"{$s}\"/>";
                } elseif (is_int($nilai) || is_float($nilai)) {
                    $x .= "<c r=\"{$ref}\" s=\"{$s}\"><v>{$nilai}</v></c>";
                } else {
                    $x .= "<c r=\"{$ref}\" s=\"{$s}\" t=\"inlineStr\"><is><t xml:space=\"preserve\">" . self::aman((string) $nilai) . '</t></is></c>';
                }
            }
            $x .= '</row>';
        }
        $x .= '</sheetData>';
        if ($gabung = $l['gabung'] ?? []) {
            $x .= '<mergeCells count="' . count($gabung) . '">' . implode('', array_map(fn ($g) => "<mergeCell ref=\"{$g}\"/>", $gabung)) . '</mergeCells>';
        }
        // Excel membatasi daftar pilihan langsung maksimal 255 karakter dan tanpa koma di dalam pilihan
        $pilihan = array_filter($l['pilihan'] ?? [], fn ($d) => $d && mb_strlen(implode(',', $d)) <= 255 && !str_contains(implode('', $d), ','));
        if ($pilihan) {
            $x .= '<dataValidations count="' . count($pilihan) . '">';
            foreach ($pilihan as $rentang => $daftar) {
                $x .= "<dataValidation type=\"list\" allowBlank=\"1\" showErrorMessage=\"1\" errorTitle=\"Pilihan tidak ada\" error=\"Pilih salah satu dari daftar.\" sqref=\"{$rentang}\"><formula1>\"" . self::aman(str_replace('"', '""', implode(',', $daftar))) . '"</formula1></dataValidation>';
            }
            $x .= '</dataValidations>';
        }

        return $x . '<pageMargins left="0.4" right="0.4" top="0.5" bottom="0.5" header="0.3" footer="0.3"/><pageSetup paperSize="9" orientation="'
            . (empty($l['lanskap']) ? 'portrait' : 'landscape') . '" fitToWidth="1" fitToHeight="0"/></worksheet>';
    }

    private static function xmlGaya(): string
    {
        $font = fn ($isi) => "<font>{$isi}<name val=\"Calibri\"/><family val=\"2\"/></font>";
        $isi = fn ($w) => "<fill><patternFill patternType=\"solid\"><fgColor rgb=\"FF{$w}\"/><bgColor indexed=\"64\"/></patternFill></fill>";
        $tepi = '';
        foreach (['left', 'right', 'top', 'bottom'] as $sisi) {
            $tepi .= "<{$sisi} style=\"thin\"><color rgb=\"FFBFC5CE\"/></{$sisi}>";
        }
        $xf = fn ($f, $w, $b, $rata = '', $fmt = 0) => "<xf numFmtId=\"{$fmt}\" fontId=\"{$f}\" fillId=\"{$w}\" borderId=\"{$b}\" xfId=\"0\" applyNumberFormat=\"1\" applyFont=\"1\" applyFill=\"1\" applyBorder=\"1\" applyAlignment=\"1\"><alignment vertical=\"center\" {$rata}/></xf>";

        return '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="5">'
            . $font('<sz val="11"/><color rgb="FF1F2937"/>') . $font('<b/><sz val="16"/><color rgb="FF1F2937"/>')
            . $font('<sz val="10"/><color rgb="FF6B7280"/>') . $font('<b/><sz val="11"/><color rgb="FFFFFFFF"/>')
            . $font('<b/><sz val="11"/><color rgb="FF1F2937"/>')
            . '</fonts><fills count="5"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            . $isi('B6252A') . $isi('F3F4F6') . $isi('4B5563')
            . '</fills><borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border>' . $tepi . '<diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="12">'
            . $xf(0, 0, 0) . $xf(1, 0, 0) . $xf(2, 0, 0) . $xf(3, 2, 1, 'horizontal="center" wrapText="1"')
            . $xf(0, 0, 1, '', 49) . $xf(0, 0, 1, 'horizontal="center"') . $xf(4, 3, 1) . $xf(4, 3, 1, 'horizontal="center"')
            . $xf(0, 0, 0, '', 49) . $xf(3, 2, 1, '', 49) . $xf(3, 4, 1, '', 49) . $xf(0, 0, 1, 'wrapText="1"')
            . '</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    }

    private static function aman(string $teks): string
    {
        return htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $teks), ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function huruf(int $i): string
    {
        $h = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $h = chr(65 + ($i - 1) % 26) . $h;
        }
        return $h;
    }

    private static function zip(array $berkas): string
    {
        $isi = $pusat = '';
        foreach ($berkas as $nama => $data) {
            $padat = gzdeflate($data);
            $meta = pack('vvvvvVVVvv', 20, 0x0800, 8, 0, 0x21, crc32($data), strlen($padat), strlen($data), strlen($nama), 0);
            $pusat .= "PK\x01\x02" . pack('v', 20) . $meta . pack('vvvVV', 0, 0, 0, 0, strlen($isi)) . $nama;
            $isi .= "PK\x03\x04" . $meta . $nama . $padat;
        }
        $n = count($berkas);

        return $isi . $pusat . "PK\x05\x06" . pack('vvvvVVv', 0, 0, $n, $n, strlen($pusat), strlen($isi), 0);
    }

    // ---------------------------------------------------------
    // Membaca
    // ---------------------------------------------------------

    /** Baca lembar pertama. Hasil: [nomor baris Excel => [nilai per kolom]]; baris kosong dilewati. */
    public static function baca(string $biner): array
    {
        $bagian = self::daftarBagian($biner);
        $teks = [];
        if (isset($bagian['xl/sharedStrings.xml'])) {
            foreach (self::xml(self::ambil($biner, $bagian['xl/sharedStrings.xml']))->si as $si) {
                $teks[] = self::gabungTeks($si);
            }
        }

        $hasil = [];
        $no = 0;
        foreach (self::xml(self::ambil($biner, $bagian[self::lembarPertama($biner, $bagian)]))->sheetData->row as $row) {
            $no = (int) ($row['r'] ?? 0) ?: $no + 1;
            $baris = [];
            $k = -1;
            foreach ($row->c as $c) {
                $k = preg_match('/^([A-Z]{1,3})\d+$/', (string) $c['r'], $m) ? self::indeks($m[1]) : $k + 1;
                if ($k > 100) {
                    break; // kolom jauh di luar template
                }
                $baris[$k] = match ((string) $c['t']) {
                    's'         => $teks[(int) $c->v] ?? '',
                    'inlineStr' => self::gabungTeks($c->is),
                    'str', 'b', 'e' => (string) $c->v,
                    default     => self::angka((string) $c->v),
                };
            }
            if (trim(implode('', $baris)) === '') {
                continue;
            }
            $penuh = array_fill(0, max(array_keys($baris)) + 1, '');
            $hasil[$no] = array_replace($penuh, $baris);
        }

        return $hasil;
    }

    /** Angka besar seperti NIM kadang disimpan Excel sebagai 1.202230013E9. */
    private static function angka(string $v): string
    {
        return is_numeric($v) && stripos($v, 'e') !== false && floor((float) $v) == (float) $v ? sprintf('%.0f', (float) $v) : $v;
    }

    private static function gabungTeks(\SimpleXMLElement $si): string
    {
        $hasil = (string) $si->t;
        foreach ($si->r as $r) {
            $hasil .= (string) $r->t;
        }
        return $hasil;
    }

    private static function indeks(string $huruf): int
    {
        $n = 0;
        foreach (str_split($huruf) as $h) {
            $n = $n * 26 + ord($h) - 64;
        }
        return $n - 1;
    }

    private static function lembarPertama(string $biner, array $bagian): string
    {
        if (isset($bagian['xl/workbook.xml'], $bagian['xl/_rels/workbook.xml.rels'])) {
            $sheet = self::xml(self::ambil($biner, $bagian['xl/workbook.xml']))->sheets->sheet[0] ?? null;
            $id = $sheet ? (string) $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'] : '';
            foreach (self::xml(self::ambil($biner, $bagian['xl/_rels/workbook.xml.rels']))->Relationship as $r) {
                $jalur = ltrim((string) $r['Target'], '/');
                $jalur = str_starts_with($jalur, 'xl/') ? $jalur : 'xl/' . $jalur;
                if ((string) $r['Id'] === $id && isset($bagian[$jalur])) {
                    return $jalur;
                }
            }
        }
        throw self::rusak();
    }

    private static function daftarBagian(string $biner): array
    {
        $akhir = strrpos($biner, "PK\x05\x06");
        if (!str_starts_with($biner, "PK\x03\x04") || $akhir === false || strlen($biner) < $akhir + 22) {
            throw self::rusak();
        }
        $e = unpack('vjumlah/Vukuran/Vposisi', substr($biner, $akhir + 10, 10));
        $p = $e['posisi'];
        $bagian = [];
        for ($i = 0; $i < $e['jumlah']; $i++) {
            if (substr($biner, $p, 4) !== "PK\x01\x02" || strlen($biner) < $p + 46) {
                throw self::rusak();
            }
            $h = unpack('vmetode/vjam/vtgl/Vcrc/Vpadat/Vasli/vnama/vekstra/vkomentar/vdisk/vin/Vluar/Vposisi', substr($biner, $p + 10, 36));
            $bagian[substr($biner, $p + 46, $h['nama'])] = $h;
            $p += 46 + $h['nama'] + $h['ekstra'] + $h['komentar'];
        }
        return $bagian;
    }

    private static function ambil(string $biner, array $h): string
    {
        $lokal = substr($biner, $h['posisi'], 30);
        if (strlen($lokal) < 30 || $h['asli'] > self::MAKS_EKSTRAK) {
            throw self::rusak();
        }
        $l = unpack('vnama/vekstra', substr($lokal, 26, 4));
        $data = substr($biner, $h['posisi'] + 30 + $l['nama'] + $l['ekstra'], $h['padat']);
        $data = $h['metode'] === 0 ? $data : @gzinflate($data, self::MAKS_EKSTRAK);

        return $data === false ? throw self::rusak() : $data;
    }

    private static function xml(string $isi): \SimpleXMLElement
    {
        $lama = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($isi, \SimpleXMLElement::class, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($lama);

        return $xml === false ? throw self::rusak() : $xml;
    }

    private static function rusak(): InvalidArgumentException
    {
        return new InvalidArgumentException('Berkas Excel tidak bisa dibaca. Buka lagi di Excel, lalu simpan sebagai "Excel Workbook (.xlsx)".');
    }
}
