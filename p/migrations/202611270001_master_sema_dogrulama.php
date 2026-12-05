<?php
/**
 * BAŞLANGIÇ DOĞRULAMASI — şema değiştirmez.
 *
 * p/database/ altındaki eski, elle uygulanan dosyaların sonuçlarının master
 * veritabanında bulunduğunu doğrular; bu noktadan sonraki migrasyonlar bilinen bir
 * şemaya kurulur. Eksik varsa DURUR ve hangi dosyanın uygulanacağını söyler.
 */
return [
    'aciklama' => 'p/database/*.sql sonuçlarını doğrular (şema değiştirmez)',
    'up' => function (MigrasyonYardimci $m): void {
        $eksik = [];

        // 2026_09_09_kurumlar_missing_columns.sql
        foreach (['city_id', 'district_id', 'official_name', 'database_user', 'subscription_type', 'sozlesme_baslangic_tarihi'] as $k) {
            if (!$m->kolonVarMi('kurumlar', $k)) { $eksik[] = "kurumlar.{$k}  → 2026_09_09_kurumlar_missing_columns.sql"; }
        }
        // 2026_10_28_kvkk_onay_ve_vergi_no_tekil.php
        foreach (['kvkk_onay_tarihi', 'kosul_onay_tarihi', 'ticari_ileti_izni', 'onay_ip', 'onay_surumu'] as $k) {
            if (!$m->kolonVarMi('kurumlar', $k)) { $eksik[] = "kurumlar.{$k}  → 2026_10_28_kvkk_onay_ve_vergi_no_tekil.php"; }
        }
        if (!$m->indexVarMi('kurumlar', 'uq_kurumlar_tax_number')) {
            $eksik[] = 'kurumlar uq_kurumlar_tax_number  → 2026_10_28_kvkk_onay_ve_vergi_no_tekil.php';
        }
        // 2026_09_09_blog_ve_video.sql + 2026_10_31_blog_video_gelistirme.php
        foreach (['blog_yazilari', 'videolar'] as $t) {
            if (!$m->tabloVarMi($t)) { $eksik[] = "{$t} tablosu  → 2026_09_09_blog_ve_video.sql"; }
        }
        foreach ([['blog_yazilari', 'kategori'], ['videolar', 'description'], ['videolar', 'kategori'], ['videolar', 'sure']] as [$t, $k]) {
            if ($m->tabloVarMi($t) && !$m->kolonVarMi($t, $k)) { $eksik[] = "{$t}.{$k}  → 2026_10_31_blog_video_gelistirme.php"; }
        }
        foreach ([['blog_yazilari', 'idx_durum_tarih'], ['blog_yazilari', 'idx_kategori'], ['videolar', 'idx_durum_sira']] as [$t, $i]) {
            if ($m->tabloVarMi($t) && !$m->indexVarMi($t, $i)) { $eksik[] = "{$t} {$i}  → 2026_10_31_blog_video_gelistirme.php"; }
        }
        // giris_denemeleri (Giriş Denemeleri sayfası / admin_login_attempt_log)
        if (!$m->tabloVarMi('giris_denemeleri')) { $eksik[] = 'giris_denemeleri tablosu'; }
        // 2026_11_04_manage_leads_izni.sql
        if ($m->tabloVarMi('izinler')) {
            $v = $m->pdo->query("SELECT 1 FROM izinler WHERE name = 'manage_leads' LIMIT 1")->fetchColumn();
            if (!$v) { $eksik[] = "izinler.manage_leads  → 2026_11_04_manage_leads_izni.sql"; }
        }

        if ($eksik) {
            $m->hata("Master şeması beklenen düzeyde değil. Önce şunları uygulayın:\n      - " . implode("\n      - ", $eksik));
        }
    },
];
