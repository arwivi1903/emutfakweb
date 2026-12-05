<?php
/**
 * Ek hak (ek kullanıcı / ek şube) hesap yardımcıları — TEK KAYNAK.
 * Panel sayfası ve sözleşme yenileme aynı fonksiyonları kullanır; tutar HİÇBİR ZAMAN istemciden alınmaz.
 */

if (!function_exists('ek_hak_ucretleri')) {
    /** Yıllık, KDV dahil birim ücretler (Panel > Paketler > Limit Artışı). */
    function ek_hak_ucretleri($db): array
    {
        $o = ['kullanici' => 0.0, 'sube' => 0.0];
        try {
            $satirlar = $db->getRowsAssoc("SELECT setting_key, setting_value FROM sistem_ayarlari WHERE setting_key IN ('ek_kullanici_ucret_yillik','ek_sube_ucret_yillik')");
            foreach ($satirlar as $s) {
                if ($s['setting_key'] === 'ek_kullanici_ucret_yillik') { $o['kullanici'] = max(0.0, (float)$s['setting_value']); }
                if ($s['setting_key'] === 'ek_sube_ucret_yillik')      { $o['sube']      = max(0.0, (float)$s['setting_value']); }
            }
        } catch (Throwable $e) { /* tablo/ayar yoksa 0 */ }
        return $o;
    }
}

if (!function_exists('ek_hak_donem')) {
    /**
     * Sözleşmenin kalan oranı. Dönem = başlangıç→bitiş gün sayısı; kalan = bugün→bitiş.
     * @return array{kalan:int,donem:int,oran:float}
     */
    function ek_hak_donem(?string $baslangic, ?string $bitis, ?string $bugun = null): array
    {
        $b0 = $baslangic ? strtotime($baslangic) : false;
        $b1 = $bitis ? strtotime($bitis) : false;
        if ($b0 === false || $b1 === false || $b1 <= $b0) { return ['kalan' => 0, 'donem' => 0, 'oran' => 0.0]; }
        $t  = strtotime($bugun ?: date('Y-m-d'));
        $donem = (int)round(($b1 - $b0) / 86400);
        $kalan = (int)round(($b1 - max($t, $b0)) / 86400);
        $kalan = max(0, min($kalan, $donem));
        return ['kalan' => $kalan, 'donem' => $donem, 'oran' => $donem > 0 ? $kalan / $donem : 0.0];
    }
}

if (!function_exists('ek_hak_tutar')) {
    /** Yalnızca ARTIŞ adetleri ücretlendirilir (azaltmada iade yok). Orantılı, 2 hane. */
    function ek_hak_tutar(int $deltaKullanici, int $deltaSube, array $ucret, float $oran): float
    {
        $yillik = max(0, $deltaKullanici) * $ucret['kullanici'] + max(0, $deltaSube) * $ucret['sube'];
        return round($yillik * $oran, 2);
    }
}

if (!function_exists('ek_hak_yillik_tutar')) {
    /** Sözleşme yenilemede: mevcut ek hakların bütün dönem (ay/12) bedeli. */
    function ek_hak_yillik_tutar(int $ekKullanici, int $ekSube, array $ucret, int $ay): float
    {
        return round(($ekKullanici * $ucret['kullanici'] + $ekSube * $ucret['sube']) * ($ay / 12), 2);
    }
}
