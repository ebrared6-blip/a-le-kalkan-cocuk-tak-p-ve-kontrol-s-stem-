<?php
// APK'yı doğru dosya türüyle indirir (bazı hosting'ler .apk dosyasını doğrudan vermez).
$f = __DIR__ . '/AileKalkani.apk';
if (!is_file($f)) { http_response_code(404); echo 'APK bulunamadı'; exit; }
while (ob_get_level()) ob_end_clean();
header('Content-Type: application/vnd.android.package-archive');
header('Content-Disposition: attachment; filename="AileKalkani.apk"');
header('Content-Length: ' . filesize($f));
header('Cache-Control: no-cache');
header('X-Content-Type-Options: nosniff');
readfile($f);
