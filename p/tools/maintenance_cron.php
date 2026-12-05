<?php
/**
 * Prolyn - Bakım Görevi (CLI + cron)
 * ----------------------------------
 * 1. Süresi dolmuş oturumları temizler (prolyn_master.oturumlar)
 * 2. Deneme (trial) süresi dolmuş ve sözleşmeye geçmemiş kiracıları raporlar
 *    Varsayılan: yalnızca RAPORLAR. Askıya almak için --askiya-al bayrağı gerekir:
 *      php maintenance_cron.php --askiya-al            (tolerans: 3 gün)
 *      php maintenance_cron.php --askiya-al --tolerans=7
 *    Askıya alınan kiracı prolyn girişinde "Hesap Askıda" mesajı görür (islem.php status kontrolü);
 *    açık oturumlar bir sonraki girişe kadar sürebilir. Geri almak: kurum durumunu 'active' yapın.
 *    Her askıya alma yöneticilere bildirim olarak yazılır.
 *
 * Cron örneği (günde bir kez, 03:10) — paylaşımlı hosting'de cPanel > Cron Jobs:
 *   10 3 * * * /usr/local/bin/php /home/KULLANICI/public_html/p/tools/maintenance_cron.php --askiya-al >> /home/KULLANICI/prolyn_maint.log 2>&1
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../functions/provision.php'; // provision_admin_pdo + env

// Askıya alma yalnızca açıkça istenirse (--askiya-al) yapılır; bayrak yoksa sadece rapor.
$argvSet      = array_slice($argv ?? [], 1);
$AUTO_SUSPEND = in_array('--askiya-al', $argvSet, true);
$GRACE_DAYS   = 3; // bitişten sonra tanınan tolerans (gün)
foreach ($argvSet as $a) {
    if (strpos($a, '--tolerans=') === 0) {
        $GRACE_DAYS = max(0, min(60, (int) substr($a, 11)));
    }
}

try {
    $host = prolynweb_env('DB_HOST', '127.0.0.1');
    $port = prolynweb_env('DB_PORT', '3306');
    $name = prolynweb_env('DB_NAME', 'prolyn_master');
    $user = prolynweb_env('DB_USER', '');
    $pass = prolynweb_env('DB_PASS', '');
    $pdo = new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
} catch (Throwable $e) {
    fwrite(STDERR, "DB bağlantısı kurulamadı: " . $e->getMessage() . "\n");
    exit(1);
}

// 1) Süresi dolmuş oturumları temizle
try {
    if ($pdo->query("SHOW TABLES LIKE 'oturumlar'")->fetch()) {
        $n = $pdo->exec("DELETE FROM oturumlar WHERE expires_at IS NOT NULL AND expires_at < NOW()");
        echo "Temizlenen oturum: " . (int)$n . "\n";
    }
} catch (Throwable $e) {
    error_log('[maintenance] oturum temizleme: ' . $e->getMessage());
}

// 2) Trial süresi dolmuş kiracılar
try {
    // Sözleşmesi olmayan (convert_trial çalışmamış) ve trial bitişi tolerans günü geçmiş aktif kiracılar.
    // '0000-00-00' gibi boş tarih değerleri de "sözleşme yok" sayılır.
    $st = $pdo->prepare("
        SELECT customer_id, company_name, trial_end_date
        FROM kurumlar
        WHERE status = 'active'
          AND trial_end_date IS NOT NULL
          AND trial_end_date < DATE_SUB(CURDATE(), INTERVAL ? DAY)
          AND (sozlesme_bitis_tarihi IS NULL OR sozlesme_bitis_tarihi < '1000-01-01')
    ");
    $st->execute([$GRACE_DAYS]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    echo "Trial süresi dolan kiracı (tolerans {$GRACE_DAYS} gün): " . count($rows) . "\n";
    foreach ($rows as $r) {
        echo " - #{$r['customer_id']} {$r['company_name']} (bitiş: {$r['trial_end_date']})\n";
        if (!$AUTO_SUSPEND) {
            continue;
        }
        // Yalnızca hâlâ 'active' ise güncelle (eşzamanlı değişiklikte yanlış üzerine yazma)
        $up = $pdo->prepare("UPDATE kurumlar SET status='suspended' WHERE customer_id=? AND status='active'");
        $up->execute([$r['customer_id']]);
        if ($up->rowCount() === 1) {
            echo "   -> askıya alındı\n";
            error_log("[maintenance] trial bitti, askıya alındı: #{$r['customer_id']} {$r['company_name']}");
            try {
                // Denetim izi: her yöneticiye bildirim
                $pdo->prepare("INSERT INTO bildirimler (admin_id, title, message, type, is_read, related_entity_type, action_url)
                               SELECT admin_id, ?, ?, 'warning', 0, 'tenant', ? FROM yoneticiler WHERE status = 'active'")
                    ->execute([
                        'Deneme bitti: kiracı askıya alındı',
                        $r['company_name'] . ' (#' . $r['customer_id'] . ') - deneme bitişi ' . $r['trial_end_date'],
                        'crm/tenant_detail.php?id=' . (int) $r['customer_id'],
                    ]);
            } catch (Throwable $e) {
                error_log('[maintenance] bildirim yazılamadı: ' . $e->getMessage());
            }
        }
    }
} catch (Throwable $e) {
    error_log('[maintenance] trial kontrol: ' . $e->getMessage());
}

echo "Bakım tamamlandı.\n";
