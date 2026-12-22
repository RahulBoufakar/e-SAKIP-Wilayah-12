<?php

use App\Jobs\SinkronisasiPtsJob;
use App\Models\SinkronisasiPts;
use App\Services\Pddikti\PddiktiKonfigurasi;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config([
        'pddikti.driver' => 'lldikti12',
        'pddikti.drivers.lldikti12.base_url' => 'https://api.test/v1',
        'pddikti.drivers.lldikti12.api_key' => 'kunci-uji',
    ]);
});

dataset('konfigurasi_rusak', [
    'base url garis bawah' => ['pddikti.drivers.lldikti12.base_url', '________', 'LLDIKTI12_BASE_URL'],
    'base url kosong' => ['pddikti.drivers.lldikti12.base_url', '', 'LLDIKTI12_BASE_URL'],
    'base url tanpa skema' => ['pddikti.drivers.lldikti12.base_url', 'app.lldikti12.id/api', 'LLDIKTI12_BASE_URL'],
    'base url skema salah' => ['pddikti.drivers.lldikti12.base_url', 'ftp://app.lldikti12.id', 'LLDIKTI12_BASE_URL'],
    'base url host garis bawah' => ['pddikti.drivers.lldikti12.base_url', 'https://________', 'LLDIKTI12_BASE_URL'],
    'api key kosong' => ['pddikti.drivers.lldikti12.api_key', '', 'LLDIKTI12_API_KEY'],
    'api key isian asal' => ['pddikti.drivers.lldikti12.api_key', '_____', 'LLDIKTI12_API_KEY'],
    'api key berspasi' => ['pddikti.drivers.lldikti12.api_key', 'abc 123', 'LLDIKTI12_API_KEY'],
    'driver kosong' => ['pddikti.driver', '', 'PDDIKTI_DRIVER'],
    'driver tak dikenal' => ['pddikti.driver', 'ngawur', 'PDDIKTI_DRIVER'],
]);

it('menolak sinkronisasi lebih awal: tanpa log, job, atau panggilan API', function (string $kunci, string $nilai, string $disebut) {
    config([$kunci => $nilai]);
    Queue::fake();
    Http::fake();
    $admin = userWithRole('admin');

    foreach (['pts', 'akreditasi', 'semua'] as $aksi) {
        $this->actingAs($admin)->post(route("admin.tools.sinkronisasi.{$aksi}"))
            ->assertSessionHas('feedback.type', 'error');
        expect(session('feedback.message'))->toContain($disebut);
    }

    expect(SinkronisasiPts::count())->toBe(0);
    Queue::assertNothingPushed();
    Http::assertNothingSent();

    // Halaman menampilkan pesan yang sama.
    $this->actingAs($admin)->get(route('admin.tools.sinkronisasi.index'))->assertSee(PddiktiKonfigurasi::masalah());
})->with('konfigurasi_rusak');

it('job yang terlanjur antre juga gagal dengan pesan konfigurasi, tanpa memanggil API', function () {
    config(['pddikti.drivers.lldikti12.base_url' => '________']);
    Http::fake();
    $log = SinkronisasiPts::create(['jenis' => 'pts']);

    try {
        SinkronisasiPtsJob::dispatchSync($log);
    } catch (Throwable) {
        // antrean sync meneruskan exception setelah failed() dipanggil
    }
    (new SinkronisasiPtsJob($log))->failed(new App\Services\Pddikti\PddiktiApiException(PddiktiKonfigurasi::masalah()));

    expect($log->fresh()->status)->toBe('gagal')->and($log->fresh()->catatan)->toContain('LLDIKTI12_BASE_URL');
    Http::assertNothingSent();
});

it('menerima konfigurasi yang valid dan tidak membocorkan API key pada pesan', function () {
    expect(PddiktiKonfigurasi::masalah())->toBeNull();

    config(['pddikti.drivers.lldikti12.api_key' => 'rahasia sekali']);
    expect(PddiktiKonfigurasi::masalah())->not->toContain('rahasia');
});
