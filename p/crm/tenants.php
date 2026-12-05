<?php

// Bitiş tarihine göre kalan gün rozeti (tarih bugünse "Bugün bitiyor", geçmişse "N gün geçti")
if (!function_exists('kalan_gun_rozet')) {
    function kalan_gun_rozet(?string $tarih): string
    {
        if (empty($tarih) || $tarih === '0000-00-00') { return ''; }
        $bitis = strtotime($tarih);
        if ($bitis === false) { return ''; }
        $fark = (int)floor(($bitis - strtotime(date('Y-m-d'))) / 86400);
        if ($fark < 0)       { $sinif = 'badge-light-danger';  $metin = abs($fark) . ' gün geçti'; }
        elseif ($fark === 0) { $sinif = 'badge-light-danger';  $metin = 'Bugün bitiyor'; }
        elseif ($fark <= 7)  { $sinif = 'badge-light-danger';  $metin = $fark . ' gün kaldı'; }
        elseif ($fark <= 30) { $sinif = 'badge-light-warning'; $metin = $fark . ' gün kaldı'; }
        else                 { $sinif = 'badge-light-success'; $metin = $fark . ' gün kaldı'; }
        return '<span class="badge ' . $sinif . ' fs-8" style="width:fit-content;" title="Bitiş: ' . date('d.m.Y', $bitis) . '">' . $metin . '</span>';
    }
}
/**
 * Prolyn Admin Panel - Müşteri Firmalar (gelişmiş liste)
 * Prolyn/p/crm/tenants.php
 *
 * Sunucu tarafı arama / filtre / sıralama / sayfalama; sağlık özeti kurum_saglik_ozeti'nden okunur
 * (liste açılırken kiracı veritabanlarına bağlanılmaz). Toplu işlemler ve CSV (tenants_export.php) aynı filtreleri kullanır.
 * Yazma işlemleri crm/tenant_islem.php'de (CSRF + yetki + işlem kaydı). Burada POST işleyicisi YOK.
 */

require_once '../config/header.php';
Auth::requireModule('manage_tenants');
require_once '../functions/kurum_panel.php';

$f = kp_filtre_kur($_GET);
$adetSecenek = [25, 50, 100];
$adetIstenen = (int)($_GET['adet'] ?? 25);
$adet  = in_array($adetIstenen, $adetSecenek, true) ? $adetIstenen : 25;
$sayfa = max(1, (int)($_GET['sayfa'] ?? 1));
$bitisSql = kp_bitis_sql();

$AKISSQL = "FROM kurumlar k
    LEFT JOIN kurum_saglik_ozeti s ON s.customer_id = k.customer_id
    LEFT JOIN yoneticiler y ON k.account_manager_id = y.admin_id";

require_once '../config/sidebar.php';

// ---- Özet kartlar (arşivsiz firmalar) ----
$oz = $db->getRowAssoc("SELECT COUNT(*) AS toplam,
        COALESCE(SUM(k.status = 'active' AND ($bitisSql IS NULL OR $bitisSql >= CURDATE())), 0) AS aktif,
        COALESCE(SUM(NOT (k.sozlesme_bitis_tarihi > '1000-01-01') AND k.trial_end_date > '1000-01-01'), 0) AS deneme,
        COALESCE(SUM($bitisSql >= CURDATE() AND $bitisSql <= (CURDATE() + INTERVAL 30 DAY)), 0) AS bitecek,
        COALESCE(SUM(k.status = 'suspended'), 0) AS askida,
        COALESCE(SUM(s.seviye = 'riskli'), 0) AS riskli
    FROM kurumlar k LEFT JOIN kurum_saglik_ozeti s ON s.customer_id = k.customer_id WHERE k.deleted_at IS NULL") ?: [];
$vadeGecen = (int)$db->getColumn("SELECT COUNT(*) FROM kurum_takipleri WHERE durum = 'acik' AND vade_tarihi < CURDATE()");

// ---- Liste ----
$toplam = (int)$db->getColumn("SELECT COUNT(*) $AKISSQL WHERE {$f['where']}", $f['params']);
$sayfaSayisi = max(1, (int)ceil($toplam / $adet));
$sayfa = min($sayfa, $sayfaSayisi);
$ofset = ($sayfa - 1) * $adet;

$tenants = $db->getRowsAssoc("SELECT k.*, y.full_name AS account_manager_name, $bitisSql AS bitis,
        s.skor, s.seviye, s.son_etkinlik, s.kullanici_sayisi, s.aktif_kullanici, s.sube_sayisi, s.hesaplandi_at, s.hata AS saglik_hata,
        (SELECT COUNT(*) FROM kurum_takipleri t WHERE t.customer_id = k.customer_id AND t.durum = 'acik') AS acik_takip,
        (SELECT po.max_total_users + COALESCE(a.ek_kullanici, 0) FROM abonelikler a JOIN paket_ozellikleri po ON po.plan_name = a.plan_name
            WHERE a.customer_id = k.customer_id AND a.status = 'active' ORDER BY a.subscription_id DESC LIMIT 1) AS kul_limit,
        (SELECT po.max_branches + COALESCE(a.ek_sube, 0) FROM abonelikler a JOIN paket_ozellikleri po ON po.plan_name = a.plan_name
            WHERE a.customer_id = k.customer_id AND a.status = 'active' ORDER BY a.subscription_id DESC LIMIT 1) AS sube_limit
    $AKISSQL WHERE {$f['where']} ORDER BY {$f['order']} LIMIT " . (int)$adet . " OFFSET " . (int)$ofset, $f['params']);

// Etiketler (sayfadaki firmalar için tek sorgu)
$etiketleri = [];
if ($tenants) {
    $ids = array_map('intval', array_column($tenants, 'customer_id'));
    $ph = implode(',', array_fill(0, count($ids), '?'));
    foreach ($db->getRowsAssoc("SELECT eb.customer_id, e.etiket_id, e.ad, e.renk FROM kurum_etiket_baglari eb
            JOIN kurum_etiketleri e ON e.etiket_id = eb.etiket_id WHERE eb.customer_id IN ($ph) ORDER BY e.ad", $ids) as $e) {
        $etiketleri[(int)$e['customer_id']][] = $e;
    }
}

// Süzgeç seçenekleri
$tumEtiketler = $db->getRowsAssoc("SELECT etiket_id, ad, renk FROM kurum_etiketleri ORDER BY ad");
$yoneticiler  = $db->getRowsAssoc("SELECT admin_id, full_name FROM yoneticiler ORDER BY full_name");
$paketler     = $db->getRowsAssoc("SELECT DISTINCT musteri_paketi FROM kurumlar WHERE deleted_at IS NULL AND musteri_paketi IS NOT NULL AND musteri_paketi <> '' ORDER BY musteri_paketi");
$kayitliFiltreler = $db->getRowsAssoc("SELECT filtre_id, ad, sorgu FROM kayitli_filtreler WHERE admin_id = ? ORDER BY ad", [(int)($_SESSION['admin_id'] ?? 0)]);

// Bağlantı kurucu: mevcut süzgeçleri koruyarak parametre değiştirir
$bag = static function (array $ekle = [], array $sil = []) use ($f, $adet): string {
    $q = array_merge($f['norm'], $adet !== 25 ? ['adet' => $adet] : [], $ekle);
    foreach ($sil as $s) { unset($q[$s]); }
    return 'crm/tenants.php' . ($q ? '?' . http_build_query($q) : '');
};
$mevcutSorgu = http_build_query($f['norm']);
$flash = $_SESSION['kp_flash'] ?? null; unset($_SESSION['kp_flash']);
$csrf = csrfTokenField();
$etiketRenk = ['primary','success','warning','danger','info','dark'];
?>

<div class="app-main flex-column flex-row-fluid" id="kt_app_main">
    <div class="d-flex flex-column flex-column-fluid">
        <div id="kt_app_toolbar" class="app-toolbar py-3 py-lg-6">
            <div id="kt_app_toolbar_container" class="app-container container-fluid d-flex flex-stack">
                <div class="page-title d-flex flex-column justify-content-center flex-wrap me-3">
                    <h1 class="page-heading d-flex text-dark fw-bold fs-3 flex-column justify-content-center my-0">Müşteri Firmalar</h1>
                    <ul class="breadcrumb breadcrumb-separatorless fw-semibold fs-7 my-0 pt-1">
                        <li class="breadcrumb-item text-muted"><a href="index.php" class="text-muted text-hover-primary">Ana Sayfa</a></li>
                        <li class="breadcrumb-item"><span class="bullet bg-gray-400 w-5px h-2px"></span></li>
                        <li class="breadcrumb-item text-dark">Firma Listesi</li>
                    </ul>
                </div>
                <div class="d-flex align-items-center gap-2 gap-lg-3">
                    <a href="crm/tenants_export.php<?= $f['norm'] ? '?' . kp_h(http_build_query($f['norm'])) : '' ?>" class="btn btn-sm btn-light-primary">CSV İndir</a>
                    <a href="crm/tenant_form.php" class="btn btn-sm fw-bold btn-primary"><i class="ki-duotone ki-plus fs-2"></i> Yeni Kurum Ekle</a>
                </div>
            </div>
        </div>

        <div id="kt_app_content" class="app-content flex-column-fluid">
            <div id="kt_app_content_container" class="app-container container-fluid">

                <?php if (isset($_GET['success'])): ?>
                <div class="alert alert-success p-4 mb-5">Kurum bilgileri başarıyla kaydedildi.</div>
                <?php endif; ?>
                <?php if ($flash): ?>
                <div class="alert alert-<?= $flash['tur'] === 'hata' ? 'danger' : 'success' ?> p-4 mb-5"><?= kp_h($flash['mesaj']) ?></div>
                <?php endif; ?>

                <!-- Özet kartlar: tıklayınca ilgili süzgeci uygular -->
                <div class="row g-3 mb-5">
                    <?php
                    $kartlar = [
                        ['Toplam firma', $oz['toplam'] ?? 0, $bag([], ['durum','bitis','seviye','takip','arsiv','sayfa']), 'text-gray-800'],
                        ['Aktif', $oz['aktif'] ?? 0, $bag(['durum' => 'aktif'], ['bitis','seviye','takip','arsiv','sayfa']), 'text-success'],
                        ['Deneme', $oz['deneme'] ?? 0, $bag(['durum' => 'deneme'], ['bitis','seviye','takip','arsiv','sayfa']), 'text-info'],
                        ['30 gün içinde bitecek', $oz['bitecek'] ?? 0, $bag(['bitis' => '30'], ['durum','seviye','takip','arsiv','sayfa']), 'text-warning'],
                        ['Askıda', $oz['askida'] ?? 0, $bag(['durum' => 'askida'], ['bitis','seviye','takip','arsiv','sayfa']), 'text-danger'],
                        ['Riskli (sağlık)', $oz['riskli'] ?? 0, $bag(['seviye' => 'riskli'], ['durum','bitis','takip','arsiv','sayfa']), 'text-danger'],
                        ['Vadesi geçen takip', $vadeGecen, $bag(['takip' => '1'], ['durum','bitis','seviye','arsiv','sayfa']), 'text-danger'],
                    ];
                    foreach ($kartlar as [$ad, $sayi, $url, $renk]): ?>
                    <div class="col-6 col-md-4 col-xl">
                        <a href="<?= kp_h($url) ?>" class="card card-flush h-100 text-decoration-none">
                            <div class="card-body p-4">
                                <div class="fs-2x fw-bold <?= $renk ?>"><?= (int)$sayi ?></div>
                                <div class="text-muted fs-7"><?= kp_h($ad) ?></div>
                            </div>
                        </a>
                    </div>
                    <?php endforeach; ?>
                </div>

                <!-- Süzgeçler -->
                <div class="card shadow-sm mb-5">
                    <div class="card-body p-5">
                        <form method="get" action="crm/tenants.php" class="row g-3 align-items-end">
                            <div class="col-12 col-md-4">
                                <label class="form-label fs-7 mb-1" for="f_q">Ara</label>
                                <input type="text" id="f_q" name="q" value="<?= kp_h($f['norm']['q'] ?? '') ?>" class="form-control form-control-solid" placeholder="Firma, yetkili, e-posta, telefon, vergi no, kod…">
                            </div>
                            <div class="col-6 col-md-2">
                                <label class="form-label fs-7 mb-1" for="f_durum">Durum</label>
                                <select id="f_durum" name="durum" class="form-select form-select-solid">
                                    <option value="">Tümü</option>
                                    <?php foreach (['aktif'=>'Aktif','deneme'=>'Deneme','sozlesmeli'=>'Sözleşmeli','askida'=>'Askıda','pasif'=>'Pasif','bitmis'=>'Süresi dolmuş'] as $v => $ad): ?>
                                    <option value="<?= $v ?>" <?= ($f['norm']['durum'] ?? '') === $v ? 'selected' : '' ?>><?= $ad ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-6 col-md-2">
                                <label class="form-label fs-7 mb-1" for="f_paket">Paket</label>
                                <select id="f_paket" name="paket" class="form-select form-select-solid">
                                    <option value="">Tümü</option>
                                    <?php foreach ($paketler as $p): ?>
                                    <option value="<?= kp_h($p['musteri_paketi']) ?>" <?= ($f['norm']['paket'] ?? '') === $p['musteri_paketi'] ? 'selected' : '' ?>><?= kp_h($p['musteri_paketi']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-6 col-md-2">
                                <label class="form-label fs-7 mb-1" for="f_seviye">Sağlık</label>
                                <select id="f_seviye" name="seviye" class="form-select form-select-solid">
                                    <option value="">Tümü</option>
                                    <?php foreach (['saglikli'=>'Sağlıklı','dikkat'=>'Dikkat','riskli'=>'Riskli','yeni'=>'Yeni','bilinmiyor'=>'Ölçülmedi'] as $v => $ad): ?>
                                    <option value="<?= $v ?>" <?= ($f['norm']['seviye'] ?? '') === $v ? 'selected' : '' ?>><?= $ad ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-6 col-md-2">
                                <label class="form-label fs-7 mb-1" for="f_yonetici">Temsilci</label>
                                <select id="f_yonetici" name="yonetici" class="form-select form-select-solid">
                                    <option value="">Tümü</option>
                                    <?php foreach ($yoneticiler as $y): ?>
                                    <option value="<?= (int)$y['admin_id'] ?>" <?= ($f['norm']['yonetici'] ?? '') === (string)$y['admin_id'] ? 'selected' : '' ?>><?= kp_h($y['full_name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-6 col-md-2">
                                <label class="form-label fs-7 mb-1" for="f_etiket">Etiket</label>
                                <select id="f_etiket" name="etiket" class="form-select form-select-solid">
                                    <option value="">Tümü</option>
                                    <?php foreach ($tumEtiketler as $e): ?>
                                    <option value="<?= (int)$e['etiket_id'] ?>" <?= ($f['norm']['etiket'] ?? '') === (string)$e['etiket_id'] ? 'selected' : '' ?>><?= kp_h($e['ad']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-6 col-md-2">
                                <label class="form-label fs-7 mb-1" for="f_olcek">Ölçek</label>
                                <select id="f_olcek" name="olcek" class="form-select form-select-solid">
                                    <option value="">Tümü</option>
                                    <?php foreach (['kucuk'=>'Küçük','orta'=>'Orta','buyuk'=>'Büyük'] as $v => $ad): ?>
                                    <option value="<?= $v ?>" <?= ($f['norm']['olcek'] ?? '') === $v ? 'selected' : '' ?>><?= $ad ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-6 col-md-2">
                                <label class="form-label fs-7 mb-1" for="f_sira">Sıralama</label>
                                <select id="f_sira" name="sira" class="form-select form-select-solid">
                                    <?php foreach (['yeni'=>'En yeni kayıt','eski'=>'En eski kayıt','ad'=>'Ad (A-Z)','bitis'=>'Bitiş (yakın önce)','skor_az'=>'Sağlık (düşük önce)','skor_cok'=>'Sağlık (yüksek önce)','etkinlik'=>'Son etkinlik'] as $v => $ad): ?>
                                    <option value="<?= $v ?>" <?= ($f['norm']['sira'] ?? 'yeni') === $v ? 'selected' : '' ?>><?= $ad ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-6 col-md-2">
                                <label class="form-label fs-7 mb-1" for="f_adet">Satır</label>
                                <select id="f_adet" name="adet" class="form-select form-select-solid">
                                    <?php foreach ($adetSecenek as $a): ?><option value="<?= $a ?>" <?= $adet === $a ? 'selected' : '' ?>><?= $a ?></option><?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-12 col-md-4 d-flex align-items-center gap-4">
                                <label class="form-check form-check-custom form-check-solid"><input class="form-check-input" type="checkbox" name="takip" value="1" <?= isset($f['norm']['takip']) ? 'checked' : '' ?>><span class="form-check-label fs-7">Açık takibi olan</span></label>
                                <label class="form-check form-check-custom form-check-solid"><input class="form-check-input" type="checkbox" name="arsiv" value="1" <?= isset($f['norm']['arsiv']) ? 'checked' : '' ?>><span class="form-check-label fs-7">Arşiv</span></label>
                            </div>
                            <div class="col-12 col-md-auto ms-md-auto d-flex gap-2">
                                <button type="submit" class="btn btn-primary btn-sm">Filtrele</button>
                                <a href="crm/tenants.php" class="btn btn-light btn-sm">Temizle</a>
                            </div>
                        </form>

                        <div class="separator my-4"></div>
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <span class="text-muted fs-8 me-2">Kayıtlı filtreler:</span>
                            <?php if (!$kayitliFiltreler): ?><span class="text-muted fs-8">yok</span><?php endif; ?>
                            <?php foreach ($kayitliFiltreler as $kf): ?>
                                <span class="d-inline-flex align-items-center me-2">
                                    <a href="crm/tenants.php?<?= kp_h($kf['sorgu']) ?>" class="badge badge-light-primary me-1"><?= kp_h($kf['ad']) ?></a>
                                    <button type="submit" form="filtre_sil_<?= (int)$kf['filtre_id'] ?>" class="btn btn-icon btn-sm p-0 w-20px h-20px text-muted" title="Kayıtlı filtreyi sil" aria-label="Kayıtlı filtreyi sil: <?= kp_h($kf['ad']) ?>">×</button>
                                </span>
                            <?php endforeach; ?>
                            <?php if ($mevcutSorgu !== ''): ?>
                                <span class="d-inline-flex align-items-center gap-2 ms-auto">
                                    <input type="text" name="ad" form="filtre_kaydet_form" maxlength="60" required class="form-control form-control-sm form-control-solid w-175px" placeholder="Bu filtreye ad ver" aria-label="Filtre adı">
                                    <button type="submit" form="filtre_kaydet_form" class="btn btn-sm btn-light-primary">Kaydet</button>
                                </span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Kayıtlı filtre formları (iç içe form olmaması için ayrı, form= ile bağlı) -->
                <?php foreach ($kayitliFiltreler as $kf): ?>
                <form method="post" action="crm/tenant_islem.php" id="filtre_sil_<?= (int)$kf['filtre_id'] ?>" class="d-none">
                    <?= $csrf ?><input type="hidden" name="islem" value="filtre_sil"><input type="hidden" name="filtre_id" value="<?= (int)$kf['filtre_id'] ?>">
                </form>
                <?php endforeach; ?>
                <?php if ($mevcutSorgu !== ''): ?>
                <form method="post" action="crm/tenant_islem.php" id="filtre_kaydet_form" class="d-none">
                    <?= $csrf ?><input type="hidden" name="islem" value="filtre_kaydet"><input type="hidden" name="sorgu" value="<?= kp_h($mevcutSorgu) ?>">
                </form>
                <?php endif; ?>

                <!-- Liste + toplu işlem -->
                <form method="post" action="crm/tenant_islem.php" id="toplu_form">
                <?= $csrf ?>
                <input type="hidden" name="islem" value="toplu">
                <input type="hidden" name="geri" value="<?= kp_h($bag()) ?>">
                <div class="card shadow-sm">
                    <div class="card-header border-0 pt-5">
                        <div class="card-title fs-6 text-muted"><?= (int)$toplam ?> firma<?= isset($f['norm']['arsiv']) ? ' (arşiv)' : '' ?></div>
                        <div class="card-toolbar d-flex flex-wrap gap-2 align-items-center">
                            <select name="toplu_islem" class="form-select form-select-sm form-select-solid w-200px" id="toplu_islem" required aria-label="Toplu işlem">
                                <option value="">Seçililere uygula…</option>
                                <option value="etiket_ekle">Etiket ekle</option>
                                <option value="etiket_kaldir">Etiket kaldır</option>
                                <option value="yonetici_ata">Temsilci ata</option>
                                <option value="saglik_yenile">Sağlık ölçümünü yenile (en çok 15)</option>
                            </select>
                            <select name="etiket_id" class="form-select form-select-sm form-select-solid w-150px d-none" id="toplu_etiket" aria-label="Etiket">
                                <?php foreach ($tumEtiketler as $e): ?><option value="<?= (int)$e['etiket_id'] ?>"><?= kp_h($e['ad']) ?></option><?php endforeach; ?>
                            </select>
                            <select name="yonetici_id" class="form-select form-select-sm form-select-solid w-175px d-none" id="toplu_yonetici" aria-label="Temsilci">
                                <?php foreach ($yoneticiler as $y): ?><option value="<?= (int)$y['admin_id'] ?>"><?= kp_h($y['full_name']) ?></option><?php endforeach; ?>
                            </select>
                            <button type="submit" class="btn btn-sm btn-primary">Uygula</button>
                        </div>
                    </div>
                    <div class="card-body pt-0">
                        <div class="table-responsive">
                            <table class="table align-middle table-row-dashed fs-6 gy-4" id="kt_tenants_table">
                                <thead>
                                    <tr class="text-start text-gray-400 fw-bold fs-7 text-uppercase gs-0">
                                        <th class="w-30px"><input type="checkbox" class="form-check-input" id="hepsini_sec" aria-label="Tümünü seç"></th>
                                        <th>Firma</th>
                                        <th>Yetkili</th>
                                        <th>Paket &amp; Kullanım</th>
                                        <th>Durum</th>
                                        <th>Bitiş</th>
                                        <th>Sağlık</th>
                                        <th class="text-end">İşlemler</th>
                                    </tr>
                                </thead>
                                <tbody class="fw-semibold text-gray-600">
                                <?php if (!$tenants): ?>
                                    <tr><td colspan="8" class="text-center text-muted py-6">Süzgece uyan firma bulunamadı.</td></tr>
                                <?php endif; ?>
                                <?php foreach ($tenants as $t):
                                    $cid = (int)$t['customer_id'];
                                    $deneme = !kp_tarih_dolu($t['sozlesme_bitis_tarihi'] ?? null) && kp_tarih_dolu($t['trial_end_date'] ?? null);
                                    $kalan = kp_kalan_gun($t['bitis']);
                                    $bitmis = $kalan !== null && $kalan < 0;
                                    if ($t['status'] === 'suspended') { $dBadge = 'badge-light-danger'; $dAd = 'Askıda'; }
                                    elseif ($t['status'] === 'passive') { $dBadge = 'badge-light-warning'; $dAd = 'Pasif'; }
                                    elseif ($bitmis) { $dBadge = 'badge-light-danger'; $dAd = $deneme ? 'Deneme bitti' : 'Süresi doldu'; }
                                    elseif ($deneme) { $dBadge = 'badge-light-info'; $dAd = 'Deneme'; }
                                    else { $dBadge = 'badge-light-success'; $dAd = 'Aktif'; }
                                    $kLim = (int)($t['kul_limit'] ?? 0); $sLim = (int)($t['sube_limit'] ?? 0);
                                    $kDolu = $kLim > 0 && (int)$t['kullanici_sayisi'] >= $kLim;
                                ?>
                                <tr>
                                    <td><input type="checkbox" class="form-check-input satir-sec" name="secili[]" value="<?= $cid ?>" aria-label="<?= kp_h($t['company_name']) ?> seç"></td>
                                    <td>
                                        <div class="d-flex align-items-center">
                                            <div class="symbol symbol-40px me-3">
                                                <?php if (!empty($t['logo_url'])): ?><img src="<?= kp_h($t['logo_url']) ?>" alt="">
                                                <?php else: ?><span class="symbol-label bg-light-primary text-primary fw-bold"><?= kp_h(mb_substr((string)$t['company_name'], 0, 1)) ?></span><?php endif; ?>
                                            </div>
                                            <div class="d-flex flex-column">
                                                <a href="crm/tenant_panel.php?id=<?= $cid ?>" class="text-gray-800 text-hover-primary fw-bold fs-5"><?= kp_h($t['company_name']) ?></a>
                                                <span class="text-muted fs-8"><?= kp_h($t['customer_code'] ?: ('#' . $cid)) ?><?= !empty($t['industry']) ? ' · ' . kp_h($t['industry']) : '' ?><?= !empty($t['olcek']) ? ' · ' . kp_h(['kucuk'=>'Küçük','orta'=>'Orta','buyuk'=>'Büyük'][$t['olcek']] ?? '') : '' ?></span>
                                                <?php if (!empty($etiketleri[$cid])): ?>
                                                <span class="mt-1"><?php foreach ($etiketleri[$cid] as $e): ?><a href="<?= kp_h($bag(['etiket' => $e['etiket_id']], ['sayfa'])) ?>" class="badge badge-light-<?= kp_h(in_array($e['renk'], $etiketRenk, true) ? $e['renk'] : 'primary') ?> me-1"><?= kp_h($e['ad']) ?></a><?php endforeach; ?></span>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="d-flex flex-column">
                                            <span class="text-gray-800 fw-bold"><?= kp_h($t['contact_person'] ?: 'Yetkili belirtilmedi') ?></span>
                                            <span class="text-muted fs-8"><?= kp_h($t['company_email']) ?></span>
                                            <span class="text-muted fs-8"><?= kp_h($t['company_phone']) ?></span>
                                            <?php if (!empty($t['account_manager_name'])): ?><span class="text-primary fs-8">MT: <?= kp_h($t['account_manager_name']) ?></span><?php endif; ?>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="d-flex flex-column">
                                            <span class="text-primary fs-8 fw-bold"><?= kp_h($t['musteri_paketi'] ?: ($deneme ? 'Deneme' : 'Belirtilmedi')) ?></span>
                                            <?php if ($t['hesaplandi_at'] && !$t['saglik_hata']): ?>
                                            <span class="fs-8 <?= $kDolu ? 'text-danger fw-bold' : 'text-gray-700' ?>" title="Kullanıcı / limit"><?= (int)$t['kullanici_sayisi'] ?><?= $kLim > 0 ? ' / ' . $kLim : '' ?> kullanıcı<?= $kDolu ? ' (dolu)' : '' ?></span>
                                            <span class="fs-8 text-gray-700" title="Şube / limit"><?= (int)$t['sube_sayisi'] ?><?= $sLim > 0 ? ' / ' . $sLim : '' ?> şube</span>
                                            <?php else: ?><span class="text-muted fs-8">Kullanım ölçülmedi</span><?php endif; ?>
                                        </div>
                                    </td>
                                    <td><span class="badge <?= $dBadge ?>"><?= $dAd ?></span>
                                        <?php if ((int)$t['acik_takip'] > 0): ?><a href="crm/tenant_panel.php?id=<?= $cid ?>&amp;sekme=takip" class="badge badge-light-warning ms-1" title="Açık takip"><?= (int)$t['acik_takip'] ?> takip</a><?php endif; ?></td>
                                    <td><?php $r = kalan_gun_rozet($t['bitis']); echo $r !== '' ? $r : '<span class="text-muted fs-8">-</span>'; ?></td>
                                    <td>
                                        <?php if ($t['hesaplandi_at']): ?>
                                            <?= $t['saglik_hata'] ? '<span class="badge badge-light-danger" title="' . kp_h($t['saglik_hata']) . '">Hata</span>' : kp_seviye_rozet($t['seviye'], $t['skor']) ?>
                                            <div class="text-muted fs-9 mt-1"><?= $t['son_etkinlik'] ? 'Son: ' . kp_h(date('d.m.Y H:i', strtotime($t['son_etkinlik']))) : 'Etkinlik yok' ?></div>
                                        <?php else: ?><?= kp_seviye_rozet('bilinmiyor') ?><?php endif; ?>
                                    </td>
                                    <td class="text-end text-nowrap">
                                        <a href="crm/tenant_panel.php?id=<?= $cid ?>" class="btn btn-sm btn-light-primary me-1">Kontrol Paneli</a>
                                        <a href="crm/tenant_form.php?id=<?= $cid ?>" class="btn btn-icon btn-light btn-sm" title="Düzenle" aria-label="Düzenle"><i class="ki-duotone ki-pencil fs-3"><span class="path1"></span><span class="path2"></span></i></a>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <?php if ($sayfaSayisi > 1): ?>
                        <nav class="d-flex justify-content-between align-items-center mt-4" aria-label="Sayfalama">
                            <span class="text-muted fs-7"><?= $ofset + 1 ?>–<?= min($ofset + $adet, $toplam) ?> / <?= $toplam ?></span>
                            <ul class="pagination mb-0">
                                <?php
                                $bas = max(1, $sayfa - 2); $son = min($sayfaSayisi, $sayfa + 2);
                                if ($sayfa > 1) { echo '<li class="page-item"><a class="page-link" href="' . kp_h($bag(['sayfa' => $sayfa - 1])) . '">‹</a></li>'; }
                                for ($i = $bas; $i <= $son; $i++) {
                                    echo '<li class="page-item' . ($i === $sayfa ? ' active' : '') . '"><a class="page-link" href="' . kp_h($bag(['sayfa' => $i])) . '">' . $i . '</a></li>';
                                }
                                if ($sayfa < $sayfaSayisi) { echo '<li class="page-item"><a class="page-link" href="' . kp_h($bag(['sayfa' => $sayfa + 1])) . '">›</a></li>'; }
                                ?>
                            </ul>
                        </nav>
                        <?php endif; ?>
                    </div>
                </div>
                </form>
            </div>
        </div>
    </div>
</div>

<?php require_once '../config/footer.php'; ?>
<script>
// Toplu işlem: seçime göre hedef listesini göster, tümünü seç, boş seçimde uyar
document.addEventListener('DOMContentLoaded', function () {
    var islem = document.getElementById('toplu_islem'), et = document.getElementById('toplu_etiket'), yo = document.getElementById('toplu_yonetici');
    if (islem) {
        islem.addEventListener('change', function () {
            et.classList.toggle('d-none', this.value !== 'etiket_ekle' && this.value !== 'etiket_kaldir');
            yo.classList.toggle('d-none', this.value !== 'yonetici_ata');
        });
    }
    var hepsi = document.getElementById('hepsini_sec');
    if (hepsi) {
        hepsi.addEventListener('change', function () {
            document.querySelectorAll('.satir-sec').forEach(function (c) { c.checked = hepsi.checked; });
        });
    }
    var form = document.getElementById('toplu_form');
    if (form) {
        form.addEventListener('submit', function (e) {
            if (!document.querySelector('.satir-sec:checked')) {
                e.preventDefault();
                if (window.Swal) { Swal.fire({ icon: 'info', text: 'Önce listeden en az bir firma seçin.', confirmButtonText: 'Tamam' }); }
            }
        });
    }
});
</script>
