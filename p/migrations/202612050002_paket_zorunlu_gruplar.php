<?php
/**
 * 05.12.2026 — Paketlerde ZORUNLU kullanıcı grupları (randevu/takvim için Montaj Ustası).
 *
 * required_user_groups: JSON grup ID listesi. [] veya NULL = zorunlu grup yok.
 * Üç pakette de Montaj Ustası (4) zorunlu: randevu planlaması montaj ustası olmadan çalışmaz.
 * İdempotent: tekrar çalıştırmak aynı değeri yazar.
 */
return [
    'aciklama' => 'paket_ozellikleri: required_user_groups kolonu + Montaj Ustası (4) zorunlu',
    'up' => function (MigrasyonYardimci $m): void {
        $m->kolonEkle('paket_ozellikleri', 'required_user_groups',
            "TEXT NULL COMMENT 'JSON: pakette ZORUNLU kullanici grup ID listesi (or. Montaj Ustasi); bos = zorunlu yok'");

        foreach (['basic', 'pro', 'enterprise'] as $kod) {
            $m->sql("UPDATE `paket_ozellikleri` SET `required_user_groups` = ? WHERE `plan_name` = ?", ['[4]', $kod]);
        }
    },
];
