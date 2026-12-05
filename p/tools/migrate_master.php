<?php
/**
 * PROLYN (master panel) — Master veritabanı migrasyon aracı (YALNIZCA CLI)
 *
 *   php tools/migrate_master.php status
 *   php tools/migrate_master.php apply [--dry-run] [--yes]
 *   php tools/migrate_master.php baseline --upto=YYYYMMDDNNNN --yes
 *   php tools/migrate_master.php new <kisa_ad>
 *
 * Hedef: .env DB_NAME (prolyn_master). Bağlantı: DB_ADMIN_USER/DB_ADMIN_PASS (boşsa DB_USER/DB_PASS);
 * kullanıcının master'da ALTER/CREATE yetkisi olmalı. ÖNCE YEDEK ALIN: MySQL'de DDL geri alınamaz.
 * Kiracı veritabanları için prolyn/tools/migrate.php kullanılır (ayrı araç, ayrı migrations/ klasörü).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$kok = dirname(__DIR__);
require_once dirname($kok) . '/env.php';               // prolynweb_env()
require_once $kok . '/classes/MasterMigrator.class.php';

$argvSet = array_slice($argv ?? [], 1);
$komut   = $argvSet[0] ?? 'status';
$bayrak  = static fn(string $b): bool => in_array($b, $argvSet, true);
$deger   = static function (string $ad) use ($argvSet): ?string {
    foreach ($argvSet as $a) { if (strpos($a, "--{$ad}=") === 0) { return substr($a, strlen($ad) + 3); } }
    return null;
};
$migDizin = $kok . '/migrations';

if ($komut === 'new') {
    $ad = strtolower((string) ($argvSet[1] ?? ''));
    if (!preg_match('/^[a-z0-9_]{3,60}$/', $ad)) {
        fwrite(STDERR, "Kullanım: php tools/migrate_master.php new <kisa_ad>   (yalnızca a-z, 0-9, _)\n");
        exit(1);
    }
    $gun = date('Ymd');
    $sira = 1;
    foreach (glob($migDizin . '/' . $gun . '*.php') ?: [] as $f) { $sira = max($sira, (int) substr(basename($f), 8, 4) + 1); }
    $ver  = $gun . str_pad((string) $sira, 4, '0', STR_PAD_LEFT);
    $yol  = "{$migDizin}/{$ver}_{$ad}.php";
    $sablon = <<<'PHP'
<?php
/**
 * ACIKLAMA — ne değişiyor ve neden (tek satır).
 * İDEMPOTENT yazın: tekrar çalışsa zarar vermemeli (kolonEkle/indexEkle zaten kontrol eder).
 * $m->pdo bağlantısı master veritabanındadır.
 */
return [
    'aciklama' => 'ACIKLAMA',
    'up' => function (MigrasyonYardimci $m): void {
        // $m->kolonEkle('kurumlar', 'Kolon', "VARCHAR(150) NULL DEFAULT NULL COMMENT 'açıklama'");
        // $m->indexEkle('kurumlar', 'idx_kurumlar_kolon', '`Kolon`');
        // $m->sql("INSERT INTO ... SELECT ... WHERE NOT EXISTS (...)");
    },
];
PHP;
    if (!is_dir($migDizin)) { mkdir($migDizin, 0755, true); }
    file_put_contents($yol, $sablon . "\n");
    echo "Oluşturuldu: migrations/" . basename($yol) . "\n";
    exit(0);
}

if (!in_array($komut, ['status', 'apply', 'baseline'], true)) {
    fwrite(STDERR, "Bilinmeyen komut. status | apply | baseline | new\n");
    exit(1);
}

$master = (string) prolynweb_env('DB_NAME', 'prolyn_master');
if (!MasterMigrator::dbAdiGecerli($master)) {
    fwrite(STDERR, "[HATA] DB_NAME geçersiz.\n");
    exit(1);
}
$host = (string) prolynweb_env('DB_HOST', '127.0.0.1');
$port = (string) prolynweb_env('DB_PORT', '3306');
$sock = (string) prolynweb_env('DB_SOCKET', '');
$admU = (string) prolynweb_env('DB_ADMIN_USER', '');
$user = $admU !== '' ? $admU : (string) prolynweb_env('DB_USER', 'root');
$pass = $admU !== '' ? (string) prolynweb_env('DB_ADMIN_PASS', '') : (string) prolynweb_env('DB_PASS', '');
$dsn  = ($sock !== '' && is_readable($sock))
    ? "mysql:unix_socket={$sock};charset=utf8mb4"
    : "mysql:host={$host};port={$port};charset=utf8mb4";
try {
    $pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
} catch (Throwable $e) {
    fwrite(STDERR, "[HATA] Veritabanına bağlanılamadı: " . $e->getMessage() . "\n");
    exit(1);
}

$mig = new MasterMigrator($pdo, $migDizin);
echo "Hedef: {$master} · migrasyon dosyası: " . count($mig->dosyalar()) . "\n\n";
$hataVar = false;

if ($komut === 'status') {
    try {
        $s = $mig->durum($master);
        echo 'bekleyen: ' . count($s['bekleyen']) . "\n";
        foreach ($s['bekleyen'] as $v) { echo "    · {$v}\n"; }
        if ($s['degisen'])    { echo 'UYARI: uygulandıktan sonra DEĞİŞTİRİLEN dosya: ' . implode(',', $s['degisen']) . "\n"; }
        if ($s['bilinmeyen']) { echo 'dosyası bulunmayan kayıt: ' . implode(',', $s['bilinmeyen']) . "\n"; }
    } catch (Throwable $e) { fwrite(STDERR, "[HATA] " . $e->getMessage() . "\n"); exit(1); }
    exit(0);
}

if ($komut === 'baseline') {
    $upto = (string) $deger('upto');
    if (!preg_match('/^\d{12}$/', $upto) || !$bayrak('--yes')) {
        fwrite(STDERR, "Kullanım: php tools/migrate_master.php baseline --upto=YYYYMMDDNNNN --yes\n"
            . "Bu komut migrasyonları ÇALIŞTIRMAZ, yalnızca 'uygulandı' işaretler.\n");
        exit(1);
    }
    try { echo $mig->baseline($master, $upto) . " migrasyon işaretlendi\n"; }
    catch (Throwable $e) { fwrite(STDERR, "[HATA] " . $e->getMessage() . "\n"); exit(1); }
    exit(0);
}

// ---- apply
$kuru = $bayrak('--dry-run');
if (!$kuru && !$bayrak('--yes')) {
    fwrite(STDERR, "Gerçek uygulama için --yes gerekir (önce --dry-run deneyin). ÖNCE VERİTABANI YEDEĞİ ALIN: DDL geri alınamaz.\n");
    exit(1);
}
echo $kuru ? "MOD: KURU ÇALIŞTIRMA (hiçbir şey değişmez)\n\n" : "MOD: UYGULA\n\n";
try {
    $r = $mig->uygula($master, $kuru);
} catch (Throwable $e) {
    $r = ['uygulanan' => [], 'hata' => $e->getMessage(), 'log' => []];
}
printf("%s: %d%s\n", $kuru ? 'uygulanacak' : 'uygulandı', count($r['uygulanan']), $r['hata'] ? '  [HATA]' : '');
foreach ($r['uygulanan'] as $u) { echo "    · {$u}\n"; }
foreach ($r['log'] as $l) { echo $l . "\n"; }
if ($r['hata']) { $hataVar = true; echo "    ✖ " . $r['hata'] . "\n"; }
echo "\n" . ($hataVar ? "Hatalarla tamamlandı." : "Tamamlandı.") . "\n";
exit($hataVar ? 1 : 0);
