<?php
/**
 * PROLYN (master panel) — Master veritabanı migrasyon motoru
 * =========================================================================
 * Amaç: MASTER veritabanının (prolyn_master) şema değişikliklerini tekrarlanabilir,
 * izlenebilir ve güvenli biçimde uygulamak (p/database/*.sql elle uygulamasının yerine).
 * NOT: prolyn/classes/TenantMigrator.class.php ile AYNI motorun kopyasıdır (sınıf adı
 * hariç). İki proje ayrı yayınlandığı için kopya tutulur — motoru değiştirirseniz
 * ikisini birlikte güncelleyin.
 *
 * NASIL ÇALIŞIR
 *  - Migrasyon dosyaları `migrations/` altındadır: YYYYMMDDNNNN_ad.php
 *    ve `return ['aciklama' => '...', 'up' => function (MigrasyonYardimci $m) {...}];` döndürür.
 *  - Uygulanan her migrasyon, master veritabanındaki `schema_migrations`
 *    tablosuna yazılır (durum veritabanıyla birlikte yedeklenir/geri yüklenir).
 *  - Yalnızca CLI'dan çalıştırılır (tools/migrate.php); web'e açık değildir.
 *  - Veritabanı başına kilit (GET_LOCK) → eşzamanlı çalıştırma engellenir.
 *  - MySQL'de DDL (ALTER/CREATE) işlem içinde GERİ ALINAMAZ. Bu yüzden her
 *    migrasyon İDEMPOTENT yazılmalıdır (MigrasyonYardimci::kolonVarMi vb.);
 *    kayıt yalnızca migrasyon başarıyla bittikten sonra yazılır.
 *  - Bir veritabanında hata olursa o veritabanı DURUR (sonrakiler atlanır),
 *    diğer veritabanlarına devam edilir, çıkış kodu 1 olur.
 * =========================================================================
 */

final class MigrasyonYardimci
{
    /** @var string[] Çalıştırılan SQL'lerin kısa günlüğü */
    public array $gunluk = [];

    public function __construct(public readonly PDO $pdo, public readonly string $db, private bool $kuru = false) {}

    public function kuruMu(): bool { return $this->kuru; }

    /** DDL/DML çalıştırır (kuru çalıştırmada yalnızca günlüğe yazar). */
    public function sql(string $sql, array $param = []): void
    {
        $this->gunluk[] = trim(preg_replace('/\s+/', ' ', $sql));
        if ($this->kuru) { return; }
        if ($param) { $this->pdo->prepare($sql)->execute($param); } else { $this->pdo->exec($sql); }
    }

    private function tek(string $sql, array $p): bool
    {
        $s = $this->pdo->prepare($sql);
        $s->execute($p);
        return (bool) $s->fetchColumn();
    }

    public function tabloVarMi(string $tablo): bool
    {
        return $this->tek('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$tablo]);
    }

    public function kolonVarMi(string $tablo, string $kolon): bool
    {
        return $this->tek('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$tablo, $kolon]);
    }

    /** Kolonun DATA_TYPE değeri (küçük harf) ya da null. */
    public function kolonTipi(string $tablo, string $kolon): ?string
    {
        $s = $this->pdo->prepare('SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $s->execute([$tablo, $kolon]);
        $v = $s->fetchColumn();
        return $v === false ? null : strtolower((string) $v);
    }

    public function indexVarMi(string $tablo, string $index): bool
    {
        return $this->tek('SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?', [$tablo, $index]);
    }

    /** Kolon yoksa ekler. $tanim: "VARCHAR(150) NULL DEFAULT NULL COMMENT '...'" */
    public function kolonEkle(string $tablo, string $kolon, string $tanim): void
    {
        if ($this->tabloVarMi($tablo) && !$this->kolonVarMi($tablo, $kolon)) {
            $this->sql("ALTER TABLE `{$tablo}` ADD COLUMN `{$kolon}` {$tanim}");
        }
    }

    /** Index yoksa ekler. $kolonlar: "`FirmaID`, `BankaID`" */
    public function indexEkle(string $tablo, string $index, string $kolonlar): void
    {
        if ($this->tabloVarMi($tablo) && !$this->indexVarMi($tablo, $index)) {
            $this->sql("ALTER TABLE `{$tablo}` ADD INDEX `{$index}` ({$kolonlar})");
        }
    }

    /** Migrasyonu durdurur; mesaj operatöre gösterilir. */
    public function hata(string $mesaj): never
    {
        throw new RuntimeException($mesaj);
    }
}

final class MasterMigrator
{
    public const TABLO = 'schema_migrations';

    public function __construct(private PDO $admin, private string $dizin) {}

    public static function dbAdiGecerli(string $d): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_]{1,64}$/', $d);
    }

    /** Hedef veritabanları: master.kurumlar.database_name + şablon. */
    public function hedefDbler(string $masterDb, string $sablonDb, ?string $tek = null): array
    {
        if ($tek !== null && $tek !== '') {
            return self::dbAdiGecerli($tek) ? [$tek] : [];
        }
        $liste = [];
        if (self::dbAdiGecerli($masterDb)) {
            $s = $this->admin->query("SELECT database_name FROM `{$masterDb}`.kurumlar WHERE database_name IS NOT NULL AND database_name <> ''");
            foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $d) { $liste[] = (string) $d; }
        }
        $liste[] = $sablonDb;
        return array_values(array_unique(array_filter($liste, [self::class, 'dbAdiGecerli'])));
    }

    /** @return array<string,array{dosya:string,ad:string,checksum:string}> versiyon => bilgi (sıralı) */
    public function dosyalar(): array
    {
        $out = [];
        foreach (glob(rtrim($this->dizin, '/') . '/*.php') ?: [] as $f) {
            $b = basename($f, '.php');
            if (!preg_match('/^(\d{12})_([a-z0-9_]+)$/', $b, $m)) { continue; }
            $out[$m[1]] = ['dosya' => $f, 'ad' => $m[2], 'checksum' => hash_file('sha256', $f)];
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    private function kullan(string $db): void
    {
        $this->admin->exec("USE `{$db}`");
    }

    public function hazirla(string $db): void
    {
        $this->kullan($db);
        $this->admin->exec(
            'CREATE TABLE IF NOT EXISTS `' . self::TABLO . "` (
                `versiyon`   CHAR(12)     NOT NULL COMMENT 'Migrasyon dosyasının YYYYMMDDNNNN öneki',
                `ad`         VARCHAR(150) NOT NULL COMMENT 'Migrasyon adı (dosya adı)',
                `checksum`   CHAR(64)     NOT NULL COMMENT 'Uygulandığı andaki dosya SHA-256 değeri',
                `tur`        VARCHAR(10)  NOT NULL DEFAULT 'uygulandi' COMMENT 'uygulandi | baseline (çalıştırılmadan işaretlendi)',
                `sure_ms`    INT          NOT NULL DEFAULT 0 COMMENT 'Çalışma süresi (ms)',
                `uygulayan`  VARCHAR(60)  NULL DEFAULT NULL COMMENT 'CLI kullanıcısı',
                `uygulanma`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Uygulanma zamanı',
                PRIMARY KEY (`versiyon`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Uygulanmış şema migrasyonları (tools/migrate.php)'"
        );
    }

    /** @return array<string,array> versiyon => satır */
    public function uygulananlar(string $db): array
    {
        // Salt-okunur: tablo henüz yoksa OLUŞTURMAZ (status/--dry-run veritabanına dokunmaz)
        $this->kullan($db);
        $v = $this->admin->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $v->execute([self::TABLO]);
        if (!$v->fetchColumn()) { return []; }
        $out = [];
        foreach ($this->admin->query('SELECT * FROM `' . self::TABLO . '`')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[$r['versiyon']] = $r;
        }
        return $out;
    }

    /** @return array{bekleyen:string[],degisen:string[],bilinmeyen:string[]} */
    public function durum(string $db): array
    {
        $dosya = $this->dosyalar();
        $uyg   = $this->uygulananlar($db);
        $bek = $deg = [];
        foreach ($dosya as $v => $d) {
            if (!isset($uyg[$v])) { $bek[] = $v; }
            elseif ($uyg[$v]['tur'] === 'uygulandi' && $uyg[$v]['checksum'] !== $d['checksum']) { $deg[] = $v; }
        }
        return ['bekleyen' => $bek, 'degisen' => $deg, 'bilinmeyen' => array_values(array_diff(array_keys($uyg), array_keys($dosya)))];
    }

    /**
     * Bekleyen migrasyonları sırayla uygular.
     * @return array{uygulanan:string[],hata:?string,log:string[]}
     */
    public function uygula(string $db, bool $kuru): array
    {
        $sonuc = ['uygulanan' => [], 'hata' => null, 'log' => []];
        $this->kullan($db);
        $kilit = 'prolyn_mig_' . substr(md5($db), 0, 20);
        $k = $this->admin->prepare('SELECT GET_LOCK(?, 5)');
        $k->execute([$kilit]);
        if ((int) $k->fetchColumn() !== 1) {
            $sonuc['hata'] = 'Kilit alınamadı (başka bir migrasyon çalışıyor olabilir).';
            return $sonuc;
        }
        try {
            if (!$kuru) { $this->hazirla($db); }
            $dosya = $this->dosyalar();
            $st = $this->durum($db);
            foreach ($st['bekleyen'] as $v) {
                $d = $dosya[$v];
                $t0 = microtime(true);
                $tanim = require $d['dosya'];
                if (!is_array($tanim) || !is_callable($tanim['up'] ?? null)) {
                    throw new RuntimeException("{$v}_{$d['ad']}: dosya ['up' => callable] dizisi döndürmeli.");
                }
                $m = new MigrasyonYardimci($this->admin, $db, $kuru);
                try {
                    $this->kullan($db);
                    ($tanim['up'])($m);
                } catch (Throwable $e) {
                    $sonuc['log'] = array_merge($sonuc['log'], array_map(fn($l) => "  [{$v}] " . $l, $m->gunluk));
                    throw new RuntimeException("{$v}_{$d['ad']}: " . $e->getMessage(), 0, $e);
                }
                $sonuc['log'] = array_merge($sonuc['log'], array_map(fn($l) => "  [{$v}] " . $l, $m->gunluk));
                if (!$kuru) {
                    $this->admin->prepare('INSERT INTO `' . self::TABLO . '` (versiyon, ad, checksum, tur, sure_ms, uygulayan) VALUES (?,?,?,?,?,?)')
                        ->execute([$v, $d['ad'], $d['checksum'], 'uygulandi', (int) round((microtime(true) - $t0) * 1000), function_exists('get_current_user') ? get_current_user() : null]);
                }
                $sonuc['uygulanan'][] = $v . '_' . $d['ad'];
            }
        } catch (Throwable $e) {
            $sonuc['hata'] = $e->getMessage();
        } finally {
            $this->admin->prepare('SELECT RELEASE_LOCK(?)')->execute([$kilit]);
        }
        return $sonuc;
    }

    /** Migrasyonları ÇALIŞTIRMADAN uygulanmış işaretler (eski betiklerle zaten yapılmış kiracılar için). */
    public function baseline(string $db, string $upto): int
    {
        $this->hazirla($db);
        $n = 0;
        $uyg = $this->uygulananlar($db);
        foreach ($this->dosyalar() as $v => $d) {
            if (strcmp($v, $upto) > 0 || isset($uyg[$v])) { continue; }
            $this->admin->prepare('INSERT INTO `' . self::TABLO . '` (versiyon, ad, checksum, tur, uygulayan) VALUES (?,?,?,?,?)')
                ->execute([$v, $d['ad'], $d['checksum'], 'baseline', get_current_user()]);
            $n++;
        }
        return $n;
    }
}
