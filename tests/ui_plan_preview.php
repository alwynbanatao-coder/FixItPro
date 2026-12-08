<?php
// Current templates with synthetic data only. Never loads authentication or a database.
if (PHP_SAPI !== 'cli-server' || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'], true)
    || $_SERVER['REQUEST_METHOD'] !== 'GET') { http_response_code(403); exit; }
$root = dirname(__DIR__);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (preg_match('~^/assets/(css/[a-z_-]+\.css|js/[a-z_-]+\.js|data/bacolod-land\.geojson|uploads/FixitProLogo-removebg-preview\.png)$~D', $path)) {
    $ext = pathinfo($path, PATHINFO_EXTENSION);
    header('Content-Type: '.(['css'=>'text/css','js'=>'application/javascript','geojson'=>'application/json','png'=>'image/png'][$ext]));
    readfile($root.$path); exit;
}
if (in_array($path, ['/login.php','/register.php'], true)) { require __DIR__.'/registration553_preview.php'; exit; }
if ($path === '/worker/dashboard.php') { require __DIR__.'/readiness555_preview.php'; exit; }
if ($path === '/' || $path === '/index.php') { require __DIR__.'/public554_preview.php'; exit; }
if (!in_array($path, ['/book','/admin','/map'], true)) { http_response_code(404); exit; }
require_once $root.'/includes/svg_icons.php';
require_once $root.'/includes/service_area.php';
require_once $root.'/includes/classes/AppointmentValidator.php';
require_once $root.'/includes/classes/BookingService.php';
define('BASE_URL','');
if (!function_exists('e')) { function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); } }
if (!function_exists('csrf')) { function csrf(): string { return 'synthetic'; } }
if (!function_exists('getBacolodBarangayCoordinates')) { function getBacolodBarangayCoordinates(): array { return ['Alijis'=>[10.627,122.968]]; } }
echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
foreach (['main','enhancements','dashboard','dashboard-enhancements','workflow'] as $css) echo '<link rel="stylesheet" href="/assets/css/'.$css.'.css">';
echo '</head><body><main style="padding:16px">';
if ($path === '/book') {
    $confirmedBooking = $preselectedWorker = null;
    $error = ''; $preCatId = 0; $prefillBarangay = $prefillStreet = ''; $submittedIdempotencyToken = str_repeat('a',64);
    $user = ['lat'=>null,'lng'=>null,'phone'=>'','name'=>'Synthetic Customer','address'=>''];
    $categories = [['id'=>1,'name'=>'Plumbing','icon'=>'wrench']]; $validCategoryIds = [1];
    $bacolod_barangays = ['Alijis'];
    echo '<script src="/assets/js/app.js" defer></script>';
    $source = file_get_contents($root.'/customer/book.php');
    $source = substr($source, strpos($source, '$pageTitle'));
    $source = str_replace(["include __DIR__ . '/../includes/header.php';","include __DIR__ . '/../includes/footer.php';"], '', $source);
    $source = str_replace('__DIR__', var_export($root.'/customer',true), $source);
    eval($source);
} elseif ($path === '/admin') {
    $source = file_get_contents($root.'/admin/bookings.php');
    $start = strpos($source, '<dialog id="overtimeModal"');
    $end = strpos($source, '</dialog>', $start) + strlen('</dialog>');
    echo '<button id="openBilling" class="btn btn-primary" onclick="document.getElementById(\'overtimeModal\').showModal()">Review billing</button>';
    eval('?>'.substr($source,$start,$end-$start));
    echo '<script>function closeOvertimeModal(){document.getElementById("overtimeModal").close()} function recalcPrice(){}</script>';
} else {
    echo '<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"><div id="map" style="height:75vh"></div><script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script><script src="/assets/js/service_area.js"></script><script>const map=L.map("map");L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png",{attribution:"© OpenStreetMap contributors"}).addTo(map);const layer=FixItServiceArea.addLandOverlay(map,'.json_encode(getBacolodLandDisplay()).');map.fitBounds(layer.getBounds());</script>';
}
echo '</main></body></html>';
