<?php
// ERHAN DEMO Sipariş Paneli - API (PHP + MySQL)
if (!is_file(__DIR__ . '/config.php')) { header('Content-Type: application/json; charset=utf-8'); http_response_code(503); echo '{"error":"Kurulum yapılmamış. Önce install.php dosyasını çalıştırın."}'; exit; }
require __DIR__ . '/config.php';
date_default_timezone_set('Europe/Istanbul');
const PERMS = ['view_all','create_order','change_status','dekont_invoice','view_reports','assign_tasks','settings','manage_products'];
const STATUSES = ['Hazırlanıyor','Sevkiyata Hazır','Fatura Bekleniyor'];
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
session_name('ERHANSESS'); session_start();
header('Content-Type: application/json; charset=utf-8'); header('X-Content-Type-Options: nosniff'); header('Cache-Control: no-store');

function out($d, $c = 200) { http_response_code($c); echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); exit; }
function fail($m, $c = 400) { out(['error' => $m], $c); }
function clean($s, $max = 255) { $s = preg_replace('/[<>"`\\\\\x00-\x1F]/u', '', (string)$s); return mb_substr(trim((string)$s), 0, $max); }
function num($v) { return is_numeric($v) ? round((float)$v, 4) : 0.0; }
function cleanPerms($p) { $o = []; foreach (PERMS as $k) $o[$k] = !empty($p[$k]); return $o; }
function pub($r) { return ['id' => (int)$r['id'], 'name' => $r['name'], 'username' => $r['username'], 'role' => $r['role'],
  'perms' => json_decode($r['perms'] ?: '{}', true) ?: new stdClass, 'active' => (bool)$r['active']]; }
function can($u, $p) { return $u['role'] === 'admin' || !empty(((array)$u['perms'])[$p]); }
function orderOut($r) { return ['id' => (int)$r['id'], 'date' => substr($r['created_at'], 0, 16), 'customer' => $r['customer'],
  'amount' => (float)$r['amount'], 'netAmount' => (float)$r['net_amount'], 'vatAmount' => (float)$r['vat_amount'], 'staff' => $r['staff'],
  'status' => $r['status'], 'assignee' => $r['assignee'] !== null ? (int)$r['assignee'] : null, 'dekont' => !empty($r['dekont_file']),
  'invoice' => !empty($r['invoice_file']), 'invoiceName' => $r['invoice_name'] ?? null, 'note' => $r['note'] ?? '', 'dekontName' => $r['dekont_name'] ?? null, 'items' => json_decode($r['items'] ?: '[]', true) ?: []]; }

try {
  $db = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
  $db->exec("SET time_zone = '+03:00'");
} catch (Exception $e) { fail('Veritabanına bağlanılamadı. config.php bilgilerini kontrol edin.', 500); }

function ensureProducts() { global $db; static $d = false; if ($d) return;
  $db->exec("CREATE TABLE IF NOT EXISTS products (id INT AUTO_INCREMENT PRIMARY KEY, brand VARCHAR(100) NOT NULL, barcode VARCHAR(40) NOT NULL UNIQUE,
    name VARCHAR(255) NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); $d = true; }
function productOut($r) { return ['id' => (int)$r['id'], 'brand' => $r['brand'], 'barcode' => $r['barcode'], 'name' => $r['name'], 'active' => (bool)$r['active']]; }
function productInput($in) {
  $brand = clean($in['brand'] ?? '', 100); $bc = trim((string)($in['barcode'] ?? '')); $name = clean($in['name'] ?? '', 255);
  if ($brand === '' || $name === '') fail('Marka ve ürün adı gerekli.');
  if (!preg_match('/^[A-Za-z0-9._-]{3,40}$/', $bc)) fail('Barkod 3-40 karakter olmalı (harf, rakam, nokta, tire, alt çizgi).');
  return [$brand, $bc, $name]; }
function storeDir($kind) { $d = __DIR__ . '/uploads/' . $kind; if (!is_dir($d)) @mkdir($d, 0755, true); return $d; }
function filePath($kind, $name) { $name = basename((string)$name); if ($name === '') return null;
  foreach ([__DIR__ . "/uploads/$kind/$name", __DIR__ . "/uploads/$name"] as $p) if (is_file($p)) return $p; return null; }
function saveUpload($kind, $maxMb, &$orig) {
  if (empty($_FILES['file'])) fail('Dosya seçilmedi.');
  $f = $_FILES['file'];
  if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE) fail('Dosya sunucunun yükleme sınırını aşıyor. Hosting panelinden PHP upload_max_filesize değerini artırın veya daha küçük dosya yükleyin.');
  if ($f['error'] !== UPLOAD_ERR_OK) fail('Dosya yüklenemedi.');
  if ($f['size'] > $maxMb * 1024 * 1024) fail("Dosya en fazla {$maxMb} MB olabilir.");
  $ext = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'][(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name'])] ?? null;
  if (!$ext) fail('Yalnızca PDF, JPG veya PNG yüklenebilir.');
  $name = bin2hex(random_bytes(12)) . '.' . $ext;
  if (!move_uploaded_file($f['tmp_name'], storeDir($kind) . '/' . $name)) fail('Dosya kaydedilemedi. uploads klasörünün yazma iznini kontrol edin.', 500);
  $orig = clean($f['name'], 190); return $name; }
function sendFile($p, $disp, $fname) {
  header_remove('Content-Type');
  header('Content-Type: ' . (['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'png' => 'image/png'][pathinfo($p, PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
  header('Content-Disposition: ' . $disp . '; filename="' . $fname . '.' . pathinfo($p, PATHINFO_EXTENSION) . '"');
  header('Content-Length: ' . filesize($p)); readfile($p); exit; }
function settings() { global $db; $s = ['defaultVat' => 20.0];
  foreach ($db->query('SELECT k,v FROM settings') as $r) if ($r['k'] === 'defaultVat') $s['defaultVat'] = (float)$r['v']; return $s; }
function me() { global $db; if (empty($_SESSION['uid'])) return null;
  $s = $db->prepare('SELECT * FROM users WHERE id=? AND active=1'); $s->execute([$_SESSION['uid']]); $r = $s->fetch(); return $r ? pub($r) : null; }
function loadOrder($u, $id) { global $db; $s = $db->prepare('SELECT * FROM orders WHERE id=?'); $s->execute([(int)$id]); $r = $s->fetch();
  if (!$r) fail('Sipariş bulunamadı.', 404);
  if (!can($u, 'view_all') && (int)$r['assignee'] !== $u['id']) fail('Bu siparişe erişim yetkiniz yok.', 403); return $r; }
function otherAdmins($id) { global $db; $s = $db->prepare("SELECT COUNT(*) FROM users WHERE role='admin' AND active=1 AND id<>?"); $s->execute([$id]); return (int)$s->fetchColumn(); }

if (empty($_SESSION['mig_inv'])) {
  try { if (!$db->query("SHOW COLUMNS FROM orders LIKE 'invoice_file'")->fetch())
    $db->exec("ALTER TABLE orders ADD COLUMN invoice_file VARCHAR(120) NULL, ADD COLUMN invoice_name VARCHAR(190) NULL");
    $_SESSION['mig_inv'] = 1; } catch (Exception $e) {}
}
if (empty($_SESSION['mig_note'])) {
  try { if (!$db->query("SHOW COLUMNS FROM orders LIKE 'note'")->fetch()) $db->exec("ALTER TABLE orders ADD COLUMN note VARCHAR(500) NULL");
    $_SESSION['mig_note'] = 1; } catch (Exception $e) {}
}
$a = $_GET['a'] ?? ''; $method = $_SERVER['REQUEST_METHOD'];
if ($method === 'POST' && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest') fail('Geçersiz istek.', 403);
$in = json_decode(file_get_contents('php://input'), true); if (!is_array($in)) $in = [];

if ($a === 'me') { $u = me(); out($u ? ['user' => $u, 'settings' => settings()] : ['user' => null]); }
if ($a === 'login' && $method === 'POST') {
  $ip = $_SERVER['REMOTE_ADDR'] ?? '0';
  $db->prepare('DELETE FROM login_attempts WHERE ts<?')->execute([time() - 900]);
  $s = $db->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip=?'); $s->execute([$ip]);
  if ((int)$s->fetchColumn() >= 8) fail('Çok fazla hatalı deneme. 15 dakika sonra tekrar deneyin.', 429);
  $s = $db->prepare('SELECT * FROM users WHERE username=?'); $s->execute([trim((string)($in['username'] ?? ''))]); $r = $s->fetch();
  if (!$r || !password_verify((string)($in['password'] ?? ''), $r['pass_hash'])) {
    $db->prepare('INSERT INTO login_attempts (ip,ts) VALUES (?,?)')->execute([$ip, time()]); usleep(400000);
    fail('Kullanıcı adı veya şifre hatalı.', 401); }
  if (!$r['active']) fail('Bu hesap devre dışı. Yöneticinizle iletişime geçin.', 403);
  $db->prepare('DELETE FROM login_attempts WHERE ip=?')->execute([$ip]);
  session_regenerate_id(true); $_SESSION['uid'] = (int)$r['id'];
  out(['user' => pub($r), 'settings' => settings()]);
}
if ($a === 'logout' && $method === 'POST') { $_SESSION = []; session_destroy(); out(['ok' => true]); }

$u = me(); if (!$u) fail('Oturum gerekli.', 401);
$admin = $u['role'] === 'admin';

switch ($a) {
case 'orders':
  $sql = 'SELECT * FROM orders' . (can($u, 'view_all') ? '' : ' WHERE assignee=' . (int)$u['id']) . ' ORDER BY id DESC LIMIT 5000';
  out(['orders' => array_map('orderOut', $db->query($sql)->fetchAll())]);

case 'order_create':
  if (!can($u, 'create_order')) fail('Sipariş girme yetkiniz yok.', 403);
  $customer = clean($in['customer'] ?? ''); if ($customer === '') fail('Müşteri / cari unvanı gerekli.');
  $items = []; $net = $vat = $gross = 0.0;
  foreach (array_slice((array)($in['items'] ?? []), 0, 200) as $it) {
    if (!is_array($it)) continue;
    $row = ['sku' => clean($it['sku'] ?? '', 60), 'name' => clean($it['name'] ?? '', 200), 'qty' => num($it['qty'] ?? 0), 'price' => num($it['price'] ?? 0),
      'grossUnitPrice' => num($it['grossUnitPrice'] ?? 0), 'discount' => num($it['discount'] ?? 0), 'vat' => num($it['vat'] ?? 0),
      'netTotal' => num($it['netTotal'] ?? 0), 'vatTotal' => num($it['vatTotal'] ?? 0), 'grossTotal' => num($it['grossTotal'] ?? 0)];
    if ($row['qty'] <= 0) continue;
    $items[] = $row; $net += $row['netTotal']; $vat += $row['vatTotal']; $gross += $row['grossTotal'];
  }
  if (!$items) fail('Siparişte en az bir ürün satırı olmalı.');
  $status = in_array($in['status'] ?? '', STATUSES, true) ? $in['status'] : STATUSES[0];
  $db->prepare('INSERT INTO orders (created_at,customer,staff,status,created_by,amount,net_amount,vat_amount,items,note) VALUES (NOW(),?,?,?,?,?,?,?,?,?)')
     ->execute([$customer, clean($in['staff'] ?? '', 120), $status, $u['id'], round($gross, 2), round($net, 2), round($vat, 2), json_encode($items, JSON_UNESCAPED_UNICODE), clean($in['note'] ?? '', 500)]);
  out(['order' => orderOut(loadOrder($u, $db->lastInsertId()))]);

case 'order_update':
  $o = loadOrder($u, $in['id'] ?? 0); $set = []; $par = [];
  if (array_key_exists('status', $in)) {
    if (!can($u, 'change_status')) fail('Durum değiştirme yetkiniz yok.', 403);
    if (!in_array($in['status'], STATUSES, true)) fail('Geçersiz durum.');
    $set[] = 'status=?'; $par[] = $in['status']; }
  if (array_key_exists('assignee', $in)) {
    if (!can($u, 'assign_tasks')) fail('Görevlendirme yetkiniz yok.', 403);
    $aid = $in['assignee'] ? (int)$in['assignee'] : null;
    if ($aid) { $s = $db->prepare('SELECT id FROM users WHERE id=? AND active=1'); $s->execute([$aid]); if (!$s->fetch()) fail('Geçersiz kullanıcı.'); }
    $set[] = 'assignee=?'; $par[] = $aid; }
  if ($set) { $par[] = $o['id']; $db->prepare('UPDATE orders SET ' . implode(',', $set) . ' WHERE id=?')->execute($par); }
  $r = $db->prepare('SELECT * FROM orders WHERE id=?'); $r->execute([$o['id']]); out(['order' => orderOut($r->fetch())]);

case 'dekont_upload':
  if (!can($u, 'dekont_invoice')) fail('Dekont işlemleri için yetkiniz yok.', 403);
  $o = loadOrder($u, $_POST['id'] ?? 0);
  $name = saveUpload('dekontlar', 5, $orig);
  if ($old = filePath('dekontlar', $o['dekont_file'])) @unlink($old);
  $db->prepare('UPDATE orders SET dekont_file=?, dekont_name=? WHERE id=?')->execute([$name, $orig, $o['id']]);
  out(['order' => orderOut(loadOrder($u, $o['id']))]);

case 'invoice_upload':
  if (!can($u, 'dekont_invoice')) fail('Fatura işlemleri için yetkiniz yok.', 403);
  $o = loadOrder($u, $_POST['id'] ?? 0);
  $name = saveUpload('faturalar', 10, $orig);
  if ($old = filePath('faturalar', $o['invoice_file'])) @unlink($old);
  $db->prepare('UPDATE orders SET invoice_file=?, invoice_name=?, invoice=1 WHERE id=?')->execute([$name, $orig, $o['id']]);
  out(['order' => orderOut(loadOrder($u, $o['id']))]);

case 'invoice_delete':
  if (!can($u, 'dekont_invoice')) fail('Fatura işlemleri için yetkiniz yok.', 403);
  $o = loadOrder($u, $in['id'] ?? 0);
  if ($old = filePath('faturalar', $o['invoice_file'])) @unlink($old);
  $db->prepare('UPDATE orders SET invoice_file=NULL, invoice_name=NULL, invoice=0 WHERE id=?')->execute([$o['id']]);
  out(['order' => orderOut(loadOrder($u, $o['id']))]);

case 'invoice':
  $o = loadOrder($u, $_GET['id'] ?? 0); $p = filePath('faturalar', $o['invoice_file']);
  if (!$p) fail('Bu sipariş için yüklenmiş fatura yok.', 404);
  sendFile($p, 'attachment', 'fatura-' . (int)$o['id']);

case 'dekont':
  $o = loadOrder($u, $_GET['id'] ?? 0); $p = filePath('dekontlar', $o['dekont_file']);
  if (!$p) fail('Dekont bulunamadı.', 404);
  sendFile($p, 'inline', 'dekont-' . (int)$o['id']);

case 'users_basic':
  out(['users' => array_map(function ($r) { return ['id' => (int)$r['id'], 'name' => $r['name'], 'username' => $r['username'], 'active' => (bool)$r['active']]; },
    $db->query('SELECT id,name,username,active FROM users ORDER BY name')->fetchAll())]);

case 'users':
  if (!$admin) fail('Yetkiniz yok.', 403);
  out(['users' => array_map('pub', $db->query('SELECT * FROM users ORDER BY id')->fetchAll())]);

case 'user_create':
  if (!$admin) fail('Yetkiniz yok.', 403);
  $name = clean($in['name'] ?? '', 120); $un = trim((string)($in['username'] ?? '')); $pw = (string)($in['password'] ?? '');
  if ($name === '' || !preg_match('/^[A-Za-z0-9._-]{3,40}$/', $un)) fail('Ad soyad ve kullanıcı adı (3-40 karakter, harf/rakam/._-) gerekli.');
  if (strlen($pw) < 8) fail('Şifre en az 8 karakter olmalı.');
  $s = $db->prepare('SELECT id FROM users WHERE username=?'); $s->execute([$un]); if ($s->fetch()) fail('Bu kullanıcı adı zaten kullanılıyor.');
  $role = ($in['role'] ?? '') === 'admin' ? 'admin' : 'user';
  $db->prepare('INSERT INTO users (name,username,pass_hash,role,perms,active,created_at) VALUES (?,?,?,?,?,1,NOW())')
     ->execute([$name, $un, password_hash($pw, PASSWORD_DEFAULT), $role, json_encode(cleanPerms($in['perms'] ?? []))]);
  out(['ok' => true]);

case 'user_update':
  if (!$admin) fail('Yetkiniz yok.', 403);
  $id = (int)($in['id'] ?? 0); $s = $db->prepare('SELECT * FROM users WHERE id=?'); $s->execute([$id]); $t = $s->fetch();
  if (!$t) fail('Kullanıcı bulunamadı.', 404);
  $self = $id === $u['id']; $set = []; $par = [];
  if (isset($in['perms'])) { $set[] = 'perms=?'; $par[] = json_encode(cleanPerms($in['perms'])); }
  if (isset($in['password'])) { if (strlen((string)$in['password']) < 8) fail('Şifre en az 8 karakter olmalı.');
    $set[] = 'pass_hash=?'; $par[] = password_hash((string)$in['password'], PASSWORD_DEFAULT); }
  if (isset($in['role'])) { if ($self) fail('Kendi rolünüzü değiştiremezsiniz.');
    $role = $in['role'] === 'admin' ? 'admin' : 'user';
    if ($t['role'] === 'admin' && $role !== 'admin' && otherAdmins($id) < 1) fail('Sistemde en az bir aktif admin kalmalı.');
    $set[] = 'role=?'; $par[] = $role; }
  if (isset($in['active'])) { if ($self) fail('Kendi hesabınızı devre dışı bırakamazsınız.');
    if (!$in['active'] && $t['role'] === 'admin' && otherAdmins($id) < 1) fail('Sistemde en az bir aktif admin kalmalı.');
    $set[] = 'active=?'; $par[] = $in['active'] ? 1 : 0; }
  if ($set) { $par[] = $id; $db->prepare('UPDATE users SET ' . implode(',', $set) . ' WHERE id=?')->execute($par); }
  $s->execute([$id]); out(['user' => pub($s->fetch())]);

case 'user_delete':
  if (!$admin) fail('Yetkiniz yok.', 403);
  $id = (int)($in['id'] ?? 0); if ($id === $u['id']) fail('Kendi hesabınızı silemezsiniz.');
  $s = $db->prepare('SELECT role FROM users WHERE id=?'); $s->execute([$id]); $t = $s->fetch(); if (!$t) fail('Kullanıcı bulunamadı.', 404);
  if ($t['role'] === 'admin' && otherAdmins($id) < 1) fail('Sistemde en az bir aktif admin kalmalı.');
  $db->prepare('UPDATE orders SET assignee=NULL WHERE assignee=?')->execute([$id]);
  $db->prepare('DELETE FROM users WHERE id=?')->execute([$id]); out(['ok' => true]);

case 'products':
  ensureProducts();
  out(['products' => array_map('productOut', $db->query('SELECT * FROM products ORDER BY brand, name')->fetchAll())]);

case 'product_create':
  if (!can($u, 'manage_products')) fail('Ürün yönetimi için yetkiniz yok.', 403);
  ensureProducts(); [$b, $bc, $n] = productInput($in);
  $s = $db->prepare('SELECT id FROM products WHERE barcode=?'); $s->execute([$bc]); if ($s->fetch()) fail('Bu barkod zaten kayıtlı.');
  $db->prepare('INSERT INTO products (brand,barcode,name,active,created_at) VALUES (?,?,?,1,NOW())')->execute([$b, $bc, $n]);
  out(['ok' => true]);

case 'product_update':
  if (!can($u, 'manage_products')) fail('Ürün yönetimi için yetkiniz yok.', 403);
  ensureProducts(); $id = (int)($in['id'] ?? 0);
  $s = $db->prepare('SELECT * FROM products WHERE id=?'); $s->execute([$id]); $cur = $s->fetch(); if (!$cur) fail('Ürün bulunamadı.', 404);
  [$b, $bc, $n] = productInput(array_merge(['brand' => $cur['brand'], 'barcode' => $cur['barcode'], 'name' => $cur['name']], array_intersect_key($in, ['brand' => 1, 'barcode' => 1, 'name' => 1])));
  $s = $db->prepare('SELECT id FROM products WHERE barcode=? AND id<>?'); $s->execute([$bc, $id]); if ($s->fetch()) fail('Bu barkod başka bir üründe kayıtlı.');
  $act = isset($in['active']) ? ($in['active'] ? 1 : 0) : (int)$cur['active'];
  $db->prepare('UPDATE products SET brand=?, barcode=?, name=?, active=? WHERE id=?')->execute([$b, $bc, $n, $act, $id]);
  out(['ok' => true]);

case 'product_delete':
  if (!can($u, 'manage_products')) fail('Ürün yönetimi için yetkiniz yok.', 403);
  ensureProducts(); $db->prepare('DELETE FROM products WHERE id=?')->execute([(int)($in['id'] ?? 0)]); out(['ok' => true]);

case 'settings_save':
  if (!can($u, 'settings')) fail('Ayarlar için yetkiniz yok.', 403);
  $v = (float)($in['defaultVat'] ?? 20); if ($v < 0 || $v > 100) fail('KDV oranı 0-100 arasında olmalı.');
  $db->prepare("INSERT INTO settings (k,v) VALUES ('defaultVat',?) ON DUPLICATE KEY UPDATE v=VALUES(v)")->execute([(string)$v]);
  out(['settings' => settings()]);

default: fail('Bilinmeyen işlem.', 404);
}
