<?php
/**
 * Evrak seti herkese açık indirme: /evrak/<kod>
 *
 * Giriş gerektirmez; erişim tahmin edilemeyen 64 karakterlik paylaşım koduyla sağlanır.
 * Set silindiğinde (Durum = 0) link çalışmaz.
 */

require_once __DIR__ . '/admin/db.php';
require_once __DIR__ . '/admin/includes/EvrakSetServis.php';

header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');

$kayit = EvrakSetServis::paylasimGetir(Database::getInstance(), $_GET['k'] ?? '');
$tam = $kayit ? BelgeHelper::tamYol($kayit['evrak_set_dosya_yolu']) : null;

if ($tam === null) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Evrak bulunamadı veya bağlantı kaldırılmış.');
}

$mimeler = [
    'zip'  => 'application/zip',
    'pdf'  => 'application/pdf',
    'doc'  => 'application/msword',
    'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
];
$ad = $kayit['evrak_set_dosya_adi'];
EvrakSetServis::gonder($tam, $ad, $mimeler[strtolower(pathinfo($ad, PATHINFO_EXTENSION))] ?? 'application/octet-stream');
