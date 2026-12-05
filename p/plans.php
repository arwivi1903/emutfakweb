<?php
/**
 * Prolyn Admin Panel - Packages & Modules Matrix
 * Prolyn/p/plans.php
 */

require_once 'config/header.php';
// Güvenlik: önceden yetki kontrolü yoktu; panele giren her yönetici fiyat/paket/içerik değiştirebiliyordu
Auth::requireModule('manage_settings');
require_once 'config/sidebar.php';

/**
 * Modül listesi.
 * Öncelik app_modules tablosundadır; tablo yoksa/boşsa aşağıdaki liste kullanılır.
 * DİKKAT: Bu liste prolyn/classes/Auth.class.php içindeki $allModules ile birebir
 * aynı olmalıdır. Burada eksik kalan bir anahtar matriste hiç gösterilemez ve
 * matris kaydedildiğinde pakete ait o modül sessizce silinir.
 */
$allModules = [
    'core'            => 'Sistem ve Kullanıcı Yönetimi',
    'customer'        => 'Müşteri Yönetimi',
    'commercial'      => 'Ticari Müşteri Takip',
    'appointment'     => 'Randevu ve Takip',
    'current_account' => 'Cari Takip',
    'inventory'       => 'Stok ve Ürün',
    'accounting'      => 'Ön Muhasebe / Finans',
    'invoice'         => 'Fatura',
    'contract'        => 'Sözleşme',
    'reports'         => 'Raporlar ve İstatistik',
    'planning'        => 'Planlama ve İmalat',
    'bank'            => 'Banka İşlemleri',
    'statistics'      => 'İstatistik ve Analiz'
];

$modulKaynagi = 'yedek';   // 'db' = app_modules (TEK KAYNAK, Prolyn uygulaması da buradan okur) | 'yedek' = yukarıdaki sabit liste
try {
    $dbModules = $db->getRowsAssoc("SELECT module_key, module_name FROM app_modules WHERE status = 1 ORDER BY id ASC");
    if (!empty($dbModules)) {
        $tmp = [];
        foreach ($dbModules as $m) {
            $tmp[$m['module_key']] = $m['module_name'];
        }
        $allModules = $tmp;
        $modulKaynagi = 'db';
    }
} catch (Throwable $e) {
    // app_modules yoksa statik liste kullanilir
}

/* Prolyn kullanıcı grupları (prolyn/functions/check_permission.php ROLE_* ile aynı numaralar).
   Pakete izinli grup seçilmezse = tüm gruplar. */
$tumGruplar = [1 => 'Yönetici', 2 => 'Satış', 3 => 'Depo', 4 => 'Montaj Ustası', 5 => 'Genel Kontrol', 6 => 'Muhasebe', 7 => 'Planlama', 8 => 'İmalathane'];

/**
 * Sema guvencesi: paket limitleri icin gereken kolonlar yoksa eklenir.
 * (max_branches sonradan eklendi; eski kurulumlarda bulunmuyor.)
 * Kolon eksikken UPDATE sorgusunun tamami patliyor ve fiyat/modul de
 * yazilamiyordu — bu yuzden kolon kontrolu KAYITTAN ONCE yapilir.
 */
$semaUyarilari = [];
foreach ([
    'max_total_users' => "INT NOT NULL DEFAULT 0 COMMENT '0 = sinirsiz'",
    'max_branches'    => "INT NOT NULL DEFAULT 0 COMMENT '0 = sinirsiz'",
    'yillik_indirim'  => "INT NOT NULL DEFAULT 10 COMMENT 'Yillik odemede uygulanacak indirim yuzdesi'",
    'allowed_user_groups' => "TEXT NULL COMMENT 'JSON: pakette acilabilecek kullanici grup ID listesi; bos = tum gruplar'",
    'required_user_groups' => "TEXT NULL COMMENT 'JSON: pakette ZORUNLU kullanici grup ID listesi (or. Montaj Ustasi); bos = zorunlu yok'",
] as $kolon => $tanim) {
    try {
        $var = $db->getRowsAssoc("SHOW COLUMNS FROM paket_ozellikleri LIKE '{$kolon}'");
        if (empty($var)) {
            $db->Update("ALTER TABLE paket_ozellikleri ADD COLUMN `{$kolon}` {$tanim}");
            $kontrol = $db->getRowsAssoc("SHOW COLUMNS FROM paket_ozellikleri LIKE '{$kolon}'");
            if (empty($kontrol)) {
                $semaUyarilari[] = "`{$kolon}` kolonu eklenemedi — bu alan kaydedilemez.";
            }
        }
    } catch (Throwable $e) {
        $semaUyarilari[] = "`{$kolon}` kolonu kontrol edilemedi: " . $e->getMessage();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action']) && $_POST['action'] === 'add_package') {
        checkCSRF();
        $plan_name = preg_replace('/[^a-z0-9_]/', '', strtolower($_POST['plan_name']));
        $plan_display_name = trim($_POST['plan_display_name']);
        $price = (float)$_POST['price'];
        
        if ($price < 0) { $price = 0; }
        if ($plan_name && $plan_display_name) {
            // INSERT IGNORE aynı kodlu paketi sessizce yutuyordu ve "eklendi" deniyordu
            $varMi = $db->getRowAssoc("SELECT feature_id FROM paket_ozellikleri WHERE plan_name = ?", [$plan_name]);
            if ($varMi) {
                $_SESSION['plans_error'] = ["'{$plan_name}' kodlu paket zaten var; yeni paket eklenmedi."];
                echo "<script>window.location.href='plans.php?success=partial';</script>";
                exit;
            }
            // Yeni pakette en az 'core' modülü bulunur (her pakette vardır)
            $db->Insert("INSERT INTO paket_ozellikleri (plan_name, plan_display_name, price, allowed_modules) VALUES (?, ?, ?, ?)",
                [$plan_name, mb_substr($plan_display_name, 0, 100), $price, json_encode(['core'])]);
            echo "<script>window.location.href='plans.php?success=added';</script>";
            exit;
        }
    }
    
    if (isset($_POST['action']) && $_POST['action'] === 'update_ek_limit') {
        checkCSRF();
        // Yıllık, KDV dahil TL. Boş/0 = vitrinde "Limit Artışı" kartı gösterilmez.
        $ekAlanlar = ['ek_kullanici_ucret_yillik' => 'Ek kullanıcı yıllık ücreti (KDV dahil)', 'ek_sube_ucret_yillik' => 'Ek şube yıllık ücreti (KDV dahil)'];
        $ekHata = [];
        foreach ($ekAlanlar as $ak => $acik) {
            $ham = trim((string)($_POST[$ak] ?? ''));
            $ham = str_replace(['.', ' '], '', $ham);       // 7.200 → 7200
            $ham = str_replace(',', '.', $ham);             // 7200,50 → 7200.50
            $deger = ($ham === '' || !is_numeric($ham)) ? 0.0 : max(0.0, min(10000000.0, (float)$ham));
            $db->Insert(
                "INSERT INTO sistem_ayarlari (setting_key, setting_value, setting_type, category, description, is_public, updated_at)
                 VALUES (?, ?, 'string', 'pricing', ?, 1, NOW())
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), category = 'pricing', is_public = 1, updated_at = NOW()",
                [$ak, (string)(int)round($deger), $acik]
            );
            // Yazdıktan sonra geri oku ($db->Insert istisnaları yutabilir)
            $oku = $db->getRowAssoc("SELECT setting_value FROM sistem_ayarlari WHERE setting_key = ?", [$ak]);
            if (!$oku || (int)$oku['setting_value'] !== (int)round($deger)) { $ekHata[] = "{$acik} yazılamadı."; }
        }
        if ($ekHata) {
            $_SESSION['plans_error'] = $ekHata;
            echo "<script>window.location.href='plans.php?success=partial';</script>";
            exit;
        }
        echo "<script>window.location.href='plans.php?success=eklimit';</script>";
        exit;
    }

    if (isset($_POST['action']) && $_POST['action'] === 'update_matrix') {
        checkCSRF();

        $prices       = $_POST['price'] ?? [];
        $max_users    = $_POST['max_users'] ?? [];
        $max_branches = $_POST['max_branches'] ?? [];
        $yil_indirim  = $_POST['yillik_indirim'] ?? [];
        $modules      = $_POST['modules'] ?? [];
        $groups       = $_POST['groups'] ?? [];
        $requiredPost = $_POST['required'] ?? [];

        /**
         * NOT: $db->Update() istisnalari yutup 0 dondurur. Eskiden bu blok
         * sonucu hic kontrol etmeden "Basarili" mesajina yonlendiriyordu;
         * bir kolon eksikse veya sorgu patlasa bile kullanici basarili
         * oldugunu saniyordu. Artik YAZDIKTAN SONRA GERI OKUYUP dogruluyoruz.
         */
        $istenen = [];
        $all_plans = $db->getRowsAssoc("SELECT plan_name, allowed_modules, allowed_user_groups, required_user_groups FROM paket_ozellikleri");
        foreach($all_plans as $p) {
            $p_name   = $p['plan_name'];
            // Form açıkken eklenen/formda olmayan pakete DOKUNMA (eskiden fiyatı 0, modülleri boş yazılıyordu)
            if (!isset($prices[$p_name])) { continue; }
            $p_price  = max(0.0, (float)($prices[$p_name] ?? 0));
            $p_max    = (int)($max_users[$p_name] ?? 0);
            $p_branch = (int)($max_branches[$p_name] ?? 0);
            $p_yil    = (int)($yil_indirim[$p_name] ?? 0);
            if ($p_max < 0)    { $p_max = 0; }
            if ($p_branch < 0) { $p_branch = 0; }
            if ($p_yil < 0)    { $p_yil = 0; }
            if ($p_yil > 100)  { $p_yil = 100; }
            $p_mods  = $modules[$p_name] ?? [];
            if (!is_array($p_mods)) { $p_mods = []; }
            // İstemciden gelen anahtarlar yalnızca bilinen modüllerle sınırlanır (sıfır güven)
            $p_mods = array_values(array_intersect(array_map('strval', $p_mods), array_keys($allModules)));
            // Listede GÖSTERİLMEYEN (pasif/tanımsız) modüller kayıtlıysa silinmez, korunur
            $eskiMods = json_decode((string)($p['allowed_modules'] ?? '[]'), true);
            if (is_array($eskiMods)) {
                foreach ($eskiMods as $em) {
                    if (is_string($em) && !isset($allModules[$em])) { $p_mods[] = $em; }
                }
            }
            // 'core' her pakette bulunur (Sistem ve Kullanıcı Yönetimi); işaretlenmese de çıkarılmaz
            if (isset($allModules['core'])) { $p_mods[] = 'core'; }
            $json_mods = json_encode(array_values(array_unique($p_mods)), JSON_UNESCAPED_UNICODE);

            // İzinli kullanıcı grupları: yalnızca bilinen grup numaraları kabul edilir (sıfır güven).
            // Listede GÖSTERİLMEYEN (özel) grup numaraları kayıtlıysa silinmez, korunur.
            $p_gr = $groups[$p_name] ?? [];
            if (!is_array($p_gr)) { $p_gr = []; }
            $p_gr = array_map('intval', $p_gr);
            $p_gr = array_values(array_intersect($p_gr, array_keys($tumGruplar)));
            $eskiGr = json_decode((string)($p['allowed_user_groups'] ?? '[]'), true);
            if (is_array($eskiGr)) {
                foreach ($eskiGr as $eg) {
                    if (is_numeric($eg) && !isset($tumGruplar[(int)$eg]) && $p_gr) { $p_gr[] = (int)$eg; }
                }
            }
            $p_gr = array_values(array_unique($p_gr));
            sort($p_gr);
            // Zorunlu gruplar: yalnızca bilinen numaralar; izinli liste doluysa zorunlu gruplar da izinli olmak zorunda
            // (zorunlu ama açılamayan grup tutarsız ayardır) — bu yüzden izinli listeye eklenir.
            $p_req = $requiredPost[$p_name] ?? [];
            if (!is_array($p_req)) { $p_req = []; }
            $p_req = array_values(array_unique(array_intersect(array_map('intval', $p_req), array_keys($tumGruplar))));
            sort($p_req);
            if ($p_gr) { $p_gr = array_values(array_unique(array_merge($p_gr, $p_req))); sort($p_gr); }
            $json_gr  = json_encode($p_gr);   // [] = tüm gruplar
            $json_req = json_encode($p_req);  // [] = zorunlu grup yok

            $istenen[$p_name] = [
                'price'    => $p_price,
                'max'      => $p_max,
                'branches' => $p_branch,
                'yil'      => $p_yil,
                'modules'  => $json_mods,
                'groups'   => $json_gr,
                'required' => $json_req,
            ];

            $db->Update(
                "UPDATE paket_ozellikleri SET price = ?, max_total_users = ?, max_branches = ?, yillik_indirim = ?, allowed_modules = ?, allowed_user_groups = ?, required_user_groups = ? WHERE plan_name = ?",
                [$p_price, $p_max, $p_branch, $p_yil, $json_mods, $json_gr, $json_req, $p_name]
            );
        }

        // --- Dogrulama: gercekten yazildi mi? ---
        $hatalar = [];
        $sonrasi = $db->getRowsAssoc("SELECT plan_name, price, max_total_users, max_branches, yillik_indirim, allowed_modules, allowed_user_groups, required_user_groups FROM paket_ozellikleri");
        foreach ($sonrasi as $row) {
            $ad = $row['plan_name'];
            if (!isset($istenen[$ad])) { continue; }
            $bekl = $istenen[$ad];

            if (abs((float)$row['price'] - $bekl['price']) > 0.001) {
                $hatalar[] = "{$ad}: fiyat yazilamadi (istenen {$bekl['price']}, kayitli {$row['price']})";
            }
            if ((int)$row['max_total_users'] !== $bekl['max']) {
                $hatalar[] = "{$ad}: maksimum kullanici yazilamadi (istenen {$bekl['max']}, kayitli {$row['max_total_users']})";
            }
            if ((int)$row['max_branches'] !== $bekl['branches']) {
                $hatalar[] = "{$ad}: maksimum sube yazilamadi (istenen {$bekl['branches']}, kayitli {$row['max_branches']})";
            }
            if ((int)$row['yillik_indirim'] !== $bekl['yil']) {
                $hatalar[] = "{$ad}: yillik indirim yazilamadi (istenen {$bekl['yil']}, kayitli {$row['yillik_indirim']})";
            }
            $kayitli = json_decode((string)$row['allowed_modules'], true);
            $beklMod = json_decode($bekl['modules'], true);
            $kayitliGr = json_decode((string)($row['allowed_user_groups'] ?? '[]'), true);
            $beklGr    = json_decode($bekl['groups'], true);
            if (!is_array($kayitliGr)) { $kayitliGr = []; }
            if (!is_array($beklGr))    { $beklGr = []; }
            sort($kayitliGr); sort($beklGr);
            if ($kayitliGr !== $beklGr) {
                $hatalar[] = "{$ad}: izinli kullanici gruplari yazilamadi";
            }
            $kayitliReq = json_decode((string)($row['required_user_groups'] ?? '[]'), true);
            $beklReq    = json_decode($bekl['required'], true);
            if (!is_array($kayitliReq)) { $kayitliReq = []; }
            if (!is_array($beklReq))    { $beklReq = []; }
            sort($kayitliReq); sort($beklReq);
            if ($kayitliReq !== $beklReq) {
                $hatalar[] = "{$ad}: zorunlu kullanici gruplari yazilamadi";
            }
            if (!is_array($kayitli)) { $kayitli = []; }
            if (!is_array($beklMod)) { $beklMod = []; }
            sort($kayitli); sort($beklMod);
            if ($kayitli !== $beklMod) {
                $hatalar[] = "{$ad}: modul listesi yazilamadi";
            }
        }

        if ($hatalar) {
            $_SESSION['plans_error'] = $hatalar;
            $son = $db->getLastError();
            if (!empty($son)) {
                $_SESSION['plans_error'][] = 'Veritabani: ' . (is_string($son) ? $son : json_encode($son));
            }
            // NOT: config/header.php zaten cikti bastigi icin header('Location: ...')
            // kullanilamaz ("headers already sent"). Yonlendirme JS ile yapilir.
            echo "<script>window.location.href='plans.php?success=partial';</script>";
            exit;
        }

        echo "<script>window.location.href='plans.php?success=updated';</script>";
        exit;
    }
}

$plans = $db->getRowsAssoc("SELECT * FROM paket_ozellikleri ORDER BY price ASC");
$ekLimitDeger = ['ek_kullanici_ucret_yillik' => '', 'ek_sube_ucret_yillik' => ''];
foreach (($db->getRowsAssoc("SELECT setting_key, setting_value FROM sistem_ayarlari WHERE setting_key IN ('ek_kullanici_ucret_yillik','ek_sube_ucret_yillik')") ?: []) as $er) {
    $ekLimitDeger[$er['setting_key']] = (string)$er['setting_value'];
}
?>

<div class="app-main flex-column flex-row-fluid" id="kt_app_main">
    <div class="d-flex flex-column flex-column-fluid">
        <!-- Toolbar -->
        <div id="kt_app_toolbar" class="app-toolbar py-3 py-lg-6">
            <div id="kt_app_toolbar_container" class="app-container container-fluid d-flex flex-stack">
                <div class="page-title d-flex flex-column justify-content-center flex-wrap me-3">
                    <h1 class="page-heading d-flex text-dark fw-bold fs-3 flex-column justify-content-center my-0">
                        SaaS Paket ve Modül Yönetimi
                    </h1>
                    <ul class="breadcrumb breadcrumb-separatorless fw-semibold fs-7 my-0 pt-1">
                        <li class="breadcrumb-item text-muted">
                            <a href="index.php" class="text-muted text-hover-primary">Ana Sayfa</a>
                        </li>
                        <li class="breadcrumb-item">
                            <span class="bullet bg-gray-400 w-5px h-2px"></span>
                        </li>
                        <li class="breadcrumb-item text-dark">Paketler</li>
                    </ul>
                </div>
                <div class="d-flex align-items-center gap-2 gap-lg-3">
                    <a href="#" class="btn btn-sm fw-bold btn-primary" data-bs-toggle="modal" data-bs-target="#kt_modal_add_package">
                        Yeni Paket Ekle
                    </a>
                </div>
            </div>
        </div>

        <!-- Content -->
        <div id="kt_app_content" class="app-content flex-column-fluid">
            <div id="kt_app_content_container" class="app-container container-fluid">
                
                <?php if(!empty($semaUyarilari)): ?>
                <div class="alert alert-warning bg-light-warning border-warning d-flex flex-column p-5 mb-10">
                    <h4 class="fw-semibold text-warning">Tablo yapısı eksik</h4>
                    <span class="mb-3">Aşağıdaki kolonlar hazırlanamadı; o alanlar kaydedilemeyecek.</span>
                    <ul class="mb-0">
                        <?php foreach($semaUyarilari as $satir): ?>
                        <li><?= htmlspecialchars($satir) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>

                <?php if ($modulKaynagi === 'yedek'): ?>
                <div class="alert alert-warning bg-light-warning border-warning p-5 mb-10">
                    <h4 class="fw-semibold text-warning">Modül listesi yedekten geliyor</h4>
                    <span>app_modules tablosu okunamadı veya boş. Prolyn uygulaması da bu tablodan okur; önce Uygulama Modülleri ekranını kontrol edin. Kayıt yapmak güvenlidir: listede olmayan modüller silinmez.</span>
                </div>
                <?php endif; ?>
                <?php
                $bilinmeyen = [];
                foreach ($plans as $pl) {
                    $am = json_decode((string)($pl['allowed_modules'] ?? '[]'), true);
                    foreach ((is_array($am) ? $am : []) as $mk) {
                        if (is_string($mk) && !isset($allModules[$mk])) { $bilinmeyen[$pl['plan_name']][] = $mk; }
                    }
                }
                if ($bilinmeyen): ?>
                <div class="alert alert-info bg-light-info border-info p-5 mb-10">
                    <h4 class="fw-semibold text-info">Matriste görünmeyen modüller var</h4>
                    <span class="d-block mb-2">Aşağıdaki modüller paketlerde kayıtlı ama aktif modül listesinde yok (pasif yapılmış ya da silinmiş olabilir). Kaydettiğinizde silinmezler.</span>
                    <ul class="mb-0">
                        <?php foreach ($bilinmeyen as $pn => $mks): ?>
                        <li><strong><?= htmlspecialchars($pn) ?></strong>: <?= htmlspecialchars(implode(', ', $mks)) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>

                <?php if(!empty($_SESSION['plans_error'])): ?>
                <div class="alert alert-danger bg-light-danger border-danger d-flex flex-column p-5 mb-10">
                    <h4 class="fw-semibold text-danger">Kaydedilemedi</h4>
                    <span class="mb-3">Aşağıdaki alanlar veritabanına yazılamadı. Değerler eski hâlinde kaldı.</span>
                    <ul class="mb-0">
                        <?php foreach($_SESSION['plans_error'] as $satir): ?>
                        <li><?= htmlspecialchars($satir) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php unset($_SESSION['plans_error']); ?>
                <?php elseif(isset($_GET['success'])): ?>
                <div class="alert alert-success bg-light-success border-success d-flex flex-column flex-sm-row p-5 mb-10">
                    <i class="ki-duotone ki-shield-tick fs-2hx text-success me-4 mb-5 mb-sm-0"><span class="path1"></span><span class="path2"></span></i>
                    <div class="d-flex flex-column pe-0 pe-sm-10">
                        <h4 class="fw-semibold">Başarılı</h4>
                        <span><?= ($_GET['success'] ?? '') === 'eklimit' ? 'Ek limit ücretleri kaydedildi ve geri okunarak doğrulandı.' : 'Paket matrisi kaydedildi ve geri okunarak doğrulandı.' ?></span>
                    </div>
                </div>
                <?php endif; ?>

                <div class="card shadow-sm">
                    <div class="card-body">
                        <form method="POST" action="plans.php">
                            <?= csrfTokenField() ?>
                            <input type="hidden" name="action" value="update_matrix">
                            
                            <div class="table-responsive">
                                <table class="table table-row-bordered table-row-gray-100 align-middle gs-0 gy-3">
                                    <thead>
                                        <tr class="fw-bold text-muted bg-light">
                                            <th class="min-w-200px ps-4 rounded-start">Özellik / Modül</th>
                                            <?php foreach($plans as $plan): ?>
                                            <th class="min-w-150px text-center">
                                                <span class="text-dark fs-5"><?= htmlspecialchars($plan['plan_display_name']) ?></span>
                                                <br>
                                                <span class="badge badge-light-primary fw-bold px-4 py-2 mt-2"><?= htmlspecialchars($plan['plan_name']) ?></span>
                                            </th>
                                            <?php endforeach; ?>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <!-- Fiyat Satırı -->
                                        <tr>
                                            <td class="ps-4 fw-semibold text-gray-800">Aylık Fiyat (TL)</td>
                                            <?php foreach($plans as $plan): ?>
                                            <td class="text-center">
                                                <input type="number" step="0.01" class="form-control form-control-sm text-center" name="price[<?= $plan['plan_name'] ?>]" value="<?= $plan['price'] ?>">
                                            </td>
                                            <?php endforeach; ?>
                                        </tr>
                                        <!-- Max Kullanıcı Satırı -->
                                        <tr>
                                            <td class="ps-4 fw-semibold text-gray-800">
                                                Maksimum Kullanıcı
                                                <span class="text-muted fw-normal d-block" style="font-size:.8rem">0 = sınırsız</span>
                                            </td>
                                            <?php foreach($plans as $plan): ?>
                                            <td class="text-center">
                                                <input type="number" min="0" class="form-control form-control-sm text-center" name="max_users[<?= $plan['plan_name'] ?>]" value="<?= (int)($plan['max_total_users'] ?? 0) ?>">
                                            </td>
                                            <?php endforeach; ?>
                                        </tr>
                                        <!-- Max Şube Satırı -->
                                        <tr>
                                            <td class="ps-4 fw-semibold text-gray-800">
                                                Maksimum Şube
                                                <span class="text-muted fw-normal d-block" style="font-size:.8rem">0 = sınırsız</span>
                                            </td>
                                            <?php foreach($plans as $plan): ?>
                                            <td class="text-center">
                                                <input type="number" min="0" class="form-control form-control-sm text-center" name="max_branches[<?= $plan['plan_name'] ?>]" value="<?= (int)($plan['max_branches'] ?? 0) ?>">
                                            </td>
                                            <?php endforeach; ?>
                                        </tr>

                                        <!-- İzinli Kullanıcı Grupları -->
                                        <tr>
                                            <td class="ps-4 fw-semibold text-gray-800">
                                                İzinli Kullanıcı Grupları
                                                <span class="text-muted fw-normal d-block" style="font-size:.8rem">Hiçbiri seçili değilse tüm gruplar açılabilir</span>
                                            </td>
                                            <?php foreach($plans as $plan):
                                                $izinGr = json_decode((string)($plan['allowed_user_groups'] ?? '[]'), true);
                                                if (!is_array($izinGr)) { $izinGr = []; }
                                            ?>
                                            <td>
                                                <?php foreach ($tumGruplar as $gid => $gad): ?>
                                                <div class="form-check form-check-custom form-check-solid mb-1">
                                                    <input class="form-check-input" type="checkbox" id="gr_<?= htmlspecialchars($plan['plan_name']) ?>_<?= $gid ?>" name="groups[<?= htmlspecialchars($plan['plan_name']) ?>][]" value="<?= $gid ?>" <?= in_array($gid, array_map('intval', $izinGr), true) ? 'checked' : '' ?>>
                                                    <label class="form-check-label fs-7" for="gr_<?= htmlspecialchars($plan['plan_name']) ?>_<?= $gid ?>"><?= htmlspecialchars($gad) ?></label>
                                                </div>
                                                <?php endforeach; ?>
                                            </td>
                                            <?php endforeach; ?>
                                        </tr>

                                        <!-- Zorunlu Kullanıcı Grupları -->
                                        <tr>
                                            <td class="ps-4 fw-semibold text-gray-800">
                                                Zorunlu Kullanıcı Grupları
                                                <span class="text-muted fw-normal d-block" style="font-size:.8rem">Randevu/takvim için gerekli (ör. Montaj Ustası). Bu gruptan aktif kullanıcı yokken kalan hak yalnızca bu gruba açılır; tek aktif kullanıcı pasife alınamaz.</span>
                                            </td>
                                            <?php foreach($plans as $plan):
                                                $zorGr = json_decode((string)($plan['required_user_groups'] ?? '[]'), true);
                                                if (!is_array($zorGr)) { $zorGr = []; }
                                            ?>
                                            <td>
                                                <?php foreach ($tumGruplar as $gid => $gad): ?>
                                                <div class="form-check form-check-custom form-check-solid mb-1">
                                                    <input class="form-check-input" type="checkbox" id="zr_<?= htmlspecialchars($plan['plan_name']) ?>_<?= $gid ?>" name="required[<?= htmlspecialchars($plan['plan_name']) ?>][]" value="<?= $gid ?>" <?= in_array($gid, array_map('intval', $zorGr), true) ? 'checked' : '' ?>>
                                                    <label class="form-check-label fs-7" for="zr_<?= htmlspecialchars($plan['plan_name']) ?>_<?= $gid ?>"><?= htmlspecialchars($gad) ?></label>
                                                </div>
                                                <?php endforeach; ?>
                                            </td>
                                            <?php endforeach; ?>
                                        </tr>

                                        <!-- Yıllık İndirim Satırı -->
                                        <tr>
                                            <td class="ps-4 fw-semibold text-gray-800">
                                                Yıllık Ödeme İndirimi (%)
                                                <span class="text-muted fw-normal d-block" style="font-size:.8rem">12 ay ve üzeri sözleşmelerde uygulanır · 0 = indirim yok</span>
                                            </td>
                                            <?php foreach($plans as $plan):
                                                $yi = (int)($plan['yillik_indirim'] ?? 0);
                                                $aylik = (float)($plan['price'] ?? 0);
                                                $yillikTutar = $aylik * 12 * (1 - $yi / 100);
                                            ?>
                                            <td class="text-center">
                                                <input type="number" min="0" max="100" class="form-control form-control-sm text-center" name="yillik_indirim[<?= $plan['plan_name'] ?>]" value="<?= $yi ?>">
                                                <span class="text-muted d-block mt-1" style="font-size:.78rem">
                                                    Yıllık: <?= number_format($yillikTutar, 2, ',', '.') ?> ₺
                                                </span>
                                            </td>
                                            <?php endforeach; ?>
                                        </tr>

                                        <!-- Ayırıcı -->
                                        <tr><td colspan="<?= count($plans) + 1 ?>" class="bg-light"></td></tr>

                                        <!-- Modüller Matrisi -->
                                        <?php foreach($allModules as $modKey => $modLabel): ?>
                                        <tr>
                                            <td class="ps-4 fw-semibold text-gray-700">
                                                <i class="ki-duotone ki-check-circle text-success me-2"><span class="path1"></span><span class="path2"></span></i>
                                                <?= $modLabel ?>
                                            </td>
                                            <?php foreach($plans as $plan): 
                                                $allowed = json_decode($plan['allowed_modules'] ?? '[]', true);
                                                if (!is_array($allowed)) $allowed = [];
                                                $isChecked = in_array('all', $allowed) || in_array($modKey, $allowed);
                                            ?>
                                            <td class="text-center">
                                                <div class="form-check form-check-custom form-check-solid justify-content-center">
                                                    <input class="form-check-input" type="checkbox" name="modules[<?= $plan['plan_name'] ?>][]" value="<?= $modKey ?>" <?= $isChecked ? 'checked' : '' ?> />
                                                </div>
                                            </td>
                                            <?php endforeach; ?>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            
                            <div class="d-flex justify-content-end mt-8">
                                <button type="submit" class="btn btn-lg btn-primary">
                                    <i class="ki-duotone ki-save-2 fs-2"><span class="path1"></span><span class="path2"></span></i>
                                    Tüm Değişiklikleri Kaydet
                                </button>
                            </div>
                        </form>
                    </div>
                </div>

                <div class="card shadow-sm mt-10">
                    <div class="card-header border-0 pt-6"><h3 class="card-title fw-bold">Limit Artışı (ek kullanıcı / ek şube)</h3></div>
                    <div class="card-body pt-0">
                        <p class="text-muted">Paket limiti aşıldığında alınan ek hak ücretleri. Yıllık, KDV dahil, TL. Boş veya 0 bırakılırsa fiyat sayfasında "Limit Artışı" bölümü gösterilmez. Sitede en geç 5 dakika içinde görünür.</p>
                        <form method="POST" action="plans.php" class="row g-5 align-items-end">
                            <?= csrfTokenField() ?>
                            <input type="hidden" name="action" value="update_ek_limit">
                            <div class="col-md-4">
                                <label class="form-label fw-semibold" for="ek_kullanici_ucret_yillik">Ek kullanıcı (₺ / yıl)</label>
                                <input type="text" inputmode="numeric" class="form-control" id="ek_kullanici_ucret_yillik" name="ek_kullanici_ucret_yillik" value="<?= htmlspecialchars($ekLimitDeger['ek_kullanici_ucret_yillik']) ?>" placeholder="örn. 3900">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-semibold" for="ek_sube_ucret_yillik">Ek şube (₺ / yıl)</label>
                                <input type="text" inputmode="numeric" class="form-control" id="ek_sube_ucret_yillik" name="ek_sube_ucret_yillik" value="<?= htmlspecialchars($ekLimitDeger['ek_sube_ucret_yillik']) ?>" placeholder="örn. 7900">
                            </div>
                            <div class="col-md-4"><button type="submit" class="btn btn-primary">Ücretleri Kaydet</button></div>
                        </form>
                    </div>
                </div>

            </div>
        </div>
    </div>
</div>

<!-- Modal: Yeni Paket Ekle -->
<div class="modal fade" id="kt_modal_add_package" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered mw-650px">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="fw-bold">Yeni Paket Oluştur</h2>
                <div class="btn btn-icon btn-sm btn-active-icon-primary" data-bs-dismiss="modal">
                    <i class="ki-duotone ki-cross fs-1"><span class="path1"></span><span class="path2"></span></i>
                </div>
            </div>
            <div class="modal-body scroll-y mx-5 mx-xl-15 my-7">
                <form method="POST" action="plans.php">
                    <?= csrfTokenField() ?>
                    <input type="hidden" name="action" value="add_package">
                    
                    <div class="d-flex flex-column mb-7 fv-row">
                        <label class="d-flex align-items-center fs-6 fw-semibold form-label mb-2">
                            <span class="required">Paket Kodu (İngilizce karakter, boşluksuz)</span>
                            <i class="fas fa-exclamation-circle ms-2 fs-7" data-bs-toggle="tooltip" title="Sistemde kullanılacak benzersiz kimlik (Örn: premium)"></i>
                        </label>
                        <input type="text" class="form-control form-control-solid" name="plan_name" placeholder="premium" required />
                    </div>
                    
                    <div class="d-flex flex-column mb-7 fv-row">
                        <label class="required fs-6 fw-semibold form-label mb-2">Görünen Ad</label>
                        <input type="text" class="form-control form-control-solid" name="plan_display_name" placeholder="Premium Paket" required />
                    </div>
                    
                    <div class="d-flex flex-column mb-7 fv-row">
                        <label class="required fs-6 fw-semibold form-label mb-2">Aylık Fiyat (TL)</label>
                        <input type="number" step="0.01" class="form-control form-control-solid" name="price" value="0.00" required />
                    </div>

                    <div class="text-center pt-15">
                        <button type="reset" class="btn btn-light me-3" data-bs-dismiss="modal">İptal</button>
                        <button type="submit" class="btn btn-primary">
                            <span class="indicator-label">Oluştur</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<?php
require_once 'config/footer.php';
?>
