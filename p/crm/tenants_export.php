<?php
/**
 * Müşteri Firmalar — CSV dışa aktarma (tenants.php ile AYNI süzgeçler).
 * HTML çıktısı başlamadan önce çalışması için header.php yerine hafif önyükleme kullanır
 * (lead_ornek.php ile aynı kalıp). Yetki: manage_tenants. DB parolası/oturum bilgisi dışarı verilmez.
 */
require_once __DIR__ . '/../functions/auth.php';
start_secure_session();
require_once __DIR__ . '/../classes/allClass.php';
require_once __DIR__ . '/../functions/combine.php';
$db = new Database();
oturumkontrol();
Auth::requireModule('manage_tenants');

$f = kp_filtre_kur($_GET);
$bitisSql = kp_bitis_sql();
$satirlar = $db->getRowsAssoc("SELECT k.customer_id, k.customer_code, k.company_name, k.official_name, k.contact_person, k.company_email,
        k.company_phone, k.tax_office, k.tax_number, k.musteri_paketi, k.status, k.olcek, k.kaynak, k.industry, k.created_at,
        $bitisSql AS bitis, y.full_name AS temsilci, s.skor, s.seviye, s.son_etkinlik
    FROM kurumlar k
    LEFT JOIN kurum_saglik_ozeti s ON s.customer_id = k.customer_id
    LEFT JOIN yoneticiler y ON k.account_manager_id = y.admin_id
    WHERE {$f['where']} ORDER BY {$f['order']} LIMIT 5000", $f['params']);

header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="musteri_firmalar_' . date('Ymd_His') . '.csv"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");   // Excel Türkçe karakterleri doğru okusun
fputcsv($out, ['ID','Kod','Firma','Resmi Unvan','Yetkili','E-posta','Telefon','Vergi Dairesi','Vergi No','Paket','Durum','Ölçek','Kaynak','Sektör','Kayıt','Bitiş','Temsilci','Sağlık Skoru','Sağlık','Son Etkinlik'], ';', '"', '\\');
foreach ($satirlar as $r) {
    fputcsv($out, array_map('kp_csv_hucre', [$r['customer_id'], $r['customer_code'], $r['company_name'], $r['official_name'], $r['contact_person'],
        $r['company_email'], $r['company_phone'], $r['tax_office'], $r['tax_number'], $r['musteri_paketi'], $r['status'], $r['olcek'],
        $r['kaynak'], $r['industry'], $r['created_at'], $r['bitis'], $r['temsilci'], $r['skor'], $r['seviye'], $r['son_etkinlik']]), ';', '"', '\\');
}
fclose($out);
