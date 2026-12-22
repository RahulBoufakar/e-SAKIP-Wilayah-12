<?php

namespace App\Services;

use App\Models\Pts;
use App\Models\PtsAkreditasi;
use App\Services\Pddikti\PddiktiApiException;
use App\Services\Pddikti\PtsDataSource;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * TDD Sinkronisasi PTS §2 & §5. Seluruh aturan bisnis (penyaringan, pemetaan,
 * "API selalu menang", null tidak menimpa) ada di sini, bukan di driver.
 * Semua data diambil ke memori dulu; penulisan baru terjadi setelah itu, dalam
 * satu transaksi, jadi galat di tengah jalan tidak meninggalkan data parsial.
 */
class PtsSyncService
{
    private const KOLOM_PTS = ['nama_pts', 'provinsi', 'status_pts', 'akreditasi_pts'];
    private const KOLOM_AKREDITASI = ['peringkat', 'no_sk', 'tgl_sk', 'tgl_akhir', 'status_sk'];
    private const MAKS_PERINGATAN = 50;
    private const MAKS_DAFTAR = 200;
    private const POTONGAN = 200;
    private const LABEL_KOLOM = [
        'nama_pts' => 'nama', 'provinsi' => 'provinsi', 'status_pts' => 'status', 'akreditasi_pts' => 'akreditasi',
        'peringkat' => 'peringkat', 'no_sk' => 'no. SK', 'tgl_sk' => 'tanggal SK', 'tgl_akhir' => 'masa berlaku', 'status_sk' => 'status SK',
    ];

    private array $peringatan = [];
    private int $peringatanTotal = 0;
    private array $rincian = []; // status => daftar ['kode', 'nama', 'alasan']

    public function __construct(private PtsDataSource $sumber)
    {
    }

    /** Sinkronisasi master PTS. Mengembalikan ringkasan untuk disimpan di log. */
    public function sinkronkanPts(): array
    {
        $this->resetCatatan();

        $respons = $this->sumber->ambilSemuaPts();
        if ($respons === []) {
            throw new PddiktiApiException('API mengembalikan daftar PTS kosong. Sinkronisasi dibatalkan, tidak ada data yang diubah.');
        }

        $ringkasan = [
            'dibuat' => 0, 'diperbarui' => 0, 'tidak_berubah' => 0, 'manual_ditimpa' => 0,
            'dilewati' => ['tidak_valid' => 0, 'bukan_wilayah' => 0],
            'duplikat_digabung' => 0,
        ];
        $masuk = $this->saringPts($respons, $ringkasan);

        $lokal = Pts::all()->keyBy('kode_pts');
        $driver = config('pddikti.driver');
        $sekarang = now()->toDateTimeString();
        $tulis = [];

        foreach ($masuk as $kode => $baris) {
            $kode = (string) $kode; // kunci array PHP bisa berubah jadi int untuk kode numerik ("121002")
            $ada = $lokal->get($kode);

            $awal = $ada ? $this->kolom($ada, self::KOLOM_PTS) : array_fill_keys(self::KOLOM_PTS, null);
            $nilai = array_replace($awal, array_filter($baris, fn ($v) => $v !== null)); // null dari API tidak menimpa

            if (! $ada) {
                $ringkasan['dibuat']++;
                $this->catat('baru', $kode, $nilai['nama_pts'], 'Belum ada di Master Data PTS');
                $diubah = true;
            } elseif ($nilai !== $awal) {
                $ringkasan['diperbarui']++;
                $alasan = $this->alasanBerubah($awal, $nilai);
                if ($ada->sumber_data === 'manual') {
                    $ringkasan['manual_ditimpa']++;
                    $alasan .= ' (data manual ditimpa API)';
                }
                $this->catat('diperbarui', $kode, $nilai['nama_pts'], $alasan);
                $diubah = true;
            } elseif ($ada->sumber_data !== $driver) {
                $ringkasan['diperbarui']++; // data sama, tetapi sumbernya beralih ke driver aktif
                $this->catat('diperbarui', $kode, $nilai['nama_pts'], "Data sama, sumber data beralih ke {$driver}");
                $diubah = true;
            } else {
                $ringkasan['tidak_berubah']++;
                $this->catat('tidak_berubah', $kode, $nilai['nama_pts'], 'Data sama dengan API');
                $diubah = false;
            }

            $tulis[] = ['kode_pts' => $kode] + $nilai + [
                'sumber_data' => $driver,
                'terakhir_sinkron_at' => $sekarang,
                'created_at' => $sekarang,
                'updated_at' => $diubah ? $sekarang : $ada->updated_at?->toDateTimeString(),
            ];
        }

        DB::transaction(function () use ($tulis) {
            foreach (array_chunk($tulis, self::POTONGAN) as $potong) {
                DB::table('pts')->upsert($potong, ['kode_pts'], [...self::KOLOM_PTS, 'sumber_data', 'terakhir_sinkron_at', 'updated_at']);
            }
        });

        // Tidak pernah menghapus/mengubah baris yang hilang dari API, hanya melaporkan.
        $hilang = $lokal
            ->filter(fn ($p) => $p->sumber_data !== 'manual' && ! isset($masuk[$p->kode_pts]))
            ->keys()->map(fn ($k) => (string) $k)->values()->all();
        $ringkasan['tidak_muncul_total'] = count($hilang);
        $ringkasan['tidak_muncul'] = array_slice($hilang, 0, self::MAKS_DAFTAR);

        return $this->selesai($ringkasan);
    }

    /** Sinkronisasi snapshot akreditasi (tabel pts_akreditasi). Tidak pernah membuat PTS baru. */
    public function sinkronkanAkreditasi(): array
    {
        $this->resetCatatan();

        $respons = $this->sumber->ambilSemuaAkreditasi();
        if ($respons === []) {
            throw new PddiktiApiException('API mengembalikan data akreditasi kosong. Sinkronisasi dibatalkan, tidak ada data yang diubah.');
        }

        $ringkasan = [
            'dibuat' => 0, 'diperbarui' => 0, 'tidak_berubah' => 0,
            'dilewati' => ['tidak_valid' => 0, 'status_bukan_aktif' => 0, 'peringkat_ditolak' => 0, 'tanpa_pts_lokal' => 0],
            'duplikat_dipilih' => 0,
        ];

        $ptsLokal = Pts::get(['id', 'kode_pts', 'nama_pts', 'akreditasi_pts'])->keyBy('kode_pts');
        $statusDiambil = $this->norm(config('pddikti.status_sk_diambil'));
        $diterima = []; // pts_id => ['pts', 'kategori', 'baris']

        foreach ($respons as $r) {
            $kode = $r['kode_pts'];
            $nama = $ptsLokal->get($kode ?? '')?->nama_pts ?? $r['nama_pts'] ?? null;
            $sk = 'No. SK '.($this->potong($r['no_sk'], 100) ?? '(kosong)').': ';

            if ($kode === null) {
                $ringkasan['dilewati']['tidak_valid']++;
                $this->catat('gagal', null, $nama, $sk.'kode PTS kosong pada data API');
                continue;
            }
            if ($this->norm($r['status']) !== $statusDiambil) {
                $ringkasan['dilewati']['status_bukan_aktif']++;
                $this->catat('dilewati', $kode, $nama, $sk.'status SK "'.($this->potong($r['status'], 30) ?? 'kosong').'", hanya SK berstatus '.config('pddikti.status_sk_diambil').' yang diambil');
                continue;
            }

            $kategori = $this->petakanAkreditasi($r['peringkat'], $r['status'], $kode);
            if (! in_array($kategori, ['unggul', 'terakreditasi'], true)) {
                $ringkasan['dilewati']['peringkat_ditolak']++;
                $this->catat('dilewati', $kode, $nama, $sk.match (true) {
                    $r['peringkat'] === null => 'peringkat akreditasi kosong',
                    $kategori === null => "peringkat \"{$this->potong($r['peringkat'], 50)}\" tidak dikenal",
                    default => "peringkat \"{$this->potong($r['peringkat'], 50)}\" bukan Unggul/Terakreditasi",
                });
                continue;
            }

            $pts = $ptsLokal->get($kode);
            if (! $pts) {
                $ringkasan['dilewati']['tanpa_pts_lokal']++;
                $this->catat('dilewati', $kode, $nama, $sk.'PTS tidak ada di Master Data PTS');
                continue;
            }

            $baris = [
                'peringkat' => $this->potong($r['peringkat'], 50), // peringkat asli API disimpan apa adanya
                'no_sk' => $this->potong($r['no_sk'], 255),
                'tgl_sk' => $this->tanggal($r['tgl_sk'], $kode),
                'tgl_akhir' => $this->tanggal($r['tgl_akhir'], $kode),
                'status_sk' => $this->potong($r['status'], 30),
            ];

            if (isset($diterima[$pts->id])) {
                $ringkasan['duplikat_dipilih']++;
                // Sama-sama aktif: yang tgl_sk-nya terbaru menang; seri = yang lebih dulu.
                if (($diterima[$pts->id]['baris']['tgl_sk'] ?? '') >= ($baris['tgl_sk'] ?? '')) {
                    continue;
                }
            }
            $diterima[$pts->id] = compact('pts', 'kategori', 'baris');
        }

        $lokal = PtsAkreditasi::all()->keyBy('pts_id');
        $sekarang = now()->toDateTimeString();
        $tulis = [];

        foreach ($diterima as $item) {
            ['pts' => $pts, 'kategori' => $kategori, 'baris' => $baris] = $item;

            // pts.akreditasi_pts hanya ditulis sinkronisasi master PTS; selisih cukup dilaporkan.
            if ($pts->akreditasi_pts !== null && $pts->akreditasi_pts !== $kategori) {
                $this->tambahPeringatan("PTS {$pts->kode_pts}: akreditasi di data PTS ({$pts->akreditasi_pts}) berbeda dengan data akreditasi API ({$kategori})");
            }

            $ada = $lokal->get($pts->id);
            $awal = $ada ? $this->kolom($ada, self::KOLOM_AKREDITASI) : array_fill_keys(self::KOLOM_AKREDITASI, null);
            $nilai = array_replace($awal, array_filter($baris, fn ($v) => $v !== null));

            if (! $ada) {
                $ringkasan['dibuat']++;
                $this->catat('baru', $pts->kode_pts, $pts->nama_pts, "Data akreditasi belum ada, peringkat {$nilai['peringkat']}");
                $diubah = true;
            } elseif ($nilai !== $awal) {
                $ringkasan['diperbarui']++;
                $this->catat('diperbarui', $pts->kode_pts, $pts->nama_pts, $this->alasanBerubah($awal, $nilai));
                $diubah = true;
            } else {
                $ringkasan['tidak_berubah']++;
                $this->catat('tidak_berubah', $pts->kode_pts, $pts->nama_pts, 'Data akreditasi sama dengan API');
                $diubah = false;
            }

            $tulis[] = ['pts_id' => $pts->id] + $nilai + [
                'terakhir_sinkron_at' => $sekarang,
                'created_at' => $sekarang,
                'updated_at' => $diubah ? $sekarang : $ada->updated_at?->toDateTimeString(),
            ];
        }

        // Satu PTS bisa punya beberapa SK: tandai SK yang dilewati bila PTS-nya tetap diproses dari SK lain.
        $diproses = array_flip(array_map(fn ($item) => $item['pts']->kode_pts, $diterima));
        foreach ($this->rincian['dilewati'] as &$baris) {
            if (isset($diproses[$baris['kode']])) {
                $baris['alasan'] .= ' (PTS ini tetap diproses dari SK lain)';
            }
        }
        unset($baris);

        DB::transaction(function () use ($tulis) {
            foreach (array_chunk($tulis, self::POTONGAN) as $potong) {
                DB::table('pts_akreditasi')->upsert($potong, ['pts_id'], [...self::KOLOM_AKREDITASI, 'terakhir_sinkron_at', 'updated_at']);
            }
        });

        return $this->selesai($ringkasan);
    }

    /** Buang baris tidak valid / di luar wilayah, gabungkan duplikat kode_pts, petakan status & akreditasi. */
    private function saringPts(array $respons, array &$ringkasan): array
    {
        $provinsiOk = array_map(fn ($p) => $this->norm($p), config('pddikti.provinsi'));
        $unik = [];

        foreach ($respons as $r) {
            $kode = $r['kode_pts'];
            $nama = $r['nama_pts'];

            if ($kode === null || $nama === null || mb_strlen($kode) > 20) {
                $ringkasan['dilewati']['tidak_valid']++;
                $this->catat('gagal', $kode, $nama, match (true) {
                    $kode === null => 'Kode PTS kosong pada data API',
                    $nama === null => 'Nama PTS kosong pada data API',
                    default => 'Kode PTS lebih dari 20 karakter',
                });
                continue;
            }

            // Persis sama (bukan contains): "Maluku" tidak boleh ikut menangkap "Maluku Utara".
            if (! in_array($this->norm($r['provinsi']), $provinsiOk, true)) {
                $ringkasan['dilewati']['bukan_wilayah']++;
                $this->catat('dilewati', $kode, $nama, 'Provinsi "'.($this->potong($r['provinsi'], 100) ?? 'kosong').'" di luar wilayah '.implode(' dan ', config('pddikti.provinsi')));
                continue;
            }

            $baris = [
                'nama_pts' => $this->potong($nama, 255),
                'provinsi' => $this->potong($r['provinsi'], 100),
                'status_pts' => $this->petakanStatus($r['status'], $kode),
                'akreditasi_pts' => $this->petakanAkreditasi($r['peringkat_akreditasi'], $r['status_akreditasi'], $kode),
            ];

            if (isset($unik[$kode])) {
                $ringkasan['duplikat_digabung']++;
                $baris = array_filter($unik[$kode], fn ($v) => $v !== null) + $baris; // yang lebih dulu menang, null diisi yang berikutnya
            }
            $unik[$kode] = $baris;
        }

        return $unik;
    }

    private function petakanStatus(?string $status, string $kode): ?string
    {
        $hasil = $status === null ? null : (config('pddikti.pemetaan.status_pts')[$this->norm($status)] ?? null);

        if ($hasil === null) {
            $this->tambahPeringatan("PTS {$kode}: status ".($status === null ? 'kosong' : "\"{$this->potong($status, 50)}\" tidak dikenal").', tidak dipetakan');
        }

        return $hasil;
    }

    /** Tanpa peringkat atau SK Kedaluwarsa = tidak_terakreditasi; peringkat di luar daftar = null + peringatan. */
    private function petakanAkreditasi(?string $peringkat, ?string $status, string $kode): ?string
    {
        if ($peringkat === null || $this->norm($status) === 'kedaluwarsa') {
            return 'tidak_terakreditasi';
        }

        $hasil = config('pddikti.pemetaan.akreditasi')[$this->norm($peringkat)] ?? null;
        if ($hasil === null) {
            $this->tambahPeringatan("PTS {$kode}: peringkat akreditasi \"{$this->potong($peringkat, 50)}\" tidak dikenal");
        }

        return $hasil;
    }

    /** Nilai mentah dari DB (tanpa cast) dengan urutan kunci tetap, supaya bisa dibandingkan ketat. */
    private function kolom(Model $model, array $kolom): array
    {
        return array_replace(array_fill_keys($kolom, null), Arr::only($model->getRawOriginal(), $kolom));
    }

    private function tanggal(?string $nilai, string $kode): ?string
    {
        if ($nilai === null) {
            return null;
        }

        try {
            return Carbon::parse($nilai)->toDateString();
        } catch (Throwable) {
            $this->tambahPeringatan("PTS {$kode}: tanggal \"{$this->potong($nilai, 30)}\" tidak valid, diabaikan");

            return null;
        }
    }

    private function potong(?string $nilai, int $maks): ?string
    {
        return $nilai === null ? null : mb_substr($nilai, 0, $maks);
    }

    /** Huruf kecil, spasi dirapikan: dipakai untuk semua pencocokan nilai dari API. */
    private function norm(?string $nilai): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $nilai) ?? ''));
    }

    private function resetCatatan(): void
    {
        $this->peringatan = [];
        $this->peringatanTotal = 0;
        $this->rincian = ['baru' => [], 'diperbarui' => [], 'dilewati' => [], 'tidak_berubah' => [], 'gagal' => []];
    }

    private function catat(string $status, ?string $kode, ?string $nama, string $alasan): void
    {
        $this->rincian[$status][] = [
            'kode' => $this->potong($kode, 50) ?? '—',
            'nama' => $this->potong($nama, 255) ?? '—',
            'alasan' => $alasan,
        ];
    }

    private function alasanBerubah(array $awal, array $nilai): string
    {
        $kolom = array_filter(array_keys($nilai), fn ($k) => $nilai[$k] !== $awal[$k]);

        return 'Berubah: '.implode(', ', array_map(fn ($k) => self::LABEL_KOLOM[$k], $kolom));
    }

    private function tambahPeringatan(string $pesan): void
    {
        $this->peringatanTotal++;
        if (count($this->peringatan) < self::MAKS_PERINGATAN) {
            $this->peringatan[] = $pesan;
        }
    }

    private function selesai(array $ringkasan): array
    {
        return $ringkasan + ['peringatan' => $this->peringatan, 'peringatan_total' => $this->peringatanTotal, 'rincian' => $this->rincian];
    }
}