{{-- Peringatan pengaturan Admin yang belum ada (mis. Jumlah PTS). Butuh $capaian. --}}
@php $pesanPengaturan = app(\App\Services\CapaianKinerjaHitungService::class)->masalahPengaturan($capaian); @endphp
@if ($pesanPengaturan)
    <div role="alert" class="mt-4 rounded-2xl border border-rose-200 bg-rose-50 px-5 py-4 text-sm font-medium text-rose-700">{{ $pesanPengaturan }}</div>
@endif
