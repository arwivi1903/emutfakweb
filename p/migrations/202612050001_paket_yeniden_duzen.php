<?php
/**
 * 05.12.2026 — Paketlerin yeniden düzenlenmesi (fiyat, limit, izinli kullanıcı grupları).
 *
 *  Başlangıç Paketi  : 1 şube, 2 kullanıcı (Yönetici + Montaj Ustası)      17.900 ₺/yıl
 *  Profesyonel Paketi: 2 şube, 3 kullanıcı (Yönetici + Satış + Montaj)     29.900 ₺/yıl
 *  Kurumsal Paketi   : 4 şube, 10 kullanıcı, tüm kullanıcı grupları        54.900 ₺/yıl
 *
 * - Yıllık fiyat = aylık × 12 × (1 − %10), en yakın 50 ₺'ye yuvarlanır (vitrinle aynı kural);
 *   aylık değerler bu hedef yıllık tutarları verecek şekilde seçildi.
 * - Modül listeleri (allowed_modules) DEĞİŞMEZ.
 * - allowed_user_groups: JSON grup ID listesi. [] veya NULL = tüm gruplar.
 *   Gruplar: 1 Yönetici, 2 Satış, 3 Depo, 4 Montaj, 5 Genel Kontrol, 6 Muhasebe, 7 Planlama, 8 İmalathane.
 * İdempotent: tekrar çalıştırmak aynı değerleri yazar.
 */
return [
    'aciklama' => 'paket_ozellikleri: allowed_user_groups kolonu + yeni fiyat/limit/grup/açıklama',
    'up' => function (MigrasyonYardimci $m): void {
        $m->kolonEkle('paket_ozellikleri', 'allowed_user_groups',
            "TEXT NULL COMMENT 'JSON: pakette acilabilecek kullanici grup ID listesi; bos = tum gruplar'");

        $paketler = [
            'basic' => [
                'ad' => 'Başlangıç Paketi', 'aylik' => 1657.41, 'kullanici' => 2, 'sube' => 1, 'gruplar' => '[1,4]',
                'aciklama' => 'Tek şubeli küçük işletmeler için: müşteri, randevu, sözleşme ve cari takip. Yönetici ve montaj ustası hesabı dahildir.',
            ],
            'pro' => [
                'ad' => 'Profesyonel Paketi', 'aylik' => 2768.52, 'kullanici' => 3, 'sube' => 2, 'gruplar' => '[1,2,4]',
                'aciklama' => 'Satış ve montaj ekibiyle çalışan işletmeler için: ön muhasebe, fatura ve ürün yönetimi eklenir.',
            ],
            'enterprise' => [
                'ad' => 'Kurumsal Paketi', 'aylik' => 5083.33, 'kullanici' => 10, 'sube' => 4, 'gruplar' => '[]',
                'aciklama' => 'Çok şubeli firmalar için tam kapsam: tüm kullanıcı grupları, raporlar, planlama, banka ve istatistik.',
            ],
        ];

        foreach ($paketler as $kod => $p) {
            $m->sql(
                "UPDATE `paket_ozellikleri`
                    SET `plan_display_name` = ?, `plan_description` = ?, `price` = ?,
                        `max_total_users` = ?, `max_branches` = ?, `yillik_indirim` = 10,
                        `allowed_user_groups` = ?
                  WHERE `plan_name` = ?",
                [$p['ad'], $p['aciklama'], $p['aylik'], $p['kullanici'], $p['sube'], $p['gruplar'], $kod]
            );
        }
    },
];
