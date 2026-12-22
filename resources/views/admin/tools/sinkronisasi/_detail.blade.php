{{-- Rincian hasil satu sinkronisasi per status. Butuh $log dan $r (ringkasan berisi 'rincian'). --}}
<button type="button" onclick="document.getElementById('rincian-{{ $log->id }}').showModal()"
        class="shrink-0 rounded-lg border border-slate-200 px-2.5 py-1 text-xs font-semibold text-brand-700 hover:bg-brand-50">Detail</button>

<dialog id="rincian-{{ $log->id }}" class="w-full max-w-3xl rounded-2xl p-0 shadow-xl backdrop:bg-ink-950/50">
    <div class="flex items-center justify-between border-b border-slate-100 px-5 py-3">
        <h3 class="text-sm font-bold text-ink-900">Detail Hasil {{ $jenisLabel[$log->jenis] ?? $log->jenis }} — {{ $log->created_at->format('d/m/Y H:i') }}</h3>
        <form method="dialog"><button class="text-lg text-slate-400 hover:text-slate-600" aria-label="Tutup">&times;</button></form>
    </div>
    <div class="max-h-[70vh] space-y-2 overflow-y-auto px-5 py-4">
        @foreach (['baru' => 'Baru', 'diperbarui' => 'Diperbarui', 'dilewati' => 'Dilewati', 'tidak_berubah' => 'Tidak berubah', 'gagal' => 'Gagal'] as $kunci => $judul)
            @php $daftar = $r['rincian'][$kunci] ?? []; @endphp
            <details class="rounded-lg border border-slate-100" @if ($daftar && in_array($kunci, ['dilewati', 'gagal'])) open @endif>
                <summary class="cursor-pointer px-3 py-2 text-xs font-semibold text-ink-900">{{ $judul }} ({{ count($daftar) }})</summary>
                @if ($daftar)
                    <table class="w-full text-left text-xs">
                        <thead class="bg-slate-50">
                            <tr><th class="w-24 px-3 py-1.5">Kode PTS</th><th class="px-3 py-1.5">Nama PTS</th><th class="px-3 py-1.5">Alasan</th></tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @foreach ($daftar as $p)
                                <tr class="align-top"><td class="px-3 py-1.5 font-mono">{{ $p['kode'] }}</td><td class="px-3 py-1.5">{{ $p['nama'] }}</td><td class="px-3 py-1.5">{{ $p['alasan'] }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                @else
                    <p class="px-3 pb-2 text-xs text-slate-400">Tidak ada data.</p>
                @endif
            </details>
        @endforeach
    </div>
</dialog>
