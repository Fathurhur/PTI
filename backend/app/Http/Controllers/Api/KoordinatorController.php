<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ArsipJudul;
use App\Models\Dosen;
use App\Models\KuotaDosen;
use App\Models\LogAktivitas;
use App\Models\Mahasiswa;
use App\Models\Peminatan;
use App\Models\Pengajuan;
use App\Models\Periode;
use App\Models\RiwayatPemindahan;
use App\Models\SuratPenetapan;
use App\Models\User;
use App\Services\DashboardService;
use App\Services\KemiripanJudulService;
use App\Services\KoordinatorService;
use App\Services\NotifikasiService;
use App\Services\PeminatanService;
use App\Services\PengajuanService;
use App\Services\SuratPenetapanService;
use App\Support\Aturan;
use App\Support\TemplateImpor;
use App\Support\Xlsx;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * MR-07: administrasi periode, kuota, slot tambahan, pemindahan, pengesahan & surat PDF, rekap CSV.
 * MR-09: impor arsip judul. Impor data pengguna (CSV).
 */
class KoordinatorController extends Controller
{
    public function __construct(
        protected KoordinatorService $koordinator,
        protected PeminatanService $peminatan,
        protected KemiripanJudulService $kemiripan,
        protected SuratPenetapanService $surat,
        protected NotifikasiService $notifikasi,
        protected PengajuanService $pengajuan,
        protected DashboardService $dashboard,
    ) {}

    // ---------------------------------------------------------
    // Periode
    // ---------------------------------------------------------

    public function daftarPeriode()
    {
        return response()->json(['periode' => Periode::latest('id')->get()]);
    }

    /**
     * Buka periode: kuota P1 & P2 tiap dosen = ceil(mahasiswa Penulisan Proposal / dosen aktif).
     */
    public function bukaPeriode(Request $request)
    {
        $data = $request->validate([
            'nama'                => ['required', 'string', 'min:3', 'max:50', Aturan::teks('Nama periode', 3)],
            'kode'                => ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9\-]+$/', 'unique:periode,kode'],
            'tgl_mulai'           => ['required', 'date'],
            'tgl_selesai'         => ['required', 'date'],
            'jumlah_mhs_proposal' => ['required', 'integer', 'min:0', 'max:2000'],
        ]);

        $this->koordinator->validasiBukaPeriode($data, Periode::where('status', 'aktif')->exists());

        $dosenAktif = Dosen::where('menerima_bimbingan', true)->get();
        $kuota = min(20, $this->koordinator->hitungKuotaOtomatis($data['jumlah_mhs_proposal'], $dosenAktif->count()));

        $periode = DB::transaction(function () use ($data, $kuota) {
            $periode = Periode::create($data + ['kuota_default' => $kuota, 'status' => 'aktif']);

            foreach (Dosen::all() as $dosen) {
                foreach (['1', '2'] as $peran) {
                    KuotaDosen::create([
                        'periode_id' => $periode->id,
                        'dosen_id'   => $dosen->id,
                        'peran'      => $peran,
                        'kuota'      => $dosen->menerima_bimbingan ? $kuota : 0,
                    ]);
                }
            }

            LogAktivitas::catat('buka_periode', ['periode_id' => $periode->id, 'kuota_per_peran' => $kuota]);
            return $periode;
        });

        return response()->json([
            'pesan'           => "Periode {$periode->nama} dibuka. Kuota Pembimbing 1 dan 2 tiap dosen aktif: {$kuota}.",
            'periode'         => $periode,
            'kuota_per_peran' => $kuota,
        ], 201);
    }

    /** Ubah tanggal mulai/selesai periode yang sedang aktif. */
    public function ubahPeriode(Request $request, Periode $periode)
    {
        $data = $request->validate([
            'tgl_mulai'   => ['required', 'date'],
            'tgl_selesai' => ['required', 'date', 'after:tgl_mulai'],
        ], ['tgl_selesai.after' => 'Tanggal selesai harus lebih akhir dari tanggal mulai.']);

        if ($periode->status !== 'aktif') {
            throw new InvalidArgumentException('Periode yang sudah ditutup tidak dapat diubah.');
        }

        $periode->update($data);
        LogAktivitas::catat('ubah_tanggal_periode', ['periode_id' => $periode->id] + $data);

        return response()->json(['pesan' => 'Tanggal periode disimpan.', 'periode' => $periode]);
    }

    public function tutupPeriode(Periode $periode)
    {
        $periode->update(['status' => 'ditutup']);
        LogAktivitas::catat('tutup_periode', ['periode_id' => $periode->id]);

        return response()->json(['pesan' => "Periode {$periode->nama} ditutup."]);
    }

    // ---------------------------------------------------------
    // Data dosen
    // ---------------------------------------------------------

    /** Tambah satu akun dosen (alternatif impor CSV), sekaligus kuota pada periode aktif. */
    public function tambahDosen(Request $request)
    {
        $data = $request->validate([
            'nama'              => ['required', 'string', 'min:3', 'max:100', Aturan::namaOrang('Nama dosen')],
            'nidn'              => ['required', 'digits:10', 'unique:dosen,nidn'],
            'email'             => ['required', 'max:150', ...Aturan::email(), 'unique:users,email'],
            'kata_sandi'        => ['required', 'string', 'min:8', 'max:72'],
            'peminatan_utama'   => ['required', Rule::exists('peminatan', 'nama')],
            'bidang_keahlian'   => ['required', 'array', 'min:1'],
            'bidang_keahlian.*' => ['string', Rule::in(Aturan::BIDANG)],
            'kata_kunci'        => ['nullable', 'array', 'max:10'],
            'kata_kunci.*'      => ['string', Aturan::kataKunci()],
            'kuota_p1'          => ['required', 'integer', 'min:0', 'max:20'],
            'kuota_p2'          => ['required', 'integer', 'min:0', 'max:20'],
            'menerima'          => ['required', 'boolean'],
        ], ['nidn.digits' => 'NIDN harus 10 digit angka.', 'nidn.unique' => 'NIDN sudah terdaftar.']);

        $dosen = DB::transaction(function () use ($data) {
            $user = User::create([
                'nama' => $data['nama'],
                'email' => $data['email'],
                'password' => $data['kata_sandi'],
                'role' => 'dosen',
            ]);
            $dosen = Dosen::create([
                'user_id'            => $user->id,
                'nidn'               => $data['nidn'],
                'peminatan_id'       => Peminatan::where('nama', $data['peminatan_utama'])->value('id'),
                'bidang_keahlian'    => array_values($data['bidang_keahlian']),
                'kata_kunci'         => array_values($data['kata_kunci'] ?? []),
                'menerima_bimbingan' => $data['menerima'],
            ]);

            if ($periode = Periode::aktif()) {
                foreach (['1' => $data['kuota_p1'], '2' => $data['kuota_p2']] as $peran => $kuota) {
                    KuotaDosen::create(['periode_id' => $periode->id, 'dosen_id' => $dosen->id, 'peran' => $peran, 'kuota' => $kuota]);
                }
            }

            LogAktivitas::catat('tambah_dosen', ['dosen_id' => $dosen->id, 'nidn' => $data['nidn']]);
            return $dosen;
        });

        // Kata sandi tidak dikirim balik: di database hanya ada hash-nya, halaman memakai isian koordinator sendiri
        return response()->json([
            'pesan'    => "{$data['nama']} ditambahkan sebagai dosen pembimbing.",
            'dosen_id' => $dosen->id,
            'login'    => ['nidn' => $data['nidn'], 'email' => $data['email']],
        ], 201);
    }

    /** Koordinator mengubah status menerima / tidak menerima bimbingan dosen. */
    public function ubahMenerima(Request $request, Dosen $dosen)
    {
        $data = $request->validate(['menerima' => ['required', 'boolean']]);

        if ($dosen->menerima_bimbingan !== (bool) $data['menerima']) {
            $dosen->update(['menerima_bimbingan' => $data['menerima']]);
            LogAktivitas::catat('ubah_menerima', ['dosen_id' => $dosen->id, 'menerima' => (bool) $data['menerima']]);
            $this->notifikasi->kirimPesan(
                $dosen->user,
                'status_menerima',
                'Status Bimbingan Diubah Koordinator',
                $data['menerima'] ? 'Koordinator mengaktifkan status Anda: sekarang menerima bimbingan.' : 'Koordinator menonaktifkan status Anda: sekarang tidak menerima bimbingan.'
            );
        }

        return response()->json(['pesan' => 'Status menerima bimbingan diperbarui.', 'menerima' => (bool) $data['menerima']]);
    }

    // ---------------------------------------------------------
    // Kuota dosen, slot tambahan, kuota peminatan
    // ---------------------------------------------------------

    /** Kuota per dosen per peran 0–20, tidak boleh di bawah jumlah terisi. */
    public function ubahKuotaDosen(Request $request, Dosen $dosen)
    {
        $data = $request->validate([
            'peran' => ['required', Rule::in(['1', '2'])],
            'kuota' => ['required', 'integer'],
        ]);
        $periode = $this->periodeAktif();

        $kd = DB::transaction(function () use ($data, $dosen, $periode) {
            $kd = KuotaDosen::where(['periode_id' => $periode->id, 'dosen_id' => $dosen->id, 'peran' => $data['peran']])
                ->lockForUpdate()->firstOrFail();
            $this->koordinator->validasiUbahKuota($data['kuota'], $kd->terisi);
            $lama = $kd->kuota;
            $kd->update(['kuota' => $data['kuota']]);
            LogAktivitas::catat('ubah_kuota_dosen', ['dosen_id' => $dosen->id, 'peran' => $data['peran'], 'dari' => $lama, 'ke' => $data['kuota']]);
            return $kd;
        });

        $dipromosikan = $this->pengajuan->promosikanAntrean($dosen->id, $data['peran'], $periode->id);

        return response()->json(['pesan' => 'Kuota diperbarui.', 'kuota' => $kd, 'antrean_dipromosikan' => $dipromosikan]);
    }

    /** Slot tambahan di luar kuota dasar, alasan minimal 10 karakter, tercatat di log, notifikasi ke dosen. */
    public function slotTambahan(Request $request, Dosen $dosen)
    {
        $data = $request->validate([
            'peran'  => ['required', Rule::in(['1', '2'])],
            'jumlah' => ['required', 'integer', 'min:1', 'max:20'],
            'alasan' => ['required', 'string', 'max:500', Aturan::teks('Alasan', 5)],
        ]);
        $periode = $this->periodeAktif();
        $log = $this->koordinator->validasiSlotTambahan($data['jumlah'], $data['alasan']);

        $kd = DB::transaction(function () use ($data, $dosen, $periode, $log) {
            $kd = KuotaDosen::where(['periode_id' => $periode->id, 'dosen_id' => $dosen->id, 'peran' => $data['peran']])
                ->lockForUpdate()->firstOrFail();
            $kd->update([
                'kuota_tambahan'  => $kd->kuota_tambahan + $log['slot_tambahan'],
                'alasan_tambahan' => $log['alasan'],
            ]);
            LogAktivitas::catat('slot_tambahan', ['dosen_id' => $dosen->id, 'peran' => $data['peran']] + $log);
            return $kd;
        });

        $this->notifikasi->kirim($dosen->user, 'slot_tambahan', ['jumlah' => $log['slot_tambahan'], 'peran' => $data['peran']]);
        $dipromosikan = $this->pengajuan->promosikanAntrean($dosen->id, $data['peran'], $periode->id);

        return response()->json([
            'pesan'                => "Slot tambahan diberikan. Kuota sekarang {$kd->kuota} + {$kd->kuota_tambahan}.",
            'kuota'                => $kd,
            'antrean_dipromosikan' => $dipromosikan,
        ]);
    }

    // ---------------------------------------------------------
    // Pemindahan (realokasi) pengajuan
    // ---------------------------------------------------------

    public function pindahkan(Request $request, Pengajuan $pengajuan)
    {
        $data = $request->validate([
            'dosen_tujuan_id' => ['required', 'integer', 'exists:dosen,id'],
            'alasan'          => ['required', 'string', 'max:500', Aturan::teks('Alasan', 5)],
        ]);

        $pengajuan->load(['peminatan', 'mahasiswa.user', 'dosen.user']);
        $tujuan = Dosen::with(['user', 'peminatan'])->findOrFail($data['dosen_tujuan_id']);
        $asalId = $pengajuan->dosen_id;
        $peran = (string) $pengajuan->peran;

        // P1 dan P2 tetap harus dosen berbeda (MR-03)
        $bentrok = Pengajuan::where(['mahasiswa_id' => $pengajuan->mahasiswa_id, 'periode_id' => $pengajuan->periode_id, 'dosen_id' => $tujuan->id])
            ->where('id', '!=', $pengajuan->id)->whereIn('status', Pengajuan::STATUS_AKTIF)->exists();
        if ($bentrok) {
            throw new InvalidArgumentException('Dosen tujuan sudah menjadi pembimbing lain mahasiswa ini. P1 dan P2 harus berbeda.');
        }

        $log = DB::transaction(function () use ($pengajuan, $tujuan, $asalId, $peran, $data) {
            // Kunci kedua baris kuota berurutan id agar tidak deadlock
            $baris = KuotaDosen::where(['periode_id' => $pengajuan->periode_id, 'peran' => $peran])
                ->whereIn('dosen_id', [$asalId, $tujuan->id])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('dosen_id');

            $kdTujuan = $baris[$tujuan->id] ?? throw new InvalidArgumentException('Kuota dosen tujuan belum diatur pada periode ini.');
            $segar = Pengajuan::lockForUpdate()->find($pengajuan->id);

            $log = $this->koordinator->validasiPemindahan(
                [
                    'id'        => $segar->id,
                    'status'    => $segar->status,
                    'dosen_id'  => (int) $segar->dosen_id,
                    'peran'     => $peran,
                    'peminatan' => $pengajuan->peminatan?->nama,
                ],
                [
                    'id'              => (int) $tujuan->id,
                    'nama'            => $tujuan->user->nama,
                    'peminatan_utama' => $tujuan->peminatan->nama,
                    'kuota_p1'        => $peran === '1' ? $kdTujuan->kuota : 0,
                    'kuota_tambahan'  => $peran === '1' ? $kdTujuan->kuota_tambahan : 0,
                    'terisi_p1'       => $peran === '1' ? $kdTujuan->terisi : 0,
                    'kuota_p2'        => $peran === '2' ? $kdTujuan->kapasitas() : 0,
                    'terisi_p2'       => $peran === '2' ? $kdTujuan->terisi : 0,
                ],
                $data['alasan']
            );

            $segar->update(['dosen_id' => $tujuan->id]);
            if (isset($baris[$asalId]) && $baris[$asalId]->terisi > 0) {
                $baris[$asalId]->decrement('terisi');
            }
            $kdTujuan->increment('terisi');

            RiwayatPemindahan::create([
                'pengajuan_id'    => $segar->id,
                'dosen_asal_id'   => $asalId,
                'dosen_tujuan_id' => $tujuan->id,
                'dipindah_oleh'   => auth()->id(),
                'alasan'          => $log['alasan'],
            ]);
            LogAktivitas::catat('pindahkan_pengajuan', $log);

            return $log;
        });

        $asal = $pengajuan->dosen;
        $pesan = "Pengajuan Pembimbing {$peran} \"{$pengajuan->judul}\" ({$pengajuan->mahasiswa->user->nama}) dipindahkan dari {$asal->user->nama} ke {$tujuan->user->nama}. Alasan: {$log['alasan']}";
        foreach ([$pengajuan->mahasiswa->user, $asal->user, $tujuan->user] as $penerima) {
            $this->notifikasi->kirimPesan($penerima, 'pemindahan', 'Pengajuan Dipindahkan Koordinator', $pesan);
        }

        $this->pengajuan->promosikanAntrean($asalId, $peran, $pengajuan->periode_id);

        return response()->json(['pesan' => 'Pengajuan berhasil dipindahkan.', 'log' => $log]);
    }

    // ---------------------------------------------------------
    // Pengesahan & surat penetapan PDF
    // ---------------------------------------------------------

    public function sahkan(Pengajuan $pengajuan)
    {
        if ($pengajuan->status !== 'Diterima') {
            throw new InvalidArgumentException('Hanya pengajuan berstatus Diterima yang dapat disahkan.');
        }

        $pengajuan->load(['mahasiswa.user', 'dosen.user', 'periode', 'peminatan']);

        $surat = DB::transaction(function () use ($pengajuan) {
            Periode::lockForUpdate()->find($pengajuan->periode_id); // nomor urut unik per periode
            $urut = SuratPenetapan::whereHas('pengajuan', fn($q) => $q->where('periode_id', $pengajuan->periode_id))->count() + 1;
            $nomor = $this->surat->generateNomorSurat($pengajuan->periode->kode, $urut);

            $berkas = 'surat/' . str_replace('/', '-', $nomor) . '.pdf';
            $pdf = Pdf::loadView('surat.penetapan', [
                'nomor'     => $nomor,
                'pengajuan' => $pengajuan,
                'tanggal'   => now(),
                'koordinator' => auth()->user()->nama,
            ]);
            Storage::disk('local')->put($berkas, $pdf->output());

            $pengajuan->update(['status' => 'Ditetapkan']);

            return SuratPenetapan::create([
                'pengajuan_id'  => $pengajuan->id,
                'disahkan_oleh' => auth()->id(),
                'nomor_surat'   => $nomor,
                'tgl_terbit'    => now(),
                'berkas_pdf'    => $berkas,
            ]);
        });

        $pesan = "Penetapan Pembimbing {$pengajuan->peran} ({$pengajuan->dosen->user->nama}) untuk {$pengajuan->mahasiswa->user->nama} telah disahkan. Nomor surat: {$surat->nomor_surat}.";
        $this->notifikasi->kirimPesan($pengajuan->mahasiswa->user, 'penetapan', 'Pembimbing Ditetapkan', $pesan);
        $this->notifikasi->kirimPesan($pengajuan->dosen->user, 'penetapan', 'Pembimbing Ditetapkan', $pesan);

        return response()->json(['pesan' => 'Penetapan disahkan.', 'surat' => $surat]);
    }

    // ---------------------------------------------------------
    // Rekap beban & log
    // ---------------------------------------------------------

    public function rekap()
    {
        return response()->json($this->dashboard->data(Periode::aktif()));
    }

    /** Rekap beban dosen ke CSV (titik koma + BOM, langsung rapi di Excel berbahasa Indonesia). */
    public function rekapCsv()
    {
        $periode = $this->periodeAktif();

        return response($this->surat->exportRekapBebanCsv($this->barisRekap($periode)), 200, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="rekap-beban-' . $periode->kode . '.csv"',
        ]);
    }

    /** Rekap beban dosen ke Excel, siap cetak. */
    public function rekapXlsx()
    {
        $periode = $this->periodeAktif();

        return $this->unduhXlsx(
            $this->surat->exportRekapBebanXlsx($this->barisRekap($periode), $periode->nama),
            'rekap-beban-dosen-' . $periode->kode . '.xlsx'
        );
    }

    protected function barisRekap(Periode $periode): array
    {
        return array_map(fn($d) => [
            'nidn'            => $d['nidn'],
            'nama'            => $d['nama'],
            'peminatan_utama' => $d['peminatan_utama'],
            'kuota_p1'        => $d['pembimbing_1']['kuota'] + $d['pembimbing_1']['tambahan'],
            'terisi_p1'       => $d['pembimbing_1']['terisi'],
            'kuota_p2'        => $d['pembimbing_2']['kuota'] + $d['pembimbing_2']['tambahan'],
            'terisi_p2'       => $d['pembimbing_2']['terisi'],
            'menerima'        => $d['menerima'],
        ], $this->dashboard->data($periode)['dosen']);
    }

    protected function unduhXlsx(string $isi, string $nama)
    {
        return response($isi, 200, [
            'Content-Type'        => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"{$nama}\"",
        ]);
    }

    public function log()
    {
        return response()->json(['log' => LogAktivitas::latest('id')->limit(100)->get()]);
    }

    // ---------------------------------------------------------
    // Impor data (Excel atau CSV)
    // ---------------------------------------------------------

    /** Unduh template impor: mahasiswa, dosen, atau arsip. */
    public function templateImpor(string $jenis)
    {
        $lembar = TemplateImpor::lembar($jenis, Peminatan::orderBy('id')->pluck('nama')->all());

        return $this->unduhXlsx(Xlsx::tulis($lembar), "template-impor-{$jenis}.xlsx");
    }

    /** Isi berkas unggahan: [isi mentah, apakah berkas Excel]. */
    protected function berkasImpor(Request $request): array
    {
        $request->validate(
            ['berkas' => ['required', 'file', 'extensions:csv,txt,xlsx', 'max:5120']],
            ['berkas.extensions' => 'Berkas harus berformat .xlsx atau .csv.', 'berkas.max' => 'Ukuran berkas maksimal 5 MB.']
        );
        $berkas = $request->file('berkas');
        $xlsx = strtolower($berkas->getClientOriginalExtension()) === 'xlsx';
        if (!$xlsx) {
            $request->validate(['berkas' => ['mimes:csv,txt']], ['berkas.mimes' => 'Isi berkas bukan CSV yang valid.']);
        }

        return [file_get_contents($berkas->getRealPath()), $xlsx];
    }

    /** MR-09: impor arsip judul TA (kolom: judul, tahun, abstrak?, sumber?). */
    public function imporArsip(Request $request)
    {
        [$isi, $xlsx] = $this->berkasImpor($request);
        $hasil = $this->kemiripan->imporArsipCsv($xlsx ? $this->xlsxKeCsv($isi) : $isi);

        $baru = 0;
        foreach ($hasil['valid'] as $baris) {
            $arsip = ArsipJudul::firstOrCreate(['judul' => $baris['judul'], 'tahun' => $baris['tahun']], $baris);
            $baru += $arsip->wasRecentlyCreated ? 1 : 0;
        }
        LogAktivitas::catat('impor_arsip', ['baru' => $baru, 'galat' => count($hasil['galat'])]);

        return response()->json([
            'pesan' => "{$baru} judul arsip baru diimpor.",
            'galat' => $hasil['galat'],
        ]);
    }

    /** Pesan galat impor pengguna dalam bahasa Indonesia (locale aplikasi masih 'en'). */
    protected const PESAN_IMPOR_PENGGUNA = [
        'peran.required'      => 'Kolom peran wajib diisi.',
        'peran.in'            => 'Kolom peran harus berisi "mahasiswa" atau "dosen".',
        'nama.required'       => 'Kolom nama wajib diisi.',
        'nama.max'            => 'Kolom nama maksimal 100 karakter.',
        'email.required'      => 'Kolom email wajib diisi.',
        'email.email'         => 'Format email tidak valid.',
        'email.unique'        => 'Email sudah terdaftar.',
        'kata_sandi.required' => 'Kolom kata_sandi wajib diisi.',
        'kata_sandi.min'      => 'Kata sandi minimal 8 karakter.',
        'kata_sandi.max'      => 'Kata sandi maksimal 72 karakter.',
        'nim.required_if'     => 'Kolom nim wajib diisi untuk peran mahasiswa.',
        'nim.unique'          => 'NIM sudah terdaftar.',
        'nim.regex'           => 'NIM harus berupa angka 5–15 digit.',
        'angkatan.required_if' => 'Kolom angkatan wajib diisi untuk peran mahasiswa.',
        'angkatan.integer'    => 'Kolom angkatan harus berupa angka tahun, misalnya 2021.',
        'nidn.required_if'    => 'Kolom nidn wajib diisi untuk peran dosen.',
        'nidn.unique'         => 'NIDN sudah terdaftar.',
        'nidn.digits'         => 'NIDN harus 10 digit angka.',
        'angkatan.between'    => 'Angkatan harus tahun antara 2000 dan 2100.',
        'peminatan.required_if' => 'Kolom peminatan wajib diisi untuk peran dosen.',
        'peminatan.exists'    => 'Peminatan tidak dikenali, sesuaikan dengan daftar peminatan yang ada.',
        'bidang_keahlian.*.in' => 'Bidang keahlian ":input" tidak dikenali, lihat daftarnya di lembar Petunjuk.',
        'kata_kunci.max'      => 'Kata kunci maksimal 10.',
        'kuota_p1.*'          => 'Kuota Pembimbing 1 harus angka 0 sampai 20.',
        'kuota_p2.*'          => 'Kuota Pembimbing 2 harus angka 0 sampai 20.',
    ];

    /**
     * Impor akun mahasiswa/dosen.
     * Kolom wajib: nama,email,kata_sandi + (mahasiswa: nim,angkatan) atau (dosen: nidn,peminatan)
     * Kolom opsional dosen: bidang_keahlian,kata_kunci,kuota_p1,kuota_p2
     * Kolom peran hanya perlu bila satu berkas memuat mahasiswa dan dosen sekaligus.
     *
     * Pemisah kolom dideteksi otomatis (koma, titik koma, tab, atau pipa) supaya
     * berkas hasil "Save As CSV" dari Excel locale Indonesia (titik koma + BOM)
     * tetap terbaca.
     */
    public function imporPengguna(Request $request)
    {
        [$isi, $xlsx] = $this->berkasImpor($request);
        $baris = $xlsx ? Xlsx::baca($isi) : $this->bacaCsv($isi); // [nomor baris => kolom]

        if (empty($baris)) {
            return response()->json([
                'pesan' => 'Berkas kosong.',
                'galat' => [['baris' => 1, 'pesan' => 'Berkas kosong.']],
            ], 422);
        }

        $nomorHeader = array_key_first($baris);
        $header = array_map(fn ($h) => $this->normalkanNamaKolom($h), $baris[$nomorHeader]);
        unset($baris[$nomorHeader]);

        // Template mahasiswa dan dosen tidak punya kolom peran: dikenali dari kolom nim / nidn
        $peranBerkas = null;
        if (!in_array('peran', $header, true)) {
            $adaNim = in_array('nim', $header, true);
            $adaNidn = in_array('nidn', $header, true);
            $peranBerkas = $adaNim === $adaNidn ? null : ($adaNidn ? 'dosen' : 'mahasiswa');
        }

        $wajib = array_diff([...($peranBerkas ? [] : ['peran']), 'nama', 'email', 'kata_sandi'], $header);
        if ($wajib) {
            $pesan = 'Judul kolom tidak lengkap, kolom wajib yang tidak ditemukan: ' . implode(', ', $wajib)
                . '. Kolom yang terbaca: ' . implode(', ', $header)
                . '. Unduh template di halaman ini, lalu isi tanpa mengubah baris judul kolomnya.';

            return response()->json([
                'pesan' => $pesan,
                'galat' => [['baris' => 1, 'pesan' => $pesan]],
            ], 422);
        }

        if (!$baris) {
            $pesan = 'Belum ada data. Isi mulai baris ke-2 pada lembar "Data", lalu unggah lagi.';

            return response()->json(['pesan' => $pesan, 'galat' => []], 422);
        }

        $jumlah = ['mahasiswa' => 0, 'dosen' => 0];
        $galat = [];
        $periode = Periode::aktif();

        foreach ($baris as $nomor => $kolom) {
            $kolom = array_slice(array_pad($kolom, count($header), ''), 0, count($header));
            $r = array_map(function ($v) {
                $v = is_string($v) ? trim($v) : $v;

                return $v === '' ? null : $v; // sel kosong -> null supaya aturan "nullable" bekerja
            }, array_combine($header, $kolom));
            $r['peran'] = $peranBerkas ?? mb_strtolower((string) ($r['peran'] ?? ''));
            // Excel membuang angka 0 di depan NIDN (0412038801 menjadi 412038801)
            if (preg_match('/^\d{8,9}$/', (string) ($r['nidn'] ?? ''))) {
                $r['nidn'] = str_pad($r['nidn'], 10, '0', STR_PAD_LEFT);
            }
            foreach (['bidang_keahlian', 'kata_kunci'] as $k) {
                $r[$k] = array_values(array_unique(array_filter(array_map('trim', preg_split('/[,;|]/', (string) ($r[$k] ?? ''))), 'strlen')));
            }
            $r['kata_kunci'] = array_map('mb_strtolower', $r['kata_kunci']);

            $validator = validator($r, [
                'peran'      => ['required', Rule::in(['mahasiswa', 'dosen'])],
                'nama'       => ['required', 'min:3', 'max:100', Aturan::namaOrang('Nama')],
                'email'      => ['required', ...Aturan::email(), 'max:150', 'unique:users,email'],
                'kata_sandi' => ['required', 'min:8', 'max:72'],
                'nim'        => ['required_if:peran,mahasiswa', 'nullable', 'regex:/^\d{5,15}$/', 'unique:mahasiswa,nim'],
                'angkatan'   => ['required_if:peran,mahasiswa', 'nullable', 'integer', 'between:2000,2100'],
                'nidn'       => ['required_if:peran,dosen', 'nullable', 'digits:10', 'unique:dosen,nidn'],
                'peminatan'  => ['required_if:peran,dosen', 'nullable', Rule::exists('peminatan', 'nama')],
                'bidang_keahlian.*' => [Rule::in(Aturan::BIDANG)],
                'kata_kunci'   => ['array', 'max:10'],
                'kata_kunci.*' => [Aturan::kataKunci()],
                'kuota_p1'   => ['nullable', 'integer', 'between:0,20'],
                'kuota_p2'   => ['nullable', 'integer', 'between:0,20'],
            ], self::PESAN_IMPOR_PENGGUNA);

            if ($validator->fails()) {
                $galat[] = ['baris' => $nomor, 'pesan' => implode(' ', $validator->errors()->all())];
                continue;
            }

            DB::transaction(function () use ($r, $periode) {
                $user = User::create([
                    'nama' => $r['nama'],
                    'email' => $r['email'],
                    'password' => $r['kata_sandi'],
                    'role' => $r['peran'],
                ]);
                if ($r['peran'] === 'mahasiswa') {
                    Mahasiswa::create(['user_id' => $user->id, 'nim' => $r['nim'], 'angkatan' => (int) $r['angkatan']]);
                } else {
                    $dosen = Dosen::create([
                        'user_id'         => $user->id,
                        'nidn'            => $r['nidn'],
                        'peminatan_id'    => Peminatan::where('nama', $r['peminatan'])->value('id'),
                        'bidang_keahlian' => $r['bidang_keahlian'] ?: [$r['peminatan']],
                        'kata_kunci'      => $r['kata_kunci'],
                    ]);
                    // Tanpa baris kuota, dosen hasil impor tidak bisa dipilih mahasiswa pada periode berjalan
                    foreach ($periode ? ['1', '2'] : [] as $peran) {
                        KuotaDosen::create([
                            'periode_id' => $periode->id,
                            'dosen_id'   => $dosen->id,
                            'peran'      => $peran,
                            'kuota'      => (int) ($r["kuota_p{$peran}"] ?? $periode->kuota_default),
                        ]);
                    }
                }
            });
            $jumlah[$r['peran']]++;
        }

        $berhasil = array_sum($jumlah);
        LogAktivitas::catat('impor_pengguna', ['berhasil' => $berhasil, 'galat' => count($galat)]);

        return response()->json(['pesan' => "{$berhasil} akun diimpor.", 'jumlah' => $jumlah, 'galat' => $galat]);
    }

    /** Pecah CSV menjadi [nomor baris => kolom], baris kosong dilewati tetapi nomornya tetap dihitung. */
    protected function bacaCsv(string $isi): array
    {
        $isi = preg_replace('/^\xEF\xBB\xBF/', '', $isi);
        $hasil = [];
        $pemisah = null;
        foreach (preg_split('/\r\n|\n|\r/', $isi) as $i => $baris) {
            if (trim($baris, " \t;,|") === '') {
                continue;
            }
            $pemisah ??= $this->deteksiPemisahCsv($baris);
            $hasil[$i + 1] = str_getcsv($baris, $pemisah, '"', '\\');
        }

        return $hasil;
    }

    /** Ubah lembar Excel menjadi CSV dengan nomor baris yang sama (dipakai impor arsip). */
    protected function xlsxKeCsv(string $isi): string
    {
        $baris = Xlsx::baca($isi);
        $csv = '';
        for ($n = 1, $akhir = (int) array_key_last($baris); $n <= $akhir; $n++) {
            $csv .= implode(',', array_map(
                fn ($v) => '"' . str_replace('"', '""', preg_replace('/\s+/u', ' ', (string) $v)) . '"',
                $baris[$n] ?? []
            )) . "\n";
        }

        return $csv;
    }

    /** Tebak pemisah kolom CSV dari baris header (Excel ID memakai titik koma). */
    protected function deteksiPemisahCsv(string $barisHeader): string
    {
        $kandidat = [',' => 0, ';' => 0, "\t" => 0, '|' => 0];
        foreach (array_keys($kandidat) as $p) {
            $kandidat[$p] = substr_count($barisHeader, $p);
        }
        arsort($kandidat);
        $terbanyak = array_key_first($kandidat);

        return $kandidat[$terbanyak] > 0 ? $terbanyak : ',';
    }

    /** Samakan penulisan nama kolom: huruf kecil, spasi/strip jadi underscore, plus alias umum. */
    protected function normalkanNamaKolom(string $nama): string
    {
        $nama = mb_strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', $nama), " \t\n\r\0\x0B\"'"));
        $nama = preg_replace('/[\s\-]+/', '_', $nama);

        return [
            'role'          => 'peran',
            'peran_pengguna' => 'peran',
            'nama_lengkap'  => 'nama',
            'alamat_email'  => 'email',
            'password'      => 'kata_sandi',
            'katasandi'     => 'kata_sandi',
            'sandi'         => 'kata_sandi',
            'tahun_angkatan' => 'angkatan',
            'bidang_peminatan' => 'peminatan',
            'peminatan_utama'  => 'peminatan',
            'kuota_pembimbing_1' => 'kuota_p1',
            'kuota_pembimbing_2' => 'kuota_p2',
        ][$nama] ?? $nama;
    }

    protected function periodeAktif(): Periode
    {
        return Periode::aktif() ?? throw new InvalidArgumentException('Belum ada periode aktif.');
    }
}
