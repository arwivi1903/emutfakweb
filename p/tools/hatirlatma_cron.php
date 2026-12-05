<?php
/**
 * Prolyn - Süre Bitişi Hatırlatma (CLI + cron)
 * --------------------------------------------
 * Deneme (trial_end_date) veya sözleşme (sozlesme_bitis_tarihi) bitişine 14 / 7 / 1 gün kala
 * kurumun company_email adresine hatırlatma e-postası KUYRUĞA yazar (mail_kuyrugu).
 * Gönderimi tools/mail_worker.php yapar (ayrı cron).
 *
 *   php hatirlatma_cron.php             → yalnızca RAPOR (kuyruğa yazmaz)
 *   php hatirlatma_cron.php --gonder    → kuyruğa yazar
 *
 * Kurallar
 *  - Yalnızca status='active' kurumlar. Bitiş tarihi bugün veya ileride olmalı (geçmiş: askıya alma cron'u ilgilenir).
 *  - Bir kuruma aynı çalıştırmada TEK hatırlatma: kalan güne uyan en küçük eşik (14/7/1).
 *    Cron birkaç gün çalışmasa bile gecikmiş eşik, gerçek kalan günle gönderilir.
 *  - Tekrar önleme: hatirlatma_gonderimleri UNIQUE(customer_id, tur, hedef_tarih, gun_esigi).
 *  - Deneme: sozlesme_bitis_tarihi boşsa "deneme" türü; sözleşmesi varsa yalnız "sozlesme" türü.
 *
 * Cron örneği (günde bir kez, 09:20):
 *   20 9 * * * /usr/local/bin/php /home/KULLANICI/public_html/p/tools/hatirlatma_cron.php --gonder >> /home/KULLANICI/prolyn_hatirlatma.log 2>&1
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../env.php'; // prolynweb_env()

const HATIRLATMA_ESIKLERI = [1, 7, 14]; // küçükten büyüğe

/** Kalan güne uyan en küçük eşik (kalan 0..14 arası; aksi halde null). */
function hatirlatma_esik(int $kalan): ?int
{
    foreach (HATIRLATMA_ESIKLERI as $e) {
        if ($kalan <= $e) { return $e; }
    }
    return null;
}

function hatirlatma_h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

/** @return array{0:string,1:string} [konu, html gövde] */
function hatirlatma_icerik(array $k, string $tur, int $kalan, string $tarih, string $iletisim): array
{
    $ad    = trim((string) ($k['contact_person'] ?? '')) !== '' ? (string) $k['contact_person'] : (string) $k['company_name'];
    $gun   = $kalan <= 0 ? 'bugün' : ($kalan === 1 ? 'yarın' : $kalan . ' gün sonra');
    $tarihTr = date('d.m.Y', strtotime($tarih));
    if ($tur === 'deneme') {
        $konu = $kalan <= 1 ? 'Prolyn deneme süreniz ' . $gun . ' sona eriyor' : 'Prolyn deneme sürenizin bitmesine ' . $kalan . ' gün kaldı';
        $govde = "<p>Merhaba " . hatirlatma_h($ad) . ",</p>"
            . "<p><strong>" . hatirlatma_h((string) $k['company_name']) . "</strong> için Prolyn deneme süreniz <strong>" . hatirlatma_h($tarihTr) . "</strong> tarihinde (" . hatirlatma_h($gun) . ") sona eriyor.</p>"
            . "<p>Kullanmaya devam etmek için sözleşme/paket işlemlerini bizimle tamamlayabilirsiniz. Süre sonunda hesabınıza girişiniz askıya alınabilir; kayıtlarınız silinmez.</p>";
    } else {
        $konu = $kalan <= 1 ? 'Prolyn sözleşmeniz ' . $gun . ' sona eriyor' : 'Prolyn sözleşmenizin bitmesine ' . $kalan . ' gün kaldı';
        $govde = "<p>Merhaba " . hatirlatma_h($ad) . ",</p>"
            . "<p><strong>" . hatirlatma_h((string) $k['company_name']) . "</strong> için Prolyn sözleşmeniz <strong>" . hatirlatma_h($tarihTr) . "</strong> tarihinde (" . hatirlatma_h($gun) . ") sona eriyor.</p>"
            . "<p>Kesinti yaşamamanız için yenileme işlemlerini bizimle planlayabilirsiniz.</p>";
    }
    $govde .= "<p>Sorularınız için: <a href=\"mailto:" . hatirlatma_h($iletisim) . "\">" . hatirlatma_h($iletisim) . "</a></p>"
        . "<p>Teşekkürler,<br>Prolyn</p>";
    return [$konu, $govde];
}

$gonder = in_array('--gonder', array_slice($argv ?? [], 1), true);

try {
    $pdo = new PDO(
        'mysql:host=' . prolynweb_env('DB_HOST', '127.0.0.1') . ';port=' . prolynweb_env('DB_PORT', '3306')
            . ';dbname=' . prolynweb_env('DB_NAME', 'prolyn_master') . ';charset=utf8mb4',
        (string) prolynweb_env('DB_USER', ''), (string) prolynweb_env('DB_PASS', ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
} catch (Throwable $e) {
    fwrite(STDERR, "DB bağlantısı kurulamadı: " . $e->getMessage() . "\n");
    exit(1);
}

// Gerekli tablolar yoksa (migrasyon uygulanmamış) sessizce geçme: açık hata
foreach (['hatirlatma_gonderimleri', 'mail_kuyrugu', 'kurumlar'] as $t) {
    $v = $pdo->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $v->execute([$t]);
    if (!$v->fetchColumn()) {
        fwrite(STDERR, "Tablo yok: {$t}. Önce: php tools/migrate_master.php apply --yes\n");
        exit(1);
    }
}

// Destek e-postası (sistem ayarı; yoksa varsayılan)
$iletisim = 'destek@prolyn.net';
try {
    $s = $pdo->prepare("SELECT setting_value FROM sistem_ayarlari WHERE setting_key = 'contact_email' LIMIT 1");
    $s->execute();
    $v = trim((string) $s->fetchColumn());
    if ($v !== '' && filter_var($v, FILTER_VALIDATE_EMAIL)) { $iletisim = $v; }
} catch (Throwable $e) { /* varsayılan */ }

// Adaylar: deneme (sözleşmesiz) ve sözleşme bitişleri; kalan gün 0..14
$sql = "
    SELECT customer_id, company_name, company_email, contact_person,
           'deneme' AS tur, trial_end_date AS bitis, DATEDIFF(trial_end_date, CURDATE()) AS kalan
    FROM kurumlar
    WHERE status = 'active' AND trial_end_date IS NOT NULL
      AND (sozlesme_bitis_tarihi IS NULL OR sozlesme_bitis_tarihi < '1000-01-01')
      AND DATEDIFF(trial_end_date, CURDATE()) BETWEEN 0 AND 14
    UNION ALL
    SELECT customer_id, company_name, company_email, contact_person,
           'sozlesme', sozlesme_bitis_tarihi, DATEDIFF(sozlesme_bitis_tarihi, CURDATE())
    FROM kurumlar
    WHERE status = 'active' AND sozlesme_bitis_tarihi IS NOT NULL AND sozlesme_bitis_tarihi >= '1000-01-01'
      AND DATEDIFF(sozlesme_bitis_tarihi, CURDATE()) BETWEEN 0 AND 14
    ORDER BY bitis
";
$adaylar = $pdo->query($sql)->fetchAll();
echo ($gonder ? 'MOD: GÖNDER' : 'MOD: RAPOR (kuyruğa yazılmaz; yazmak için --gonder)') . "\n";
echo 'Aday kurum: ' . count($adaylar) . "\n";

$yazildi = 0; $atlandi = 0; $hata = 0;
foreach ($adaylar as $k) {
    $kalan = (int) $k['kalan'];
    $esik  = hatirlatma_esik($kalan);
    $alici = trim((string) $k['company_email']);
    $etiket = "#{$k['customer_id']} {$k['company_name']} · {$k['tur']} · {$k['bitis']} · kalan {$kalan} gün · eşik {$esik}";

    if ($esik === null) { continue; }
    if ($alici === '' || !filter_var($alici, FILTER_VALIDATE_EMAIL)) {
        echo " - {$etiket} → ATLANDI (geçerli e-posta yok)\n";
        $atlandi++;
        continue;
    }

    // Bu eşik için daha önce gönderildi mi?
    $var = $pdo->prepare('SELECT 1 FROM hatirlatma_gonderimleri WHERE customer_id = ? AND tur = ? AND hedef_tarih = ? AND gun_esigi = ?');
    $var->execute([$k['customer_id'], $k['tur'], $k['bitis'], $esik]);
    if ($var->fetchColumn()) { continue; }

    echo " - {$etiket} → " . ($gonder ? 'kuyruğa yazılıyor' : 'yazılacak') . "\n";
    if (!$gonder) { $yazildi++; continue; }

    try {
        [$konu, $govde] = hatirlatma_icerik($k, $k['tur'], $kalan, (string) $k['bitis'], $iletisim);
        $pdo->beginTransaction();
        // Önce tekrar-önleme kaydı (UNIQUE): eşzamanlı çalışmada ikincisi burada düşer
        $ins = $pdo->prepare('INSERT IGNORE INTO hatirlatma_gonderimleri (customer_id, tur, hedef_tarih, gun_esigi, kalan_gun, alici) VALUES (?,?,?,?,?,?)');
        $ins->execute([$k['customer_id'], $k['tur'], $k['bitis'], $esik, $kalan, $alici]);
        if ($ins->rowCount() !== 1) { $pdo->rollBack(); continue; }
        $logId = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO mail_kuyrugu (channel, recipient, subject, message, source, status, attempts, payload, created_at)
                       VALUES ('email', ?, ?, ?, 'hatirlatma', 'pending', 0, ?, NOW())")
            ->execute([$alici, $konu, $govde, json_encode(['html' => 1, 'kimlik' => 'bilgi'])]);
        $pdo->prepare('UPDATE hatirlatma_gonderimleri SET kuyruk_id = ? WHERE id = ?')->execute([(int) $pdo->lastInsertId(), $logId]);
        $pdo->commit();
        $yazildi++;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        $hata++;
        error_log('[hatirlatma] ' . $etiket . ': ' . $e->getMessage());
        echo "   ✖ hata: " . $e->getMessage() . "\n";
    }
}

echo ($gonder ? "Kuyruğa yazılan: {$yazildi}" : "Yazılacak: {$yazildi}") . ", atlanan: {$atlandi}, hata: {$hata}\n";
exit($hata > 0 ? 1 : 0);
