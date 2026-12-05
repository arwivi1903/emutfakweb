<?php
/**
 * 05.12.2026 — Ek kullanıcı / ek şube hakkı (limit artışı).
 *
 * - abonelikler.ek_kullanici / ek_sube : paket limitine EKLENEN hak adedi (prolyn girişte plan limiti + ek).
 * - ek_hak_hareketleri : her ekleme/azaltma işleminin kaydı (kim, ne zaman, kaç gün üzerinden, tutar).
 * - sistem_ayarlari : yıllık ek kullanıcı 7.200 ₺, ek şube 15.000 ₺ (KDV dahil). Panel > Paketler'den değişir.
 * İdempotent: tekrar çalıştırmak mevcut ek hakları ve hareketleri bozmaz.
 */
return [
    'aciklama' => 'abonelikler.ek_kullanici/ek_sube + ek_hak_hareketleri + ek hak ücretleri (7200 / 15000)',
    'up' => function (MigrasyonYardimci $m): void {
        $m->kolonEkle('abonelikler', 'ek_kullanici', "INT NOT NULL DEFAULT 0 COMMENT 'Pakete eklenen ek kullanici hakki'");
        $m->kolonEkle('abonelikler', 'ek_sube',      "INT NOT NULL DEFAULT 0 COMMENT 'Pakete eklenen ek sube hakki'");

        $m->sql("CREATE TABLE IF NOT EXISTS `ek_hak_hareketleri` (
            `hareket_id`      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `customer_id`     INT NOT NULL,
            `subscription_id` INT NULL,
            `islem`           VARCHAR(10) NOT NULL COMMENT 'ekle | azalt',
            `ek_kullanici`    INT NOT NULL DEFAULT 0 COMMENT 'degisim adedi (+/-)',
            `ek_sube`         INT NOT NULL DEFAULT 0 COMMENT 'degisim adedi (+/-)',
            `birim_kullanici` DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT 'yillik birim ucret (KDV dahil)',
            `birim_sube`      DECIMAL(12,2) NOT NULL DEFAULT 0,
            `kalan_gun`       INT NOT NULL DEFAULT 0,
            `donem_gun`       INT NOT NULL DEFAULT 0,
            `tutar`           DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT 'orantili tutar (KDV dahil); azaltmada 0',
            `fatura_no`       VARCHAR(40) NULL,
            `aciklama`        VARCHAR(255) NULL,
            `admin_id`        INT NULL,
            `created_at`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`hareket_id`),
            KEY `idx_ek_hak_customer` (`customer_id`, `created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        foreach ([
            ['ek_kullanici_ucret_yillik', '7200',  'Ek kullanıcı yıllık ücreti (KDV dahil)'],
            ['ek_sube_ucret_yillik',      '15000', 'Ek şube yıllık ücreti (KDV dahil)'],
        ] as [$anahtar, $deger, $acik]) {
            $m->sql(
                "INSERT INTO `sistem_ayarlari` (`setting_key`, `setting_value`, `setting_type`, `category`, `description`, `is_public`, `updated_at`)
                 VALUES (?, ?, 'string', 'pricing', ?, 1, NOW())
                 ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`), `category` = 'pricing', `is_public` = 1, `updated_at` = NOW()",
                [$anahtar, $deger, $acik]
            );
        }
    },
];
