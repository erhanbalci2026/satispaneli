<?php
// ERHAN DEMO Sipariş Paneli - Kurulum sihirbazı. Kurulumdan sonra bu dosya SİLİNMELİDİR.
header('Content-Type: text/html; charset=utf-8');
$done = false; $err = ''; $deleted = false;
$exists = is_file(__DIR__ . '/config.php');
$checks = [
  'PHP 7.4 veya üzeri (sizde: ' . PHP_VERSION . ')' => version_compare(PHP_VERSION, '7.4.0', '>='),
  'pdo_mysql eklentisi' => extension_loaded('pdo_mysql'),
  'fileinfo eklentisi' => extension_loaded('fileinfo'),
  'Klasöre yazma izni (config.php oluşturmak için)' => is_writable(__DIR__),
  'uploads klasörüne yazma izni' => is_dir(__DIR__ . '/uploads') && is_writable(__DIR__ . '/uploads'),
];
$ok = !in_array(false, $checks, true);
$v = ['host' => 'localhost', 'name' => '', 'user' => '', 'aname' => '', 'auser' => ''];
if (!$exists && $ok && $_SERVER['REQUEST_METHOD'] === 'POST') {
  foreach ($v as $k => $_) $v[$k] = trim($_POST[$k] ?? '');
  $dbpass = $_POST['pass'] ?? ''; $apass = $_POST['apass'] ?? '';
  try {
    if ($v['name'] === '' || $v['user'] === '') throw new Exception('Veritabanı adı ve kullanıcısı gerekli.');
    if ($v['aname'] === '' || !preg_match('/^[A-Za-z0-9._-]{3,40}$/', $v['auser'])) throw new Exception('Ad soyad ve kullanıcı adı (3-40 karakter, harf/rakam/._-) gerekli.');
    if (strlen($apass) < 8) throw new Exception('Yönetici şifresi en az 8 karakter olmalı.');
    try {
      $db = new PDO("mysql:host={$v['host']};dbname={$v['name']};charset=utf8mb4", $v['user'], $dbpass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    } catch (PDOException $e) { throw new Exception('Veritabanına bağlanılamadı: ' . $e->getMessage()); }
    $db->exec("CREATE TABLE IF NOT EXISTS users (
      id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL, username VARCHAR(60) NOT NULL UNIQUE,
      pass_hash VARCHAR(255) NOT NULL, role VARCHAR(10) NOT NULL DEFAULT 'user', perms TEXT NULL,
      active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS orders (
      id INT AUTO_INCREMENT PRIMARY KEY, created_at DATETIME NOT NULL, customer VARCHAR(255) NOT NULL,
      staff VARCHAR(120) NOT NULL DEFAULT '', status VARCHAR(40) NOT NULL, assignee INT NULL, created_by INT NULL,
      amount DECIMAL(14,2) NOT NULL DEFAULT 0, net_amount DECIMAL(14,2) NOT NULL DEFAULT 0, vat_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
      dekont_file VARCHAR(120) NULL, dekont_name VARCHAR(190) NULL, invoice_file VARCHAR(120) NULL, invoice_name VARCHAR(190) NULL, invoice TINYINT(1) NOT NULL DEFAULT 0,
      items LONGTEXT NULL, note VARCHAR(500) NULL, INDEX(assignee), INDEX(created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 AUTO_INCREMENT=10001");
    $db->exec("CREATE TABLE IF NOT EXISTS products (id INT AUTO_INCREMENT PRIMARY KEY, brand VARCHAR(100) NOT NULL, barcode VARCHAR(40) NOT NULL UNIQUE, name VARCHAR(255) NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS settings (k VARCHAR(50) PRIMARY KEY, v VARCHAR(255) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS login_attempts (id INT AUTO_INCREMENT PRIMARY KEY, ip VARCHAR(45) NOT NULL, ts INT NOT NULL, INDEX(ip), INDEX(ts)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if ((int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0) throw new Exception('Bu veritabanında zaten kullanıcı var. Boş bir veritabanı kullanın.');
    $perms = []; foreach (['view_all','create_order','change_status','dekont_invoice','view_reports','assign_tasks','settings','manage_products'] as $p) $perms[$p] = true;
    $db->prepare('INSERT INTO users (name,username,pass_hash,role,perms,active,created_at) VALUES (?,?,?,?,?,1,NOW())')
       ->execute([$v['aname'], $v['auser'], password_hash($apass, PASSWORD_DEFAULT), 'admin', json_encode($perms)]);
    $db->prepare("INSERT INTO settings (k,v) VALUES ('defaultVat','20') ON DUPLICATE KEY UPDATE v=v")->execute();
    $cfg = "<?php\ndefine('DB_HOST', " . var_export($v['host'], true) . ");\ndefine('DB_NAME', " . var_export($v['name'], true) . ");\ndefine('DB_USER', " . var_export($v['user'], true) . ");\ndefine('DB_PASS', " . var_export($dbpass, true) . ");\n";
    if (file_put_contents(__DIR__ . '/config.php', $cfg) === false) throw new Exception('config.php yazılamadı.');
    @chmod(__DIR__ . '/config.php', 0640);
    $done = true; $deleted = @unlink(__FILE__);
  } catch (Exception $e) { $err = $e->getMessage(); }
}
function h($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
?><!DOCTYPE html><html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">
<title>Kurulum</title><style>
body{font-family:Arial,sans-serif;background:#F4F5F7;color:#1F2937;margin:0;padding:24px}.c{max-width:520px;margin:auto;background:#fff;border:1px solid #e5e7eb;border-radius:6px;padding:24px}
h1{font-size:20px;margin:0 0 4px}h2{font-size:15px;margin:20px 0 8px;border-top:1px solid #eee;padding-top:16px}label{display:block;font-size:13px;font-weight:bold;margin:10px 0 4px}
input{width:100%;box-sizing:border-box;padding:9px;border:1px solid #d1d5db;border-radius:4px}button{margin-top:18px;width:100%;padding:11px;background:#C8102E;color:#fff;border:0;border-radius:4px;font-weight:bold;cursor:pointer}
.e{background:#FEF2F2;border:1px solid #FECACA;color:#991B1B;padding:10px;border-radius:4px;margin:12px 0;font-size:13px}.o{background:#ECFDF5;border:1px solid #A7F3D0;color:#065F46;padding:12px;border-radius:4px;font-size:14px}
li{font-size:13px;margin:4px 0}.y{color:#059669}.n{color:#DC2626}</style></head><body><div class="c">
<h1>ERHAN DEMO · Sipariş Paneli Kurulumu</h1>
<?php if ($done): ?>
  <div class="o"><b>Kurulum tamamlandı.</b><br>
  <?= $deleted ? 'install.php güvenlik için otomatik silindi.' : '<b style="color:#991B1B">ÖNEMLİ: install.php silinemedi. FTP ile hemen kendiniz silin!</b>' ?><br><br>
  <a href="index.html"><b>Panele git ve giriş yap →</b></a></div>
<?php elseif ($exists): ?>
  <div class="e">Kurulum zaten yapılmış (config.php mevcut). Güvenlik için <b>install.php dosyasını FTP'den silin</b>. Yeniden kurmak için önce config.php'yi silmeniz gerekir.</div>
<?php else: ?>
  <ul><?php foreach ($checks as $t => $r): ?><li class="<?= $r ? 'y' : 'n' ?>"><?= $r ? '✔' : '✘' ?> <?= h($t) ?></li><?php endforeach; ?></ul>
  <?php if ($err): ?><div class="e"><?= h($err) ?></div><?php endif; ?>
  <?php if (!$ok): ?><div class="e">Kırmızı maddeleri düzeltmeden kurulum yapılamaz. Hosting firmanızın desteğine bildirin.</div><?php else: ?>
  <form method="post"><h2>1) Veritabanı bilgileri</h2>
    <label>Sunucu (genelde localhost)</label><input name="host" value="<?= h($v['host']) ?>" required>
    <label>Veritabanı adı</label><input name="name" value="<?= h($v['name']) ?>" required>
    <label>Veritabanı kullanıcısı</label><input name="user" value="<?= h($v['user']) ?>" required>
    <label>Veritabanı şifresi</label><input name="pass" type="password" autocomplete="off">
    <h2>2) Yönetici (Admin) hesabı</h2>
    <label>Ad Soyad</label><input name="aname" value="<?= h($v['aname']) ?>" required>
    <label>Kullanıcı adı</label><input name="auser" value="<?= h($v['auser']) ?>" required autocomplete="off">
    <label>Şifre (en az 8 karakter)</label><input name="apass" type="password" required autocomplete="new-password">
    <button type="submit">Kurulumu Başlat</button></form>
  <?php endif; ?>
<?php endif; ?>
</div></body></html>
