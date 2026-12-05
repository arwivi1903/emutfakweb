<?php
/**
 * Süre bitişi hatırlatmaları için kayıt tablosu (tools/hatirlatma_cron.php).
 * UNIQUE(customer_id, tur, hedef_tarih, gun_esigi) → aynı hatırlatma ikinci kez GÖNDERİLEMEZ
 * (cron birden fazla çalışsa da, tarih uzatılırsa yeni hedef_tarih ile yeniden başlar).
 */
return [
    'aciklama' => 'hatirlatma_gonderimleri tablosunu oluşturur',
    'up' => function (MigrasyonYardimci $m): void {
        if ($m->tabloVarMi('hatirlatma_gonderimleri')) {
            return;
        }
        $m->sql("CREATE TABLE `hatirlatma_gonderimleri` (
            `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'Kayıt no',
            `customer_id` INT NOT NULL COMMENT 'kurumlar.customer_id — hatırlatılan kurum',
            `tur`         VARCHAR(10) NOT NULL COMMENT 'deneme | sozlesme',
            `hedef_tarih` DATE NOT NULL COMMENT 'Bitiş tarihi (trial_end_date veya sozlesme_bitis_tarihi) — tarih uzatılırsa yeni hatırlatma çıkar',
            `gun_esigi`   TINYINT UNSIGNED NOT NULL COMMENT 'Eşik: 14 | 7 | 1 gün kala',
            `kalan_gun`   SMALLINT NOT NULL COMMENT 'Gönderim anındaki gerçek kalan gün',
            `alici`       VARCHAR(190) NOT NULL COMMENT 'Mailin gittiği adres',
            `kuyruk_id`   INT NULL DEFAULT NULL COMMENT 'mail_kuyrugu.queue_id (gönderim durumu orada izlenir)',
            `created_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Kuyruğa alınma zamanı',
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_hatirlatma` (`customer_id`, `tur`, `hedef_tarih`, `gun_esigi`),
            KEY `idx_hatirlatma_tarih` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
          COMMENT='Gönderilen süre bitişi hatırlatmaları (tekrarı önler)'");
    },
];
