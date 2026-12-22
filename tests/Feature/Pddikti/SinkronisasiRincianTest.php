<?php

use App\Jobs\SinkronisasiPtsJob;
use App\Models\SinkronisasiPts;
use App\Services\PtsSyncService;

beforeEach(fn () => config(['pddikti.driver' => 'lldikti12']));

it('master PTS: merinci kode, nama, dan alasan per status', function () {
    makePts('E1', ['nama_pts' => 'Nama Lama']);

    $r = (new PtsSyncService(sumberPalsu([
        apiPts(['kode_pts' => 'E1', 'nama_pts' => 'Nama Baru']),
        apiPts(['kode_pts' => 'N1', 'nama_pts' => 'PTS Anyar']),
        apiPts(['kode_pts' => 'L1', 'nama_pts' => 'PTS Luar', 'provinsi' => 'Papua']),
        apiPts(['kode_pts' => 'G1', 'nama_pts' => null]),
    ])))->sinkronkanPts();

    expect($r['rincian']['baru'][0])->toMatchArray(['kode' => 'N1', 'nama' => 'PTS Anyar'])
        ->and($r['rincian']['diperbarui'][0]['alasan'])->toContain('nama')->toContain('data manual ditimpa')
        ->and($r['rincian']['dilewati'][0])->toMatchArray(['kode' => 'L1', 'nama' => 'PTS Luar'])
        ->and($r['rincian']['dilewati'][0]['alasan'])->toContain('Papua')
        ->and($r['rincian']['gagal'][0])->toMatchArray(['kode' => 'G1', 'nama' => '—']);
});

it('akreditasi: daftar dilewati memuat kode, nama, alasan, dan tampil di halaman beserta tombol Detail', function () {
    makePts('A1', ['nama_pts' => 'PTS Satu']);
    makePts('A2', ['nama_pts' => 'PTS Dua']);
    $log = SinkronisasiPts::create(['jenis' => 'akreditasi']);

    (new SinkronisasiPtsJob($log))->handle(new PtsSyncService(sumberPalsu([], [
        apiAkreditasi(['kode_pts' => 'A1']),
        apiAkreditasi(['kode_pts' => 'A1', 'no_sk' => 'SK/lama', 'status' => 'Kedaluwarsa']),
        apiAkreditasi(['kode_pts' => 'A2', 'peringkat' => 'Entah']),
        apiAkreditasi(['kode_pts' => 'Z9', 'nama_pts' => 'PTS Tak Terdaftar']),
    ])));

    $dilewati = collect($log->fresh()->ringkasan['rincian']['dilewati']);
    expect($dilewati->pluck('nama')->all())->toBe(['PTS Satu', 'PTS Dua', 'PTS Tak Terdaftar'])
        ->and($dilewati[0]['alasan'])->toContain('tetap diproses dari SK lain')
        ->and($dilewati[1]['alasan'])->toContain('"Entah" tidak dikenal')
        ->and($dilewati[2]['alasan'])->toContain('tidak ada di Master Data PTS');

    $this->actingAs(userWithRole('admin'))->get(route('admin.tools.sinkronisasi.index'))
        ->assertOk()
        ->assertSee('Daftar PTS dilewati')
        ->assertSee('Detail Hasil Akreditasi PTS')
        ->assertSee('PTS Tak Terdaftar')
        ->assertSeeInOrder(['Baru (1)', 'Diperbarui (0)', 'Dilewati (3)', 'Tidak berubah (0)', 'Gagal (0)']);
});

it('log lama tanpa rincian tetap tampil, tanpa tombol Detail', function () {
    SinkronisasiPts::create(['jenis' => 'pts', 'status' => 'berhasil', 'ringkasan' => ['dibuat' => 2, 'dilewati' => ['bukan_wilayah' => 1]]]);

    $this->actingAs(userWithRole('admin'))->get(route('admin.tools.sinkronisasi.index'))
        ->assertOk()->assertSee('1 dilewati')->assertDontSee('Detail Hasil');
});
