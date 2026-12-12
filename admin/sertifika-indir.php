<?php
/**
 * KVKK Uyumluluk Sertifikası İndirme
 *
 * Sertifika kayıt tutulmadan istek anında üretilir. Firma Yönetimi sayfa yetkisi
 * ve firma kapsamı doğrulanmadan üretilmez.
 *
 * Kullanım: /admin/sertifika-indir.php?firma_id=12
 * Başarıda PDF, hatada JSON ({success:false, message}) döner.
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/PageAuth.php';
require_once __DIR__ . '/includes/SertifikaServis.php';
requireAuth();

$user = Auth::user();
$db = Database::getInstance();

$permissions = PageAuth::checkPagePermissions($user['kullanici_id'], $user['departman_id'], 'firma-yonetimi.php');

function sertifikaHatasi($kod, $mesaj) {
    http_response_code($kod);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['success' => false, 'message' => $mesaj], JSON_UNESCAPED_UNICODE);
    exit;
}

if (!$permissions['has_access']) {
    sertifikaHatasi(403, 'Bu sertifikaya erişim yetkiniz yok.');
}

$firmaId = (int)($_GET['firma_id'] ?? 0);
if ($firmaId <= 0) {
    sertifikaHatasi(400, 'Geçersiz firma kimliği.');
}

// Firma kapsamı kontrolü (Firma Yönetimi ile aynı kural)
$firmaScopeIds = PageAuth::firmaScopeIds($permissions, $user['firma_id'] ?? null);
if ($firmaScopeIds !== null && !in_array($firmaId, $firmaScopeIds, true)) {
    sertifikaHatasi(403, 'Bu sertifikaya erişim yetkiniz yok.');
}
if (!empty($permissions['can_view_own_records'])) {
    $sahip = $db->fetchOne(
        "SELECT firma_id FROM dbo.Firmalar WHERE firma_id = ? AND firma_olusturan_kullanici_id = ?",
        [$firmaId, $user['kullanici_id']]
    );
    if (!$sahip) {
        sertifikaHatasi(403, 'Bu sertifikaya erişim yetkiniz yok.');
    }
}

try {
    $veri = SertifikaServis::veri($db, $firmaId);
} catch (Exception $e) {
    sertifikaHatasi(422, $e->getMessage());
}

try {
    $pdf = SertifikaServis::pdf($veri);
} catch (Throwable $e) {
    error_log('Sertifika üretim hatası (Firma ID: ' . $firmaId . '): ' . $e->getMessage());
    sertifikaHatasi(500, 'Sertifika üretilemedi.');
}

$indirmeAdi = SertifikaServis::dosyaAdi($veri);

while (ob_get_level() > 0) {
    ob_end_clean();
}

header('Content-Type: application/pdf');
header('Content-Length: ' . strlen($pdf));
header('Content-Disposition: attachment; filename="' . $indirmeAdi . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=0, no-cache');
header('Pragma: no-cache');

echo $pdf;
exit;
