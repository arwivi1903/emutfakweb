<?php
/**
 * Eski "Denetim Logları" sayfası kaldırıldı: denetim_loglari tablosuna yazan kod yoktu.
 * Gerçek denetim kayıtları (eski/yeni değer dahil) settings/logs.php'de (Yönetici Logları).
 * Eski bağlantılar/yer imleri bozulmasın diye yönlendirme bırakıldı.
 */
header('Location: ../settings/logs.php', true, 301);
exit;
