<?php
/**
 * 05.12.2026 — Müşteri Firmalar: gelişmiş liste + tenant kontrol paneli.
 *
 * - kurum_etiketleri / kurum_etiket_baglari : serbest etiketler (VIP, riskli, bayi…) ve firma bağları.
 * - kurumlar.olcek / kurumlar.kaynak        : segmentleme alanları (küçük/orta/büyük, kayıt kaynağı).
 * - kurum_takipleri                          : firma başına takip görevleri (vade tarihli).
 * - kurum_islem_kayitlari                    : panelden yapılan her operasyonun denetim kaydı (zaman çizelgesi).
 * - kurum_saglik_ozeti                       : firma DB'lerinden hesaplanan kullanım/sağlık anlık görüntüsü
 *                                              (liste sayfası N adet kiracı DB'sine bağlanmasın diye).
 * - kayitli_filtreler                        : yöneticinin kaydettiği liste filtreleri.
 * İdempotent: tekrar çalıştırmak veriyi bozmaz.
 */
return [
    'aciklama' => 'Kurum etiketleri, segment alanları, takipler, işlem kayıtları, sağlık özeti, kayıtlı filtreler',
    'up' => function (MigrasyonYardimci $m): void {
        $m->kolonEkle('kurumlar', 'olcek',  "VARCHAR(10) NULL COMMENT 'Firma olcegi: kucuk | orta | buyuk'");
        $m->kolonEkle('kurumlar', 'kaynak', "VARCHAR(40) NULL COMMENT 'Kayit kaynagi: web, referans, bayi, telefon...'");

        $m->sql("CREATE TABLE IF NOT EXISTS `kurum_etiketleri` (
            `etiket_id`  INT NOT NULL AUTO_INCREMENT,
            `ad`         VARCHAR(40) NOT NULL,
            `renk`       VARCHAR(12) NOT NULL DEFAULT 'primary' COMMENT 'primary|success|warning|danger|info|dark',
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`etiket_id`),
            UNIQUE KEY `uq_kurum_etiket_ad` (`ad`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $m->sql("CREATE TABLE IF NOT EXISTS `kurum_etiket_baglari` (
            `customer_id` INT NOT NULL,
            `etiket_id`   INT NOT NULL,
            `created_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`customer_id`, `etiket_id`),
            KEY `idx_etiket_bagi_etiket` (`etiket_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $m->sql("CREATE TABLE IF NOT EXISTS `kurum_takipleri` (
            `takip_id`       BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `customer_id`    INT NOT NULL,
            `admin_id`       INT NULL COMMENT 'takibi olusturan yonetici',
            `baslik`         VARCHAR(200) NOT NULL,
            `aciklama`       VARCHAR(500) NULL,
            `vade_tarihi`    DATE NULL,
            `durum`          VARCHAR(10) NOT NULL DEFAULT 'acik' COMMENT 'acik | tamam',
            `tamamlandi_at`  DATETIME NULL,
            `created_at`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`takip_id`),
            KEY `idx_takip_kurum` (`customer_id`, `durum`),
            KEY `idx_takip_vade` (`durum`, `vade_tarihi`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $m->sql("CREATE TABLE IF NOT EXISTS `kurum_islem_kayitlari` (
            `kayit_id`    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `customer_id` INT NOT NULL,
            `admin_id`    INT NULL,
            `tur`         VARCHAR(30) NOT NULL COMMENT 'durum | deneme | etiket | segment | takip | arsiv | saglik | diger',
            `baslik`      VARCHAR(200) NOT NULL,
            `ayrinti`     TEXT NULL,
            `ip`          VARCHAR(45) NULL,
            `created_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`kayit_id`),
            KEY `idx_kurum_islem` (`customer_id`, `created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $m->sql("CREATE TABLE IF NOT EXISTS `kurum_saglik_ozeti` (
            `customer_id`      INT NOT NULL,
            `hesaplandi_at`    DATETIME NOT NULL,
            `son_etkinlik`     DATETIME NULL,
            `etkinlik_30g`     INT NOT NULL DEFAULT 0,
            `kullanici_sayisi` INT NOT NULL DEFAULT 0,
            `aktif_kullanici`  INT NOT NULL DEFAULT 0,
            `sube_sayisi`      INT NOT NULL DEFAULT 0,
            `musteri_sayisi`   INT NOT NULL DEFAULT 0,
            `randevu_30g`      INT NOT NULL DEFAULT 0,
            `skor`             TINYINT UNSIGNED NOT NULL DEFAULT 0,
            `seviye`           VARCHAR(10) NOT NULL DEFAULT 'bilinmiyor' COMMENT 'saglikli | dikkat | riskli | yeni | bilinmiyor',
            `db_boyut_mb`      DECIMAL(10,2) NULL,
            `hata`             VARCHAR(255) NULL,
            PRIMARY KEY (`customer_id`),
            KEY `idx_saglik_seviye` (`seviye`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $m->sql("CREATE TABLE IF NOT EXISTS `kayitli_filtreler` (
            `filtre_id`  INT NOT NULL AUTO_INCREMENT,
            `admin_id`   INT NOT NULL,
            `ad`         VARCHAR(60) NOT NULL,
            `sorgu`      VARCHAR(500) NOT NULL COMMENT 'liste filtresi (query string)',
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`filtre_id`),
            KEY `idx_filtre_admin` (`admin_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // Başlangıç etiketleri (varsa dokunmaz)
        foreach ([['VIP','warning'],['Riskli','danger'],['Bayi','info'],['Referans','success'],['Pilot','primary']] as [$ad,$renk]) {
            $m->sql("INSERT IGNORE INTO `kurum_etiketleri` (`ad`,`renk`) VALUES (?, ?)", [$ad, $renk]);
        }
    },
];
