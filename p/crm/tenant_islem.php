<?php
/**
 * Müşteri Firmalar — yazma işlemleri (YALNIZ POST). Çıktı üretmez; işlem sonrası yönlendirir.
 *
 * Güvenlik:
 *  - header.php yerine hafif önyükleme (lead_ornek.php kalıbı): HTML başlamadan Location yönlendirmesi çalışır.
 *  - CSRF: safe.php içindeki otomatik checkCSRF() combine.php ile bu dosyada da devrede.
 *  - Yetki: Auth::requireModule('manage_tenants') — menüde gizlemek yetkilendirme sayılmaz.
 *  - Her kayıt kimliği (customer_id, etiket_id, takip_id…) sunucuda doğrulanır; istemci değerine güvenilmez.
 *  - Her operasyon kurum_islem_kayitlari'na yazılır (kim, ne, ne zaman, IP).
 *  - Geri dönüşsüz/etkili işlemler (askıya al, arşivle) ayrı onay sayfasından gelir (tenant_onay.php, modal yok).
 */
require_once __DIR__ . '/../functions/auth.php';
start_secure_session();
require_once __DIR__ . '/../classes/allClass.php';
require_once __DIR__ . '/../functions/combine.php';
$db = new Database();
oturumkontrol();
Auth::requireModule('manage_tenants');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: ' . prolynweb_panel_url('crm/tenants.php'));
    exit;
}

$islem = (string)($_POST['islem'] ?? '');
$cid   = (int)($_POST['customer_id'] ?? 0);

/** Flash mesajı yazıp yönlendirir. $hedef panel içi göreli yol (crm/...). */
function kp_git(string $hedef, string $mesaj, string $tur = 'ok'): void
{
    $_SESSION['kp_flash'] = ['tur' => $tur, 'mesaj' => $mesaj];
    header('Location: ' . prolynweb_panel_url($hedef));
    exit;
}

/** İç hedef güvenliği: yalnızca crm/tenants.php veya crm/tenant_panel.php (açık yönlendirme yok). */
function kp_geri_hedef(string $geri, string $varsayilan): string
{
    if (preg_match('~^crm/(tenants|tenant_panel)\.php(\?[A-Za-z0-9_=&%\-\.\+]*)?$~', $geri)) { return $geri; }
    return $varsayilan;
}

$panel = static fn(int $id, string $sekme = ''): string => 'crm/tenant_panel.php?id=' . $id . ($sekme !== '' ? '&sekme=' . $sekme : '');

// ---------- Kayıtlı filtreler (firma bağımsız) ----------
if ($islem === 'filtre_kaydet') {
    $ad = trim((string)($_POST['ad'] ?? ''));
    $sorgu = (string)($_POST['sorgu'] ?? '');
    // Sorgu yalnızca beklenen anahtarları içerebilir (yeniden kurulup temizlenir)
    parse_str($sorgu, $dizi);
    $temiz = kp_filtre_kur(is_array($dizi) ? $dizi : [])['norm'];
    if ($ad === '' || mb_strlen($ad) > 60 || !$temiz) { kp_git('crm/tenants.php', 'Filtre adı boş olamaz ve en az bir süzgeç seçili olmalı.', 'hata'); }
    $adminId = (int)$_SESSION['admin_id'];
    if ((int)$db->getColumn("SELECT COUNT(*) FROM kayitli_filtreler WHERE admin_id = ?", [$adminId]) >= 20) {
        kp_git('crm/tenants.php?' . http_build_query($temiz), 'En fazla 20 filtre kaydedebilirsiniz; önce birini silin.', 'hata');
    }
    $db->Insert("INSERT INTO kayitli_filtreler (admin_id, ad, sorgu) VALUES (?,?,?)", [$adminId, $ad, http_build_query($temiz)]);
    kp_git('crm/tenants.php?' . http_build_query($temiz), 'Filtre kaydedildi.');
}
if ($islem === 'filtre_sil') {
    $db->Delete("DELETE FROM kayitli_filtreler WHERE filtre_id = ? AND admin_id = ?", [(int)($_POST['filtre_id'] ?? 0), (int)$_SESSION['admin_id']]);
    kp_git('crm/tenants.php', 'Kayıtlı filtre silindi.');
}

// ---------- Toplu işlemler (liste) ----------
if ($islem === 'toplu') {
    $geri = kp_geri_hedef((string)($_POST['geri'] ?? ''), 'crm/tenants.php');
    $secili = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['secili'] ?? [])), static fn($v) => $v > 0)));
    $secili = array_slice($secili, 0, 200);
    $toplu = (string)($_POST['toplu_islem'] ?? '');
    if (!$secili) { kp_git($geri, 'Firma seçilmedi.', 'hata'); }

    // Yalnızca gerçekten var olan firmalar (sıfır güven)
    $ph = implode(',', array_fill(0, count($secili), '?'));
    $gecerli = array_map('intval', array_column($db->getRowsAssoc("SELECT customer_id FROM kurumlar WHERE customer_id IN ($ph)", $secili), 'customer_id'));
    if (!$gecerli) { kp_git($geri, 'Seçili firmalar bulunamadı.', 'hata'); }

    if ($toplu === 'etiket_ekle' || $toplu === 'etiket_kaldir') {
        $etiket = $db->getRowAssoc("SELECT etiket_id, ad FROM kurum_etiketleri WHERE etiket_id = ?", [(int)($_POST['etiket_id'] ?? 0)]);
        if (!$etiket) { kp_git($geri, 'Etiket bulunamadı.', 'hata'); }
        foreach ($gecerli as $id) {
            if ($toplu === 'etiket_ekle') {
                $db->Insert("INSERT IGNORE INTO kurum_etiket_baglari (customer_id, etiket_id) VALUES (?,?)", [$id, (int)$etiket['etiket_id']]);
            } else {
                $db->Delete("DELETE FROM kurum_etiket_baglari WHERE customer_id = ? AND etiket_id = ?", [$id, (int)$etiket['etiket_id']]);
            }
            kp_islem_yaz($db, $id, 'etiket', ($toplu === 'etiket_ekle' ? 'Etiket eklendi: ' : 'Etiket kaldırıldı: ') . $etiket['ad'], 'Toplu işlem');
        }
        kp_git($geri, count($gecerli) . ' firmada etiket güncellendi: ' . $etiket['ad']);
    }
    if ($toplu === 'yonetici_ata') {
        $y = $db->getRowAssoc("SELECT admin_id, full_name FROM yoneticiler WHERE admin_id = ?", [(int)($_POST['yonetici_id'] ?? 0)]);
        if (!$y) { kp_git($geri, 'Temsilci bulunamadı.', 'hata'); }
        foreach ($gecerli as $id) {
            $db->Update("UPDATE kurumlar SET account_manager_id = ?, updated_at = NOW() WHERE customer_id = ?", [(int)$y['admin_id'], $id]);
            kp_islem_yaz($db, $id, 'diger', 'Temsilci atandı: ' . $y['full_name'], 'Toplu işlem');
        }
        kp_git($geri, count($gecerli) . ' firmaya temsilci atandı: ' . $y['full_name']);
    }
    if ($toplu === 'saglik_yenile') {
        @set_time_limit(120);
        $yapilan = 0;
        foreach (array_slice($gecerli, 0, 15) as $id) { kp_saglik_yenile($db, $id); $yapilan++; }
        kp_git($geri, $yapilan . ' firmanın sağlık ölçümü yenilendi' . (count($gecerli) > 15 ? ' (ilk 15; kalanı için tekrar çalıştırın).' : '.'));
    }
    kp_git($geri, 'Geçersiz toplu işlem.', 'hata');
}

// ---------- Etiket yönetimi (global) ----------
if ($islem === 'etiket_olustur') {
    $ad = trim((string)($_POST['ad'] ?? ''));
    $renk = in_array($_POST['renk'] ?? '', ['primary','success','warning','danger','info','dark'], true) ? $_POST['renk'] : 'primary';
    $geri = $cid > 0 ? $panel($cid, 'etiket') : 'crm/tenants.php';
    if ($ad === '' || mb_strlen($ad) > 40) { kp_git($geri, 'Etiket adı 1-40 karakter olmalı.', 'hata'); }
    if ($db->getColumn("SELECT COUNT(*) FROM kurum_etiketleri WHERE ad = ?", [$ad])) { kp_git($geri, 'Bu etiket zaten var.', 'hata'); }
    $db->Insert("INSERT INTO kurum_etiketleri (ad, renk) VALUES (?,?)", [$ad, $renk]);
    kp_git($geri, 'Etiket oluşturuldu: ' . $ad);
}

// ---------- Aşağıdakiler tek bir firmaya ait: firma doğrulanır ----------
$kurum = $cid > 0 ? $db->getRowAssoc("SELECT * FROM kurumlar WHERE customer_id = ?", [$cid]) : null;
if (!$kurum) { kp_git('crm/tenants.php', 'Firma bulunamadı.', 'hata'); }

if ($islem === 'etiket_kaydet') {
    // Gelen etiket kimliklerinin tamamı sunucuda doğrulanır; geri kalanlar sessizce yok sayılır.
    $istenen = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['etiketler'] ?? [])), static fn($v) => $v > 0)));
    $var = $istenen ? array_map('intval', array_column($db->getRowsAssoc(
        "SELECT etiket_id FROM kurum_etiketleri WHERE etiket_id IN (" . implode(',', array_fill(0, count($istenen), '?')) . ")", $istenen), 'etiket_id')) : [];
    $db->beginTransaction();
    try {
        $db->Delete("DELETE FROM kurum_etiket_baglari WHERE customer_id = ?", [$cid]);
        foreach ($var as $eid) { $db->Insert("INSERT INTO kurum_etiket_baglari (customer_id, etiket_id) VALUES (?,?)", [$cid, $eid]); }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        error_log('[tenant_islem] etiket_kaydet: ' . $e->getMessage());
        kp_git($panel($cid, 'etiket'), 'Etiketler kaydedilemedi.', 'hata');
    }
    kp_islem_yaz($db, $cid, 'etiket', 'Etiketler güncellendi (' . count($var) . ' etiket)');
    kp_git($panel($cid, 'etiket'), 'Etiketler kaydedildi.');
}

if ($islem === 'segment_kaydet') {
    $olcek  = in_array($_POST['olcek'] ?? '', ['kucuk','orta','buyuk'], true) ? $_POST['olcek'] : null;
    $kaynak = trim((string)($_POST['kaynak'] ?? ''));
    $kaynak = $kaynak === '' ? null : mb_substr($kaynak, 0, 40);
    $db->Update("UPDATE kurumlar SET olcek = ?, kaynak = ?, updated_at = NOW() WHERE customer_id = ?", [$olcek, $kaynak, $cid]);
    kp_islem_yaz($db, $cid, 'segment', 'Segment güncellendi', 'Ölçek: ' . ($olcek ?? '-') . ' | Kaynak: ' . ($kaynak ?? '-'));
    kp_git($panel($cid, 'etiket'), 'Segment bilgisi kaydedildi.');
}

if ($islem === 'takip_ekle') {
    $baslik = trim((string)($_POST['baslik'] ?? ''));
    $aciklama = trim((string)($_POST['aciklama'] ?? ''));
    $vade = (string)($_POST['vade_tarihi'] ?? '');
    $vadeOk = preg_match('/^\d{4}-\d{2}-\d{2}$/', $vade) === 1 && strtotime($vade) !== false;
    if ($baslik === '' || mb_strlen($baslik) > 200) { kp_git($panel($cid, 'takip'), 'Takip başlığı 1-200 karakter olmalı.', 'hata'); }
    $db->Insert("INSERT INTO kurum_takipleri (customer_id, admin_id, baslik, aciklama, vade_tarihi) VALUES (?,?,?,?,?)",
        [$cid, (int)$_SESSION['admin_id'], $baslik, $aciklama === '' ? null : mb_substr($aciklama, 0, 500), $vadeOk ? $vade : null]);
    kp_islem_yaz($db, $cid, 'takip', 'Takip eklendi: ' . $baslik, $vadeOk ? 'Vade: ' . $vade : null);
    kp_git($panel($cid, 'takip'), 'Takip eklendi.');
}
if ($islem === 'takip_tamamla' || $islem === 'takip_sil') {
    // Takip bu firmaya ait olmalı (IDOR: başka firmanın takibine dokunulamaz)
    $takip = $db->getRowAssoc("SELECT takip_id, baslik FROM kurum_takipleri WHERE takip_id = ? AND customer_id = ?", [(int)($_POST['takip_id'] ?? 0), $cid]);
    if (!$takip) { kp_git($panel($cid, 'takip'), 'Takip bulunamadı.', 'hata'); }
    if ($islem === 'takip_tamamla') {
        $db->Update("UPDATE kurum_takipleri SET durum = 'tamam', tamamlandi_at = NOW() WHERE takip_id = ?", [(int)$takip['takip_id']]);
        kp_islem_yaz($db, $cid, 'takip', 'Takip tamamlandı: ' . $takip['baslik']);
    } else {
        $db->Delete("DELETE FROM kurum_takipleri WHERE takip_id = ?", [(int)$takip['takip_id']]);
        kp_islem_yaz($db, $cid, 'takip', 'Takip silindi: ' . $takip['baslik']);
    }
    kp_git($panel($cid, 'takip'), $islem === 'takip_tamamla' ? 'Takip tamamlandı.' : 'Takip silindi.');
}

if ($islem === 'saglik_yenile') {
    @set_time_limit(60);
    $o = kp_saglik_yenile($db, $cid);
    kp_islem_yaz($db, $cid, 'saglik', 'Sağlık ölçümü yenilendi', $o['hata'] ? 'Hata: ' . $o['hata'] : 'Skor: ' . $o['skor'] . ' (' . $o['seviye'] . ')');
    kp_git($panel($cid, 'saglik'), $o['hata'] ? 'Ölçüm alınamadı: ' . $o['hata'] : 'Sağlık ölçümü yenilendi.', $o['hata'] ? 'hata' : 'ok');
}

if ($islem === 'aktif_et') {
    if ($kurum['deleted_at'] !== null) { kp_git($panel($cid, 'operasyon'), 'Arşivdeki firma önce arşivden çıkarılmalı.', 'hata'); }
    $db->Update("UPDATE kurumlar SET status = 'active', updated_at = NOW() WHERE customer_id = ?", [$cid]);
    kp_islem_yaz($db, $cid, 'durum', 'Hesap aktifleştirildi', 'Önceki durum: ' . $kurum['status']);
    kp_git($panel($cid, 'operasyon'), 'Hesap aktifleştirildi. Kullanıcılar sonraki girişte erişebilir.');
}

if ($islem === 'askiya_al') {
    // Onay sayfasından gelir: neden zorunlu
    $neden = trim((string)($_POST['neden'] ?? ''));
    if ($neden === '' || mb_strlen($neden) > 300) { kp_git($panel($cid, 'operasyon'), 'Askıya alma nedeni zorunludur (en çok 300 karakter).', 'hata'); }
    $db->Update("UPDATE kurumlar SET status = 'suspended', updated_at = NOW() WHERE customer_id = ?", [$cid]);
    kp_islem_yaz($db, $cid, 'durum', 'Hesap askıya alındı', 'Neden: ' . $neden . ' | Önceki durum: ' . $kurum['status']);
    kp_git($panel($cid, 'operasyon'), 'Hesap askıya alındı. Yeni girişler engellenir; açık oturumlar sürebilir.');
}

if ($islem === 'deneme_uzat') {
    $gun = (int)($_POST['gun'] ?? 0);
    if ($gun < 1 || $gun > 60) { kp_git($panel($cid, 'operasyon'), 'Gün sayısı 1-60 arasında olmalı.', 'hata'); }
    if (kp_tarih_dolu($kurum['sozlesme_bitis_tarihi'] ?? null)) { kp_git($panel($cid, 'operasyon'), 'Sözleşmeli firmada deneme uzatılamaz.', 'hata'); }
    $baz = (kp_tarih_dolu($kurum['trial_end_date'] ?? null) && strtotime($kurum['trial_end_date']) > strtotime(date('Y-m-d'))) ? $kurum['trial_end_date'] : date('Y-m-d');
    $yeni = date('Y-m-d', strtotime($baz . ' +' . $gun . ' days'));
    $db->Update("UPDATE kurumlar SET trial_end_date = ?, updated_at = NOW() WHERE customer_id = ?", [$yeni, $cid]);
    kp_islem_yaz($db, $cid, 'deneme', 'Deneme süresi uzatıldı: +' . $gun . ' gün', 'Yeni bitiş: ' . $yeni . ' | Eski: ' . ($kurum['trial_end_date'] ?? '-'));
    kp_git($panel($cid, 'operasyon'), 'Deneme süresi ' . date('d.m.Y', strtotime($yeni)) . ' tarihine uzatıldı.');
}

if ($islem === 'arsivle') {
    // Onay sayfasından gelir: firma adı yazılarak doğrulanır; veri SİLİNMEZ (deleted_at + hesap kapatma)
    $yazilan = trim((string)($_POST['firma_adi'] ?? ''));
    if ($yazilan === '' || mb_strtolower($yazilan) !== mb_strtolower(trim((string)$kurum['company_name']))) {
        kp_git($panel($cid, 'operasyon'), 'Firma adı eşleşmedi; arşivleme yapılmadı.', 'hata');
    }
    $db->Update("UPDATE kurumlar SET deleted_at = NOW(), status = 'passive', updated_at = NOW() WHERE customer_id = ?", [$cid]);
    kp_islem_yaz($db, $cid, 'arsiv', 'Firma arşivlendi', 'Önceki durum: ' . $kurum['status'] . ' (veri silinmedi; veritabanı yerinde)');
    kp_git('crm/tenants.php', 'Firma arşivlendi: ' . $kurum['company_name'] . '. Kiracı veritabanı silinmedi.');
}
if ($islem === 'arsiv_geri') {
    $db->Update("UPDATE kurumlar SET deleted_at = NULL, status = 'suspended', updated_at = NOW() WHERE customer_id = ?", [$cid]);
    kp_islem_yaz($db, $cid, 'arsiv', 'Firma arşivden çıkarıldı', 'Durum askıya alındı; erişim için Aktifleştir gerekir.');
    kp_git($panel($cid, 'operasyon'), 'Firma arşivden çıkarıldı (askıda). Erişim vermek için Aktifleştir’i kullanın.');
}

kp_git('crm/tenants.php', 'Geçersiz işlem.', 'hata');
