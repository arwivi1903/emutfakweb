<?php
/**
 * Müşteri Firmalar — ortak yardımcılar (liste filtresi, sağlık hesabı, işlem kaydı).
 * Tüm fonksiyonlar kp_ önekli: functions/combine.php klasördeki her dosyayı otomatik dahil eder.
 *
 * Güvenlik notları:
 *  - Sıralama ve filtre alanları beyaz listeden gelir; kullanıcı girdisi SQL'e asla birleştirilmez (prepared).
 *  - Kiracı veritabanı adı yalnızca kp_db_adi_gecerli() geçerse sorgularda kullanılır (tanımlayıcı olarak
 *    parametre bağlanamadığı için kesin biçim denetimi: harf/rakam/alt çizgi).
 *  - Kiracı DB parolası hiçbir ekrana/CSV'ye yazılmaz.
 */

if (!function_exists('kp_h')) {
    function kp_h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
}

/** Kiracı DB adı güvenli tanımlayıcı mı? (prolyn_k12 gibi) */
if (!function_exists('kp_db_adi_gecerli')) {
    function kp_db_adi_gecerli(?string $ad): bool
    {
        return $ad !== null && preg_match('/^[A-Za-z0-9_]{1,64}$/', $ad) === 1;
    }
}

/** Sözleşme tarihi gerçekten dolu mu ('0000-00-00' ve boş değerler dolu sayılmaz). */
if (!function_exists('kp_tarih_dolu')) {
    function kp_tarih_dolu($t): bool
    {
        return !empty($t) && $t !== '0000-00-00' && strtotime((string)$t) !== false;
    }
}

/** Etkin bitiş tarihi: sözleşme bitişi varsa o, yoksa deneme bitişi. */
if (!function_exists('kp_bitis_tarihi')) {
    function kp_bitis_tarihi(array $k): ?string
    {
        if (kp_tarih_dolu($k['sozlesme_bitis_tarihi'] ?? null)) { return $k['sozlesme_bitis_tarihi']; }
        return kp_tarih_dolu($k['trial_end_date'] ?? null) ? $k['trial_end_date'] : null;
    }
}

/** Bitişe kalan gün (negatif = geçmiş, null = tarih yok). */
if (!function_exists('kp_kalan_gun')) {
    function kp_kalan_gun(?string $tarih, ?int $bugun = null): ?int
    {
        if (!kp_tarih_dolu($tarih)) { return null; }
        $bugun = $bugun ?? strtotime(date('Y-m-d'));
        return (int)floor((strtotime($tarih) - $bugun) / 86400);
    }
}

/**
 * Sağlık skoru (0-100) — SAF fonksiyon, test edilebilir.
 * Girdi: son_etkinlik (Y-m-d H:i:s|null), etkinlik_30g, aktif_kullanici, randevu_30g.
 * Bileşenler: son etkinliğin yakınlığı (40), 30 günlük işlem hacmi (25), aktif kullanıcı (15), randevu (20).
 *
 * @return array{skor:int,bilesen:array<string,int>}
 */
if (!function_exists('kp_saglik_skoru')) {
    function kp_saglik_skoru(array $o, ?int $simdi = null): array
    {
        $simdi = $simdi ?? time();
        $gun = null;
        if (!empty($o['son_etkinlik']) && ($ts = strtotime((string)$o['son_etkinlik'])) !== false) {
            $gun = (int)floor(($simdi - $ts) / 86400);
        }
        $yakin = 0;
        if ($gun !== null) {
            $yakin = $gun <= 3 ? 40 : ($gun <= 7 ? 32 : ($gun <= 14 ? 22 : ($gun <= 30 ? 10 : 0)));
        }
        $e = (int)($o['etkinlik_30g'] ?? 0);
        $hacim = $e >= 200 ? 25 : ($e >= 50 ? 18 : ($e >= 10 ? 10 : ($e >= 1 ? 4 : 0)));
        $a = (int)($o['aktif_kullanici'] ?? 0);
        $kul = $a >= 3 ? 15 : ($a === 2 ? 10 : ($a === 1 ? 5 : 0));
        $r = (int)($o['randevu_30g'] ?? 0);
        $ran = $r >= 10 ? 20 : ($r >= 3 ? 12 : ($r >= 1 ? 6 : 0));
        return [
            'skor'    => $yakin + $hacim + $kul + $ran,
            'bilesen' => ['son_etkinlik' => $yakin, 'islem_hacmi' => $hacim, 'aktif_kullanici' => $kul, 'randevu' => $ran],
        ];
    }
}

/** Skordan seviye. Yeni açılan firma (kayıttan <14 gün) "yeni" sayılır: düşük skor risk değildir. */
if (!function_exists('kp_saglik_seviyesi')) {
    function kp_saglik_seviyesi(int $skor, ?string $kayitTarihi = null, ?int $simdi = null): string
    {
        $simdi = $simdi ?? time();
        if ($kayitTarihi && ($ts = strtotime($kayitTarihi)) !== false && ($simdi - $ts) < 14 * 86400) { return 'yeni'; }
        return $skor >= 70 ? 'saglikli' : ($skor >= 40 ? 'dikkat' : 'riskli');
    }
}

if (!function_exists('kp_seviye_rozet')) {
    function kp_seviye_rozet(?string $seviye, $skor = null): string
    {
        $harita = [
            'saglikli'   => ['badge-light-success', 'Sağlıklı'],
            'dikkat'     => ['badge-light-warning', 'Dikkat'],
            'riskli'     => ['badge-light-danger',  'Riskli'],
            'yeni'       => ['badge-light-info',    'Yeni'],
            'bilinmiyor' => ['badge-light',         'Ölçülmedi'],
        ];
        [$sinif, $ad] = $harita[$seviye ?? 'bilinmiyor'] ?? $harita['bilinmiyor'];
        $ek = ($skor !== null && $seviye && $seviye !== 'bilinmiyor') ? ' · ' . (int)$skor : '';
        return '<span class="badge ' . $sinif . '">' . $ad . $ek . '</span>';
    }
}

/**
 * Bir firmanın kiracı veritabanından kullanım ölçülerini okuyup kurum_saglik_ozeti'ne yazar.
 * Hata olursa (DB yok/bağlanamadı) hata mesajı özetine yazılır, istisna dışarı sızmaz.
 * @return array özet satırı
 */
if (!function_exists('kp_saglik_yenile')) {
    function kp_saglik_yenile(Database $master, int $customerId): array
    {
        $k = $master->getRowAssoc("SELECT customer_id, database_name, created_at FROM kurumlar WHERE customer_id = ?", [$customerId]);
        $ozet = [
            'customer_id' => $customerId, 'hesaplandi_at' => date('Y-m-d H:i:s'), 'son_etkinlik' => null,
            'etkinlik_30g' => 0, 'kullanici_sayisi' => 0, 'aktif_kullanici' => 0, 'sube_sayisi' => 0,
            'musteri_sayisi' => 0, 'randevu_30g' => 0, 'skor' => 0, 'seviye' => 'bilinmiyor',
            'db_boyut_mb' => null, 'hata' => null,
        ];
        if (!$k) { return $ozet; }
        $dbAdi = (string)($k['database_name'] ?? '');
        if (!kp_db_adi_gecerli($dbAdi)) {
            $ozet['hata'] = 'Veritabanı adı tanımsız veya geçersiz';
        } else {
            try {
                $t = new Database($dbAdi);
                $u = $t->getRowAssoc("SELECT COUNT(*) AS toplam, COALESCE(SUM(UserStatus = 1), 0) AS aktif FROM users WHERE del_status = 1");
                if (!is_array($u)) { throw new RuntimeException('users tablosu okunamadı'); }
                $ozet['kullanici_sayisi'] = (int)($u['toplam'] ?? 0);
                $ozet['aktif_kullanici']  = (int)($u['aktif'] ?? 0);
                $ozet['sube_sayisi']      = (int)($t->getColumn("SELECT COUNT(*) FROM subeler") ?: 0);
                $ozet['musteri_sayisi']   = (int)($t->getColumn("SELECT COUNT(*) FROM musteriler") ?: 0);
                $ozet['randevu_30g']      = (int)($t->getColumn("SELECT COUNT(*) FROM randevular WHERE AppDate >= (CURDATE() - INTERVAL 30 DAY)") ?: 0);
                // Etkinlik: yeni günlük tablosu; yoksa/boşsa eskisi
                foreach (['lognew', 'log'] as $tablo) {
                    try {
                        if (!$t->tableExists($tablo)) { continue; }   // tablo yoksa sorgu hatası/log gürültüsü üretme
                        $son = $t->getRowAssoc("SELECT MAX(LogDate) AS son, SUM(LogDate >= (NOW() - INTERVAL 30 DAY)) AS yirmi FROM `{$tablo}` WHERE del_status = 1");
                        if (!empty($son['son'])) {
                            $ozet['son_etkinlik'] = $son['son'];
                            $ozet['etkinlik_30g'] = (int)($son['yirmi'] ?? 0);
                            break;
                        }
                    } catch (Throwable $e) { /* tablo yok: sıradakini dene */ }
                }
            } catch (Throwable $e) {
                $ozet['hata'] = 'Kiracı veritabanına bağlanılamadı';
                error_log('[kurum_panel] saglik_yenile customer_id=' . $customerId . ': ' . $e->getMessage());
            }
            try {
                $mb = $master->getColumn("SELECT ROUND(SUM(data_length + index_length) / 1048576, 2) FROM information_schema.tables WHERE table_schema = ?", [$dbAdi]);
                $ozet['db_boyut_mb'] = $mb !== null && $mb !== false ? (float)$mb : null;
            } catch (Throwable $e) { /* yetki yoksa boş kalır */ }
        }
        if ($ozet['hata'] === null) {
            $s = kp_saglik_skoru($ozet);
            $ozet['skor']   = $s['skor'];
            $ozet['seviye'] = kp_saglik_seviyesi($s['skor'], $k['created_at'] ?? null);
        }
        $master->Update(
            "INSERT INTO kurum_saglik_ozeti (customer_id, hesaplandi_at, son_etkinlik, etkinlik_30g, kullanici_sayisi, aktif_kullanici, sube_sayisi, musteri_sayisi, randevu_30g, skor, seviye, db_boyut_mb, hata)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE hesaplandi_at=VALUES(hesaplandi_at), son_etkinlik=VALUES(son_etkinlik), etkinlik_30g=VALUES(etkinlik_30g),
               kullanici_sayisi=VALUES(kullanici_sayisi), aktif_kullanici=VALUES(aktif_kullanici), sube_sayisi=VALUES(sube_sayisi),
               musteri_sayisi=VALUES(musteri_sayisi), randevu_30g=VALUES(randevu_30g), skor=VALUES(skor), seviye=VALUES(seviye),
               db_boyut_mb=VALUES(db_boyut_mb), hata=VALUES(hata)",
            [$ozet['customer_id'], $ozet['hesaplandi_at'], $ozet['son_etkinlik'], $ozet['etkinlik_30g'], $ozet['kullanici_sayisi'],
             $ozet['aktif_kullanici'], $ozet['sube_sayisi'], $ozet['musteri_sayisi'], $ozet['randevu_30g'], $ozet['skor'],
             $ozet['seviye'], $ozet['db_boyut_mb'], $ozet['hata']]
        );
        return $ozet;
    }
}

/** Panelden yapılan işlemi firma zaman çizelgesine yazar (kim, ne, ne zaman, hangi IP). */
if (!function_exists('kp_islem_yaz')) {
    function kp_islem_yaz(Database $db, int $customerId, string $tur, string $baslik, ?string $ayrinti = null): void
    {
        $db->Insert(
            "INSERT INTO kurum_islem_kayitlari (customer_id, admin_id, tur, baslik, ayrinti, ip) VALUES (?,?,?,?,?,?)",
            [$customerId, (int)($_SESSION['admin_id'] ?? 0) ?: null, mb_substr($tur, 0, 30), mb_substr($baslik, 0, 200),
             $ayrinti, mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45)]
        );
    }
}

/** Liste sıralama beyaz listesi: anahtar => SQL ifadesi. */
if (!function_exists('kp_siralama_haritasi')) {
    function kp_siralama_haritasi(): array
    {
        return [
            'yeni'    => 'k.customer_id DESC',
            'eski'    => 'k.customer_id ASC',
            'ad'      => 'k.company_name ASC',
            'bitis'   => 'bitis IS NULL, bitis ASC',
            'skor_az' => 's.skor IS NULL, s.skor ASC',
            'skor_cok'=> 's.skor IS NULL, s.skor DESC',
            'etkinlik'=> 's.son_etkinlik IS NULL, s.son_etkinlik DESC',
        ];
    }
}

/** Etkin bitiş tarihi SQL ifadesi (liste sorguları ve filtreler aynı tanımı kullanır). */
if (!function_exists('kp_bitis_sql')) {
    function kp_bitis_sql(): string
    {
        return "(CASE WHEN k.sozlesme_bitis_tarihi > '1000-01-01' THEN k.sozlesme_bitis_tarihi
                      WHEN k.trial_end_date > '1000-01-01' THEN k.trial_end_date ELSE NULL END)";
    }
}

/**
 * GET parametrelerinden güvenli WHERE/ORDER üretir (saf; DB'ye dokunmaz).
 * @return array{where:string,params:array,order:string,norm:array}
 */
if (!function_exists('kp_filtre_kur')) {
    function kp_filtre_kur(array $g): array
    {
        $bitis = kp_bitis_sql();
        $where = ['1=1'];
        $p = [];
        $norm = [];

        // Arşiv görünümü: varsayılan arşivlenmemişler
        $arsiv = (($g['arsiv'] ?? '') === '1');
        $where[] = $arsiv ? 'k.deleted_at IS NOT NULL' : 'k.deleted_at IS NULL';
        if ($arsiv) { $norm['arsiv'] = '1'; }

        $q = trim((string)($g['q'] ?? ''));
        if ($q !== '') {
            $q = mb_substr($q, 0, 80);
            $norm['q'] = $q;
            $kacis = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $where[] = "(k.company_name LIKE ? OR k.official_name LIKE ? OR k.tenant_alias LIKE ? OR k.company_email LIKE ?
                         OR k.company_phone LIKE ? OR k.contact_person LIKE ? OR k.tax_number LIKE ? OR k.customer_code LIKE ? OR k.database_name LIKE ?)";
            for ($i = 0; $i < 9; $i++) { $p[] = $kacis; }
        }

        $durum = (string)($g['durum'] ?? '');
        $durumlar = [
            'aktif'    => "k.status = 'active' AND ($bitis IS NULL OR $bitis >= CURDATE())",
            'deneme'   => "NOT (k.sozlesme_bitis_tarihi > '1000-01-01') AND k.trial_end_date > '1000-01-01'",
            'sozlesmeli'=> "k.sozlesme_bitis_tarihi > '1000-01-01'",
            'askida'   => "k.status = 'suspended'",
            'pasif'    => "k.status = 'passive'",
            'bitmis'   => "$bitis < CURDATE()",
        ];
        if (isset($durumlar[$durum])) { $where[] = '(' . $durumlar[$durum] . ')'; $norm['durum'] = $durum; }

        $bitisF = (string)($g['bitis'] ?? '');
        if ($bitisF === '7' || $bitisF === '30') {
            $where[] = "($bitis >= CURDATE() AND $bitis <= (CURDATE() + INTERVAL " . (int)$bitisF . " DAY))";
            $norm['bitis'] = $bitisF;
        }

        $paket = trim((string)($g['paket'] ?? ''));
        if ($paket !== '') { $where[] = 'k.musteri_paketi = ?'; $p[] = mb_substr($paket, 0, 80); $norm['paket'] = $paket; }

        if (!empty($g['yonetici']) && ctype_digit((string)$g['yonetici'])) {
            $where[] = 'k.account_manager_id = ?'; $p[] = (int)$g['yonetici']; $norm['yonetici'] = (string)(int)$g['yonetici'];
        }
        if (!empty($g['etiket']) && ctype_digit((string)$g['etiket'])) {
            $where[] = 'EXISTS (SELECT 1 FROM kurum_etiket_baglari eb WHERE eb.customer_id = k.customer_id AND eb.etiket_id = ?)';
            $p[] = (int)$g['etiket']; $norm['etiket'] = (string)(int)$g['etiket'];
        }
        $seviye = (string)($g['seviye'] ?? '');
        if (in_array($seviye, ['saglikli', 'dikkat', 'riskli', 'yeni', 'bilinmiyor'], true)) {
            $where[] = $seviye === 'bilinmiyor' ? '(s.seviye IS NULL OR s.seviye = \'bilinmiyor\')' : 's.seviye = ?';
            if ($seviye !== 'bilinmiyor') { $p[] = $seviye; }
            $norm['seviye'] = $seviye;
        }
        $olcek = (string)($g['olcek'] ?? '');
        if (in_array($olcek, ['kucuk', 'orta', 'buyuk'], true)) { $where[] = 'k.olcek = ?'; $p[] = $olcek; $norm['olcek'] = $olcek; }
        if (($g['takip'] ?? '') === '1') {
            $where[] = "EXISTS (SELECT 1 FROM kurum_takipleri t WHERE t.customer_id = k.customer_id AND t.durum = 'acik')";
            $norm['takip'] = '1';
        }

        $harita = kp_siralama_haritasi();
        $sira = isset($harita[$g['sira'] ?? '']) ? (string)$g['sira'] : 'yeni';
        if ($sira !== 'yeni') { $norm['sira'] = $sira; }

        return ['where' => implode(' AND ', $where), 'params' => $p, 'order' => $harita[$sira], 'norm' => $norm];
    }
}

/** CSV hücresi: formül enjeksiyonuna (=,+,-,@) karşı başa ' koyar. */
if (!function_exists('kp_csv_hucre')) {
    function kp_csv_hucre($v): string
    {
        $s = (string)$v;
        if ($s !== '' && strpbrk($s[0], "=+-@\t\r") !== false) { $s = "'" . $s; }
        return $s;
    }
}
