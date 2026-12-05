<?php
/**
 * Prolyn - Firma sağlık/kullanım özetini yenileme (CLI + cron)
 * ----------------------------------------------------------
 * Her firmanın kiracı veritabanından kullanıcı/şube/müşteri/randevu sayıları ve son etkinliği okunur,
 * kurum_saglik_ozeti tablosuna yazılır (Müşteri Firmalar listesi ve kontrol paneli bu özeti kullanır).
 * Kiracı DB'lerinde YALNIZCA OKUMA yapılır.
 *
 *   php saglik_ozeti_cron.php                → en eski ölçülen 40 firma (varsayılan)
 *   php saglik_ozeti_cron.php --limit=100    → en eski 100 firma
 *   php saglik_ozeti_cron.php --hepsi        → tüm (arşivsiz) firmalar
 *
 * Paylaşımlı barındırmada tek çalıştırmayı kısa tutmak için varsayılan 40'tır; günlük çalıştırma yeterlidir.
 * Cron örneği (her gün 04:10):
 *   10 4 * * * /usr/local/bin/php /home/KULLANICI/public_html/p/tools/saglik_ozeti_cron.php --limit=100 >> /home/KULLANICI/prolyn_saglik.log 2>&1
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../env.php';
require_once __DIR__ . '/../classes/database.class.php';
require_once __DIR__ . '/../functions/kurum_panel.php';

$limit = 40;
$hepsi = false;
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--hepsi') { $hepsi = true; }
    elseif (preg_match('/^--limit=(\d{1,4})$/', $a, $m)) { $limit = max(1, (int)$m[1]); }
    else { fwrite(STDERR, "Bilinmeyen bayrak: $a\n"); exit(2); }
}

$db = new Database();
$sql = "SELECT k.customer_id, k.company_name FROM kurumlar k
        LEFT JOIN kurum_saglik_ozeti s ON s.customer_id = k.customer_id
        WHERE k.deleted_at IS NULL AND k.database_name IS NOT NULL AND k.database_name <> ''
        ORDER BY s.hesaplandi_at IS NOT NULL, s.hesaplandi_at ASC" . ($hepsi ? '' : ' LIMIT ' . (int)$limit);
$firmalar = $db->getRowsAssoc($sql);

$ok = 0; $hata = 0;
foreach ($firmalar as $f) {
    $o = kp_saglik_yenile($db, (int)$f['customer_id']);
    if ($o['hata']) { $hata++; echo date('c') . " HATA  #{$f['customer_id']} {$f['company_name']}: {$o['hata']}\n"; }
    else { $ok++; echo date('c') . " OK    #{$f['customer_id']} {$f['company_name']} skor={$o['skor']} ({$o['seviye']})\n"; }
}
echo date('c') . " bitti: $ok başarılı, $hata hatalı, toplam " . count($firmalar) . "\n";
exit($hata > 0 && $ok === 0 && $firmalar ? 1 : 0);
