import Alpine from 'alpinejs';
import collapse from '@alpinejs/collapse';
import Chart from 'chart.js/auto'; // Impor Chart.js lengkap (auto register controller & scales)

// Registrasi Alpine Plugin
Alpine.plugin(collapse);

// Impor Store Workflow Status
import './stores/workflow-status';

// Komponen tombol export tabel & tombol copy
import { tableExport, copyButton } from './table-export';
import { tanggalPicker } from './date-picker';

// Set Global Variables
window.Alpine = Alpine;
window.Chart = Chart;
window.tableExport = tableExport;
window.copyButton = copyButton;
window.tanggalPicker = tanggalPicker;

// Komponen bell notifikasi in-app — dipakai bareng di navbar Admin, Tim Kerja, dan Validator
window.notificationBell = function () {
    return {
        open: false,
        count: 0,
        items: [],
        init() {
            this.fetchNotifications();
            setInterval(() => this.fetchNotifications(), 20000);
        },
        async fetchNotifications() {
            try {
                const res = await fetch('/notifications/unread', { headers: { Accept: 'application/json' } });
                const data = await res.json();
                this.count = data.count;
                this.items = data.items;
            } catch (e) {
                // diamkan, polling berikutnya akan coba lagi
            }
        },
        async markAllRead() {
            await fetch('/notifications/mark-all-read', {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content,
                },
            });
            this.count = 0;
            this.items = [];
        },
    };
};

// Tema gelap (saat ini hanya layout Admin yang memuat tombol & skrip awalnya).
// Warna Chart.js diatur lewat JS karena <canvas> tidak ikut CSS.
function warnaChart(gelap) {
    Chart.defaults.color = gelap ? '#9aa8ba' : '#64748b';
    Chart.defaults.borderColor = gelap ? 'rgba(148, 163, 184, 0.16)' : 'rgba(0, 0, 0, 0.1)';
    Chart.defaults.elements.arc.borderColor = gelap ? '#111c2b' : '#fff';
}

window.terapkanTema = function (gelap) {
    document.documentElement.classList.toggle('dark', gelap);
    try { localStorage.setItem('tema', gelap ? 'gelap' : 'terang'); } catch (e) { /* mode privat */ }
    warnaChart(gelap);
    Object.values(Chart.instances).forEach((c) => c.update());
};

warnaChart(document.documentElement.classList.contains('dark'));

// Start Alpine
Alpine.start();