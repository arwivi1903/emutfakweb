<?php
/**
 * Prolyn Admin Panel — Ek hak (ek kullanıcı / ek şube) yönetimi
 * p/crm/ek_hak.php?id=<customer_id>
 *
 * Akış (modal yok, iki adım): 1) adet gir → 2) tutarı gör ve onayla.
 * Güvenlik: CSRF (checkCSRF otomatik), yetki 'manage_tenants', tutar SUNUCUDA yeniden hesaplanır
 * (istemciden tutar alınmaz), tüm yazmalar tek transaction içinde.
 */

require_once '../config/header.php';
Auth::requireModule('manage_tenants');
require_once '../functions/ek_hak.php';
require_once '../config/sidebar.php';

$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$tl = static fn($v): string => number_format((float)$v, 2, ',', '.') . ' ₺';

$tenant_id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$kurum = $tenant_id > 0 ? $db->getRowAssoc("SELECT customer_id, company_name, musteri_paketi FROM kurumlar WHERE customer_id = ? AND deleted_at IS NULL", [$tenant_id]) : null;
if (!$kurum) {
    echo '<div class="app-main flex-column flex-row-fluid"><div class="container py-10"><div class="alert alert-danger">Kurum bulunamadı.</div></div></div>';
    exit;
}

// Ek hak yalnızca AKTİF sözleşmeye eklenir (deneme süresinde satış yok).
$sub = $db->getRowAssoc("SELECT * FROM abonelikler WHERE customer_id = ? AND status = 'active' ORDER BY subscription_id DESC LIMIT 1", [$tenant_id]);
$planRow = $sub ? $db->getRowAssoc("SELECT plan_display_name, max_total_users, max_branches FROM paket_ozellikleri WHERE plan_name = ?", [$sub['plan_name']]) : null;

$ekK = (int)($sub['ek_kullanici'] ?? 0);
$ekS = (int)($sub['ek_sube'] ?? 0);
$ucret = ek_hak_ucretleri($db);
$donem = $sub ? ek_hak_donem($sub['start_date'] ?? null, $sub['end_date'] ?? null) : ['kalan' => 0, 'donem' => 0, 'oran' => 0.0];

$hatalar = [];
$adim = 'form';
$dK = 0; $dS = 0; $tutar = 0.0;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $sub && $planRow) {
    // Değişim adetleri: sıfır güven — tamsayıya çevir, sınırla.
    $dK = max(-1000, min(1000, (int)($_POST['d_kullanici'] ?? 0)));
    $dS = max(-1000, min(1000, (int)($_POST['d_sube'] ?? 0)));

    if ($dK === 0 && $dS === 0) { $hatalar[] = 'En az bir adet giriniz.'; }
    if ($ekK + $dK < 0) { $hatalar[] = 'Ek kullanıcı sayısı 0\'ın altına inemez (mevcut ek: ' . $ekK . ').'; }
    if ($ekS + $dS < 0) { $hatalar[] = 'Ek şube sayısı 0\'ın altına inemez (mevcut ek: ' . $ekS . ').'; }
    if (($dK > 0 || $dS > 0) && ($donem['donem'] <= 0 || $donem['kalan'] <= 0)) { $hatalar[] = 'Sözleşme süresi bitmiş veya tarihleri geçersiz; önce sözleşmeyi yenileyin.'; }
    if ($dK > 0 && $ucret['kullanici'] <= 0) { $hatalar[] = 'Ek kullanıcı ücreti tanımlı değil (Paketler > Limit Artışı).'; }
    if ($dS > 0 && $ucret['sube'] <= 0)      { $hatalar[] = 'Ek şube ücreti tanımlı değil (Paketler > Limit Artışı).'; }

    // Azaltma: kiracının GERÇEK kullanımı yeni limitin altına düşmemeli (prolyn tarafında sayım kiracı DB'sindedir; burada uyarı notu).
    if (!$hatalar) {
        $tutar = ek_hak_tutar($dK, $dS, $ucret, $donem['oran']);
        $adim = (($_POST['adim'] ?? '') === 'onayla') ? 'onayla' : 'onizle';
    }

    if ($adim === 'onayla') {
        $faturaNo = null;
        try {
            $db->beginTransaction();
            $db->Update("UPDATE abonelikler SET ek_kullanici = ek_kullanici + ?, ek_sube = ek_sube + ?, total_price = total_price + ?, updated_at = NOW() WHERE subscription_id = ? AND customer_id = ?",
                [$dK, $dS, $tutar, $sub['subscription_id'], $tenant_id]);
            if ($tutar > 0) {
                $faturaNo = 'EKH-' . date('YmdHis') . '-' . $tenant_id;
                $db->Insert("INSERT INTO faturalar (invoice_number, customer_id, issue_date, due_date, total_amount, status, notes) VALUES (?, ?, CURDATE(), CURDATE(), ?, 'draft', ?)",
                    [$faturaNo, $tenant_id, $tutar, "Ek hak (kıst): +{$dK} kullanıcı, +{$dS} şube — {$donem['kalan']}/{$donem['donem']} gün"]);
            }
            $db->Insert("INSERT INTO ek_hak_hareketleri (customer_id, subscription_id, islem, ek_kullanici, ek_sube, birim_kullanici, birim_sube, kalan_gun, donem_gun, tutar, fatura_no, aciklama, admin_id)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$tenant_id, $sub['subscription_id'], ($dK > 0 || $dS > 0) ? 'ekle' : 'azalt', $dK, $dS, $ucret['kullanici'], $ucret['sube'],
                 $donem['kalan'], $donem['donem'], $tutar, $faturaNo, mb_substr(trim((string)($_POST['aciklama'] ?? '')), 0, 255), (int)($_SESSION['admin_id'] ?? 0) ?: null]);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) { $db->rollback(); }
            error_log('ek_hak onayla: ' . $e->getMessage());
            $hatalar[] = 'Kayıt yazılamadı; hiçbir değişiklik yapılmadı. Tekrar deneyin.';
            $adim = 'form';
        }
        if (!$hatalar) {
            // Yazıldı mı? Geri oku (Database sınıfı istisnaları yutabilir).
            $kontrol = $db->getRowAssoc("SELECT ek_kullanici, ek_sube FROM abonelikler WHERE subscription_id = ?", [$sub['subscription_id']]);
            if (!$kontrol || (int)$kontrol['ek_kullanici'] !== $ekK + $dK || (int)$kontrol['ek_sube'] !== $ekS + $dS) {
                $hatalar[] = 'Doğrulama başarısız: ek haklar beklenen değerde değil. Kayıtları kontrol edin.';
                $adim = 'form';
            } else {
                echo "<script>window.location.href='crm/ek_hak.php?id={$tenant_id}&ok=1';</script>";
                exit;
            }
        }
    }
}

// Güncel veriyi (işlemden sonra) yeniden oku ve geçmiş hareketleri getir
$hareketler = $db->getRowsAssoc("SELECT * FROM ek_hak_hareketleri WHERE customer_id = ? ORDER BY hareket_id DESC LIMIT 20", [$tenant_id]);
$planK = (int)($planRow['max_total_users'] ?? 0);
$planS = (int)($planRow['max_branches'] ?? 0);
?>
<div class="app-main flex-column flex-row-fluid" id="kt_app_main">
  <div class="d-flex flex-column flex-column-fluid">
    <div id="kt_app_content" class="app-content flex-column-fluid"><div id="kt_app_content_container" class="app-container container-xxl">

      <div class="d-flex justify-content-between align-items-center mb-6">
        <h2 class="fw-bold m-0">Ek Hak — <?= $h($kurum['company_name']) ?></h2>
        <a href="crm/tenant_detail.php?id=<?= $tenant_id ?>" class="btn btn-light">Kuruma dön</a>
      </div>

      <?php if (isset($_GET['ok'])): ?><div class="alert alert-success">Ek hak kaydedildi. Müşterinin yeni limiti bir sonraki girişinde geçerli olur.</div><?php endif; ?>
      <?php foreach ($hatalar as $he): ?><div class="alert alert-danger"><?= $h($he) ?></div><?php endforeach; ?>

      <?php if (!$sub || !$planRow): ?>
        <div class="alert alert-warning">Bu kurumun aktif bir sözleşmesi yok. Ek hak yalnızca aktif sözleşmeli kurumlara eklenir; önce deneme sürümünden paket sözleşmesine geçin.</div>
      <?php else: ?>

      <div class="card mb-6"><div class="card-body">
        <div class="row g-5">
          <div class="col-md-4"><div class="text-gray-600">Paket</div><div class="fw-bold fs-5"><?= $h($planRow['plan_display_name']) ?></div>
            <div class="text-muted fs-7">Sözleşme: <?= $h(date('d.m.Y', strtotime($sub['start_date']))) ?> → <?= $h(date('d.m.Y', strtotime($sub['end_date']))) ?> (kalan <?= (int)$donem['kalan'] ?> / <?= (int)$donem['donem'] ?> gün)</div></div>
          <div class="col-md-4"><div class="text-gray-600">Kullanıcı limiti</div><div class="fw-bold fs-5"><?= $planK > 0 ? ($planK . ' + ' . $ekK . ' ek = ' . ($planK + $ekK)) : 'Sınırsız' ?></div></div>
          <div class="col-md-4"><div class="text-gray-600">Şube limiti</div><div class="fw-bold fs-5"><?= $planS > 0 ? ($planS . ' + ' . $ekS . ' ek = ' . ($planS + $ekS)) : 'Sınırsız' ?></div></div>
        </div>
        <div class="text-muted fs-7 mt-4">Birim ücretler (yıllık, KDV dahil): ek kullanıcı <?= $tl($ucret['kullanici']) ?> · ek şube <?= $tl($ucret['sube']) ?>. Tutar kalan güne göre orantılanır; azaltmada iade yapılmaz.</div>
      </div></div>

      <?php if ($adim === 'onizle'): ?>
      <div class="card mb-6"><div class="card-header"><h3 class="card-title">Onay</h3></div><div class="card-body">
        <table class="table table-row-bordered w-auto">
          <tr><td class="pe-10">Kullanıcı değişimi</td><td class="fw-bold"><?= $dK > 0 ? '+' : '' ?><?= $dK ?> → toplam ek <?= $ekK + $dK ?></td></tr>
          <tr><td>Şube değişimi</td><td class="fw-bold"><?= $dS > 0 ? '+' : '' ?><?= $dS ?> → toplam ek <?= $ekS + $dS ?></td></tr>
          <tr><td>Kalan süre oranı</td><td><?= (int)$donem['kalan'] ?> / <?= (int)$donem['donem'] ?> gün (<?= number_format($donem['oran'] * 100, 1, ',', '.') ?>%)</td></tr>
          <tr><td>Tahsil edilecek tutar</td><td class="fw-bolder fs-3 text-primary"><?= $tl($tutar) ?></td></tr>
        </table>
        <?php if ($dK < 0 || $dS < 0): ?><div class="alert alert-warning">Azaltma yeni limiti düşürür; müşterinin mevcut kullanıcı/şube sayısı yeni limitin üstündeyse yeni kayıt açamaz (mevcutlar silinmez).</div><?php endif; ?>
        <form method="POST" action="crm/ek_hak.php?id=<?= $tenant_id ?>">
          <?= csrfTokenField() ?>
          <input type="hidden" name="id" value="<?= $tenant_id ?>">
          <input type="hidden" name="d_kullanici" value="<?= $dK ?>">
          <input type="hidden" name="d_sube" value="<?= $dS ?>">
          <input type="hidden" name="adim" value="onayla">
          <div class="mb-4"><label class="form-label" for="aciklama">Not (isteğe bağlı)</label><input class="form-control" id="aciklama" name="aciklama" maxlength="255" value="<?= $h($_POST['aciklama'] ?? '') ?>"></div>
          <button type="submit" class="btn btn-primary">Onayla ve kaydet</button>
          <a href="crm/ek_hak.php?id=<?= $tenant_id ?>" class="btn btn-light">Vazgeç</a>
        </form>
      </div></div>
      <?php else: ?>
      <div class="card mb-6"><div class="card-header"><h3 class="card-title">Ek hak ekle / azalt</h3></div><div class="card-body">
        <form method="POST" action="crm/ek_hak.php?id=<?= $tenant_id ?>" class="row g-5">
          <?= csrfTokenField() ?>
          <input type="hidden" name="id" value="<?= $tenant_id ?>">
          <input type="hidden" name="adim" value="onizle">
          <div class="col-md-4"><label class="form-label" for="d_kullanici">Ek kullanıcı (+ ekle / − azalt)</label><input type="number" class="form-control" id="d_kullanici" name="d_kullanici" value="0" min="-1000" max="1000" step="1"></div>
          <div class="col-md-4"><label class="form-label" for="d_sube">Ek şube (+ ekle / − azalt)</label><input type="number" class="form-control" id="d_sube" name="d_sube" value="0" min="-1000" max="1000" step="1"></div>
          <div class="col-md-4 d-flex align-items-end"><button type="submit" class="btn btn-primary">Tutarı hesapla</button></div>
        </form>
      </div></div>
      <?php endif; ?>

      <?php endif; ?>

      <div class="card"><div class="card-header"><h3 class="card-title">Son işlemler</h3></div><div class="card-body p-0">
        <div class="table-responsive"><table class="table table-row-dashed align-middle mb-0">
          <thead><tr class="text-muted fs-7"><th>Tarih</th><th>İşlem</th><th>Kullanıcı</th><th>Şube</th><th>Kalan/Dönem</th><th>Tutar</th><th>Fatura</th></tr></thead>
          <tbody>
          <?php if (!$hareketler): ?><tr><td colspan="7" class="text-center text-muted py-6">Henüz işlem yok.</td></tr><?php endif; ?>
          <?php foreach ($hareketler as $r): ?>
            <tr><td><?= $h(date('d.m.Y H:i', strtotime($r['created_at']))) ?></td><td><?= $h($r['islem']) ?></td><td><?= (int)$r['ek_kullanici'] ?></td><td><?= (int)$r['ek_sube'] ?></td>
                <td><?= (int)$r['kalan_gun'] ?>/<?= (int)$r['donem_gun'] ?></td><td><?= $tl($r['tutar']) ?></td><td><?= $h($r['fatura_no'] ?? '') ?></td></tr>
          <?php endforeach; ?>
          </tbody></table></div>
      </div></div>

    </div></div>
  </div>
</div>
<?php require_once '../config/footer.php'; ?>
