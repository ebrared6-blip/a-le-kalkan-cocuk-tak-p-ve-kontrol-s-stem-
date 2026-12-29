<?php
// QR kod telefonun normal kamerasıyla okutulursa bu sayfa açılır.
$k = isset($_GET['k']) ? preg_replace('/\D/', '', $_GET['k']) : '';
$k = substr($k, 0, 6);
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
$base = ($https ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
$link = 'ailekalkani://esle?k=' . $k . '&s=' . rawurlencode($base);
$h = function ($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); };
?><!DOCTYPE html>
<html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Aile Kalkanı – Telefonu bağla</title><link rel="icon" href="icon.svg">
<style>
body{margin:0;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#f4f6fb;color:#1d2433;display:flex;min-height:100vh;align-items:center;justify-content:center;padding:16px;box-sizing:border-box}
.c{background:#fff;border:1px solid #e4e8f0;border-radius:16px;padding:24px;max-width:420px;width:100%;text-align:center}
.code{font-size:40px;letter-spacing:8px;font-weight:800;padding:12px;background:#e7ecff;color:#3b5bdb;border-radius:12px;margin:14px 0;font-family:ui-monospace,monospace}
a.b{display:block;background:#3b5bdb;color:#fff;text-decoration:none;padding:14px;border-radius:10px;font-weight:600;margin-top:10px}
a.s{display:block;color:#3b5bdb;margin-top:14px;font-size:14px}
p{color:#6b7385;font-size:14.5px}
</style></head><body><div class="c">
<img src="icon.svg" width="64" height="64" alt="">
<h2>Telefonu bağla</h2>
<?php if (strlen($k) === 6): ?>
<p>Aile Kalkanı uygulaması bu telefonda yüklüyse aşağıdaki düğmeye basın, bağlantı otomatik yapılır.</p>
<a class="b" href="<?= $h($link) ?>">Aile Kalkanı'nda aç ve bağlan</a>
<p style="margin-top:20px">Düğme çalışmazsa uygulamayı açıp bu kodu yazın:</p>
<div class="code"><?= $h($k) ?></div>
<?php else: ?>
<p>Geçersiz bağlantı. Ebeveyn panelindeki QR kodu tekrar okutun.</p>
<?php endif; ?>
<a class="s" href="kurulum.html">Uygulama yüklü değil mi? Kurulum rehberi ve indirme</a>
</div></body></html>
