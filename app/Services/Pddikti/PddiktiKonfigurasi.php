<?php

namespace App\Services\Pddikti;

/** Validasi konfigurasi API dari .env. Pesannya aman ditampilkan (nilai API key tidak pernah ikut). */
class PddiktiKonfigurasi
{
    /** Masalah pada driver aktif beserta base URL & API key-nya, atau null bila valid. */
    public static function masalah(): ?string
    {
        $driver = (string) config('pddikti.driver');
        $cfg = config("pddikti.drivers.{$driver}");

        if (! $cfg) {
            return "PDDIKTI_DRIVER \"{$driver}\" tidak dikenal. Gunakan lldikti12 atau pddikti.";
        }

        return self::masalahApi(strtoupper($driver), $cfg);
    }

    public static function masalahApi(string $awalan, array $cfg): ?string
    {
        $url = (string) ($cfg['base_url'] ?? '');
        $kunci = (string) ($cfg['api_key'] ?? '');
        $saran = ' Perbaiki di .env, lalu jalankan php artisan config:clear.';

        $kosong = array_keys(array_filter(["{$awalan}_BASE_URL" => blank($url), "{$awalan}_API_KEY" => blank($kunci)]));
        if ($kosong !== []) {
            return 'Konfigurasi API belum lengkap: '.implode(' dan ', $kosong).' kosong.'.$saran;
        }

        if (! filter_var($url, FILTER_VALIDATE_URL) || ! preg_match('#^https?://#i', $url)) {
            return "Konfigurasi API tidak valid: {$awalan}_BASE_URL harus berupa URL http(s), mis. https://app.lldikti12.id/api/v1.".$saran;
        }

        // Format asli key tidak diketahui: cukup tolak spasi/karakter tak tercetak dan isian asal seperti "_____".
        if (! preg_match('/^(?=.*[A-Za-z0-9])[\x21-\x7E]+$/D', $kunci)) {
            return "Konfigurasi API tidak valid: format {$awalan}_API_KEY salah (mengandung spasi/karakter tidak valid atau masih berupa isian kosong).".$saran;
        }

        return null;
    }
}
