<?php
/**
 * Prolyn Admin Panel - Paket Özellikleri (görünen ad, depolama kotası, destek)
 * Prolyn/p/settings/package_features.php
 *
 * SADELEŞTİRİLDİ: Yalnızca gerçekten kullanılan alanlar yönetilir.
 *  - plan_display_name, support_level, support_response_hours : fiyat sayfası / ana sayfa / karşılaştırma tablosu
 *  - max_storage_gb : fiyat sayfası + Sistem Dosyaları kota raporu (uygulamada henüz otomatik ZORLANMAZ)
 * Kaldırılanlar (Prolyn uygulamasında hiçbir yerde uygulanmıyordu, yanlış vaat sayılırdı):
 *  max_admin_users, max_file_size_mb, max_files_per_upload, api_access, api_requests_per_month,
 *  custom_reports, advanced_analytics, white_label, email_campaigns, bulk_operations.
 *  Kolonlar veritabanında DURUR (veri kaybı yok); yalnızca panelden yönetilmez/gösterilmez.
 * Fiyat, kullanıcı/şube limiti, yıllık indirim ve modüller: Paketler (plans.php).
 * Modal yok: düzenleme ayrı sayfada (?duzenle=ID).
 */

require_once '../config/header.php';
Auth::requireModule('manage_settings');
require_once '../config/sidebar.php';

const PF_DESTEK = ['email' => 'E-posta', 'priority' => 'Öncelikli', 'dedicated' => 'Özel temsilci'];

// Güncelleme işlemi
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_plan') {
    if (function_exists('checkCSRF')) { checkCSRF(); }   // CSRF doğrulaması
    $feature_id = (int)($_POST['feature_id'] ?? 0);

    // Sunucu tarafı doğrulama: istemciden gelen hiçbir değere güvenilmez
    $ad       = mb_substr(trim((string)($_POST['plan_display_name'] ?? '')), 0, 100);
    $destek   = (string)($_POST['support_level'] ?? '');
    $saat     = max(0, min(720, (int)($_POST['support_response_hours'] ?? 0)));
    $depolama = max(0, min(100000, (int)($_POST['max_storage_gb'] ?? 0)));

    if ($feature_id <= 0 || $ad === '' || !isset(PF_DESTEK[$destek])) {
        $_SESSION['package_features_error'] = 'Görünür ad ve destek seviyesi zorunludur.';
        echo "<script>window.location.href='settings/package_features.php?duzenle={$feature_id}&success=0';</script>";
        exit;
    }

    $db->Update(
        "UPDATE paket_ozellikleri SET plan_display_name = ?, support_level = ?, support_response_hours = ?, max_storage_gb = ? WHERE feature_id = ?",
        [$ad, $destek, $saat, $depolama, $feature_id]
    );

    // $db->Update() istisnaları yutar; yazdıktan sonra geri okunup doğrulanır
    $k = $db->getRowAssoc("SELECT plan_display_name, support_level, max_storage_gb FROM paket_ozellikleri WHERE feature_id = ?", [$feature_id]);
    if (!$k || (string)$k['plan_display_name'] !== $ad || (string)$k['support_level'] !== $destek || (int)$k['max_storage_gb'] !== $depolama) {
        $_SESSION['package_features_error'] = 'Değişiklikler kaydedilemedi. Tablo yapısını kontrol edin.';
        echo "<script>window.location.href='settings/package_features.php?duzenle={$feature_id}&success=0';</script>";
        exit;
    }
    // Not: vitrin (fiyat sayfası) paket önbelleği 5 dk sürer; değişiklik en geç 5 dk içinde sitede görünür.

    echo "<script>window.location.href='settings/package_features.php?success=1';</script>";
    exit;
}

$duzenleId = (int)($_GET['duzenle'] ?? 0);
$plans = $db->getRowsAssoc("SELECT * FROM paket_ozellikleri ORDER BY feature_id ASC");
$duzenlenen = null;
if ($duzenleId > 0) {
    foreach ($plans as $p) { if ((int)$p['feature_id'] === $duzenleId) { $duzenlenen = $p; break; } }
}
$hata = $_SESSION['package_features_error'] ?? '';
unset($_SESSION['package_features_error']);
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>

<div class="app-main flex-column flex-row-fluid" id="kt_app_main">
    <div class="d-flex flex-column flex-column-fluid">
        <div id="kt_app_toolbar" class="app-toolbar py-3 py-lg-6">
            <div id="kt_app_toolbar_container" class="app-container container-fluid d-flex flex-stack">
                <div class="page-title d-flex flex-column justify-content-center flex-wrap me-3">
                    <h1 class="page-heading d-flex text-dark fw-bold fs-3 flex-column justify-content-center my-0">
                        Paket Özellikleri
                    </h1>
                    <ul class="breadcrumb breadcrumb-separatorless fw-semibold fs-7 my-0 pt-1">
                        <li class="breadcrumb-item text-muted"><a href="index.php" class="text-muted text-hover-primary">Ana Sayfa</a></li>
                        <li class="breadcrumb-item"><span class="bullet bg-gray-400 w-5px h-2px"></span></li>
                        <li class="breadcrumb-item text-muted">Paketler ve Sistem</li>
                        <li class="breadcrumb-item"><span class="bullet bg-gray-400 w-5px h-2px"></span></li>
                        <li class="breadcrumb-item text-dark">Paket Özellikleri</li>
                    </ul>
                </div>
            </div>
        </div>

        <div id="kt_app_content" class="app-content flex-column-fluid">
            <div id="kt_app_content_container" class="app-container container-fluid">

                <?php if (($_GET['success'] ?? '') === '1'): ?>
                <div class="alert alert-success p-5 mb-5"><h4 class="mb-1 text-success">Başarılı</h4><span>Paket bilgileri güncellendi.</span></div>
                <?php elseif ($hata !== ''): ?>
                <div class="alert alert-danger p-5 mb-5"><h4 class="mb-1 text-danger">Kaydedilemedi</h4><span><?= $h($hata) ?></span></div>
                <?php endif; ?>

                <?php if ($duzenlenen): ?>
                <!-- Düzenleme sayfası (modal yok) -->
                <div class="card shadow-sm">
                    <div class="card-header border-0 pt-6">
                        <h3 class="card-title fw-bold"><?= $h(strtoupper($duzenlenen['plan_name'])) ?> paketini düzenle</h3>
                    </div>
                    <form action="settings/package_features.php" method="POST">
                        <?= csrfTokenField() ?>
                        <input type="hidden" name="action" value="update_plan">
                        <input type="hidden" name="feature_id" value="<?= (int)$duzenlenen['feature_id'] ?>">
                        <div class="card-body">
                            <div class="row">
                                <div class="col-md-6 mb-6">
                                    <label class="required fs-6 fw-semibold mb-2">Görünen ad</label>
                                    <input type="text" class="form-control form-control-solid" name="plan_display_name" maxlength="100" required value="<?= $h($duzenlenen['plan_display_name']) ?>">
                                    <div class="form-text">Fiyat sayfasında ve ana sayfada paketin adı olarak görünür.</div>
                                </div>
                                <div class="col-md-3 mb-6">
                                    <label class="required fs-6 fw-semibold mb-2">Destek seviyesi</label>
                                    <select class="form-select form-select-solid" name="support_level" required>
                                        <?php foreach (PF_DESTEK as $k => $ad): ?>
                                        <option value="<?= $h($k) ?>" <?= $duzenlenen['support_level'] === $k ? 'selected' : '' ?>><?= $h($ad) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-3 mb-6">
                                    <label class="fs-6 fw-semibold mb-2">Destek yanıt süresi (saat)</label>
                                    <input type="number" min="0" max="720" class="form-control form-control-solid" name="support_response_hours" value="<?= (int)$duzenlenen['support_response_hours'] ?>">
                                    <div class="form-text">0 yazarsanız süre gösterilmez.</div>
                                </div>
                                <div class="col-md-4 mb-6">
                                    <label class="fs-6 fw-semibold mb-2">Depolama kotası (GB)</label>
                                    <input type="number" min="0" max="100000" class="form-control form-control-solid" name="max_storage_gb" value="<?= (int)$duzenlenen['max_storage_gb'] ?>">
                                    <div class="form-text">0 veya 900+ = "sınırsız", fiyat sayfasında gösterilmez. Uygulama bu kotayı henüz otomatik uygulamaz; Sistem Dosyaları raporundan izlenir.</div>
                                </div>
                            </div>
                            <div class="separator my-4"></div>
                            <p class="text-muted mb-0">Fiyat, kullanıcı/şube sayısı, yıllık indirim ve modüller için <a href="plans.php">Paket Matrisi</a> ekranını kullanın.</p>
                        </div>
                        <div class="card-footer d-flex justify-content-end">
                            <a href="settings/package_features.php" class="btn btn-light me-3">İptal</a>
                            <button type="submit" class="btn btn-primary">Kaydet</button>
                        </div>
                    </form>
                </div>
                <?php else: ?>
                <div class="row g-5 g-xl-8">
                    <?php foreach ($plans as $plan): $d = (int)$plan['max_storage_gb']; ?>
                    <div class="col-xl-4">
                        <div class="card shadow-sm h-100">
                            <div class="card-header border-0 pt-5">
                                <h3 class="card-title align-items-start flex-column">
                                    <span class="card-label fw-bold fs-3 mb-1 text-uppercase text-primary"><?= $h($plan['plan_name']) ?></span>
                                    <span class="text-muted fw-semibold fs-7"><?= $h($plan['plan_display_name']) ?></span>
                                </h3>
                                <div class="card-toolbar">
                                    <a class="btn btn-sm btn-light-primary" href="settings/package_features.php?duzenle=<?= (int)$plan['feature_id'] ?>">Düzenle</a>
                                </div>
                            </div>
                            <div class="card-body pt-5">
                                <div class="d-flex flex-stack fs-6 fw-semibold mb-3"><span class="text-gray-400">Fiyat (aylık):</span>
                                    <span class="text-gray-800 fw-bold"><?= number_format((float)$plan['price'], 2, ',', '.') ?> TL</span></div>
                                <div class="d-flex flex-stack fs-6 fw-semibold mb-3"><span class="text-gray-400">Kullanıcı / şube:</span>
                                    <span class="text-gray-800"><?= (int)$plan['max_total_users'] ?: 'Sınırsız' ?> / <?= (int)$plan['max_branches'] ?: 'Sınırsız' ?></span></div>
                                <div class="d-flex flex-stack fs-6 fw-semibold mb-3"><span class="text-gray-400">Depolama:</span>
                                    <span class="text-gray-800"><?= ($d > 0 && $d < 900) ? $d . ' GB' : 'Sınırsız' ?></span></div>
                                <div class="d-flex flex-stack fs-6 fw-semibold mb-3"><span class="text-gray-400">Destek:</span>
                                    <span class="text-gray-800"><?= $h(PF_DESTEK[$plan['support_level']] ?? $plan['support_level']) ?><?= (int)$plan['support_response_hours'] > 0 ? ' (' . (int)$plan['support_response_hours'] . ' sa)' : '' ?></span></div>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>

            </div>
        </div>
    </div>
</div>

<?php require_once '../config/footer.php'; ?>
