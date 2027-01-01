<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LogAktivitas;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;

/**
 * MR-08: ganti kata sandi sendiri (semua peran) dan reset kata sandi mahasiswa/dosen oleh koordinator.
 */
class KataSandiController extends Controller
{
    /** Tanpa karakter yang mirip (0/O, 1/l/I) supaya mudah disalin dengan tangan. */
    protected const KARAKTER = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789';

    /** Ganti kata sandi sendiri. Sesi lain milik akun ini dikeluarkan. */
    public function ganti(Request $request)
    {
        $data = $request->validate([
            'kata_sandi_lama' => ['required', 'string', 'max:72'],
            'kata_sandi_baru' => ['required', 'string', 'min:8', 'max:72', 'confirmed', 'different:kata_sandi_lama'],
        ], [
            'kata_sandi_lama.required'  => 'Kata sandi lama wajib diisi.',
            'kata_sandi_baru.required'  => 'Kata sandi baru wajib diisi.',
            'kata_sandi_baru.min'       => 'Kata sandi baru minimal 8 karakter.',
            'kata_sandi_baru.max'       => 'Kata sandi baru maksimal 72 karakter.',
            'kata_sandi_baru.confirmed' => 'Ulangi kata sandi baru dengan isi yang sama.',
            'kata_sandi_baru.different' => 'Kata sandi baru harus berbeda dari yang lama.',
        ]);

        $user = $request->user();
        if (!Hash::check($data['kata_sandi_lama'], $user->password)) {
            throw new InvalidArgumentException('Kata sandi lama salah.');
        }

        $user->update(['password' => $data['kata_sandi_baru']]);
        $request->session()->regenerate();
        $this->keluarkanSesi($user, $request->session()->getId());
        LogAktivitas::catat('ganti_kata_sandi');

        return response()->json(['pesan' => 'Kata sandi berhasil diganti.']);
    }

    /** Daftar akun mahasiswa dan dosen untuk koordinator, dicari dari nama, email, NIM, atau NIDN. */
    public function daftar(Request $request)
    {
        $cari = trim((string) ($request->validate(['cari' => ['nullable', 'string', 'max:100']])['cari'] ?? ''));
        $pola = '%' . addcslashes($cari, '%_\\') . '%';

        $query = User::with(['mahasiswa', 'dosen'])
            ->whereIn('role', ['mahasiswa', 'dosen'])
            ->when($cari !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('nama', 'like', $pola)
                ->orWhere('email', 'like', $pola)
                ->orWhereHas('mahasiswa', fn ($m) => $m->where('nim', 'like', $pola))
                ->orWhereHas('dosen', fn ($d) => $d->where('nidn', 'like', $pola))));

        return response()->json([
            'total'    => (clone $query)->count(),
            'pengguna' => $query->orderBy('role')->orderBy('nama')->limit(50)->get()->map(fn ($u) => $this->ringkas($u)),
        ]);
    }

    /** Buat kata sandi acak baru. Kata sandi asli hanya dikirim sekali lewat jawaban ini. */
    public function reset(User $user)
    {
        if (!in_array($user->role, ['mahasiswa', 'dosen'], true)) {
            throw new InvalidArgumentException('Hanya kata sandi mahasiswa dan dosen yang dapat direset di sini.');
        }

        $sandi = '';
        for ($i = 0; $i < 10; $i++) {
            $sandi .= self::KARAKTER[random_int(0, strlen(self::KARAKTER) - 1)];
        }

        $user->update(['password' => $sandi]);
        $this->keluarkanSesi($user);
        LogAktivitas::catat('reset_kata_sandi', ['user_id' => $user->id]); // kata sandi tidak dicatat

        return response()->json([
            'pesan'      => "Kata sandi {$user->nama} direset.",
            'pengguna'   => $this->ringkas($user),
            'kata_sandi' => $sandi,
        ])->header('Cache-Control', 'no-store');
    }

    protected function ringkas(User $u): array
    {
        return [
            'id'    => $u->id,
            'nama'  => $u->nama,
            'email' => $u->email,
            'peran' => $u->role,
            'nomor' => $u->mahasiswa?->nim ?? $u->dosen?->nidn,
        ];
    }

    /** Sesi disimpan di tabel sessions, jadi akun bisa dikeluarkan dari perangkat lain. */
    protected function keluarkanSesi(User $user, ?string $kecuali = null): void
    {
        if (config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)
                ->when($kecuali, fn ($q) => $q->where('id', '!=', $kecuali))->delete();
        }
    }
}
