<?php

use App\Models\JumlahPts;
use App\Services\AkreditasiImportService;
use App\Services\CapaianKinerjaHitungService;

function capaianUji(string $tipe): array
{
    $ta = makeTahunAnggaran();
    activateTriwulan($ta);
    $iku = makeIku(makeSasaranKegiatan($ta), ['tipe_iku' => $tipe, 'kode' => 'IKU-X']);
    $tim = makeTimKerja();
    $iku->timKerja()->attach($tim);
    $user = userWithRole('tim_kerja');
    $user->timKerja()->attach($tim);

    return [$iku, $ta, makeCapaianKinerja($iku, $ta), $user];
}

it('memberi pesan bila Jumlah PTS belum diatur atau 0, bukan menghitung sebagai 0', function (string $tipe, ?int $jumlah) {
    [$iku, $ta, $capaian, $user] = capaianUji($tipe);
    if ($jumlah !== null) {
        JumlahPts::create(['tahun_anggaran_id' => $ta->id, 'jumlah' => $jumlah]);
    }

    $hasil = app(CapaianKinerjaHitungService::class)->ringkasan($capaian, ['draft']);
    expect($hasil['realisasi'])->toBeNull()->and($hasil['pesan_pengaturan'])->toContain('Jumlah PTS Tahun Anggaran 2026');

    // Pratinjau Realisasi (JSON) dan halaman Realisasi.
    $this->actingAs($user)->getJson(route('tim-kerja.capaian-kinerja.preview-kirim', $iku->id).'?triwulan_id='.$capaian->triwulan_id)
        ->assertOk()->assertJsonPath('pesan_pengaturan', $hasil['pesan_pengaturan']);
    $this->actingAs($user)->get(route('tim-kerja.capaian-kinerja.show', $iku->id))
        ->assertOk()->assertSee($hasil['pesan_pengaturan']);
    $this->actingAs($user)->get(route('tim-kerja.capaian-kinerja.index'))
        ->assertOk()->assertSee('Jumlah PTS belum diatur Admin');

    $this->actingAs(userWithRole('validator'))->get(route('validator.capaian-kinerja.show', $iku->id))
        ->assertOk()->assertSee($hasil['pesan_pengaturan']);
})->with(['arsitektur_pts', 'fasilitasi_mutu_pts', 'kebijakan_ppks', 'fasilitasi_kemahasiswaan'])
    ->with(['belum ada' => [null], 'bernilai 0' => [0]]);

it('tidak memberi pesan bila Jumlah PTS sudah diatur atau IKU tidak memakainya', function () {
    [, $ta, $capaian] = capaianUji('arsitektur_pts');
    JumlahPts::create(['tahun_anggaran_id' => $ta->id, 'jumlah' => 10]);

    expect(app(CapaianKinerjaHitungService::class)->masalahPengaturan($capaian))->toBeNull();

    $capaian->iku->tipe_iku = 'nilai_rka';
    JumlahPts::query()->delete();
    expect(app(CapaianKinerjaHitungService::class)->masalahPengaturan($capaian))->toBeNull();
});

it('mendaftar PTS Master Data yang tidak memenuhi syarat Akreditasi beserta alasannya', function () {
    [$iku, , $capaian, $user] = capaianUji('arsitektur_pts');
    $sk = ['peringkat' => 'Unggul', 'no_sk' => 'SK/1', 'status_sk' => 'Aktif', 'tgl_akhir' => now()->addYear()];
    makePts('OK')->akreditasi()->create($sk); // layak, belum diimport: tidak didaftar
    makePts('NA', ['status_pts' => 'non_aktif']);
    makePts('BLM');
    makePts('EXP')->akreditasi()->create(['tgl_akhir' => now()->subDay()] + $sk);
    makePts('SK0')->akreditasi()->create(['no_sk' => null] + $sk);

    $daftar = app(AkreditasiImportService::class)->tidakMemenuhiSyarat($capaian)->keyBy('kode');

    expect($daftar->keys()->all())->toBe(['BLM', 'EXP', 'NA', 'SK0'])
        ->and($daftar['NA']['alasan'])->toContain('non aktif')
        ->and($daftar['BLM']['alasan'])->toContain('Belum ada data akreditasi')
        ->and($daftar['EXP']['alasan'])->toContain('Masa berlaku')
        ->and($daftar['SK0']['alasan'])->toContain('tidak lengkap');

    $this->actingAs($user)->get(route('tim-kerja.capaian-kinerja.show', $iku->id))
        ->assertOk()->assertSee('4 PTS di Master Data tidak masuk Akreditasi PTS')->assertSee('PTS EXP');
});
