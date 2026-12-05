<?php
/**
 * Firma işlemleri — ONAY SAYFASI (modal yok).
 * p/crm/tenant_onay.php?id=<customer_id>&islem=askiya_al|arsivle
 *
 * Etkisi büyük işlemler burada, neden/ad doğrulamasıyla ve ayrı bir sayfada onaylanır.
 * Bu sayfa yazmaz: form crm/tenant_islem.php'ye POST eder (CSRF + yetki + işlem kaydı + sunucu doğrulaması orada).
 */
require_once '../config/header.php';
Auth::requireModule('manage_tenants');
require_once '../functions/kurum_panel.php';

$cid = (int)($_GET['id'] ?? 0);
$islem = in_array($_GET['islem'] ?? '', ['askiya_al', 'arsivle'], true) ? $_GET['islem'] : '';
$k = $cid > 0 ? $db->getRowAssoc("SELECT customer_id, company_name, status, deleted_at, database_name FROM kurumlar WHERE customer_id = ?", [$cid]) : null;
require_once '../config/sidebar.php';

if (!$k || $islem === '') {
    echo '<div class="app-main flex-column flex-row-fluid"><div class="container py-10"><div class="alert alert-danger">Geçersiz istek. <a href="crm/tenants.php">Listeye dön</a></div></div></div>';
    require_once '../config/footer.php';
    exit;
}

$csrf = csrfTokenField();
$ad = (string)$k['company_name'];
$kullanici = (int)$db->getColumn("SELECT COALESCE(kullanici_sayisi, 0) FROM kurum_saglik_ozeti WHERE customer_id = ?", [$cid]);
?>
<div class="app-main flex-column flex-row-fluid" id="kt_app_main">
    <div class="d-flex flex-column flex-column-fluid">
        <div id="kt_app_toolbar" class="app-toolbar py-3 py-lg-6">
            <div id="kt_app_toolbar_container" class="app-container container-fluid">
                <h1 class="page-heading text-dark fw-bold fs-3 my-0"><?= $islem === 'askiya_al' ? 'Hesabı askıya al' : 'Firmayı arşivle' ?>: <?= kp_h($ad) ?></h1>
            </div>
        </div>
        <div id="kt_app_content" class="app-content flex-column-fluid">
            <div id="kt_app_content_container" class="app-container container-fluid">
                <div class="card mw-700px">
                    <div class="card-body">
                    <?php if ($islem === 'askiya_al'): ?>
                        <div class="alert alert-warning">
                            Askıya alınca <strong><?= kp_h($ad) ?></strong> kullanıcıları <strong>yeni giriş yapamaz</strong> ("Hesap Askıda" mesajı görür).
                            Açık oturumlar bir süre devam edebilir. Veri silinmez; istediğiniz an tekrar aktifleştirebilirsiniz.
                        </div>
                        <form method="post" action="crm/tenant_islem.php">
                            <?= $csrf ?><input type="hidden" name="islem" value="askiya_al"><input type="hidden" name="customer_id" value="<?= $cid ?>">
                            <div class="mb-5">
                                <label class="form-label" for="neden">Askıya alma nedeni <span class="text-danger">*</span></label>
                                <textarea id="neden" name="neden" rows="3" maxlength="300" required class="form-control form-control-solid" placeholder="Örn. Ödeme gecikmesi, müşteri talebi…"></textarea>
                                <div class="form-text">İşlem kaydına yazılır (kim, ne zaman, neden).</div>
                            </div>
                            <button type="submit" class="btn btn-danger">Askıya al</button>
                            <a href="crm/tenant_panel.php?id=<?= $cid ?>&amp;sekme=operasyon" class="btn btn-light ms-2">Vazgeç</a>
                        </form>
                    <?php else: ?>
                        <div class="alert alert-danger">
                            <strong><?= kp_h($ad) ?></strong> arşive alınacak: listeden kalkar, hesap kapanır (kullanıcılar giriş yapamaz).
                            <?= $kullanici > 0 ? ' Firmada ' . $kullanici . ' kullanıcı kayıtlı.' : '' ?>
                            <br><strong>Veri ve kiracı veritabanı silinmez</strong>; arşivden geri alınabilir.
                        </div>
                        <form method="post" action="crm/tenant_islem.php" autocomplete="off">
                            <?= $csrf ?><input type="hidden" name="islem" value="arsivle"><input type="hidden" name="customer_id" value="<?= $cid ?>">
                            <div class="mb-5">
                                <label class="form-label" for="firma_adi">Onaylamak için firma adını yazın: <code><?= kp_h($ad) ?></code></label>
                                <input id="firma_adi" name="firma_adi" required class="form-control form-control-solid" autocomplete="off">
                            </div>
                            <button type="submit" class="btn btn-danger">Arşivle</button>
                            <a href="crm/tenant_panel.php?id=<?= $cid ?>&amp;sekme=operasyon" class="btn btn-light ms-2">Vazgeç</a>
                        </form>
                    <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<?php require_once '../config/footer.php'; ?>
