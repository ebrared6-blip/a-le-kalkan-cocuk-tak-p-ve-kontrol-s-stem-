<?php
// =====================================================================
//  Aile Kalkanı - Veritabanı ayarları
//  Tablolar ilk açılışta OTOMATİK oluşturulur, elle bir şey yapmayın.
// =====================================================================
if (!defined('AK')) { http_response_code(404); exit; }

define('DB_HOST', 'localhost');
define('DB_NAME', 'ard1e7zcom_odev');
define('DB_USER', 'ard1e7zcom_odev');
define('DB_PASS', '%s#x3-lpV(;[s?Gh');

// true: siteye giren herkes veli hesabı açabilir.
// false (önerilen): sadece İLK hesap açılabilir, sonra kayıt kapanır.
define('KAYIT_ACIK', false);
