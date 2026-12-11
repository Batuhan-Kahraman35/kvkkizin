<?php
/**
 * Admin Panel - KVKK Tanımları
 *
 * Envanter ve Yetki Matrisi modüllerinin kullandığı listeler (veri kategorisi, amaç, tedbir vb.)
 * ve KVKK m.5 / m.6 hukuki sebepleri. Hukuki onaycı kayıtları buradan onaylar.
 */

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../includes/PageAuth.php';
require_once __DIR__ . '/../includes/KvkkServis.php';
requireAuth();

$user = Auth::user();
$db = Database::getInstance();

// Mevcut sayfanın bilgilerini al
$currentPagefile = basename($_SERVER['PHP_SELF']);
$pageinfo = $db->fetchOne("
    SELECT
        s.sayfalar_sayfa_adi,
        s.sayfalar_aciklama,
        m.menuler_menu_adi as menu_adi
    FROM Menu_Sayfalar s
    LEFT JOIN Menuler m ON s.sayfalar_menu_id = m.menuler_id
    WHERE s.sayfalar_sayfa_url LIKE ? AND s.sayfalar_durum = 1
", ['%' . $currentPagefile]);

$pageTitle = $pageinfo['sayfalar_sayfa_adi'] ?? 'KVKK Tanımları';
$pageDescription = $pageinfo['sayfalar_aciklama'] ?? '';
$menuAdi = $pageinfo['menu_adi'] ?? null;

// Sayfa yetkilerini kontrol et (onay işlemi düzenleme yetkisine bağlıdır)
$permissions = PageAuth::checkPagePermissions($user['kullanici_id'], $user['departman_id'], $currentPagefile);

if (!$permissions['has_access']) {
    PageAuth::accessDenied($permissions['error'] ?? 'Bu sayfaya erişim yetkiniz yok!');
}

$siteAyarlari = $db->fetchOne("SELECT TOP 1 site_ayarlari_site_title FROM dbo.tanim_site_ayarlari ORDER BY site_ayarlari_id DESC");
$siteTitle = $siteAyarlari['site_ayarlari_site_title'] ?? 'Örnek Yazılım Portal';

/**
 * POST'tan gelen ID listesini temizler
 */
function idListesi($deger) {
    if (!is_array($deger)) {
        $deger = explode(',', (string)$deger);
    }
    return array_values(array_unique(array_filter(array_map('intval', $deger), fn($i) => $i > 0)));
}

// AJAX işlemleri
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');

    $action = $_POST['action'] ?? '';
    $simdi = date('Y-m-d H:i:s');

    try {
        switch ($action) {
            case 'stats':
                $s = $db->fetchOne("
                    SELECT
                        (SELECT COUNT(*) FROM dbo.tanim_KvkkSecenekler) AS secenek,
                        (SELECT COUNT(*) FROM dbo.tanim_KvkkSecenekler WHERE kvkk_secenek_onaylandi = 0 AND Durum = 1) AS secenek_bekleyen,
                        (SELECT COUNT(*) FROM dbo.tanim_KvkkHukukiSebepler) AS sebep,
                        (SELECT COUNT(*) FROM dbo.tanim_KvkkHukukiSebepler WHERE kvkk_hukuki_sebep_onaylandi = 0 AND Durum = 1) AS sebep_bekleyen
                ");
                echo json_encode(['success' => true, 'data' => $s]);
                break;

            /* ================= SEÇENEKLER ================= */

            case 'ust_list':
                // Üst kayıt ve sektör seçimleri için (filtre + modal)
                $liste = $db->fetchAll("
                    SELECT kvkk_secenek_id, kvkk_secenek_tip, kvkk_secenek_adi, kvkk_secenek_ozel_nitelikli, kvkk_secenek_sektor_id
                    FROM dbo.tanim_KvkkSecenekler
                    WHERE kvkk_secenek_tip IN ('sektor', 'departman', 'veri_kategorisi')
                    ORDER BY kvkk_secenek_tip, kvkk_secenek_sira_no, kvkk_secenek_adi
                ");
                echo json_encode(['success' => true, 'data' => $liste]);
                break;

            case 'secenek_list':
                $where = ["1=1"];
                $params = [];

                $search = trim($_POST['search'] ?? '');
                if ($search !== '') {
                    $where[] = "(s.kvkk_secenek_adi LIKE ? OR s.kvkk_secenek_aciklama LIKE ?)";
                    $params[] = "%$search%";
                    $params[] = "%$search%";
                }
                if (($_POST['tip'] ?? '') !== '' && KvkkServis::tip($_POST['tip'])) {
                    $where[] = "s.kvkk_secenek_tip = ?";
                    $params[] = $_POST['tip'];
                }
                if (($_POST['ust'] ?? '') !== '') {
                    $where[] = "s.kvkk_secenek_ust_id = ?";
                    $params[] = (int)$_POST['ust'];
                }
                if (($_POST['sektor'] ?? '') !== '') {
                    if ($_POST['sektor'] === 'genel') {
                        $where[] = "s.kvkk_secenek_sektor_id IS NULL";
                    } else {
                        $where[] = "s.kvkk_secenek_sektor_id = ?";
                        $params[] = (int)$_POST['sektor'];
                    }
                }
                if (($_POST['onay'] ?? '') !== '') {
                    $where[] = "s.kvkk_secenek_onaylandi = ?";
                    $params[] = (int)$_POST['onay'];
                }
                if (($_POST['ozel'] ?? '') !== '') {
                    $where[] = "s.kvkk_secenek_ozel_nitelikli = ?";
                    $params[] = (int)$_POST['ozel'];
                }
                if (($_POST['status'] ?? '') !== '') {
                    $where[] = "s.Durum = ?";
                    $params[] = (int)$_POST['status'];
                }

                $liste = $db->fetchAll("
                    SELECT
                        s.kvkk_secenek_id,
                        s.kvkk_secenek_tip,
                        s.kvkk_secenek_kod,
                        s.kvkk_secenek_adi,
                        s.kvkk_secenek_aciklama,
                        s.kvkk_secenek_ozel_nitelikli,
                        s.kvkk_secenek_onaylandi,
                        s.kvkk_secenek_sira_no,
                        s.Durum,
                        u.kvkk_secenek_adi AS ust_adi,
                        sek.kvkk_secenek_adi AS sektor_adi
                    FROM dbo.tanim_KvkkSecenekler s
                    LEFT JOIN dbo.tanim_KvkkSecenekler u ON u.kvkk_secenek_id = s.kvkk_secenek_ust_id
                    LEFT JOIN dbo.tanim_KvkkSecenekler sek ON sek.kvkk_secenek_id = s.kvkk_secenek_sektor_id
                    WHERE " . implode(' AND ', $where) . "
                    ORDER BY CHARINDEX(',' + s.kvkk_secenek_tip + ',', ?), u.kvkk_secenek_sira_no, u.kvkk_secenek_adi, s.kvkk_secenek_sira_no, s.kvkk_secenek_adi
                ", array_merge($params, [',' . implode(',', array_keys(KvkkServis::TIPLER)) . ',']));
                echo json_encode(['success' => true, 'data' => $liste]);
                break;

            case 'secenek_get':
                $kayit = $db->fetchOne("SELECT * FROM dbo.tanim_KvkkSecenekler WHERE kvkk_secenek_id = ?", [(int)($_POST['id'] ?? 0)]);
                echo json_encode(['success' => (bool)$kayit, 'data' => $kayit]);
                break;

            case 'secenek_save':
                $id = (int)($_POST['kvkk_secenek_id'] ?? 0);

                if ($id > 0 && !$permissions['can_edit']) {
                    echo json_encode(['success' => false, 'message' => 'Düzenleme yetkiniz yok!']);
                    break;
                }
                if ($id == 0 && !$permissions['can_add']) {
                    echo json_encode(['success' => false, 'message' => 'Ekleme yetkiniz yok!']);
                    break;
                }

                $mevcut = null;
                if ($id > 0) {
                    $mevcut = $db->fetchOne("SELECT * FROM dbo.tanim_KvkkSecenekler WHERE kvkk_secenek_id = ?", [$id]);
                    if (!$mevcut) {
                        echo json_encode(['success' => false, 'message' => 'Kayıt bulunamadı!']);
                        break;
                    }
                    $tip = $mevcut['kvkk_secenek_tip']; // tip sonradan değiştirilemez
                } else {
                    $tip = $_POST['kvkk_secenek_tip'] ?? '';
                }

                $tanim = KvkkServis::tip($tip);
                if (!$tanim) {
                    echo json_encode(['success' => false, 'message' => 'Geçersiz tanım tipi!']);
                    break;
                }
                if ($id == 0 && $tanim['sistem']) {
                    echo json_encode(['success' => false, 'message' => 'Sistem tanımlarına yeni kayıt eklenemez!']);
                    break;
                }

                $adi = trim($_POST['kvkk_secenek_adi'] ?? '');
                if ($adi === '' || mb_strlen($adi) > 300) {
                    echo json_encode(['success' => false, 'message' => 'Ad boş olamaz ve en fazla 300 karakter olabilir!']);
                    break;
                }
                $aciklama = trim($_POST['kvkk_secenek_aciklama'] ?? '');
                if (mb_strlen($aciklama) > 1000) {
                    echo json_encode(['success' => false, 'message' => 'Açıklama en fazla 1000 karakter olabilir!']);
                    break;
                }

                $data = [
                    'kvkk_secenek_adi'       => $adi,
                    'kvkk_secenek_aciklama'  => $aciklama !== '' ? $aciklama : null,
                    'kvkk_secenek_sira_no'   => (int)($_POST['kvkk_secenek_sira_no'] ?? 0),
                    'kvkk_secenek_onaylandi' => isset($_POST['kvkk_secenek_onaylandi']) ? 1 : 0,
                ];

                $ustId = null;
                if (!$tanim['sistem']) {
                    // Üst kayıt
                    $ust = null;
                    if ($tanim['ust']) {
                        $ustId = (int)($_POST['kvkk_secenek_ust_id'] ?? 0);
                        $ust = $db->fetchOne(
                            "SELECT * FROM dbo.tanim_KvkkSecenekler WHERE kvkk_secenek_id = ? AND kvkk_secenek_tip = ?",
                            [$ustId, $tanim['ust']]
                        );
                        if (!$ust) {
                            echo json_encode(['success' => false, 'message' => KvkkServis::tip($tanim['ust'])['adi'] . ' seçilmelidir!']);
                            break;
                        }
                    }

                    // Sektör: departmanda seçilir, faaliyet departmandan alır
                    $sektorId = null;
                    if ($tanim['sektor']) {
                        $sektorId = (int)($_POST['kvkk_secenek_sektor_id'] ?? 0) ?: null;
                        if ($sektorId !== null && !$db->fetchOne(
                            "SELECT 1 AS var FROM dbo.tanim_KvkkSecenekler WHERE kvkk_secenek_id = ? AND kvkk_secenek_tip = 'sektor'",
                            [$sektorId]
                        )) {
                            echo json_encode(['success' => false, 'message' => 'Geçersiz sektör!']);
                            break;
                        }
                    } elseif ($ust) {
                        $sektorId = $ust['kvkk_secenek_sektor_id'];
                    }

                    // Özel nitelik: kategoride seçilir, veri türü kategoriden alır
                    if ($tanim['ozel']) {
                        $ozel = isset($_POST['kvkk_secenek_ozel_nitelikli']) ? 1 : 0;
                    } elseif ($ust) {
                        $ozel = (int)$ust['kvkk_secenek_ozel_nitelikli'];
                    } else {
                        $ozel = 0;
                    }

                    $data['kvkk_secenek_ust_id'] = $ustId;
                    $data['kvkk_secenek_sektor_id'] = $sektorId;
                    $data['kvkk_secenek_ozel_nitelikli'] = $ozel;
                    $data['Durum'] = isset($_POST['Durum']) ? 1 : 0;
                }

                // Aynı tip ve üst altında aynı ad ikinci kez olmasın
                $ayni = $db->fetchOne("
                    SELECT COUNT(*) AS adet FROM dbo.tanim_KvkkSecenekler
                    WHERE kvkk_secenek_tip = ? AND kvkk_secenek_adi = ?
                      AND ISNULL(kvkk_secenek_ust_id, 0) = ? AND kvkk_secenek_id <> ?
                ", [$tip, $adi, $tanim['sistem'] ? (int)$mevcut['kvkk_secenek_ust_id'] : (int)$ustId, $id])['adet'] ?? 0;
                if ($ayni > 0) {
                    echo json_encode(['success' => false, 'message' => 'Bu isimde bir kayıt zaten var!']);
                    break;
                }

                if ($id > 0) {
                    $data['GuncelleyenKullanici'] = $user['kullanici_id'];
                    $data['GuncellemeTarihi'] = $simdi;
                    $db->update('dbo.tanim_KvkkSecenekler', $data, ['kvkk_secenek_id' => $id]);

                    // Alt kayıtların devraldığı alanları eşitle
                    if ($tip === 'veri_kategorisi') {
                        $db->execute("
                            UPDATE dbo.tanim_KvkkSecenekler
                            SET kvkk_secenek_ozel_nitelikli = ?, GuncelleyenKullanici = ?, GuncellemeTarihi = ?
                            WHERE kvkk_secenek_ust_id = ? AND kvkk_secenek_ozel_nitelikli <> ?
                        ", [$data['kvkk_secenek_ozel_nitelikli'], $user['kullanici_id'], $simdi, $id, $data['kvkk_secenek_ozel_nitelikli']]);
                    } elseif ($tip === 'departman') {
                        $db->execute("
                            UPDATE dbo.tanim_KvkkSecenekler
                            SET kvkk_secenek_sektor_id = ?, GuncelleyenKullanici = ?, GuncellemeTarihi = ?
                            WHERE kvkk_secenek_ust_id = ? AND ISNULL(kvkk_secenek_sektor_id, 0) <> ISNULL(?, 0)
                        ", [$data['kvkk_secenek_sektor_id'], $user['kullanici_id'], $simdi, $id, $data['kvkk_secenek_sektor_id']]);
                    }

                    echo json_encode(['success' => true, 'message' => 'Kayıt güncellendi']);
                } else {
                    $data['kvkk_secenek_tip'] = $tip;
                    $data['OlusturanKullanici'] = $user['kullanici_id'];
                    $data['OlusturmaTarihi'] = $simdi;
                    $db->insert('dbo.tanim_KvkkSecenekler', $data);
                    echo json_encode(['success' => true, 'message' => 'Kayıt eklendi']);
                }
                break;

            case 'secenek_toggle':
                if (!$permissions['can_edit']) {
                    echo json_encode(['success' => false, 'message' => 'Düzenleme yetkiniz yok!']);
                    break;
                }
                $id = (int)($_POST['id'] ?? 0);
                $mevcut = $db->fetchOne("SELECT kvkk_secenek_tip, Durum FROM dbo.tanim_KvkkSecenekler WHERE kvkk_secenek_id = ?", [$id]);
                if (!$mevcut) {
                    echo json_encode(['success' => false, 'message' => 'Kayıt bulunamadı!']);
                    break;
                }
                if (KvkkServis::tip($mevcut['kvkk_secenek_tip'])['sistem'] ?? false) {
                    echo json_encode(['success' => false, 'message' => 'Sistem tanımları pasife alınamaz!']);
                    break;
                }
                $yeni = $mevcut['Durum'] ? 0 : 1;
                $db->update('dbo.tanim_KvkkSecenekler', [
                    'Durum' => $yeni,
                    'GuncelleyenKullanici' => $user['kullanici_id'],
                    'GuncellemeTarihi' => $simdi,
                ], ['kvkk_secenek_id' => $id]);
                echo json_encode(['success' => true, 'message' => $yeni ? 'Kayıt aktif edildi' : 'Kayıt pasife alındı']);
                break;

            case 'secenek_onay':
            case 'sebep_onay':
                if (!$permissions['can_edit']) {
                    echo json_encode(['success' => false, 'message' => 'Onay yetkiniz yok!']);
                    break;
                }
                $idler = idListesi($_POST['ids'] ?? []);
                if (empty($idler)) {
                    echo json_encode(['success' => false, 'message' => 'Kayıt seçilmedi!']);
                    break;
                }
                $deger = (int)($_POST['deger'] ?? 1) ? 1 : 0;

                if ($action === 'secenek_onay') {
                    $tablo = 'dbo.tanim_KvkkSecenekler';
                    $onayKolon = 'kvkk_secenek_onaylandi';
                    $idKolon = 'kvkk_secenek_id';
                } else {
                    $tablo = 'dbo.tanim_KvkkHukukiSebepler';
                    $onayKolon = 'kvkk_hukuki_sebep_onaylandi';
                    $idKolon = 'kvkk_hukuki_sebep_id';
                }

                $yer = implode(',', array_fill(0, count($idler), '?'));
                $db->execute(
                    "UPDATE $tablo SET $onayKolon = ?, GuncelleyenKullanici = ?, GuncellemeTarihi = ? WHERE $idKolon IN ($yer)",
                    array_merge([$deger, $user['kullanici_id'], $simdi], $idler)
                );
                echo json_encode(['success' => true, 'message' => count($idler) . ' kayıt ' . ($deger ? 'onaylandı' : 'onay bekliyor olarak işaretlendi')]);
                break;

            case 'secenek_delete':
                if (!$permissions['can_delete']) {
                    echo json_encode(['success' => false, 'message' => 'Silme yetkiniz yok!']);
                    break;
                }
                $id = (int)($_POST['id'] ?? 0);
                $mevcut = $db->fetchOne("SELECT kvkk_secenek_tip FROM dbo.tanim_KvkkSecenekler WHERE kvkk_secenek_id = ?", [$id]);
                if (!$mevcut) {
                    echo json_encode(['success' => false, 'message' => 'Kayıt bulunamadı!']);
                    break;
                }
                if (KvkkServis::tip($mevcut['kvkk_secenek_tip'])['sistem'] ?? false) {
                    echo json_encode(['success' => false, 'message' => 'Sistem tanımları silinemez!']);
                    break;
                }
                $kullanim = KvkkServis::secenekKullanimi($db, $id);
                if (!empty($kullanim)) {
                    echo json_encode(['success' => false, 'message' => 'Bu kayıt silinemez, şurada kullanılıyor: ' . implode(', ', $kullanim) . '. Pasife alabilirsiniz.']);
                    break;
                }
                $db->delete('dbo.tanim_KvkkSecenekler', ['kvkk_secenek_id' => $id]);
                echo json_encode(['success' => true, 'message' => 'Kayıt silindi']);
                break;

            /* ================= HUKUKİ SEBEPLER ================= */

            case 'sebep_list':
                $where = ["1=1"];
                $params = [];

                $search = trim($_POST['search'] ?? '');
                if ($search !== '') {
                    $where[] = "(h.kvkk_hukuki_sebep_adi LIKE ? OR h.kvkk_hukuki_sebep_aciklama LIKE ?)";
                    $params[] = "%$search%";
                    $params[] = "%$search%";
                }
                if (($_POST['madde'] ?? '') !== '') {
                    $where[] = "h.kvkk_hukuki_sebep_madde = ?";
                    $params[] = (string)$_POST['madde'];
                }
                if (($_POST['onay'] ?? '') !== '') {
                    $where[] = "h.kvkk_hukuki_sebep_onaylandi = ?";
                    $params[] = (int)$_POST['onay'];
                }
                if (($_POST['status'] ?? '') !== '') {
                    $where[] = "h.Durum = ?";
                    $params[] = (int)$_POST['status'];
                }

                $liste = $db->fetchAll("
                    SELECT
                        h.kvkk_hukuki_sebep_id,
                        h.kvkk_hukuki_sebep_madde,
                        h.kvkk_hukuki_sebep_fikra,
                        h.kvkk_hukuki_sebep_bent,
                        h.kvkk_hukuki_sebep_adi,
                        h.kvkk_hukuki_sebep_aciklama,
                        h.kvkk_hukuki_sebep_ozel_nitelikli,
                        h.kvkk_hukuki_sebep_acik_riza,
                        CONVERT(VARCHAR(10), h.kvkk_hukuki_sebep_yururluk_tarihi, 104) AS yururluk,
                        h.kvkk_hukuki_sebep_onaylandi,
                        h.kvkk_hukuki_sebep_sira_no,
                        h.Durum
                    FROM dbo.tanim_KvkkHukukiSebepler h
                    WHERE " . implode(' AND ', $where) . "
                    ORDER BY h.kvkk_hukuki_sebep_sira_no, h.kvkk_hukuki_sebep_madde, h.kvkk_hukuki_sebep_fikra, h.kvkk_hukuki_sebep_bent
                ", $params);
                echo json_encode(['success' => true, 'data' => $liste]);
                break;

            case 'sebep_get':
                $kayit = $db->fetchOne("
                    SELECT *, CONVERT(VARCHAR(10), kvkk_hukuki_sebep_yururluk_tarihi, 23) AS yururluk
                    FROM dbo.tanim_KvkkHukukiSebepler WHERE kvkk_hukuki_sebep_id = ?
                ", [(int)($_POST['id'] ?? 0)]);
                echo json_encode(['success' => (bool)$kayit, 'data' => $kayit]);
                break;

            case 'sebep_save':
                $id = (int)($_POST['kvkk_hukuki_sebep_id'] ?? 0);

                if ($id > 0 && !$permissions['can_edit']) {
                    echo json_encode(['success' => false, 'message' => 'Düzenleme yetkiniz yok!']);
                    break;
                }
                if ($id == 0 && !$permissions['can_add']) {
                    echo json_encode(['success' => false, 'message' => 'Ekleme yetkiniz yok!']);
                    break;
                }

                $madde = (string)($_POST['kvkk_hukuki_sebep_madde'] ?? '');
                if (!in_array($madde, ['5', '6'], true)) {
                    echo json_encode(['success' => false, 'message' => 'Madde 5 (genel) veya 6 (özel nitelikli) olmalıdır!']);
                    break;
                }
                $fikra = trim($_POST['kvkk_hukuki_sebep_fikra'] ?? '');
                $bent = trim($_POST['kvkk_hukuki_sebep_bent'] ?? '');
                if (mb_strlen($fikra) > 10 || mb_strlen($bent) > 10) {
                    echo json_encode(['success' => false, 'message' => 'Fıkra ve bent en fazla 10 karakter olabilir!']);
                    break;
                }
                $adi = trim($_POST['kvkk_hukuki_sebep_adi'] ?? '');
                if ($adi === '' || mb_strlen($adi) > 300) {
                    echo json_encode(['success' => false, 'message' => 'Ad boş olamaz ve en fazla 300 karakter olabilir!']);
                    break;
                }
                $aciklama = trim($_POST['kvkk_hukuki_sebep_aciklama'] ?? '');
                if (mb_strlen($aciklama) > 2000) {
                    echo json_encode(['success' => false, 'message' => 'Açıklama en fazla 2000 karakter olabilir!']);
                    break;
                }
                $yururluk = trim($_POST['kvkk_hukuki_sebep_yururluk_tarihi'] ?? '');
                if ($yururluk !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $yururluk)) {
                    echo json_encode(['success' => false, 'message' => 'Geçersiz yürürlük tarihi!']);
                    break;
                }

                $ayni = $db->fetchOne("
                    SELECT COUNT(*) AS adet FROM dbo.tanim_KvkkHukukiSebepler
                    WHERE kvkk_hukuki_sebep_madde = ?
                      AND ISNULL(kvkk_hukuki_sebep_fikra, '') = ?
                      AND ISNULL(kvkk_hukuki_sebep_bent, '') = ?
                      AND kvkk_hukuki_sebep_id <> ?
                ", [$madde, $fikra, $bent, $id])['adet'] ?? 0;
                if ($ayni > 0) {
                    echo json_encode(['success' => false, 'message' => 'Bu madde / fıkra / bent için kayıt zaten var!']);
                    break;
                }

                $data = [
                    'kvkk_hukuki_sebep_madde'           => $madde,
                    'kvkk_hukuki_sebep_fikra'           => $fikra !== '' ? $fikra : null,
                    'kvkk_hukuki_sebep_bent'            => $bent !== '' ? $bent : null,
                    'kvkk_hukuki_sebep_adi'             => $adi,
                    'kvkk_hukuki_sebep_aciklama'        => $aciklama !== '' ? $aciklama : null,
                    'kvkk_hukuki_sebep_ozel_nitelikli'  => $madde === '6' ? 1 : 0,
                    'kvkk_hukuki_sebep_acik_riza'       => isset($_POST['kvkk_hukuki_sebep_acik_riza']) ? 1 : 0,
                    'kvkk_hukuki_sebep_yururluk_tarihi' => $yururluk !== '' ? $yururluk : null,
                    'kvkk_hukuki_sebep_onaylandi'       => isset($_POST['kvkk_hukuki_sebep_onaylandi']) ? 1 : 0,
                    'kvkk_hukuki_sebep_sira_no'         => (int)($_POST['kvkk_hukuki_sebep_sira_no'] ?? 0),
                    'Durum'                             => isset($_POST['Durum']) ? 1 : 0,
                ];

                if ($id > 0) {
                    $data['GuncelleyenKullanici'] = $user['kullanici_id'];
                    $data['GuncellemeTarihi'] = $simdi;
                    $db->update('dbo.tanim_KvkkHukukiSebepler', $data, ['kvkk_hukuki_sebep_id' => $id]);
                    echo json_encode(['success' => true, 'message' => 'Hukuki sebep güncellendi']);
                } else {
                    $data['OlusturanKullanici'] = $user['kullanici_id'];
                    $data['OlusturmaTarihi'] = $simdi;
                    $db->insert('dbo.tanim_KvkkHukukiSebepler', $data);
                    echo json_encode(['success' => true, 'message' => 'Hukuki sebep eklendi']);
                }
                break;

            case 'sebep_toggle':
                if (!$permissions['can_edit']) {
                    echo json_encode(['success' => false, 'message' => 'Düzenleme yetkiniz yok!']);
                    break;
                }
                $id = (int)($_POST['id'] ?? 0);
                $mevcut = $db->fetchOne("SELECT Durum FROM dbo.tanim_KvkkHukukiSebepler WHERE kvkk_hukuki_sebep_id = ?", [$id]);
                if (!$mevcut) {
                    echo json_encode(['success' => false, 'message' => 'Kayıt bulunamadı!']);
                    break;
                }
                $yeni = $mevcut['Durum'] ? 0 : 1;
                $db->update('dbo.tanim_KvkkHukukiSebepler', [
                    'Durum' => $yeni,
                    'GuncelleyenKullanici' => $user['kullanici_id'],
                    'GuncellemeTarihi' => $simdi,
                ], ['kvkk_hukuki_sebep_id' => $id]);
                echo json_encode(['success' => true, 'message' => $yeni ? 'Hukuki sebep aktif edildi' : 'Hukuki sebep pasife alındı']);
                break;

            case 'sebep_delete':
                if (!$permissions['can_delete']) {
                    echo json_encode(['success' => false, 'message' => 'Silme yetkiniz yok!']);
                    break;
                }
                $id = (int)($_POST['id'] ?? 0);
                $adet = $db->fetchOne("SELECT COUNT(*) AS adet FROM dbo.Kvkk_Iliskiler WHERE kvkk_iliski_hukuki_sebep_id = ?", [$id])['adet'] ?? 0;
                if ($adet > 0) {
                    echo json_encode(['success' => false, 'message' => "Bu hukuki sebep $adet envanter kaydında kullanılıyor, silinemez. Pasife alabilirsiniz."]);
                    break;
                }
                $db->delete('dbo.tanim_KvkkHukukiSebepler', ['kvkk_hukuki_sebep_id' => $id]);
                echo json_encode(['success' => true, 'message' => 'Hukuki sebep silindi']);
                break;

            default:
                echo json_encode(['success' => false, 'message' => 'Geçersiz işlem']);
        }
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'Hata: ' . $e->getMessage()]);
    }
    exit;
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle) ?> - <?= htmlspecialchars($siteTitle) ?></title>

    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fontsource/source-sans-3@5.0.12/index.css" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.13.1/font/bootstrap-icons.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="/Admin/assets/css/adminlte.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    <link rel="stylesheet" href="/Admin/assets/css/custom.css">

    <style>
        .status-badge { padding: 0.25rem 0.5rem; border-radius: 0.25rem; font-size: 0.875rem; }
        .status-active { background-color: #d4edda; color: #155724; }
        .status-inactive { background-color: #f8d7da; color: #721c24; }
        .secim-kolon { width: 40px; }
        .secim-kolon .form-check { margin: 0; }
    </style>
</head>
<body class="layout-fixed sidebar-expand-lg sidebar-open bg-body-tertiary">
    <div class="app-wrapper">
        <?php include __DIR__ . '/../includes/header.php'; ?>
        <?php include __DIR__ . '/../includes/sidebar.php'; ?>

        <main class="app-main">
            <div class="app-content-header">
                <div class="container-fluid">
                    <div class="row">
                        <div class="col-sm-6">
                            <h3 class="mb-0"><?= htmlspecialchars($pageTitle) ?></h3>
                        </div>
                        <div class="col-sm-6">
                            <ol class="breadcrumb float-sm-end">
                                <?php if ($menuAdi): ?>
                                <li class="breadcrumb-item"><?= htmlspecialchars($menuAdi) ?></li>
                                <?php endif; ?>
                                <li class="breadcrumb-item active"><?= htmlspecialchars($pageTitle) ?></li>
                            </ol>
                        </div>
                    </div>
                </div>
            </div>

            <div class="app-content">
                <div class="container-fluid">
                    <!-- Info Boxes -->
                    <div class="row mb-3">
                        <div class="col-md-3">
                            <div class="info-box text-bg-primary">
                                <span class="info-box-icon"><i class="bi bi-list-check"></i></span>
                                <div class="info-box-content">
                                    <span class="info-box-text">Toplam Seçenek</span>
                                    <span class="info-box-number" id="stat-secenek">0</span>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="info-box text-bg-warning">
                                <span class="info-box-icon"><i class="bi bi-hourglass-split"></i></span>
                                <div class="info-box-content">
                                    <span class="info-box-text">Onay Bekleyen Seçenek</span>
                                    <span class="info-box-number" id="stat-secenek-bekleyen">0</span>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="info-box text-bg-info">
                                <span class="info-box-icon"><i class="bi bi-bank"></i></span>
                                <div class="info-box-content">
                                    <span class="info-box-text">Hukuki Sebep</span>
                                    <span class="info-box-number" id="stat-sebep">0</span>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="info-box text-bg-danger">
                                <span class="info-box-icon"><i class="bi bi-shield-exclamation"></i></span>
                                <div class="info-box-content">
                                    <span class="info-box-text">Onay Bekleyen Hukuki Sebep</span>
                                    <span class="info-box-number" id="stat-sebep-bekleyen">0</span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="card card-primary card-outline card-outline-tabs">
                        <div class="card-header p-0 border-bottom-0">
                            <ul class="nav nav-tabs" role="tablist">
                                <li class="nav-item">
                                    <button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tabSecenek" type="button" role="tab">
                                        <i class="bi bi-list-check"></i> Seçenekler
                                    </button>
                                </li>
                                <li class="nav-item">
                                    <button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabSebep" type="button" role="tab">
                                        <i class="bi bi-bank"></i> Hukuki Sebepler
                                    </button>
                                </li>
                            </ul>
                        </div>
                        <div class="card-body">
                            <div class="tab-content">

                                <!-- ============ SEÇENEKLER ============ -->
                                <div class="tab-pane fade show active" id="tabSecenek" role="tabpanel">
                                    <div class="card card-secondary card-outline mb-3">
                                        <div class="card-header">
                                            <h3 class="card-title"><i class="bi bi-funnel"></i> Filtrele</h3>
                                            <div class="card-tools">
                                                <button type="button" class="btn btn-tool" data-bs-toggle="collapse" data-bs-target="#filtreSecenek" aria-expanded="false">
                                                    <i class="bi bi-chevron-down"></i>
                                                </button>
                                            </div>
                                        </div>
                                        <div class="card-body collapse" id="filtreSecenek">
                                            <form id="filtreSecenekForm">
                                                <div class="row g-3">
                                                    <div class="col-md-3">
                                                        <label class="form-label">Ara</label>
                                                        <input type="text" class="form-control" id="fs_search" placeholder="Ad veya açıklama...">
                                                    </div>
                                                    <div class="col-md-3">
                                                        <label class="form-label">Tip</label>
                                                        <select class="form-select select2-filter" id="fs_tip" style="width: 100%;">
                                                            <option value="">Tümü</option>
                                                        </select>
                                                    </div>
                                                    <div class="col-md-3">
                                                        <label class="form-label">Üst Kayıt</label>
                                                        <select class="form-select select2-filter" id="fs_ust" style="width: 100%;">
                                                            <option value="">Tümü</option>
                                                        </select>
                                                    </div>
                                                    <div class="col-md-3">
                                                        <label class="form-label">Sektör</label>
                                                        <select class="form-select select2-filter" id="fs_sektor" style="width: 100%;">
                                                            <option value="">Tümü</option>
                                                            <option value="genel">Tüm sektörler (genel)</option>
                                                        </select>
                                                    </div>
                                                    <div class="col-md-3">
                                                        <label class="form-label">Onay</label>
                                                        <select class="form-select select2-filter" id="fs_onay" style="width: 100%;">
                                                            <option value="">Tümü</option>
                                                            <option value="0">Onay bekliyor</option>
                                                            <option value="1">Onaylandı</option>
                                                        </select>
                                                    </div>
                                                    <div class="col-md-3">
                                                        <label class="form-label">Nitelik</label>
                                                        <select class="form-select select2-filter" id="fs_ozel" style="width: 100%;">
                                                            <option value="">Tümü</option>
                                                            <option value="0">Genel nitelikli</option>
                                                            <option value="1">Özel nitelikli</option>
                                                        </select>
                                                    </div>
                                                    <div class="col-md-3">
                                                        <label class="form-label">Durum</label>
                                                        <select class="form-select select2-filter" id="fs_status" style="width: 100%;">
                                                            <option value="">Tümü</option>
                                                            <option value="1">Aktif</option>
                                                            <option value="0">Pasif</option>
                                                        </select>
                                                    </div>
                                                    <div class="col-md-12">
                                                        <button type="submit" class="btn btn-primary"><i class="bi bi-search"></i> Filtrele</button>
                                                        <button type="button" class="btn btn-secondary" id="fs_temizle"><i class="bi bi-x-circle"></i> Temizle</button>
                                                    </div>
                                                </div>
                                            </form>
                                        </div>
                                    </div>

                                    <div class="d-flex flex-wrap gap-2 mb-3">
                                        <?php if ($permissions['can_add']): ?>
                                        <button type="button" class="btn btn-primary btn-sm" onclick="yeniSecenek()">
                                            <i class="bi bi-plus-circle"></i> Yeni Seçenek
                                        </button>
                                        <?php endif; ?>
                                        <?php if ($permissions['can_edit']): ?>
                                        <button type="button" class="btn btn-success btn-sm" onclick="topluOnay('secenek', 1)">
                                            <i class="bi bi-check2-all"></i> Seçilenleri Onayla
                                        </button>
                                        <button type="button" class="btn btn-outline-warning btn-sm" onclick="topluOnay('secenek', 0)">
                                            <i class="bi bi-arrow-counterclockwise"></i> Onayı Kaldır
                                        </button>
                                        <?php endif; ?>
                                    </div>

                                    <table id="secenekTable" class="table table-bordered table-striped table-hover w-100">
                                        <thead>
                                            <tr>
                                                <th class="secim-kolon">
                                                    <div class="form-check form-switch d-flex justify-content-center">
                                                        <input class="form-check-input" type="checkbox" role="switch" id="secenekTumu">
                                                        <label class="form-check-label" for="secenekTumu"></label>
                                                    </div>
                                                </th>
                                                <th>Tip</th>
                                                <th>Ad</th>
                                                <th>Üst Kayıt</th>
                                                <th>Sektör</th>
                                                <th>Nitelik</th>
                                                <th>Sıra</th>
                                                <th>Onay</th>
                                                <th>Durum</th>
                                                <th>İşlemler</th>
                                            </tr>
                                        </thead>
                                        <tbody></tbody>
                                    </table>
                                </div>

                                <!-- ============ HUKUKİ SEBEPLER ============ -->
                                <div class="tab-pane fade" id="tabSebep" role="tabpanel">
                                    <div class="alert alert-warning py-2">
                                        <i class="bi bi-exclamation-triangle"></i>
                                        Hukuki sebep metinleri hukuki onaycı tarafından kontrol edilmeden onaylanmamalıdır.
                                        Açık rıza, diğer işleme şartlarından biri varsa tercih edilmemelidir.
                                    </div>

                                    <div class="card card-secondary card-outline mb-3">
                                        <div class="card-header">
                                            <h3 class="card-title"><i class="bi bi-funnel"></i> Filtrele</h3>
                                            <div class="card-tools">
                                                <button type="button" class="btn btn-tool" data-bs-toggle="collapse" data-bs-target="#filtreSebep" aria-expanded="false">
                                                    <i class="bi bi-chevron-down"></i>
                                                </button>
                                            </div>
                                        </div>
                                        <div class="card-body collapse" id="filtreSebep">
                                            <form id="filtreSebepForm">
                                                <div class="row g-3">
                                                    <div class="col-md-3">
                                                        <label class="form-label">Ara</label>
                                                        <input type="text" class="form-control" id="fh_search" placeholder="Ad veya açıklama...">
                                                    </div>
                                                    <div class="col-md-3">
                                                        <label class="form-label">Madde</label>
                                                        <select class="form-select select2-filter" id="fh_madde" style="width: 100%;">
                                                            <option value="">Tümü</option>
                                                            <option value="5">m.5 - Genel nitelikli</option>
                                                            <option value="6">m.6 - Özel nitelikli</option>
                                                        </select>
                                                    </div>
                                                    <div class="col-md-3">
                                                        <label class="form-label">Onay</label>
                                                        <select class="form-select select2-filter" id="fh_onay" style="width: 100%;">
                                                            <option value="">Tümü</option>
                                                            <option value="0">Onay bekliyor</option>
                                                            <option value="1">Onaylandı</option>
                                                        </select>
                                                    </div>
                                                    <div class="col-md-3">
                                                        <label class="form-label">Durum</label>
                                                        <select class="form-select select2-filter" id="fh_status" style="width: 100%;">
                                                            <option value="">Tümü</option>
                                                            <option value="1">Aktif</option>
                                                            <option value="0">Pasif</option>
                                                        </select>
                                                    </div>
                                                    <div class="col-md-12">
                                                        <button type="submit" class="btn btn-primary"><i class="bi bi-search"></i> Filtrele</button>
                                                        <button type="button" class="btn btn-secondary" id="fh_temizle"><i class="bi bi-x-circle"></i> Temizle</button>
                                                    </div>
                                                </div>
                                            </form>
                                        </div>
                                    </div>

                                    <div class="d-flex flex-wrap gap-2 mb-3">
                                        <?php if ($permissions['can_add']): ?>
                                        <button type="button" class="btn btn-primary btn-sm" onclick="yeniSebep()">
                                            <i class="bi bi-plus-circle"></i> Yeni Hukuki Sebep
                                        </button>
                                        <?php endif; ?>
                                        <?php if ($permissions['can_edit']): ?>
                                        <button type="button" class="btn btn-success btn-sm" onclick="topluOnay('sebep', 1)">
                                            <i class="bi bi-check2-all"></i> Seçilenleri Onayla
                                        </button>
                                        <button type="button" class="btn btn-outline-warning btn-sm" onclick="topluOnay('sebep', 0)">
                                            <i class="bi bi-arrow-counterclockwise"></i> Onayı Kaldır
                                        </button>
                                        <?php endif; ?>
                                    </div>

                                    <table id="sebepTable" class="table table-bordered table-striped table-hover w-100">
                                        <thead>
                                            <tr>
                                                <th class="secim-kolon">
                                                    <div class="form-check form-switch d-flex justify-content-center">
                                                        <input class="form-check-input" type="checkbox" role="switch" id="sebepTumu">
                                                        <label class="form-check-label" for="sebepTumu"></label>
                                                    </div>
                                                </th>
                                                <th>Dayanak</th>
                                                <th>Hukuki Sebep</th>
                                                <th>Nitelik</th>
                                                <th>Açık Rıza</th>
                                                <th>Yürürlük</th>
                                                <th>Onay</th>
                                                <th>Durum</th>
                                                <th>İşlemler</th>
                                            </tr>
                                        </thead>
                                        <tbody></tbody>
                                    </table>
                                </div>

                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </main>

        <?php include __DIR__ . '/../includes/footer.php'; ?>
    </div>

    <!-- Seçenek Modal -->
    <div class="modal fade" id="secenekModal" tabindex="-1" aria-labelledby="secenekModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="secenekModalLabel">Yeni Seçenek</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form id="secenekForm">
                    <div class="modal-body">
                        <input type="hidden" id="kvkk_secenek_id" name="kvkk_secenek_id" value="">

                        <div class="row g-3">
                            <div class="col-md-6">
                                <label for="kvkk_secenek_tip" class="form-label">Tip <span class="text-danger">*</span></label>
                                <select class="form-select" id="kvkk_secenek_tip" name="kvkk_secenek_tip" style="width: 100%;" required></select>
                                <small class="text-muted" id="tip_kilit_notu" style="display:none;">Kayıt oluşturulduktan sonra tip değiştirilemez.</small>
                            </div>

                            <div class="col-md-6" id="alan_kod" style="display:none;">
                                <label class="form-label">Sistem Kodu</label>
                                <input type="text" class="form-control" id="kvkk_secenek_kod" readonly>
                            </div>

                            <div class="col-md-6" id="alan_ust" style="display:none;">
                                <label for="kvkk_secenek_ust_id" class="form-label"><span id="ust_etiket">Üst Kayıt</span> <span class="text-danger">*</span></label>
                                <select class="form-select" id="kvkk_secenek_ust_id" name="kvkk_secenek_ust_id" style="width: 100%;"></select>
                            </div>

                            <div class="col-md-6" id="alan_sektor" style="display:none;">
                                <label for="kvkk_secenek_sektor_id" class="form-label">Sektör</label>
                                <select class="form-select" id="kvkk_secenek_sektor_id" name="kvkk_secenek_sektor_id" style="width: 100%;"></select>
                                <small class="text-muted">Boş bırakılırsa tüm sektörlerde önerilir.</small>
                            </div>

                            <div class="col-md-12">
                                <label for="kvkk_secenek_adi" class="form-label">Ad <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="kvkk_secenek_adi" name="kvkk_secenek_adi" required maxlength="300">
                            </div>

                            <div class="col-md-12">
                                <label for="kvkk_secenek_aciklama" class="form-label">Açıklama</label>
                                <textarea class="form-control" id="kvkk_secenek_aciklama" name="kvkk_secenek_aciklama" rows="3" maxlength="1000"></textarea>
                                <small class="text-muted">Sihirbazda hukuki bilgisi olmayan kullanıcıya gösterilir. Örnekle açıklayın.</small>
                            </div>

                            <div class="col-md-4">
                                <label for="kvkk_secenek_sira_no" class="form-label">Sıra No</label>
                                <input type="number" class="form-control" id="kvkk_secenek_sira_no" name="kvkk_secenek_sira_no" min="0" value="0">
                            </div>

                            <div class="col-md-8 d-flex flex-column justify-content-end gap-2">
                                <div class="form-check form-switch" id="alan_ozel" style="display:none;">
                                    <input class="form-check-input" type="checkbox" role="switch" id="kvkk_secenek_ozel_nitelikli" name="kvkk_secenek_ozel_nitelikli" value="1">
                                    <label class="form-check-label" for="kvkk_secenek_ozel_nitelikli">Özel nitelikli kişisel veri (KVKK m.6)</label>
                                </div>
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" role="switch" id="kvkk_secenek_onaylandi" name="kvkk_secenek_onaylandi" value="1">
                                    <label class="form-check-label" for="kvkk_secenek_onaylandi">Hukuki olarak onaylandı</label>
                                </div>
                                <div class="form-check form-switch" id="alan_durum">
                                    <input class="form-check-input" type="checkbox" role="switch" id="secenek_durum" name="Durum" value="1" checked>
                                    <label class="form-check-label" for="secenek_durum">Aktif</label>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><i class="bi bi-x-circle"></i> İptal</button>
                        <button type="submit" class="btn btn-primary"><i class="bi bi-save"></i> Kaydet</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Hukuki Sebep Modal -->
    <div class="modal fade" id="sebepModal" tabindex="-1" aria-labelledby="sebepModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="sebepModalLabel">Yeni Hukuki Sebep</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form id="sebepForm">
                    <div class="modal-body">
                        <input type="hidden" id="kvkk_hukuki_sebep_id" name="kvkk_hukuki_sebep_id" value="">

                        <div class="row g-3">
                            <div class="col-md-4">
                                <label for="kvkk_hukuki_sebep_madde" class="form-label">Madde <span class="text-danger">*</span></label>
                                <select class="form-select" id="kvkk_hukuki_sebep_madde" name="kvkk_hukuki_sebep_madde" style="width: 100%;" required>
                                    <option value="5">m.5 - Genel nitelikli</option>
                                    <option value="6">m.6 - Özel nitelikli</option>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label for="kvkk_hukuki_sebep_fikra" class="form-label">Fıkra</label>
                                <input type="text" class="form-control" id="kvkk_hukuki_sebep_fikra" name="kvkk_hukuki_sebep_fikra" maxlength="10">
                            </div>
                            <div class="col-md-4">
                                <label for="kvkk_hukuki_sebep_bent" class="form-label">Bent</label>
                                <input type="text" class="form-control" id="kvkk_hukuki_sebep_bent" name="kvkk_hukuki_sebep_bent" maxlength="10">
                            </div>

                            <div class="col-md-12">
                                <label for="kvkk_hukuki_sebep_adi" class="form-label">Hukuki Sebep <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="kvkk_hukuki_sebep_adi" name="kvkk_hukuki_sebep_adi" required maxlength="300">
                            </div>

                            <div class="col-md-12">
                                <label for="kvkk_hukuki_sebep_aciklama" class="form-label">Açıklama / Kanun Metni</label>
                                <textarea class="form-control" id="kvkk_hukuki_sebep_aciklama" name="kvkk_hukuki_sebep_aciklama" rows="4" maxlength="2000"></textarea>
                            </div>

                            <div class="col-md-4">
                                <label for="kvkk_hukuki_sebep_yururluk_tarihi" class="form-label">Yürürlük Tarihi</label>
                                <input type="date" class="form-control" id="kvkk_hukuki_sebep_yururluk_tarihi" name="kvkk_hukuki_sebep_yururluk_tarihi">
                            </div>
                            <div class="col-md-4">
                                <label for="kvkk_hukuki_sebep_sira_no" class="form-label">Sıra No</label>
                                <input type="number" class="form-control" id="kvkk_hukuki_sebep_sira_no" name="kvkk_hukuki_sebep_sira_no" min="0" value="0">
                            </div>

                            <div class="col-md-4 d-flex flex-column justify-content-end gap-2">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" role="switch" id="kvkk_hukuki_sebep_acik_riza" name="kvkk_hukuki_sebep_acik_riza" value="1">
                                    <label class="form-check-label" for="kvkk_hukuki_sebep_acik_riza">Açık rıza</label>
                                </div>
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" role="switch" id="kvkk_hukuki_sebep_onaylandi" name="kvkk_hukuki_sebep_onaylandi" value="1">
                                    <label class="form-check-label" for="kvkk_hukuki_sebep_onaylandi">Hukuki olarak onaylandı</label>
                                </div>
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" role="switch" id="sebep_durum" name="Durum" value="1" checked>
                                    <label class="form-check-label" for="sebep_durum">Aktif</label>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><i class="bi bi-x-circle"></i> İptal</button>
                        <button type="submit" class="btn btn-primary"><i class="bi bi-save"></i> Kaydet</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/@popperjs/core@2.11.8/dist/umd/popper.min.js" crossorigin="anonymous"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.7/dist/js/bootstrap.min.js" crossorigin="anonymous"></script>
    <script src="/Admin/assets/js/adminlte.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.all.min.js"></script>
    <script src="/Admin/assets/js/custom.js"></script>

    <script>
        const permissions = {
            canAdd: <?= $permissions['can_add'] ? 'true' : 'false' ?>,
            canEdit: <?= $permissions['can_edit'] ? 'true' : 'false' ?>,
            canDelete: <?= $permissions['can_delete'] ? 'true' : 'false' ?>
        };
        const TIPLER = <?= json_encode(KvkkServis::TIPLER, JSON_UNESCAPED_UNICODE) ?>;

        let secenekTable, sebepTable, secenekModal, sebepModal;
        let ustListesi = [];
        let secenekFiltre = {};
        let sebepFiltre = {};

        function escapeHtml(text) {
            if (text === null || text === undefined) return '';
            return String(text)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');
        }

        function kisalt(metin, uzunluk) {
            if (!metin) return '';
            return metin.length > uzunluk ? metin.substring(0, uzunluk) + '...' : metin;
        }

        function onayRozeti(onay) {
            return onay == 1
                ? '<span class="badge text-bg-success"><i class="bi bi-check-circle"></i> Onaylandı</span>'
                : '<span class="badge text-bg-warning"><i class="bi bi-hourglass-split"></i> Onay bekliyor</span>';
        }

        function durumRozeti(durum) {
            return durum == 1
                ? '<span class="status-badge status-active">Aktif</span>'
                : '<span class="status-badge status-inactive">Pasif</span>';
        }

        function secimKutusu(sinif, id) {
            return `<div class="form-check form-switch d-flex justify-content-center">
                        <input class="form-check-input ${sinif}" type="checkbox" role="switch" id="${sinif}_${id}" value="${id}">
                        <label class="form-check-label" for="${sinif}_${id}"></label>
                    </div>`;
        }

        $(document).ready(function() {
            secenekModal = new bootstrap.Modal(document.getElementById('secenekModal'));
            sebepModal = new bootstrap.Modal(document.getElementById('sebepModal'));

            const dilAyari = { url: '//cdn.datatables.net/plug-ins/1.13.6/i18n/tr.json' };

            secenekTable = $('#secenekTable').DataTable({
                language: dilAyari,
                order: [],
                columnDefs: [{ orderable: false, targets: [0, 9] }],
                pageLength: 25,
                lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, "Tümü"]]
            });

            sebepTable = $('#sebepTable').DataTable({
                language: dilAyari,
                order: [],
                columnDefs: [{ orderable: false, targets: [0, 8] }],
                pageLength: 25,
                lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, "Tümü"]]
            });

            // Gizli sekmede kurulan tablonun kolon genişliklerini düzelt
            $('button[data-bs-toggle="tab"]').on('shown.bs.tab', function() {
                secenekTable.columns.adjust();
                sebepTable.columns.adjust();
            });

            // Tip listeleri (filtre + modal)
            Object.keys(TIPLER).forEach(kod => {
                $('#fs_tip').append(new Option(TIPLER[kod].adi, kod));
                if (!TIPLER[kod].sistem) {
                    $('#kvkk_secenek_tip').append(new Option(TIPLER[kod].adi, kod));
                }
            });

            // Aranabilir dropdown'lar
            $('.select2-filter').select2({ theme: 'bootstrap-5', width: '100%', placeholder: 'Seçiniz...', allowClear: true });
            $('#kvkk_secenek_tip, #kvkk_secenek_ust_id, #kvkk_secenek_sektor_id').select2({
                theme: 'bootstrap-5', width: '100%', placeholder: 'Seçiniz...', allowClear: true, dropdownParent: $('#secenekModal')
            });
            $('#kvkk_hukuki_sebep_madde').select2({ theme: 'bootstrap-5', width: '100%', dropdownParent: $('#sebepModal') });

            $('#kvkk_secenek_tip').on('change', function() {
                tipAlanlariniAyarla($(this).val(), null);
            });

            // Tümünü seç: yalnız filtrelenmiş satırlar
            $('#secenekTumu').on('change', function() {
                $(secenekTable.rows({ search: 'applied' }).nodes()).find('.secenek-sec').prop('checked', this.checked);
            });
            $('#sebepTumu').on('change', function() {
                $(sebepTable.rows({ search: 'applied' }).nodes()).find('.sebep-sec').prop('checked', this.checked);
            });

            $('#secenekForm').on('submit', function(e) { e.preventDefault(); kaydet('secenek'); });
            $('#sebepForm').on('submit', function(e) { e.preventDefault(); kaydet('sebep'); });

            $('#filtreSecenekForm').on('submit', function(e) {
                e.preventDefault();
                secenekFiltre = {
                    search: $('#fs_search').val(),
                    tip: $('#fs_tip').val(),
                    ust: $('#fs_ust').val(),
                    sektor: $('#fs_sektor').val(),
                    onay: $('#fs_onay').val(),
                    ozel: $('#fs_ozel').val(),
                    status: $('#fs_status').val()
                };
                Object.keys(secenekFiltre).forEach(k => { if (!secenekFiltre[k]) delete secenekFiltre[k]; });
                secenekYukle();
                showToast('Filtre uygulandı', 'info');
            });
            $('#fs_temizle').on('click', function() {
                $('#filtreSecenekForm')[0].reset();
                $('#filtreSecenekForm select').val('').trigger('change.select2');
                secenekFiltre = {};
                secenekYukle();
                showToast('Filtreler temizlendi', 'info');
            });

            $('#filtreSebepForm').on('submit', function(e) {
                e.preventDefault();
                sebepFiltre = {
                    search: $('#fh_search').val(),
                    madde: $('#fh_madde').val(),
                    onay: $('#fh_onay').val(),
                    status: $('#fh_status').val()
                };
                Object.keys(sebepFiltre).forEach(k => { if (!sebepFiltre[k]) delete sebepFiltre[k]; });
                sebepYukle();
                showToast('Filtre uygulandı', 'info');
            });
            $('#fh_temizle').on('click', function() {
                $('#filtreSebepForm')[0].reset();
                $('#filtreSebepForm select').val('').trigger('change.select2');
                sebepFiltre = {};
                sebepYukle();
                showToast('Filtreler temizlendi', 'info');
            });

            ustListesiYukle(function() { secenekYukle(); });
            sebepYukle();
            loadStats();
        });

        function loadStats() {
            $.post('', { action: 'stats' }, function(r) {
                if (r.success) {
                    $('#stat-secenek').text(r.data.secenek);
                    $('#stat-secenek-bekleyen').text(r.data.secenek_bekleyen);
                    $('#stat-sebep').text(r.data.sebep);
                    $('#stat-sebep-bekleyen').text(r.data.sebep_bekleyen);
                }
            }, 'json');
        }

        // Sektör, departman ve kategori listesi: filtre ve modal seçimleri
        function ustListesiYukle(callback) {
            $.post('', { action: 'ust_list' }, function(r) {
                if (r.success) {
                    ustListesi = r.data;

                    const $ust = $('#fs_ust');
                    const $sektor = $('#fs_sektor');
                    const seciliUst = $ust.val();
                    const seciliSektor = $sektor.val();
                    $ust.find('optgroup').remove();
                    $sektor.find('option').not('[value=""],[value="genel"]').remove();

                    ['departman', 'veri_kategorisi'].forEach(tip => {
                        const $grup = $('<optgroup>').attr('label', TIPLER[tip].adi);
                        ustListesi.filter(u => u.kvkk_secenek_tip === tip)
                            .forEach(u => $grup.append(new Option(u.kvkk_secenek_adi, u.kvkk_secenek_id)));
                        $ust.append($grup);
                    });
                    ustListesi.filter(u => u.kvkk_secenek_tip === 'sektor')
                        .forEach(u => $sektor.append(new Option(u.kvkk_secenek_adi, u.kvkk_secenek_id)));

                    $ust.val(seciliUst).trigger('change.select2');
                    $sektor.val(seciliSektor).trigger('change.select2');
                }
                if (typeof callback === 'function') callback();
            }, 'json');
        }

        function secenekYukle() {
            $.post('', { action: 'secenek_list', ...secenekFiltre }, function(r) {
                if (!r.success) { showToast(r.message || 'Liste yüklenemedi', 'error'); return; }

                secenekTable.clear();
                $('#secenekTumu').prop('checked', false);

                r.data.forEach(s => {
                    const tanim = TIPLER[s.kvkk_secenek_tip] || { adi: s.kvkk_secenek_tip, sistem: false };
                    const aciklama = s.kvkk_secenek_aciklama
                        ? `<br><small class="text-muted">${escapeHtml(kisalt(s.kvkk_secenek_aciklama, 80))}</small>` : '';
                    const kod = s.kvkk_secenek_kod && tanim.sistem
                        ? ` <code class="small">${escapeHtml(s.kvkk_secenek_kod)}</code>` : '';
                    const nitelik = s.kvkk_secenek_ozel_nitelikli == 1
                        ? '<span class="badge text-bg-danger">Özel nitelikli</span>' : '<span class="text-muted">Genel</span>';
                    const tipRozet = tanim.sistem
                        ? `<span class="badge text-bg-dark">${escapeHtml(tanim.adi)}</span>`
                        : `<span class="badge text-bg-secondary">${escapeHtml(tanim.adi)}</span>`;

                    let islemler = '';
                    if (permissions.canEdit) {
                        islemler += `<button class="btn btn-sm btn-warning" onclick="secenekDuzenle(${s.kvkk_secenek_id})" title="Düzenle"><i class="bi bi-pencil"></i></button> `;
                        islemler += s.kvkk_secenek_onaylandi == 1
                            ? `<button class="btn btn-sm btn-outline-warning" onclick="tekOnay('secenek', ${s.kvkk_secenek_id}, 0)" title="Onayı Kaldır"><i class="bi bi-arrow-counterclockwise"></i></button> `
                            : `<button class="btn btn-sm btn-success" onclick="tekOnay('secenek', ${s.kvkk_secenek_id}, 1)" title="Onayla"><i class="bi bi-check-lg"></i></button> `;
                        if (!tanim.sistem) {
                            islemler += `<button class="btn btn-sm btn-secondary" onclick="durumDegistir('secenek', ${s.kvkk_secenek_id})" title="${s.Durum == 1 ? 'Pasife Al' : 'Aktif Et'}"><i class="bi ${s.Durum == 1 ? 'bi-toggle-on' : 'bi-toggle-off'}"></i></button> `;
                        }
                    }
                    if (permissions.canDelete && !tanim.sistem) {
                        islemler += `<button class="btn btn-sm btn-danger" onclick="sil('secenek', ${s.kvkk_secenek_id})" title="Sil"><i class="bi bi-trash"></i></button>`;
                    }

                    secenekTable.row.add([
                        permissions.canEdit ? secimKutusu('secenek-sec', s.kvkk_secenek_id) : '',
                        tipRozet,
                        '<strong>' + escapeHtml(s.kvkk_secenek_adi) + '</strong>' + kod + aciklama,
                        escapeHtml(s.ust_adi || '-'),
                        s.sektor_adi ? escapeHtml(s.sektor_adi) : '<span class="text-muted">Tümü</span>',
                        nitelik,
                        s.kvkk_secenek_sira_no,
                        onayRozeti(s.kvkk_secenek_onaylandi),
                        durumRozeti(s.Durum),
                        islemler || '<span class="text-muted">-</span>'
                    ]);
                });
                secenekTable.draw();
            }, 'json').fail(() => showToast('Sunucu hatası oluştu', 'error'));
        }

        function sebepYukle() {
            $.post('', { action: 'sebep_list', ...sebepFiltre }, function(r) {
                if (!r.success) { showToast(r.message || 'Liste yüklenemedi', 'error'); return; }

                sebepTable.clear();
                $('#sebepTumu').prop('checked', false);

                r.data.forEach(h => {
                    let dayanak = 'm.' + escapeHtml(h.kvkk_hukuki_sebep_madde);
                    if (h.kvkk_hukuki_sebep_fikra) dayanak += '/' + escapeHtml(h.kvkk_hukuki_sebep_fikra);
                    if (h.kvkk_hukuki_sebep_bent) dayanak += '-' + escapeHtml(h.kvkk_hukuki_sebep_bent);

                    const aciklama = h.kvkk_hukuki_sebep_aciklama
                        ? `<br><small class="text-muted">${escapeHtml(kisalt(h.kvkk_hukuki_sebep_aciklama, 120))}</small>` : '';

                    let islemler = '';
                    if (permissions.canEdit) {
                        islemler += `<button class="btn btn-sm btn-warning" onclick="sebepDuzenle(${h.kvkk_hukuki_sebep_id})" title="Düzenle"><i class="bi bi-pencil"></i></button> `;
                        islemler += h.kvkk_hukuki_sebep_onaylandi == 1
                            ? `<button class="btn btn-sm btn-outline-warning" onclick="tekOnay('sebep', ${h.kvkk_hukuki_sebep_id}, 0)" title="Onayı Kaldır"><i class="bi bi-arrow-counterclockwise"></i></button> `
                            : `<button class="btn btn-sm btn-success" onclick="tekOnay('sebep', ${h.kvkk_hukuki_sebep_id}, 1)" title="Onayla"><i class="bi bi-check-lg"></i></button> `;
                        islemler += `<button class="btn btn-sm btn-secondary" onclick="durumDegistir('sebep', ${h.kvkk_hukuki_sebep_id})" title="${h.Durum == 1 ? 'Pasife Al' : 'Aktif Et'}"><i class="bi ${h.Durum == 1 ? 'bi-toggle-on' : 'bi-toggle-off'}"></i></button> `;
                    }
                    if (permissions.canDelete) {
                        islemler += `<button class="btn btn-sm btn-danger" onclick="sil('sebep', ${h.kvkk_hukuki_sebep_id})" title="Sil"><i class="bi bi-trash"></i></button>`;
                    }

                    sebepTable.row.add([
                        permissions.canEdit ? secimKutusu('sebep-sec', h.kvkk_hukuki_sebep_id) : '',
                        `<span class="text-nowrap fw-semibold">${dayanak}</span>`,
                        '<strong>' + escapeHtml(h.kvkk_hukuki_sebep_adi) + '</strong>' + aciklama,
                        h.kvkk_hukuki_sebep_ozel_nitelikli == 1 ? '<span class="badge text-bg-danger">Özel nitelikli</span>' : '<span class="text-muted">Genel</span>',
                        h.kvkk_hukuki_sebep_acik_riza == 1 ? '<span class="badge text-bg-info">Açık rıza</span>' : '<i class="bi bi-dash text-muted"></i>',
                        h.yururluk ? escapeHtml(h.yururluk) : '<span class="text-muted">-</span>',
                        onayRozeti(h.kvkk_hukuki_sebep_onaylandi),
                        durumRozeti(h.Durum),
                        islemler || '<span class="text-muted">-</span>'
                    ]);
                });
                sebepTable.draw();
            }, 'json').fail(() => showToast('Sunucu hatası oluştu', 'error'));
        }

        // Tipe göre modal alanlarını göster / gizle
        function tipAlanlariniAyarla(tip, kayit) {
            const tanim = TIPLER[tip];
            $('#alan_ust, #alan_sektor, #alan_ozel').hide();
            if (!tanim) return;

            if (tanim.ust) {
                const $ust = $('#kvkk_secenek_ust_id').empty().append(new Option('', ''));
                ustListesi.filter(u => u.kvkk_secenek_tip === tanim.ust)
                    .forEach(u => $ust.append(new Option(u.kvkk_secenek_adi, u.kvkk_secenek_id)));
                $ust.val(kayit ? kayit.kvkk_secenek_ust_id : '').trigger('change.select2');
                $('#ust_etiket').text(TIPLER[tanim.ust].adi);
                $('#alan_ust').show();
            }
            if (tanim.sektor) {
                const $sek = $('#kvkk_secenek_sektor_id').empty().append(new Option('', ''));
                ustListesi.filter(u => u.kvkk_secenek_tip === 'sektor')
                    .forEach(u => $sek.append(new Option(u.kvkk_secenek_adi, u.kvkk_secenek_id)));
                $sek.val(kayit ? kayit.kvkk_secenek_sektor_id : '').trigger('change.select2');
                $('#alan_sektor').show();
            }
            if (tanim.ozel) {
                $('#alan_ozel').show();
            }
            $('#alan_durum').toggle(!tanim.sistem);
        }

        function yeniSecenek() {
            const form = document.getElementById('secenekForm');
            form.reset();
            $('#kvkk_secenek_id').val('');
            $('#kvkk_secenek_sira_no').val(0);
            $('#alan_kod').hide();
            $('#tip_kilit_notu').hide();
            $('#kvkk_secenek_tip').prop('disabled', false);
            // Filtrede bir tip seçiliyse onu varsayılan yap
            const varsayilan = $('#fs_tip').val() && TIPLER[$('#fs_tip').val()] && !TIPLER[$('#fs_tip').val()].sistem ? $('#fs_tip').val() : '';
            $('#kvkk_secenek_tip').val(varsayilan).trigger('change.select2');
            tipAlanlariniAyarla(varsayilan, null);
            $('#secenekModalLabel').text('Yeni Seçenek');
            secenekModal.show();
        }

        function secenekDuzenle(id) {
            $.post('', { action: 'secenek_get', id: id }, function(r) {
                if (!r.success || !r.data) { showToast('Kayıt yüklenemedi', 'error'); return; }
                const s = r.data;
                const tanim = TIPLER[s.kvkk_secenek_tip] || {};

                document.getElementById('secenekForm').reset();
                $('#kvkk_secenek_id').val(s.kvkk_secenek_id);

                // Sistem tipleri yeni kayıt listesinde yok; düzenlemede geçici seçenek eklenir
                const $tip = $('#kvkk_secenek_tip');
                $tip.find('option[data-gecici]').remove();
                if (!$tip.find(`option[value="${s.kvkk_secenek_tip}"]`).length) {
                    $tip.append($(new Option(tanim.adi || s.kvkk_secenek_tip, s.kvkk_secenek_tip)).attr('data-gecici', '1'));
                }
                $tip.val(s.kvkk_secenek_tip).trigger('change.select2').prop('disabled', true);
                $('#tip_kilit_notu').show();

                $('#kvkk_secenek_kod').val(s.kvkk_secenek_kod || '');
                $('#alan_kod').toggle(!!s.kvkk_secenek_kod);

                $('#kvkk_secenek_adi').val(s.kvkk_secenek_adi || '');
                $('#kvkk_secenek_aciklama').val(s.kvkk_secenek_aciklama || '');
                $('#kvkk_secenek_sira_no').val(s.kvkk_secenek_sira_no || 0);
                $('#kvkk_secenek_ozel_nitelikli').prop('checked', s.kvkk_secenek_ozel_nitelikli == 1);
                $('#kvkk_secenek_onaylandi').prop('checked', s.kvkk_secenek_onaylandi == 1);
                $('#secenek_durum').prop('checked', s.Durum == 1);

                tipAlanlariniAyarla(s.kvkk_secenek_tip, s);
                $('#secenekModalLabel').text('Seçenek Düzenle');
                secenekModal.show();
            }, 'json');
        }

        function yeniSebep() {
            document.getElementById('sebepForm').reset();
            $('#kvkk_hukuki_sebep_id').val('');
            $('#kvkk_hukuki_sebep_sira_no').val(0);
            $('#kvkk_hukuki_sebep_madde').val('5').trigger('change.select2');
            $('#sebepModalLabel').text('Yeni Hukuki Sebep');
            sebepModal.show();
        }

        function sebepDuzenle(id) {
            $.post('', { action: 'sebep_get', id: id }, function(r) {
                if (!r.success || !r.data) { showToast('Kayıt yüklenemedi', 'error'); return; }
                const h = r.data;

                document.getElementById('sebepForm').reset();
                $('#kvkk_hukuki_sebep_id').val(h.kvkk_hukuki_sebep_id);
                $('#kvkk_hukuki_sebep_madde').val(h.kvkk_hukuki_sebep_madde).trigger('change.select2');
                $('#kvkk_hukuki_sebep_fikra').val(h.kvkk_hukuki_sebep_fikra || '');
                $('#kvkk_hukuki_sebep_bent').val(h.kvkk_hukuki_sebep_bent || '');
                $('#kvkk_hukuki_sebep_adi').val(h.kvkk_hukuki_sebep_adi || '');
                $('#kvkk_hukuki_sebep_aciklama').val(h.kvkk_hukuki_sebep_aciklama || '');
                $('#kvkk_hukuki_sebep_yururluk_tarihi').val(h.yururluk || '');
                $('#kvkk_hukuki_sebep_sira_no').val(h.kvkk_hukuki_sebep_sira_no || 0);
                $('#kvkk_hukuki_sebep_acik_riza').prop('checked', h.kvkk_hukuki_sebep_acik_riza == 1);
                $('#kvkk_hukuki_sebep_onaylandi').prop('checked', h.kvkk_hukuki_sebep_onaylandi == 1);
                $('#sebep_durum').prop('checked', h.Durum == 1);

                $('#sebepModalLabel').text('Hukuki Sebep Düzenle');
                sebepModal.show();
            }, 'json');
        }

        function kaydet(tur) {
            const formId = tur === 'secenek' ? 'secenekForm' : 'sebepForm';
            const $tip = $('#kvkk_secenek_tip');
            const kilitli = $tip.prop('disabled');
            if (tur === 'secenek') $tip.prop('disabled', false); // disabled alan POST'a girmez

            const formData = new FormData(document.getElementById(formId));
            formData.append('action', tur + '_save');

            if (tur === 'secenek') $tip.prop('disabled', kilitli);

            $.ajax({
                url: '', method: 'POST', data: formData, processData: false, contentType: false, dataType: 'json',
                success: function(r) {
                    if (r.success) {
                        showToast(r.message, 'success');
                        if (tur === 'secenek') {
                            secenekModal.hide();
                            ustListesiYukle(secenekYukle);
                        } else {
                            sebepModal.hide();
                            sebepYukle();
                        }
                        loadStats();
                    } else {
                        showToast(r.message, 'error');
                    }
                },
                error: function() { showToast('Kayıt sırasında hata oluştu', 'error'); }
            });
        }

        function onayGonder(tur, idler, deger) {
            $.post('', { action: tur + '_onay', ids: idler, deger: deger }, function(r) {
                if (r.success) {
                    showToast(r.message, 'success');
                    tur === 'secenek' ? secenekYukle() : sebepYukle();
                    loadStats();
                } else {
                    showToast(r.message, 'error');
                }
            }, 'json').fail(() => showToast('İşlem sırasında hata oluştu', 'error'));
        }

        function tekOnay(tur, id, deger) {
            onayGonder(tur, [id], deger);
        }

        function topluOnay(tur, deger) {
            const tablo = tur === 'secenek' ? secenekTable : sebepTable;
            const idler = tablo.$('.' + tur + '-sec:checked').map(function() { return this.value; }).get();
            if (!idler.length) {
                showToast('Önce listeden kayıt seçin', 'warning');
                return;
            }
            confirmAction(
                idler.length + ' kayıt ' + (deger ? 'onaylanacak' : 'onay bekliyor durumuna alınacak'),
                deger ? 'Kayıtların hukuki içeriğini kontrol ettiğinizden emin olun.' : '',
                function() { onayGonder(tur, idler, deger); }
            );
        }

        function durumDegistir(tur, id) {
            $.post('', { action: tur + '_toggle', id: id }, function(r) {
                if (r.success) {
                    showToast(r.message, 'success');
                    tur === 'secenek' ? secenekYukle() : sebepYukle();
                    loadStats();
                } else {
                    showToast(r.message, 'error');
                }
            }, 'json').fail(() => showToast('İşlem sırasında hata oluştu', 'error'));
        }

        function sil(tur, id) {
            confirmAction('Bu kaydı silmek istediğinize emin misiniz?', 'Bu işlem geri alınamaz!', function() {
                $.post('', { action: tur + '_delete', id: id }, function(r) {
                    if (r.success) {
                        showSuccess('Silindi!', r.message);
                        if (tur === 'secenek') {
                            ustListesiYukle(secenekYukle);
                        } else {
                            sebepYukle();
                        }
                        loadStats();
                    } else {
                        showError('Hata!', r.message);
                    }
                }, 'json').fail(() => showError('Bağlantı Hatası!', 'Sunucuya ulaşılamıyor.'));
            });
        }
    </script>
</body>
</html>
