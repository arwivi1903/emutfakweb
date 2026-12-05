<?php
/**
 * Prolyn Admin Panel — Firma Kontrol Paneli
 * p/crm/tenant_panel.php?id=<customer_id>&sekme=ozet|saglik|zaman|takip|etiket|db|operasyon
 *
 * Tek firma için: özet + uyarılar, kullanım/sağlık, zaman çizelgesi, takipler, etiket/segment,
 * kiracı veritabanı bilgisi ve operasyonlar. Bu sayfa OKUR; tüm yazmalar crm/tenant_islem.php'ye POST edilir
 * (CSRF + yetki + işlem kaydı orada). Geri dönüşsüz işlemler ayrı onay sayfasındadır (tenant_onay.php, modal yok).
 * Kiracı DB parolası hiçbir yerde gösterilmez.
 */

require_once '../config/header.php';
Auth::requireModule('manage_tenants');
require_once '../functions/kurum_panel.php';

$cid = (int)($_GET['id'] ?? 0);
$k = $cid > 0 ? $db->getRowAssoc("SELECT k.*, y.full_name AS temsilci FROM kurumlar k LEFT JOIN yoneticiler y ON y.admin_id = k.account_manager_id WHERE k.customer_id = ?", [$cid]) : null;
if (!$k) {
    require_once '../config/sidebar.php';
    echo '<div class="app-main flex-column flex-row-fluid"><div class="container py-10"><div class="alert alert-danger">Firma bulunamadı. <a href="crm/tenants.php">Listeye dön</a></div></div></div>';
    require_once '../config/footer.php';
    exit;
}
require_once '../config/sidebar.php';

$sekmeler = ['ozet' => 'Özet', 'saglik' => 'Sağlık & Kullanım', 'zaman' => 'Zaman Çizelgesi', 'takip' => 'Takipler', 'etiket' => 'Etiket & Segment', 'db' => 'Veritabanı', 'operasyon' => 'Operasyonlar'];
$sekme = isset($sekmeler[$_GET['sekme'] ?? '']) ? $_GET['sekme'] : 'ozet';
$csrf = csrfTokenField();
$flash = $_SESSION['kp_flash'] ?? null; unset($_SESSION['kp_flash']);
$admin = (int)($_SESSION['admin_id'] ?? 0);

// ---- Ortak veriler ----
$saglik = $db->getRowAssoc("SELECT * FROM kurum_saglik_ozeti WHERE customer_id = ?", [$cid]);
$sub = $db->getRowAssoc("SELECT a.*, po.plan_display_name, po.max_total_users, po.max_branches FROM abonelikler a
        LEFT JOIN paket_ozellikleri po ON po.plan_name = a.plan_name
        WHERE a.customer_id = ? AND a.status = 'active' ORDER BY a.subscription_id DESC LIMIT 1", [$cid]);
$kulLimit = $sub && (int)$sub['max_total_users'] > 0 ? (int)$sub['max_total_users'] + (int)$sub['ek_kullanici'] : 0;
$subeLimit = $sub && (int)$sub['max_branches'] > 0 ? (int)$sub['max_branches'] + (int)$sub['ek_sube'] : 0;
$bitis = kp_bitis_tarihi($k);
$kalan = kp_kalan_gun($bitis);
$deneme = !kp_tarih_dolu($k['sozlesme_bitis_tarihi'] ?? null) && kp_tarih_dolu($k['trial_end_date'] ?? null);
$arsivde = $k['deleted_at'] !== null;
$acikTalep = (int)$db->getColumn("SELECT COUNT(*) FROM destek_talepleri WHERE customer_id = ? AND del_status = 1 AND status IN ('open','new','pending')", [$cid]);
$acikTakip = (int)$db->getColumn("SELECT COUNT(*) FROM kurum_takipleri WHERE customer_id = ? AND durum = 'acik'", [$cid]);
$vadeGecen = (int)$db->getColumn("SELECT COUNT(*) FROM kurum_takipleri WHERE customer_id = ? AND durum = 'acik' AND vade_tarihi < CURDATE()", [$cid]);

// ---- Uyarılar (önem sırasıyla) ----
$uyarilar = [];
if ($arsivde) { $uyarilar[] = ['danger', 'Firma arşivde; hesap kapalı.']; }
if ($k['status'] === 'suspended') { $uyarilar[] = ['danger', 'Hesap askıda: kullanıcılar yeni giriş yapamaz.']; }
if ($kalan !== null && $kalan < 0) { $uyarilar[] = ['danger', ($deneme ? 'Deneme süresi ' : 'Sözleşme süresi ') . abs($kalan) . ' gün önce bitti.']; }
elseif ($kalan !== null && $kalan <= 14) { $uyarilar[] = ['warning', ($deneme ? 'Deneme' : 'Sözleşme') . ' bitişine ' . $kalan . ' gün var.']; }
if ($saglik && $saglik['hata']) { $uyarilar[] = ['danger', 'Kiracı veritabanı ölçülemedi: ' . $saglik['hata']]; }
if ($saglik && !$saglik['hata']) {
    if ($kulLimit > 0 && (int)$saglik['kullanici_sayisi'] >= $kulLimit) { $uyarilar[] = ['warning', 'Kullanıcı limiti dolu (' . (int)$saglik['kullanici_sayisi'] . '/' . $kulLimit . '). Ek kullanıcı satışı fırsatı olabilir.']; }
    if ($subeLimit > 0 && (int)$saglik['sube_sayisi'] >= $subeLimit) { $uyarilar[] = ['warning', 'Şube limiti dolu (' . (int)$saglik['sube_sayisi'] . '/' . $subeLimit . ').']; }
    if ($saglik['seviye'] === 'riskli') { $uyarilar[] = ['danger', 'Kullanım düşük (sağlık skoru ' . (int)$saglik['skor'] . '): kayıp riski.']; }
    elseif ($saglik['son_etkinlik'] && (time() - strtotime($saglik['son_etkinlik'])) > 14 * 86400 && $saglik['seviye'] !== 'yeni') { $uyarilar[] = ['warning', '14 günden uzun süredir etkinlik yok.']; }
}
if (!$saglik) { $uyarilar[] = ['info', 'Kullanım henüz ölçülmedi. "Sağlık & Kullanım" sekmesinden ölçümü yenileyin.']; }
elseif (strtotime($saglik['hesaplandi_at']) < time() - 7 * 86400) { $uyarilar[] = ['info', 'Sağlık ölçümü 7 günden eski; yenilemeniz önerilir.']; }
if ($vadeGecen > 0) { $uyarilar[] = ['warning', $vadeGecen . ' takibin vadesi geçti.']; }
if ($acikTalep > 0) { $uyarilar[] = ['info', $acikTalep . ' açık destek talebi var.']; }

$tl = static fn($v): string => number_format((float)$v, 2, ',', '.') . ' ₺';
$tarih = static fn($t, $f = 'd.m.Y H:i'): string => $t ? date($f, strtotime((string)$t)) : '—';
$baslikDurum = $arsivde ? ['badge-light-dark', 'Arşiv'] : ($k['status'] === 'suspended' ? ['badge-light-danger', 'Askıda'] : ($k['status'] === 'passive' ? ['badge-light-warning', 'Pasif'] : (($kalan !== null && $kalan < 0) ? ['badge-light-danger', 'Süresi doldu'] : ($deneme ? ['badge-light-info', 'Deneme'] : ['badge-light-success', 'Aktif']))));
?>

<div class="app-main flex-column flex-row-fluid" id="kt_app_main">
    <div class="d-flex flex-column flex-column-fluid">
        <div id="kt_app_toolbar" class="app-toolbar py-3 py-lg-6">
            <div id="kt_app_toolbar_container" class="app-container container-fluid d-flex flex-stack flex-wrap gap-3">
                <div class="page-title d-flex flex-column justify-content-center flex-wrap me-3">
                    <h1 class="page-heading d-flex align-items-center text-dark fw-bold fs-3 my-0 gap-3">
                        <?= kp_h($k['company_name']) ?>
                        <span class="badge <?= $baslikDurum[0] ?>"><?= $baslikDurum[1] ?></span>
                        <?= $saglik && !$saglik['hata'] ? kp_seviye_rozet($saglik['seviye'], $saglik['skor']) : '' ?>
                    </h1>
                    <ul class="breadcrumb breadcrumb-separatorless fw-semibold fs-7 my-0 pt-1">
                        <li class="breadcrumb-item text-muted"><a href="crm/tenants.php" class="text-muted text-hover-primary">Müşteri Firmalar</a></li>
                        <li class="breadcrumb-item"><span class="bullet bg-gray-400 w-5px h-2px"></span></li>
                        <li class="breadcrumb-item text-dark"><?= kp_h($k['customer_code'] ?: '#' . $cid) ?> · Kontrol Paneli</li>
                    </ul>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <a href="crm/tenant_form.php?id=<?= $cid ?>" class="btn btn-sm btn-light">Düzenle</a>
                    <a href="crm/tenant_detail.php?id=<?= $cid ?>&amp;tab=users" class="btn btn-sm btn-light">Kullanıcılar</a>
                    <a href="crm/tenant_detail.php?id=<?= $cid ?>&amp;tab=notes" class="btn btn-sm btn-light">Notlar</a>
                    <a href="crm/ek_hak.php?id=<?= $cid ?>" class="btn btn-sm btn-light-primary">Ek Hak</a>
                    <a href="crm/tenant_detail.php?id=<?= $cid ?>&amp;tab=info" class="btn btn-sm btn-light-primary">Paket / Sözleşme</a>
                </div>
            </div>
        </div>

        <div id="kt_app_content" class="app-content flex-column-fluid">
            <div id="kt_app_content_container" class="app-container container-fluid">

                <?php if ($flash): ?>
                <div class="alert alert-<?= $flash['tur'] === 'hata' ? 'danger' : 'success' ?> p-4 mb-5" role="status"><?= kp_h($flash['mesaj']) ?></div>
                <?php endif; ?>

                <ul class="nav nav-tabs nav-line-tabs nav-line-tabs-2x mb-6 fs-6 flex-nowrap overflow-auto" role="tablist">
                    <?php foreach ($sekmeler as $anahtar => $ad): ?>
                    <li class="nav-item">
                        <a class="nav-link text-nowrap <?= $sekme === $anahtar ? 'active' : '' ?>" href="crm/tenant_panel.php?id=<?= $cid ?>&amp;sekme=<?= $anahtar ?>"><?= kp_h($ad) ?><?= $anahtar === 'takip' && $acikTakip > 0 ? ' <span class="badge badge-light-warning ms-1">' . $acikTakip . '</span>' : '' ?></a>
                    </li>
                    <?php endforeach; ?>
                </ul>

<?php // ============================ ÖZET ============================ ?>
<?php if ($sekme === 'ozet'): ?>
                <?php foreach ($uyarilar as [$tur, $mesaj]): ?>
                <div class="alert alert-<?= $tur ?> py-3 px-4 mb-3"><?= kp_h($mesaj) ?></div>
                <?php endforeach; ?>
                <?php if (!$uyarilar): ?><div class="alert alert-success py-3 px-4 mb-3">Dikkat gerektiren bir durum yok.</div><?php endif; ?>

                <div class="row g-4 mt-1 mb-6">
                    <?php
                    $kartlar = [
                        ['Paket', $k['musteri_paketi'] ?: ($deneme ? 'Deneme' : 'Belirtilmedi'), $sub ? 'Aktif abonelik: ' . kp_h($sub['plan_display_name'] ?? $sub['plan_name']) : 'Aktif abonelik yok'],
                        [$deneme ? 'Deneme bitişi' : 'Sözleşme bitişi', $bitis ? date('d.m.Y', strtotime($bitis)) : '—', $kalan === null ? '' : ($kalan < 0 ? abs($kalan) . ' gün önce bitti' : $kalan . ' gün kaldı')],
                        ['Kullanıcı', $saglik && !$saglik['hata'] ? (int)$saglik['kullanici_sayisi'] . ($kulLimit ? ' / ' . $kulLimit : '') : '—', $saglik && !$saglik['hata'] ? (int)$saglik['aktif_kullanici'] . ' aktif' : 'Ölçülmedi'],
                        ['Şube', $saglik && !$saglik['hata'] ? (int)$saglik['sube_sayisi'] . ($subeLimit ? ' / ' . $subeLimit : '') : '—', $sub && ((int)$sub['ek_kullanici'] || (int)$sub['ek_sube']) ? 'Ek hak: +' . (int)$sub['ek_kullanici'] . ' kullanıcı, +' . (int)$sub['ek_sube'] . ' şube' : ''],
                        ['Müşteri kaydı', $saglik && !$saglik['hata'] ? number_format((int)$saglik['musteri_sayisi'], 0, ',', '.') : '—', 'Firmanın kendi cari sayısı'],
                        ['Son etkinlik', $saglik && $saglik['son_etkinlik'] ? $tarih($saglik['son_etkinlik'], 'd.m.Y') : '—', $saglik ? (int)$saglik['etkinlik_30g'] . ' işlem (30 gün)' : ''],
                    ];
                    foreach ($kartlar as [$ad, $deger, $alt]): ?>
                    <div class="col-6 col-lg-4 col-xxl-2"><div class="card card-flush h-100"><div class="card-body p-4">
                        <div class="text-muted fs-8"><?= kp_h($ad) ?></div>
                        <div class="fs-3 fw-bold text-gray-800 text-truncate"><?= kp_h($deger) ?></div>
                        <div class="text-muted fs-8"><?= is_string($alt) ? $alt : '' ?></div>
                    </div></div></div>
                    <?php endforeach; ?>
                </div>

                <div class="row g-5">
                    <div class="col-lg-6"><div class="card h-100"><div class="card-header"><h3 class="card-title fs-5">Firma bilgileri</h3></div><div class="card-body fs-7">
                        <dl class="row mb-0">
                            <dt class="col-5 text-muted fw-normal">Resmi unvan</dt><dd class="col-7"><?= kp_h($k['official_name'] ?: '—') ?></dd>
                            <dt class="col-5 text-muted fw-normal">Yetkili</dt><dd class="col-7"><?= kp_h($k['contact_person'] ?: '—') ?></dd>
                            <dt class="col-5 text-muted fw-normal">E-posta</dt><dd class="col-7"><?= kp_h($k['company_email'] ?: '—') ?></dd>
                            <dt class="col-5 text-muted fw-normal">Telefon</dt><dd class="col-7"><?= kp_h($k['company_phone'] ?: '—') ?></dd>
                            <dt class="col-5 text-muted fw-normal">Vergi</dt><dd class="col-7"><?= kp_h(trim(($k['tax_office'] ?? '') . ' / ' . ($k['tax_number'] ?? ''), ' /') ?: '—') ?></dd>
                            <dt class="col-5 text-muted fw-normal">Sektör / Ölçek</dt><dd class="col-7"><?= kp_h(($k['industry'] ?: '—') . ' / ' . (['kucuk'=>'Küçük','orta'=>'Orta','buyuk'=>'Büyük'][$k['olcek'] ?? ''] ?? '—')) ?></dd>
                            <dt class="col-5 text-muted fw-normal">Kayıt kaynağı</dt><dd class="col-7"><?= kp_h($k['kaynak'] ?: '—') ?></dd>
                            <dt class="col-5 text-muted fw-normal">Temsilci</dt><dd class="col-7"><?= kp_h($k['temsilci'] ?: '—') ?></dd>
                            <dt class="col-5 text-muted fw-normal">Kayıt tarihi</dt><dd class="col-7"><?= $tarih($k['created_at'], 'd.m.Y') ?></dd>
                        </dl>
                    </div></div></div>
                    <div class="col-lg-6"><div class="card h-100"><div class="card-header"><h3 class="card-title fs-5">Son hareketler</h3>
                        <div class="card-toolbar"><a href="crm/tenant_panel.php?id=<?= $cid ?>&amp;sekme=zaman" class="btn btn-sm btn-light">Tümü</a></div></div>
                        <div class="card-body fs-7">
                        <?php
                        $son = $db->getRowsAssoc("SELECT i.tur, i.baslik, i.created_at, a.full_name FROM kurum_islem_kayitlari i LEFT JOIN yoneticiler a ON a.admin_id = i.admin_id WHERE i.customer_id = ? ORDER BY i.created_at DESC LIMIT 6", [$cid]);
                        if (!$son) { echo '<span class="text-muted">Henüz panelden yapılmış işlem yok.</span>'; }
                        foreach ($son as $s): ?>
                            <div class="d-flex justify-content-between border-bottom py-2"><span><?= kp_h($s['baslik']) ?><span class="text-muted"> · <?= kp_h($s['full_name'] ?: 'Sistem') ?></span></span><span class="text-muted text-nowrap ms-3"><?= $tarih($s['created_at']) ?></span></div>
                        <?php endforeach; ?>
                    </div></div></div>
                </div>

<?php // ============================ SAĞLIK ============================ ?>
<?php elseif ($sekme === 'saglik'): ?>
                <div class="card mb-5"><div class="card-header"><h3 class="card-title fs-5">Sağlık ölçümü</h3>
                    <div class="card-toolbar">
                        <form method="post" action="crm/tenant_islem.php" class="d-inline"><?= $csrf ?><input type="hidden" name="islem" value="saglik_yenile"><input type="hidden" name="customer_id" value="<?= $cid ?>">
                            <button type="submit" class="btn btn-sm btn-primary">Ölçümü yenile</button></form>
                    </div></div>
                    <div class="card-body">
                    <?php if (!$saglik): ?>
                        <p class="text-muted mb-0">Henüz ölçülmedi. “Ölçümü yenile” firmanın veritabanından kullanım verilerini okur (salt okunur).</p>
                    <?php elseif ($saglik['hata']): ?>
                        <div class="alert alert-danger mb-0">Ölçüm alınamadı: <?= kp_h($saglik['hata']) ?> <span class="text-muted">(<?= $tarih($saglik['hesaplandi_at']) ?>)</span></div>
                    <?php else:
                        $sk = kp_saglik_skoru($saglik);
                        $bilesenler = [['son_etkinlik', 'Son etkinliğin yakınlığı', 40], ['islem_hacmi', '30 günlük işlem hacmi', 25], ['aktif_kullanici', 'Aktif kullanıcı sayısı', 15], ['randevu', '30 günlük randevu', 20]]; ?>
                        <div class="row g-5">
                            <div class="col-lg-4">
                                <div class="fs-2hx fw-bold"><?= (int)$saglik['skor'] ?><span class="fs-4 text-muted"> / 100</span></div>
                                <div class="mb-3"><?= kp_seviye_rozet($saglik['seviye']) ?></div>
                                <div class="text-muted fs-8">Ölçüm: <?= $tarih($saglik['hesaplandi_at']) ?><br>Son etkinlik: <?= $tarih($saglik['son_etkinlik']) ?></div>
                            </div>
                            <div class="col-lg-8">
                                <?php foreach ($bilesenler as [$an, $ad, $max]): $p = (int)$sk['bilesen'][$an]; ?>
                                <div class="mb-3">
                                    <div class="d-flex justify-content-between fs-7"><span><?= kp_h($ad) ?></span><span class="text-muted"><?= $p ?> / <?= $max ?></span></div>
                                    <div class="progress h-6px"><div class="progress-bar bg-<?= $p / $max >= 0.7 ? 'success' : ($p / $max >= 0.35 ? 'warning' : 'danger') ?>" style="width: <?= (int)round($p / $max * 100) ?>%"></div></div>
                                </div>
                                <?php endforeach; ?>
                                <p class="text-muted fs-8 mb-0">70+ sağlıklı, 40-69 dikkat, 40 altı riskli. Kayıttan 14 günden az geçen firmalar “yeni” sayılır.</p>
                            </div>
                        </div>
                    <?php endif; ?>
                    </div>
                </div>

                <?php if ($saglik && !$saglik['hata']): ?>
                <div class="row g-4">
                    <?php foreach ([
                        ['Kullanıcı', (int)$saglik['kullanici_sayisi'], $kulLimit, (int)$saglik['aktif_kullanici'] . ' aktif'],
                        ['Şube', (int)$saglik['sube_sayisi'], $subeLimit, ''],
                        ['Müşteri kaydı', (int)$saglik['musteri_sayisi'], 0, 'Firmanın cari sayısı'],
                        ['Randevu (30 gün)', (int)$saglik['randevu_30g'], 0, ''],
                        ['İşlem günlüğü (30 gün)', (int)$saglik['etkinlik_30g'], 0, ''],
                        ['Veritabanı boyutu', $saglik['db_boyut_mb'] !== null ? number_format((float)$saglik['db_boyut_mb'], 2, ',', '.') . ' MB' : '—', 0, ''],
                    ] as [$ad, $deger, $limit, $alt]):
                        $yuzde = ($limit > 0 && is_int($deger)) ? min(100, (int)round($deger / $limit * 100)) : null; ?>
                    <div class="col-6 col-lg-4"><div class="card card-flush h-100"><div class="card-body p-4">
                        <div class="text-muted fs-8"><?= kp_h($ad) ?></div>
                        <div class="fs-3 fw-bold"><?= kp_h($deger) ?><?= $limit > 0 ? '<span class="fs-6 text-muted"> / ' . (int)$limit . '</span>' : '' ?></div>
                        <?php if ($yuzde !== null): ?><div class="progress h-6px mt-2"><div class="progress-bar bg-<?= $yuzde >= 100 ? 'danger' : ($yuzde >= 80 ? 'warning' : 'success') ?>" style="width: <?= $yuzde ?>%"></div></div><?php endif; ?>
                        <div class="text-muted fs-8 mt-1"><?= kp_h($alt) ?></div>
                    </div></div></div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>

<?php // ============================ ZAMAN ÇİZELGESİ ============================ ?>
<?php elseif ($sekme === 'zaman'):
    $olay = [];
    $ekle = static function (string $tur, string $baslik, ?string $ayrinti, ?string $zaman, ?string $kim = null) use (&$olay) {
        if ($zaman) { $olay[] = ['tur' => $tur, 'baslik' => $baslik, 'ayrinti' => $ayrinti, 'zaman' => $zaman, 'kim' => $kim]; }
    };
    $ekle('kayit', 'Firma kaydı oluşturuldu', null, $k['created_at']);
    foreach ($db->getRowsAssoc("SELECT i.tur, i.baslik, i.ayrinti, i.created_at, a.full_name FROM kurum_islem_kayitlari i LEFT JOIN yoneticiler a ON a.admin_id = i.admin_id WHERE i.customer_id = ? ORDER BY i.created_at DESC LIMIT 100", [$cid]) as $r) { $ekle($r['tur'], $r['baslik'], $r['ayrinti'], $r['created_at'], $r['full_name']); }
    foreach ($db->getRowsAssoc("SELECT n.note_text, n.is_urgent, n.created_at, a.full_name FROM kurum_notlari n LEFT JOIN yoneticiler a ON a.admin_id = n.admin_id WHERE n.customer_id = ? ORDER BY n.created_at DESC LIMIT 50", [$cid]) as $r) { $ekle('not', ($r['is_urgent'] ? 'Acil not' : 'Not'), mb_substr((string)$r['note_text'], 0, 300), $r['created_at'], $r['full_name']); }
    foreach ($db->getRowsAssoc("SELECT islem, ek_kullanici, ek_sube, tutar, created_at FROM ek_hak_hareketleri WHERE customer_id = ? ORDER BY created_at DESC LIMIT 50", [$cid]) as $r) { $ekle('ekhak', 'Ek hak ' . ($r['islem'] === 'ekle' ? 'eklendi' : 'azaltıldı') . ': ' . (int)$r['ek_kullanici'] . ' kullanıcı, ' . (int)$r['ek_sube'] . ' şube', $r['tutar'] > 0 ? 'Tutar: ' . $tl($r['tutar']) : null, $r['created_at']); }
    foreach ($db->getRowsAssoc("SELECT ticket_number, subject, status, created_at FROM destek_talepleri WHERE customer_id = ? AND del_status = 1 ORDER BY created_at DESC LIMIT 50", [$cid]) as $r) { $ekle('destek', 'Destek talebi ' . $r['ticket_number'], $r['subject'] . ' (' . $r['status'] . ')', $r['created_at']); }
    foreach ($db->getRowsAssoc("SELECT invoice_number, total_amount, status, issue_date FROM faturalar WHERE customer_id = ? ORDER BY issue_date DESC LIMIT 50", [$cid]) as $r) { $ekle('fatura', 'Fatura ' . $r['invoice_number'], $tl($r['total_amount']) . ' (' . $r['status'] . ')', $r['issue_date'] ? $r['issue_date'] . ' 00:00:00' : null); }
    foreach ($db->getRowsAssoc("SELECT plan_name, status, start_date, end_date FROM abonelikler WHERE customer_id = ? ORDER BY start_date DESC LIMIT 20", [$cid]) as $r) { $ekle('abonelik', 'Abonelik: ' . $r['plan_name'] . ' (' . $r['status'] . ')', ($r['start_date'] ?? '') . ' → ' . ($r['end_date'] ?? ''), $r['start_date'] ? $r['start_date'] . ' 00:00:00' : null); }
    usort($olay, static fn($a, $b) => strcmp($b['zaman'], $a['zaman']));
    $olay = array_slice($olay, 0, 150);
    $turAd = ['kayit' => ['Kayıt', 'primary'], 'durum' => ['Durum', 'danger'], 'deneme' => ['Deneme', 'info'], 'etiket' => ['Etiket', 'dark'], 'segment' => ['Segment', 'dark'], 'takip' => ['Takip', 'warning'], 'arsiv' => ['Arşiv', 'danger'], 'saglik' => ['Sağlık', 'success'], 'not' => ['Not', 'warning'], 'ekhak' => ['Ek hak', 'primary'], 'destek' => ['Destek', 'info'], 'fatura' => ['Fatura', 'success'], 'abonelik' => ['Abonelik', 'primary'], 'diger' => ['İşlem', 'dark']]; ?>
                <div class="card"><div class="card-header"><h3 class="card-title fs-5">Zaman çizelgesi <span class="text-muted fs-8 ms-2">son <?= count($olay) ?> olay: panel işlemleri, notlar, ek hak, destek, fatura, abonelik</span></h3></div>
                    <div class="card-body">
                    <?php foreach ($olay as $o): [$ad, $renk] = $turAd[$o['tur']] ?? $turAd['diger']; ?>
                        <div class="d-flex gap-4 border-bottom py-3">
                            <div class="w-125px text-muted fs-8 text-nowrap"><?= $tarih($o['zaman']) ?></div>
                            <div class="w-75px"><span class="badge badge-light-<?= $renk ?>"><?= $ad ?></span></div>
                            <div class="flex-grow-1"><div class="fw-semibold"><?= kp_h($o['baslik']) ?><?= $o['kim'] ? '<span class="text-muted fw-normal"> · ' . kp_h($o['kim']) . '</span>' : '' ?></div>
                                <?php if ($o['ayrinti']): ?><div class="text-muted fs-8"><?= kp_h($o['ayrinti']) ?></div><?php endif; ?></div>
                        </div>
                    <?php endforeach; ?>
                    </div>
                </div>

<?php // ============================ TAKİPLER ============================ ?>
<?php elseif ($sekme === 'takip'):
    $takipler = $db->getRowsAssoc("SELECT t.*, a.full_name FROM kurum_takipleri t LEFT JOIN yoneticiler a ON a.admin_id = t.admin_id WHERE t.customer_id = ? ORDER BY (t.durum = 'acik') DESC, t.vade_tarihi IS NULL, t.vade_tarihi ASC, t.created_at DESC LIMIT 200", [$cid]); ?>
                <div class="row g-5">
                    <div class="col-lg-4"><div class="card"><div class="card-header"><h3 class="card-title fs-5">Yeni takip</h3></div><div class="card-body">
                        <form method="post" action="crm/tenant_islem.php"><?= $csrf ?><input type="hidden" name="islem" value="takip_ekle"><input type="hidden" name="customer_id" value="<?= $cid ?>">
                            <div class="mb-3"><label class="form-label fs-7" for="t_baslik">Başlık</label><input id="t_baslik" name="baslik" maxlength="200" required class="form-control form-control-solid" placeholder="Örn. Yenileme görüşmesi yap"></div>
                            <div class="mb-3"><label class="form-label fs-7" for="t_vade">Vade tarihi</label><input id="t_vade" type="date" name="vade_tarihi" class="form-control form-control-solid"></div>
                            <div class="mb-4"><label class="form-label fs-7" for="t_acik">Açıklama (isteğe bağlı)</label><textarea id="t_acik" name="aciklama" maxlength="500" rows="3" class="form-control form-control-solid"></textarea></div>
                            <button class="btn btn-primary btn-sm" type="submit">Takibi ekle</button>
                        </form>
                    </div></div></div>
                    <div class="col-lg-8"><div class="card"><div class="card-header"><h3 class="card-title fs-5">Takipler</h3></div><div class="card-body">
                        <?php if (!$takipler): ?><span class="text-muted">Bu firma için takip yok.</span><?php endif; ?>
                        <?php foreach ($takipler as $t): $gecmis = $t['durum'] === 'acik' && $t['vade_tarihi'] && $t['vade_tarihi'] < date('Y-m-d'); ?>
                        <div class="d-flex justify-content-between align-items-start gap-3 border-bottom py-3">
                            <div>
                                <div class="fw-semibold <?= $t['durum'] === 'tamam' ? 'text-decoration-line-through text-muted' : '' ?>"><?= kp_h($t['baslik']) ?></div>
                                <?php if ($t['aciklama']): ?><div class="text-muted fs-8"><?= kp_h($t['aciklama']) ?></div><?php endif; ?>
                                <div class="fs-8 text-muted"><?= $t['vade_tarihi'] ? 'Vade: <span class="' . ($gecmis ? 'text-danger fw-bold' : '') . '">' . $tarih($t['vade_tarihi'], 'd.m.Y') . '</span> · ' : '' ?><?= kp_h($t['full_name'] ?: '—') ?> · <?= $tarih($t['created_at']) ?><?= $t['durum'] === 'tamam' ? ' · tamamlandı ' . $tarih($t['tamamlandi_at']) : '' ?></div>
                            </div>
                            <div class="d-flex gap-1 text-nowrap">
                                <?php if ($t['durum'] === 'acik'): ?>
                                <form method="post" action="crm/tenant_islem.php"><?= $csrf ?><input type="hidden" name="islem" value="takip_tamamla"><input type="hidden" name="customer_id" value="<?= $cid ?>"><input type="hidden" name="takip_id" value="<?= (int)$t['takip_id'] ?>"><button class="btn btn-sm btn-light-success" type="submit">Tamamla</button></form>
                                <?php endif; ?>
                                <form method="post" action="crm/tenant_islem.php" class="takip-sil"><?= $csrf ?><input type="hidden" name="islem" value="takip_sil"><input type="hidden" name="customer_id" value="<?= $cid ?>"><input type="hidden" name="takip_id" value="<?= (int)$t['takip_id'] ?>"><button class="btn btn-sm btn-light-danger" type="submit">Sil</button></form>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div></div></div>
                </div>

<?php // ============================ ETİKET & SEGMENT ============================ ?>
<?php elseif ($sekme === 'etiket'):
    $tum = $db->getRowsAssoc("SELECT etiket_id, ad, renk FROM kurum_etiketleri ORDER BY ad");
    $secili = array_map('intval', array_column($db->getRowsAssoc("SELECT etiket_id FROM kurum_etiket_baglari WHERE customer_id = ?", [$cid]), 'etiket_id'));
    $renkler = ['primary','success','warning','danger','info','dark']; ?>
                <div class="row g-5">
                    <div class="col-lg-6"><div class="card h-100"><div class="card-header"><h3 class="card-title fs-5">Etiketler</h3></div><div class="card-body">
                        <form method="post" action="crm/tenant_islem.php"><?= $csrf ?><input type="hidden" name="islem" value="etiket_kaydet"><input type="hidden" name="customer_id" value="<?= $cid ?>">
                            <div class="d-flex flex-wrap gap-3 mb-4">
                                <?php foreach ($tum as $e): ?>
                                <label class="form-check form-check-custom form-check-solid"><input class="form-check-input" type="checkbox" name="etiketler[]" value="<?= (int)$e['etiket_id'] ?>" <?= in_array((int)$e['etiket_id'], $secili, true) ? 'checked' : '' ?>><span class="form-check-label"><span class="badge badge-light-<?= kp_h(in_array($e['renk'], $renkler, true) ? $e['renk'] : 'primary') ?>"><?= kp_h($e['ad']) ?></span></span></label>
                                <?php endforeach; ?>
                                <?php if (!$tum): ?><span class="text-muted">Henüz etiket yok; sağdan oluşturun.</span><?php endif; ?>
                            </div>
                            <button class="btn btn-primary btn-sm" type="submit">Etiketleri kaydet</button>
                        </form>
                        <div class="separator my-5"></div>
                        <form method="post" action="crm/tenant_islem.php" class="row g-2 align-items-end"><?= $csrf ?><input type="hidden" name="islem" value="etiket_olustur"><input type="hidden" name="customer_id" value="<?= $cid ?>">
                            <div class="col-6"><label class="form-label fs-8 mb-1" for="e_ad">Yeni etiket</label><input id="e_ad" name="ad" maxlength="40" required class="form-control form-control-sm form-control-solid"></div>
                            <div class="col-4"><label class="form-label fs-8 mb-1" for="e_renk">Renk</label><select id="e_renk" name="renk" class="form-select form-select-sm form-select-solid"><?php foreach (['primary'=>'Mavi','success'=>'Yeşil','warning'=>'Sarı','danger'=>'Kırmızı','info'=>'Açık mavi','dark'=>'Gri'] as $v => $ad): ?><option value="<?= $v ?>"><?= $ad ?></option><?php endforeach; ?></select></div>
                            <div class="col-2"><button class="btn btn-light-primary btn-sm w-100" type="submit">Ekle</button></div>
                        </form>
                    </div></div></div>
                    <div class="col-lg-6"><div class="card h-100"><div class="card-header"><h3 class="card-title fs-5">Segment</h3></div><div class="card-body">
                        <form method="post" action="crm/tenant_islem.php"><?= $csrf ?><input type="hidden" name="islem" value="segment_kaydet"><input type="hidden" name="customer_id" value="<?= $cid ?>">
                            <div class="mb-3"><label class="form-label fs-7" for="s_olcek">Firma ölçeği</label>
                                <select id="s_olcek" name="olcek" class="form-select form-select-solid"><option value="">Belirtilmedi</option>
                                <?php foreach (['kucuk'=>'Küçük','orta'=>'Orta','buyuk'=>'Büyük'] as $v => $ad): ?><option value="<?= $v ?>" <?= ($k['olcek'] ?? '') === $v ? 'selected' : '' ?>><?= $ad ?></option><?php endforeach; ?></select></div>
                            <div class="mb-4"><label class="form-label fs-7" for="s_kaynak">Kayıt kaynağı</label><input id="s_kaynak" name="kaynak" maxlength="40" value="<?= kp_h($k['kaynak'] ?? '') ?>" list="kaynak_oneri" class="form-control form-control-solid" placeholder="web, referans, bayi, telefon…">
                                <datalist id="kaynak_oneri"><option value="web"><option value="referans"><option value="bayi"><option value="telefon"><option value="fuar"><option value="lead"></datalist></div>
                            <button class="btn btn-primary btn-sm" type="submit">Segmenti kaydet</button>
                        </form>
                    </div></div></div>
                </div>

<?php // ============================ VERİTABANI ============================ ?>
<?php elseif ($sekme === 'db'):
    $dbAdi = (string)($k['database_name'] ?? '');
    $dbGecerli = kp_db_adi_gecerli($dbAdi);
    $baglanti = ['ok' => false, 'ms' => null, 'hata' => null];
    $tablolar = []; $tabloSayisi = 0; $boyut = null; $harmanlama = null; $migrasyonlar = []; $migSayisi = null;
    if (!$dbGecerli) { $baglanti['hata'] = 'Veritabanı adı tanımsız veya geçersiz.'; }
    else {
        $t0 = microtime(true);
        try {
            $tdb = new Database($dbAdi);
            $baglanti['ok'] = ($tdb->getColumn("SELECT 1") == 1);
            $baglanti['ms'] = (int)round((microtime(true) - $t0) * 1000);
            if ($baglanti['ok']) {
                $migSayisi = $tdb->getColumn("SELECT COUNT(*) FROM schema_migrations");
                $migrasyonlar = $tdb->getRowsAssoc("SELECT versiyon, ad, tur FROM schema_migrations ORDER BY versiyon DESC LIMIT 5");
            } else { $baglanti['hata'] = 'Sorgu yanıt vermedi.'; }
        } catch (Throwable $e) {
            $baglanti['hata'] = 'Bağlanılamadı.';
            error_log('[tenant_panel] db testi customer_id=' . $cid . ': ' . $e->getMessage());
        }
        $tablolar = $db->getRowsAssoc("SELECT table_name AS ad, table_rows AS satir, ROUND((data_length + index_length) / 1048576, 2) AS mb
            FROM information_schema.tables WHERE table_schema = ? ORDER BY (data_length + index_length) DESC LIMIT 12", [$dbAdi]);
        $ozetDb = $db->getRowAssoc("SELECT COUNT(*) AS adet, ROUND(SUM(data_length + index_length) / 1048576, 2) AS mb FROM information_schema.tables WHERE table_schema = ?", [$dbAdi]);
        $tabloSayisi = (int)($ozetDb['adet'] ?? 0); $boyut = $ozetDb['mb'] ?? null;
        $harmanlama = $db->getColumn("SELECT default_collation_name FROM information_schema.schemata WHERE schema_name = ?", [$dbAdi]);
    } ?>
                <div class="row g-5">
                    <div class="col-lg-5"><div class="card h-100"><div class="card-header"><h3 class="card-title fs-5">Bağlantı</h3></div><div class="card-body fs-7">
                        <dl class="row mb-0">
                            <dt class="col-5 text-muted fw-normal">Veritabanı</dt><dd class="col-7"><code><?= kp_h($dbAdi ?: '—') ?></code></dd>
                            <dt class="col-5 text-muted fw-normal">Kullanıcı</dt><dd class="col-7"><code><?= kp_h($k['database_user'] ?: 'ortak hesap') ?></code></dd>
                            <dt class="col-5 text-muted fw-normal">Parola</dt><dd class="col-7">Kayıtlı <span class="text-muted">(güvenlik gereği gösterilmez)</span></dd>
                            <dt class="col-5 text-muted fw-normal">Bağlantı testi</dt><dd class="col-7"><?= $baglanti['ok'] ? '<span class="badge badge-light-success">Başarılı · ' . (int)$baglanti['ms'] . ' ms</span>' : '<span class="badge badge-light-danger">' . kp_h($baglanti['hata'] ?? 'Başarısız') . '</span>' ?></dd>
                            <dt class="col-5 text-muted fw-normal">Tablo sayısı</dt><dd class="col-7"><?= (int)$tabloSayisi ?></dd>
                            <dt class="col-5 text-muted fw-normal">Toplam boyut</dt><dd class="col-7"><?= $boyut !== null ? number_format((float)$boyut, 2, ',', '.') . ' MB' : '—' ?></dd>
                            <dt class="col-5 text-muted fw-normal">Harmanlama</dt><dd class="col-7"><?= kp_h($harmanlama ?: '—') ?></dd>
                            <dt class="col-5 text-muted fw-normal">Uygulanan migrasyon</dt><dd class="col-7"><?= $migSayisi !== null && $migSayisi !== false ? (int)$migSayisi : '<span class="text-muted">tablo yok</span>' ?></dd>
                        </dl>
                        <?php if ($migrasyonlar): ?><div class="mt-3 fs-8 text-muted">Son migrasyonlar:</div>
                            <?php foreach ($migrasyonlar as $m): ?><div class="fs-8"><code><?= kp_h($m['versiyon']) ?></code> <?= kp_h($m['ad']) ?> <span class="text-muted">(<?= kp_h($m['tur']) ?>)</span></div><?php endforeach; ?>
                        <?php endif; ?>
                    </div></div></div>
                    <div class="col-lg-7"><div class="card h-100"><div class="card-header"><h3 class="card-title fs-5">En büyük tablolar</h3></div><div class="card-body">
                        <div class="table-responsive"><table class="table table-row-dashed align-middle fs-7 mb-0">
                            <thead><tr class="text-muted fs-8 text-uppercase"><th>Tablo</th><th class="text-end">Satır (yaklaşık)</th><th class="text-end">Boyut</th></tr></thead>
                            <tbody>
                            <?php foreach ($tablolar as $tb): ?><tr><td><code><?= kp_h($tb['ad']) ?></code></td><td class="text-end"><?= number_format((int)$tb['satir'], 0, ',', '.') ?></td><td class="text-end"><?= number_format((float)$tb['mb'], 2, ',', '.') ?> MB</td></tr><?php endforeach; ?>
                            <?php if (!$tablolar): ?><tr><td colspan="3" class="text-muted">Tablo bilgisi okunamadı (yetki veya veritabanı yok).</td></tr><?php endif; ?>
                            </tbody></table></div>
                    </div></div></div>
                </div>
                <div class="card mt-5"><div class="card-body fs-7 text-muted">
                    <strong class="text-gray-800">Bu ekran salt okunurdur.</strong> Kiracı şema güncellemesi <code>prolyn/tools/migrate.php</code> (CLI) ile yapılır; yedek/geri yükleme bu paylaşımlı barındırmada panelden sunulmaz
                    (cPanel yedeği kullanın). Cloud Server’a geçişte buraya yedek alma ve ayrı veritabanı kullanıcısı yönetimi eklenebilir.
                </div></div>

<?php // ============================ OPERASYONLAR ============================ ?>
<?php elseif ($sekme === 'operasyon'): ?>
                <div class="row g-5">
                    <div class="col-lg-6"><div class="card h-100"><div class="card-header"><h3 class="card-title fs-5">Hesap durumu</h3></div><div class="card-body fs-7">
                        <p>Şu an: <span class="badge <?= $baslikDurum[0] ?>"><?= $baslikDurum[1] ?></span> <span class="text-muted ms-2">(kayıt durumu: <?= kp_h($k['status']) ?>)</span></p>
                        <?php if ($arsivde): ?>
                            <p class="text-muted">Arşivdeki firmanın verisi silinmemiştir. Arşivden çıkarılınca hesap <strong>askıda</strong> açılır; erişim için ayrıca Aktifleştir gerekir.</p>
                            <form method="post" action="crm/tenant_islem.php"><?= $csrf ?><input type="hidden" name="islem" value="arsiv_geri"><input type="hidden" name="customer_id" value="<?= $cid ?>"><button class="btn btn-light-primary btn-sm" type="submit">Arşivden çıkar</button></form>
                        <?php else: ?>
                            <div class="d-flex flex-wrap gap-2">
                                <?php if ($k['status'] !== 'active'): ?>
                                <form method="post" action="crm/tenant_islem.php"><?= $csrf ?><input type="hidden" name="islem" value="aktif_et"><input type="hidden" name="customer_id" value="<?= $cid ?>"><button class="btn btn-success btn-sm" type="submit">Hesabı aktifleştir</button></form>
                                <?php endif; ?>
                                <?php if ($k['status'] !== 'suspended'): ?>
                                <a href="crm/tenant_onay.php?id=<?= $cid ?>&amp;islem=askiya_al" class="btn btn-light-danger btn-sm">Askıya al…</a>
                                <?php endif; ?>
                            </div>
                            <p class="text-muted fs-8 mt-3 mb-0">Askıya alma yeni girişleri engeller; açık oturumlar bir süre devam edebilir. Veri silinmez.</p>
                        <?php endif; ?>
                    </div></div></div>

                    <div class="col-lg-6"><div class="card h-100"><div class="card-header"><h3 class="card-title fs-5">Deneme süresi</h3></div><div class="card-body fs-7">
                        <?php if (!$deneme): ?>
                            <p class="text-muted mb-0">Firma sözleşmeli; deneme uzatma uygulanmaz. Sözleşme/paket işlemleri için “Paket / Sözleşme” ve “Ek Hak” düğmelerini kullanın.</p>
                        <?php else: ?>
                            <p>Deneme bitişi: <strong><?= $tarih($k['trial_end_date'], 'd.m.Y') ?></strong> <?= $kalan !== null ? '(' . ($kalan < 0 ? abs($kalan) . ' gün önce bitti' : $kalan . ' gün kaldı') . ')' : '' ?></p>
                            <form method="post" action="crm/tenant_islem.php" class="d-flex gap-2 align-items-end"><?= $csrf ?><input type="hidden" name="islem" value="deneme_uzat"><input type="hidden" name="customer_id" value="<?= $cid ?>">
                                <div><label class="form-label fs-8 mb-1" for="d_gun">Uzatılacak gün (1-60)</label><input id="d_gun" type="number" name="gun" min="1" max="60" value="7" required class="form-control form-control-sm form-control-solid w-125px"></div>
                                <button class="btn btn-primary btn-sm" type="submit">Uzat</button>
                            </form>
                            <p class="text-muted fs-8 mt-3 mb-0">Süre geçmişse bugünden, geçmemişse mevcut bitişten itibaren uzar. İşlem kayda geçer.</p>
                        <?php endif; ?>
                    </div></div></div>

                    <div class="col-lg-6"><div class="card h-100"><div class="card-header"><h3 class="card-title fs-5">Kısayollar</h3></div><div class="card-body fs-7 d-flex flex-column gap-2">
                        <a href="crm/tenant_detail.php?id=<?= $cid ?>&amp;tab=users">Firma kullanıcıları ve şifre sıfırlama</a>
                        <a href="crm/ek_hak.php?id=<?= $cid ?>">Ek kullanıcı / şube satışı</a>
                        <a href="crm/tenant_detail.php?id=<?= $cid ?>&amp;tab=info">Paket değiştir / deneme → sözleşme</a>
                        <a href="crm/subscriptions.php">Abonelik listesi</a>
                        <a href="crm/tickets.php">Destek talepleri</a>
                    </div></div></div>

                    <?php if (!$arsivde): ?>
                    <div class="col-lg-6"><div class="card h-100 border border-danger border-dashed"><div class="card-header"><h3 class="card-title fs-5 text-danger">Arşivle</h3></div><div class="card-body fs-7">
                        <p class="text-muted">Firma listeden kalkar ve hesap kapanır. <strong>Veri ve kiracı veritabanı silinmez</strong>; arşivden geri alınabilir. KVKK kapsamında kalıcı silme ayrı, bilinçli bir süreçtir ve panelden yapılmaz.</p>
                        <a href="crm/tenant_onay.php?id=<?= $cid ?>&amp;islem=arsivle" class="btn btn-light-danger btn-sm">Arşivle…</a>
                    </div></div></div>
                    <?php endif; ?>
                </div>
<?php endif; ?>

            </div>
        </div>
    </div>
</div>

<?php require_once '../config/footer.php'; ?>
<script>
// Takip silme: modal yerine SweetAlert onayı (sayfa içi, form gönderiminden önce)
document.querySelectorAll('form.takip-sil').forEach(function (f) {
    f.addEventListener('submit', function (e) {
        if (f.dataset.onayli === '1' || !window.Swal) { return; }
        e.preventDefault();
        Swal.fire({ icon: 'warning', title: 'Takip silinsin mi?', text: 'Bu işlem geri alınamaz.', showCancelButton: true, confirmButtonText: 'Evet, sil', cancelButtonText: 'Vazgeç' })
            .then(function (r) { if (r.isConfirmed) { f.dataset.onayli = '1'; f.submit(); } });
    });
});
</script>
