<?php
/**
 * Admin Panel - Firma Yönetimi
 */

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../includes/PageAuth.php';
require_once __DIR__ . '/../includes/BelgeServis.php';
require_once __DIR__ . '/../includes/EvrakSetServis.php';
require_once __DIR__ . '/../includes/SertifikaServis.php';
require_once __DIR__ . '/../includes/SmsPanel.php';
require_once __DIR__ . '/../includes/SmsAktivasyon.php';
require_once __DIR__ . '/../includes/SmsPanelGonderim.php';
require_once __DIR__ . '/../includes/PanelEvrak.php';
require_once __DIR__ . '/../includes/FirmaAdres.php';
require_once __DIR__ . '/../includes/FirmaYetkili.php';
require_once __DIR__ . '/../includes/VerbisServis.php';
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

$pageTitle = $pageinfo['sayfalar_sayfa_adi'] ?? 'Firma Yönetimi';
$pageDescription = $pageinfo['sayfalar_aciklama'] ?? '';
$menuAdi = $pageinfo['menu_adi'] ?? null;

// Sayfa yetkilerini kontrol et
$permissions = PageAuth::checkPagePermissions($user['kullanici_id'], $user['departman_id'], $currentPagefile);

// Erişim Yetkisi yoksa hata sayfası göster
if (!$permissions['has_access']) {
    PageAuth::accessDenied($permissions['error'] ?? 'Bu sayfaya erişim Yetkiniz yok!');
}

// Firma kapsamı: null = kısıtlama yok (admin), dizi = görülebilecek firma id'leri
$firmaScopeIds = PageAuth::firmaScopeIds($permissions, $user['firma_id'] ?? null);
$sadeceKendiKayitlari = !empty($permissions['can_view_own_records']);

// Personel Yönetimi sayfasına erişim yetkisi (satır bazlı personel butonu için)
$personelPermissions = PageAuth::checkPagePermissions($user['kullanici_id'], $user['departman_id'], 'personel-yonetimi.php');
$personelErisimi = !empty($personelPermissions['has_access']);

// Yetkili personel bölümü: Personel Yönetimi yetkileri ve kapsamı geçerlidir
$yetkiliFirmaScope = PageAuth::firmaScopeIds($personelPermissions, $user['firma_id'] ?? null);
$yetkiliDepartmanScope = $personelErisimi ? PageAuth::departmanScopeIds($personelPermissions, $user['departman_id'] ?? null) : [];
$yetkiliBolumu = $personelErisimi && empty($personelPermissions['can_view_own_records'])
    && ($yetkiliDepartmanScope === null || in_array(FirmaYetkili::departmanId($db), $yetkiliDepartmanScope, true));
$yetkiliYetki = [
    'ekle'    => $yetkiliBolumu && !empty($personelPermissions['can_add']),
    'duzenle' => $yetkiliBolumu && !empty($personelPermissions['can_edit']),
];
// Yeni firmada üst firmanın kapsamına bakılır
$yetkiliKapsamda = fn($firmaId, $ustFirmaId = null) => $yetkiliBolumu
    && ($yetkiliFirmaScope === null || in_array((int)($firmaId ?: $ustFirmaId), $yetkiliFirmaScope, true));

// Firma Belgeleri sayfası yetkileri (satır bazlı belge butonu ve belge modalı için)
$belgePermissions = PageAuth::checkPagePermissions($user['kullanici_id'], $user['departman_id'], 'firma-belgeleri.php');
$belgeErisimi = !empty($belgePermissions['has_access']);

// Pasife alma tarihiyle birlikte yüklenen İptal Dilekçesi: onaylı kaydedildiği için ekleme + düzenleme yetkisi gerekir
$iptalBelgeTipi = ($belgeErisimi && !empty($belgePermissions['can_add']) && !empty($belgePermissions['can_edit']))
    ? $db->fetchOne("SELECT * FROM dbo.tanim_BelgeTipleri WHERE belge_tipi_kod = 'IPTAL' AND belge_tipi_durum = 1")
    : null;

/**
 * Firmanın aktif İptal Dilekçesi kaydı
 */
$iptalBelgesiGetir = function ($firmaId) use ($db, $iptalBelgeTipi) {
    return $db->fetchOne("
        SELECT TOP 1 *
        FROM dbo.Firma_Belgeleri
        WHERE firma_id = ? AND belge_tipi_id = ? AND firma_belge_durum = 1
        ORDER BY firma_belge_id DESC
    ", [(int)$firmaId, $iptalBelgeTipi['belge_tipi_id']]);
};

// Form Yönetimi sayfası erişimi (satır bazlı form butonu için)
$formPermissions = PageAuth::checkPagePermissions($user['kullanici_id'], $user['departman_id'], 'form-yonetimi.php');
$formErisimi = !empty($formPermissions['has_access']);
$evrakPermissions = PageAuth::checkPagePermissions($user['kullanici_id'], $user['departman_id'], 'evrak-seti-hazirla.php');
$evrakErisimi = !empty($evrakPermissions['can_add']);

// SMS Hesapları sayfası erişimi (kredi hücresinin bağlantı olması için)
$smsPermissions = PageAuth::checkPagePermissions($user['kullanici_id'], $user['departman_id'], 'sms-hesaplari.php');
$smsErisimi = !empty($smsPermissions['has_access']);
$smsEkleyebilir = $smsErisimi && !empty($smsPermissions['can_add']);

// SMS aktivasyon kolonu ve penceresi (sms-aktivasyon-modal.php)
$asamalar = $smsErisimi ? SmsAktivasyon::asamalar($db) : [];
$asamaDuzenlenebilir = $smsErisimi && !empty($smsPermissions['can_edit']);
$grubaGonderebilir = $asamaDuzenlenebilir && PageAuth::firmaScopeIds($smsPermissions, $user['firma_id'] ?? null) === null;
$paneleGonderebilir = $grubaGonderebilir;

// Operatör panelinden bilgi bulma: yalnız tüm firmaları gören ve SMS hesaplarına erişen kullanıcılar
$panelBulabilir = $firmaScopeIds === null && !$sadeceKendiKayitlari && $smsErisimi && !empty($permissions['can_edit']);
$panelEvrakAlabilir = $panelBulabilir && $belgeErisimi && !empty($belgePermissions['can_add']);

// VERBİS takibi: yalnız tüm firmaları gören kullanıcılar; kontrol kaydı düzenleme yetkisi ister
$verbisErisimi = $firmaScopeIds === null && !$sadeceKendiKayitlari;
$verbisDurumlari = $verbisErisimi ? VerbisServis::durumlar($db) : [];

/**
 * Verilen firma id kullanıcının kapsamında mı?
 */
$firmaKapsamdaMi = function ($firmaId) use ($firmaScopeIds, $sadeceKendiKayitlari, $db, $user) {
    $firmaId = (int)$firmaId;
    if ($firmaId <= 0) {
        return false;
    }
    if ($firmaScopeIds !== null && !in_array($firmaId, $firmaScopeIds, true)) {
        return false;
    }
    if ($sadeceKendiKayitlari) {
        $sahip = $db->fetchOne(
            "SELECT firma_id FROM Firmalar WHERE firma_id = ? AND firma_olusturan_kullanici_id = ?",
            [$firmaId, $user['kullanici_id']]
        );
        if (!$sahip) {
            return false;
        }
    }
    return true;
};

/** Firmanın operatör panelinde aranacağı SMS hesabı */
$panelHesabi = fn($firmaId) => PanelEvrak::hesaplar($db, (int)$firmaId)[0] ?? null;

$siteAyarlari = $db->fetchOne("SELECT TOP 1 site_ayarlari_site_title FROM dbo.tanim_site_ayarlari ORDER BY site_ayarlari_id DESC");
$siteTitle = $siteAyarlari['site_ayarlari_site_title'] ?? 'Örnek Yazılım Portal';

// AJAX işlemleri
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');

    $action = $_POST['action'] ?? '';

    try {
        switch ($action) {
            case 'list':
                $search      = $_POST['search'] ?? '';
                $status      = $_POST['status'] ?? '';
                $ustFirmaId  = $_POST['ust_firma_id'] ?? '';
                $tip         = $_POST['tip'] ?? '';

                $whereConditions = ["1=1"];
                $params = [];

                // Firma kapsam filtresi
                [$scopeSql, $scopeParams] = PageAuth::firmaScopeWhere($firmaScopeIds, 'f.firma_id');
                $whereConditions[] = $scopeSql;
                $params = array_merge($params, $scopeParams);

                // Sadece kendi oluşturduğu kayıtlar
                if ($sadeceKendiKayitlari) {
                    $whereConditions[] = "f.firma_olusturan_kullanici_id = ?";
                    $params[] = $user['kullanici_id'];
                }

                if ($search) {
                    $whereConditions[] = "(f.firma_adi LIKE ? OR f.firma_ticari_unvan LIKE ? OR f.firma_vkn_tc LIKE ? OR f.firma_email LIKE ? OR f.firma_kep_adresi LIKE ?
                        OR EXISTS (SELECT 1 FROM Kullanicilar y INNER JOIN Kullanici_Departmanlar yd ON yd.departman_id = y.kullanici_departman_id
                                   WHERE y.kullanici_firma_id = f.firma_id AND y.kullanici_durum = 1 AND yd.departman_kod = '" . FirmaYetkili::DEPARTMAN_KODU . "'
                                     AND CONCAT(y.kullanici_ad, ' ', y.kullanici_soyad) LIKE ?))";
                    $params[] = "%$search%";
                    $params[] = "%$search%";
                    $params[] = "%$search%";
                    $params[] = "%$search%";
                    $params[] = "%$search%";
                    $params[] = "%$search%";
                }

                if ($status !== '') {
                    $whereConditions[] = "f.firma_durum = ?";
                    $params[] = $status;
                }

                if ($ustFirmaId !== '') {
                    $whereConditions[] = "f.firma_ust_firma_id = ?";
                    $params[] = $ustFirmaId;
                }

                if ($tip === 'ana') {
                    $whereConditions[] = "f.firma_ust_firma_id IS NULL";
                } elseif ($tip === 'alt') {
                    $whereConditions[] = "f.firma_ust_firma_id IS NOT NULL";
                }

                // Belge durumu filtresi (eksik zorunlu / süresi dolan / onay bekleyen / tam)
                $belgeDurumu = $_POST['belge_durumu'] ?? '';
                if ($belgeDurumu !== '') {
                    $belgeFiltre = BelgeServis::firmaOzetFiltreSql($belgeDurumu);
                    if ($belgeFiltre !== null) {
                        $whereConditions[] = $belgeFiltre;
                    }
                }

                // SMS aktivasyon filtresi
                $asama = $_POST['asama'] ?? '';
                if ($asama !== '' && $smsErisimi) {
                    [$asamaSql, $asamaParams] = SmsAktivasyon::filtreSql($asama);
                    $whereConditions[] = "EXISTS (SELECT 1 FROM SmsHesaplari h WHERE h.sms_hesap_firma_id = f.firma_id AND $asamaSql)";
                    $params = array_merge($params, $asamaParams);
                }

                // VERBİS filtresi
                $verbis = $_POST['verbis'] ?? '';
                if ($verbis !== '' && $verbisErisimi) {
                    [$verbisSql, $verbisParams] = VerbisServis::filtreSql($verbis);
                    $whereConditions[] = $verbisSql;
                    $params = array_merge($params, $verbisParams);
                }
                $verbisKolon = $verbisErisimi ? VerbisServis::KOLON_SQL . ',' : '';
                $verbisApply = $verbisErisimi ? VerbisServis::sonKontrolSql() : '';

                $whereClause = implode(" AND ", $whereConditions);
                $belgeOzetSql = BelgeServis::firmaOzetSql();

                $firmaList = $db->fetchAll("
                    SELECT
                        f.firma_id,
                        f.firma_ust_firma_id,
                        f.firma_adi,
                        f.firma_vkn_tc,
                        f.firma_ticari_unvan,
                        f.firma_adres,
                        f.firma_telefon,
                        f.firma_internet_sitesi,
                        f.firma_kep_adresi,
                        f.firma_email,
                        f.firma_max_alt_firma_sayisi,
                        f.firma_max_kullanici_sayisi,
                        f.firma_durum,
                        CONVERT(VARCHAR(10), f.firma_pasif_tarihi, 23) as firma_pasif_tarihi,
                        uf.firma_adi as ust_firma_adi,
                        (SELECT count(*) FROM Firmalar a WHERE a.firma_ust_firma_id = f.firma_id) as alt_firma_sayisi,
                        (SELECT count(*) FROM kullanicilar k WHERE k.kullanici_firma_id = f.firma_id) as kullanici_sayisi,
                        (SELECT count(*) FROM SmsHesaplari sh WHERE sh.sms_hesap_firma_id = f.firma_id AND sh.Durum = 1) as sms_hesap_sayisi,
                        (SELECT SUM(sh.sms_hesap_kredi) FROM SmsHesaplari sh WHERE sh.sms_hesap_firma_id = f.firma_id AND sh.Durum = 1) as sms_kredi,
                        (SELECT CONVERT(VARCHAR(19), MAX(sh.sms_hesap_kredi_tarihi), 120) FROM SmsHesaplari sh WHERE sh.sms_hesap_firma_id = f.firma_id AND sh.Durum = 1) as sms_kredi_tarihi,
                        $belgeOzetSql,
                        akt.*,
                        $verbisKolon
                        CONVERT(VARCHAR(19), f.firma_olusturma_tarihi, 120) as firma_olusturma_tarihi,
                        ko.kullanici_ad + ' ' + ko.kullanici_soyad as olusturan_kullanici,
                        CONVERT(VARCHAR(19), f.firma_guncelleme_tarihi, 120) as firma_guncelleme_tarihi
                    FROM Firmalar f
                    LEFT JOIN Firmalar uf ON f.firma_ust_firma_id = uf.firma_id
                    LEFT JOIN kullanicilar ko ON f.firma_olusturan_kullanici_id = ko.kullanici_id
                    OUTER APPLY (
                        -- Firmanın süreçteki hesabı, yoksa varsayılan hesabı
                        SELECT TOP 1 h.sms_hesap_id, " . SmsAktivasyon::KOLON_SQL . "
                        FROM SmsHesaplari h
                        LEFT JOIN dbo.tanim_SmsHesapAsamalari a ON h.sms_hesap_asama_id = a.sms_hesap_asama_id
                        WHERE h.sms_hesap_firma_id = f.firma_id
                        ORDER BY CASE WHEN " . SmsAktivasyon::SURECTE_SQL . " THEN 0 ELSE 1 END, h.Durum DESC, h.sms_hesap_varsayilan DESC, h.sms_hesap_id
                    ) akt
                    $verbisApply
                    WHERE $whereClause
                    ORDER BY f.firma_adi
                ", $params);

                // Tablonun arama kutusu için: personel (Personel Yönetimi kapsamında) ve SMS kullanıcı adları
                $aramaEkleri = [];
                if ($personelErisimi) {
                    [$scopeSql, $scopeParams] = PageAuth::firmaScopeWhere($yetkiliFirmaScope, 'kullanici_firma_id');
                    if (!empty($personelPermissions['can_view_own_records'])) {
                        $scopeSql .= " AND kullanici_olusturan_id = ?";
                        $scopeParams[] = $user['kullanici_id'];
                    }
                    foreach ($db->fetchAll("SELECT kullanici_firma_id, kullanici_ad, kullanici_soyad, kullanici_email, kullanici_telefon
                                            FROM Kullanicilar WHERE kullanici_firma_id IS NOT NULL AND $scopeSql", $scopeParams) as $k) {
                        // Telefon 90 ile kayıtlı, 0 ile yazılınca da bulunur
                        $telefon = substr((string)$k['kullanici_telefon'], -10);
                        $aramaEkleri[$k['kullanici_firma_id']][] = "{$k['kullanici_ad']} {$k['kullanici_soyad']} {$k['kullanici_email']} {$k['kullanici_telefon']}" . ($telefon !== '' ? " 0$telefon" : '');
                    }
                }
                if ($smsErisimi) {
                    foreach ($db->fetchAll("SELECT sms_hesap_firma_id, sms_hesap_kullanici_adi FROM SmsHesaplari WHERE sms_hesap_kullanici_adi <> ''") as $h) {
                        $aramaEkleri[$h['sms_hesap_firma_id']][] = $h['sms_hesap_kullanici_adi'];
                    }
                }
                foreach ($firmaList as &$f) {
                    $f['arama_ek'] = implode(' | ', $aramaEkleri[$f['firma_id']] ?? []);
                }
                unset($f);
                echo json_encode(['success' => true, 'data' => $firmaList]);
                break;

            case 'get':
                $firmaid = $_POST['firma_id'] ?? 0;

                if (!$firmaKapsamdaMi($firmaid)) {
                    echo json_encode(['success' => false, 'message' => 'Bu firmaya erişim yetkiniz yok!']);
                    break;
                }

                $firma = $db->fetchOne("SELECT *, CONVERT(VARCHAR(10), firma_pasif_tarihi, 23) AS firma_pasif_tarihi_str FROM Firmalar WHERE firma_id = ?", [$firmaid]);
                if ($firma && $iptalBelgeTipi) {
                    $iptalBelge = $iptalBelgesiGetir($firmaid);
                    $firma['iptal_belge_id'] = $iptalBelge['firma_belge_id'] ?? null;
                    $firma['iptal_belge_dosya_adi'] = $iptalBelge['firma_belge_dosya_adi'] ?? null;
                }
                if ($firma) {
                    $firma += FirmaAdres::getir($db, $firmaid);
                    $firma['ilceler'] = FirmaAdres::ilceler($db, $firma['firma_il_id']);
                    $firma['yetkililer'] = $yetkiliKapsamda($firmaid) ? FirmaYetkili::liste($db, $firmaid) : null;
                }
                $firma['sms_hesap_var'] = (bool)$db->fetchOne("SELECT TOP 1 sms_hesap_id FROM SmsHesaplari WHERE sms_hesap_firma_id = ?", [$firmaid]);
                echo json_encode(['success' => true, 'data' => $firma]);
                break;

            case 'ilceler':
                echo json_encode(['success' => true, 'data' => FirmaAdres::ilceler($db, $_POST['il_id'] ?? 0)]);
                break;

            case 'panel_bul':
                // Firmanın SMS kullanıcı adıyla operatör panelinde arar; kayıt yazmaz, değerler formda gösterilir
                $firmaid = (int)($_POST['firma_id'] ?? 0);
                if (!$panelBulabilir || !$firmaKapsamdaMi($firmaid)) {
                    echo json_encode(['success' => false, 'message' => 'Bu işlem için yetkiniz yok!']);
                    break;
                }

                $smsHesap = $panelHesabi($firmaid);
                if (!$smsHesap) {
                    echo json_encode(['success' => false, 'message' => 'Firmanın SMS hesabı yok, panelde aranamaz.']);
                    break;
                }
                $panel = SmsPanel::getir($smsHesap['sms_hesap_operator_id']);
                if (!$panel) {
                    echo json_encode(['success' => false, 'message' => $smsHesap['sms_operator_adi'] . ' için panel bağlantısı tanımlı değil.']);
                    break;
                }

                $sonuc = SmsPanel::firmaKarti($panel, $smsHesap['sms_hesap_kullanici_adi'], $firmaid);
                if (!$sonuc['success']) {
                    echo json_encode(['success' => false, 'message' => $smsHesap['sms_operator_adi'] . ': ' . $sonuc['message'],
                        'oturum_kapali' => $paneleGonderebilir && !empty($sonuc['oturum_kapali']), 'sms_hesap_id' => (int)$smsHesap['sms_hesap_id']]);
                    break;
                }
                $k = $sonuc['kart'];
                echo json_encode(['success' => true, 'data' => [
                    'kullanici_adi' => $smsHesap['sms_hesap_kullanici_adi'],
                    'unvan'         => $k['unvan'],
                    'vkn_firma'     => $k['vkn_firma'],
                    'alanlar'       => [
                        'firma_vkn_tc'           => $k['vkn_firma'] === null ? $k['vkn'] : '',
                        'firma_ticari_unvan'     => mb_substr($k['unvan'], 0, 300),
                        'firma_adres'            => mb_substr($k['adres'], 0, 500),
                        'firma_telefon'          => $k['telefon'],
                        'firma_email'            => $k['email'],
                        'firma_il_id'            => $k['il_id'],
                    ] + $k['adres_parcalari'],
                    'yetkili'       => $yetkiliKapsamda($firmaid) ? $k['yetkili'] : null,
                    'il_adi'        => $k['il_adi'],
                    'ilce_adi'      => $k['ilce_adi'],
                    'ilceler'       => $k['il_id'] ? FirmaAdres::ilceler($db, $k['il_id']) : [],
                ]]);
                break;

            case 'panel_evrak_bul':
            case 'panel_evrak_al':
                // bul: panelde olup firmada olmayan evrakları listeler; al: seçilenleri indirip firmaya ekler
                $firmaid = (int)($_POST['firma_id'] ?? 0);
                if (!$panelEvrakAlabilir || !$firmaKapsamdaMi($firmaid) || !BelgeServis::kapsamdaMi($firmaScopeIds, $firmaid)) {
                    echo json_encode(['success' => false, 'message' => 'Bu işlem için yetkiniz yok!']);
                    break;
                }
                $smsHesap = $panelHesabi($firmaid);
                $panel = $smsHesap ? SmsPanel::getir($smsHesap['sms_hesap_operator_id']) : null;
                if (!$panel) {
                    echo json_encode(['success' => false, 'message' => 'Firmanın SMS hesabı veya panel bağlantısı yok.']);
                    break;
                }
                if ($action === 'panel_evrak_bul') {
                    echo json_encode(PanelEvrak::eksikler($db, $panel, $smsHesap['sms_hesap_kullanici_adi'], $firmaid));
                    break;
                }
                $secilen = array_filter((array)($_POST['belge_tipi_idleri'] ?? []), 'is_numeric');
                echo json_encode($secilen
                    ? PanelEvrak::al($db, $panel, $smsHesap['sms_hesap_kullanici_adi'], $firmaid, $secilen, $user['kullanici_id'])
                    : ['success' => false, 'message' => 'Evrak seçilmedi.']);
                break;

            case 'ust_firma_list':
                // Düzenlemede firmanın kendisi ve alt firmaları üst firma olarak seçilemez
                $haricFirmaId = (int)($_POST['haric_firma_id'] ?? 0);

                // Firma kapsam filtresi
                [$scopeSql, $scopeParams] = PageAuth::firmaScopeWhere($firmaScopeIds, 'firma_id');

                if ($haricFirmaId > 0) {
                    $firmalar = $db->fetchAll("
                        WITH AltAgac AS (
                            SELECT firma_id FROM Firmalar WHERE firma_id = ?
                            UNION ALL
                            SELECT f.firma_id FROM Firmalar f
                            INNER JOIN AltAgac a ON f.firma_ust_firma_id = a.firma_id
                        )
                        SELECT firma_id, firma_adi
                        FROM Firmalar
                        WHERE firma_durum = 1
                          AND firma_id NOT IN (SELECT firma_id FROM AltAgac)
                          AND $scopeSql
                        ORDER BY firma_adi
                    ", array_merge([$haricFirmaId], $scopeParams));
                } else {
                    $firmalar = $db->fetchAll("
                        SELECT firma_id, firma_adi
                        FROM Firmalar
                        WHERE firma_durum = 1 AND $scopeSql
                        ORDER BY firma_adi
                    ", $scopeParams);
                }
                echo json_encode(['success' => true, 'data' => $firmalar]);
                break;

            case 'save':
                $firmaid = (int)($_POST['firma_id'] ?? 0);

                // Yetki kontrolü
                if ($firmaid > 0 && !$permissions['can_edit']) {
                    echo json_encode(['success' => false, 'message' => 'Düzenleme yetkiniz yok!']);
                    break;
                }
                if ($firmaid == 0 && !$permissions['can_add']) {
                    echo json_encode(['success' => false, 'message' => 'Ekleme Yetkiniz yok!']);
                    break;
                }

                // Kapsam kontrolü: düzenlenen firma kullanıcının kapsamında olmalı
                if ($firmaid > 0 && !$firmaKapsamdaMi($firmaid)) {
                    echo json_encode(['success' => false, 'message' => 'Bu firmaya erişim yetkiniz yok!']);
                    break;
                }

                $firmaAdi = trim($_POST['firma_adi'] ?? '');
                if ($firmaAdi === '') {
                    echo json_encode(['success' => false, 'message' => 'Firma adı zorunludur!']);
                    break;
                }

                $firmaTurId = (int)($_POST['firma_tur_id'] ?? 0);
                if (!$db->fetchOne("SELECT firma_tur_id FROM dbo.tanim_FirmaTurleri WHERE firma_tur_id = ? AND Durum = 1", [$firmaTurId])) {
                    echo json_encode(['success' => false, 'message' => 'Firma türü seçmelisiniz!']);
                    break;
                }

                // Pasife alınmış sektör yalnız firmada zaten kayıtlıysa kabul edilir
                $sektorId = (int)($_POST['firma_sektor_id'] ?? 0) ?: null;
                if ($sektorId !== null && !$db->fetchOne("
                    SELECT kvkk_secenek_id FROM dbo.tanim_KvkkSecenekler
                    WHERE kvkk_secenek_id = ? AND kvkk_secenek_tip = 'sektor'
                      AND (Durum = 1 OR EXISTS (SELECT 1 FROM dbo.Firmalar WHERE firma_id = ? AND firma_sektor_id = kvkk_secenek_id))
                ", [$sektorId, $firmaid])) {
                    echo json_encode(['success' => false, 'message' => 'Seçilen sektör geçersiz!']);
                    break;
                }

                $vknTc = trim($_POST['firma_vkn_tc'] ?? '');
                if ($vknTc !== '') {
                    if (!preg_match('/^\d{10,11}$/', $vknTc)) {
                        echo json_encode(['success' => false, 'message' => 'VKN 10, TC Kimlik No 11 haneli ve sadece rakam olmalıdır!']);
                        break;
                    }

                    $mevcut = $db->fetchOne(
                        "SELECT firma_id, firma_adi FROM Firmalar WHERE firma_vkn_tc = ? AND firma_id <> ?",
                        [$vknTc, $firmaid]
                    );
                    if ($mevcut) {
                        echo json_encode(['success' => false, 'message' => 'Bu VKN/TC başka bir firmada kayıtlı: ' . $mevcut['firma_adi']]);
                        break;
                    }
                } else {
                    $vknTc = null;
                }

                $email = trim($_POST['firma_email'] ?? '');
                if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    echo json_encode(['success' => false, 'message' => 'Geçerli bir e-posta adresi giriniz!']);
                    break;
                }

                $kepAdresi = trim($_POST['firma_kep_adresi'] ?? '');
                if ($kepAdresi !== '' && !filter_var($kepAdresi, FILTER_VALIDATE_EMAIL)) {
                    echo json_encode(['success' => false, 'message' => 'Geçerli bir KEP adresi giriniz!']);
                    break;
                }

                $ilId = (int)($_POST['firma_il_id'] ?? 0) ?: null;
                if ($ilId !== null && !$db->fetchOne("SELECT il_id FROM tanim_Iller WHERE il_id = ? AND il_durum = 1", [$ilId])) {
                    echo json_encode(['success' => false, 'message' => 'Seçilen il geçersiz!']);
                    break;
                }

                $adres = FirmaAdres::dogrula($db, $_POST, $ilId);
                if ($adres['hata'] !== null) {
                    echo json_encode(['success' => false, 'message' => $adres['hata']]);
                    break;
                }
                // Evrak ve sertifikaya basılan adres boşsa parçalardan oluşturulur, dolu adrese dokunulmaz
                $adresMetni = trim($_POST['firma_adres'] ?? '');
                $adresOlusturuldu = $adresMetni === '' && ($adresMetni = FirmaAdres::metin($db, $adres['veri'])) !== '';

                if (mb_strlen(trim($_POST['firma_basvuru_formu_linki'] ?? '')) > 500) {
                    echo json_encode(['success' => false, 'message' => 'Başvuru formu linki en fazla 500 karakter olabilir!']);
                    break;
                }

                $ustFirmaId = $_POST['firma_ust_firma_id'] ?? '';
                $ustFirmaId = ($ustFirmaId === '' || $ustFirmaId == 0) ? null : (int)$ustFirmaId;

                if ($ustFirmaId !== null) {
                    if ($ustFirmaId === $firmaid) {
                        echo json_encode(['success' => false, 'message' => 'Firma kendi üst firması olamaz!']);
                        break;
                    }

                    // Üst firma da kullanıcının kapsamında olmalı
                    if ($firmaScopeIds !== null && !in_array($ustFirmaId, $firmaScopeIds, true)) {
                        echo json_encode(['success' => false, 'message' => 'Seçilen üst firma için yetkiniz yok!']);
                        break;
                    }

                    // Döngüsel bağ kontrolü: üst firma, bu firmanın alt ağacında olamaz
                    if ($firmaid > 0) {
                        $dongu = $db->fetchOne("
                            WITH AltAgac AS (
                                SELECT firma_id FROM Firmalar WHERE firma_ust_firma_id = ?
                                UNION ALL
                                SELECT f.firma_id FROM Firmalar f
                                INNER JOIN AltAgac a ON f.firma_ust_firma_id = a.firma_id
                            )
                            SELECT count(*) as count FROM AltAgac WHERE firma_id = ?
                        ", [$firmaid, $ustFirmaId])['count'] ?? 0;

                        if ($dongu > 0) {
                            echo json_encode(['success' => false, 'message' => 'Seçilen üst firma, bu firmanın alt firmalarından biri! Döngüsel bağ kurulamaz.']);
                            break;
                        }
                    }

                    // Üst firmanın alt firma limiti kontrolü
                    $ustFirma = $db->fetchOne("SELECT firma_adi, firma_max_alt_firma_sayisi FROM Firmalar WHERE firma_id = ?", [$ustFirmaId]);
                    if (!$ustFirma) {
                        echo json_encode(['success' => false, 'message' => 'Seçilen üst firma bulunamadı!']);
                        break;
                    }

                    $limit = (int)$ustFirma['firma_max_alt_firma_sayisi'];
                    if ($limit > 0) {
                        $mevcutAlt = $db->fetchOne(
                            "SELECT count(*) as count FROM Firmalar WHERE firma_ust_firma_id = ? AND firma_id <> ?",
                            [$ustFirmaId, $firmaid]
                        )['count'] ?? 0;

                        if ($mevcutAlt >= $limit) {
                            echo json_encode(['success' => false, 'message' => $ustFirma['firma_adi'] . ' firmasının alt firma limiti dolu (' . $mevcutAlt . '/' . $limit . ')']);
                            break;
                        }
                    }
                }

                $maxAlt = (int)($_POST['firma_max_alt_firma_sayisi'] ?? 0);
                $maxKullanici = (int)($_POST['firma_max_kullanici_sayisi'] ?? 0);

                // Limitler mevcut kayıt sayısının altına çekilemez
                if ($firmaid > 0) {
                    if ($maxAlt > 0) {
                        $altSayi = $db->fetchOne("SELECT count(*) as count FROM Firmalar WHERE firma_ust_firma_id = ?", [$firmaid])['count'] ?? 0;
                        if ($altSayi > $maxAlt) {
                            echo json_encode(['success' => false, 'message' => "Firmanın $altSayi alt firması var, limit bunun altına çekilemez!"]);
                            break;
                        }
                    }
                    if ($maxKullanici > 0) {
                        $kullaniciSayi = $db->fetchOne("SELECT count(*) as count FROM kullanicilar WHERE kullanici_firma_id = ?", [$firmaid])['count'] ?? 0;
                        if ($kullaniciSayi > $maxKullanici) {
                            echo json_encode(['success' => false, 'message' => "Firmaya bağlı $kullaniciSayi kullanıcı var, limit bunun altına çekilemez!"]);
                            break;
                        }
                    }
                }

                // Yetkili personel bölümü; bölümü görmeyen kullanıcının kaydı yetkililere dokunmaz
                $yetkililer = null;
                if (isset($_POST['yetkili_bolumu']) && ($yetkiliYetki['ekle'] || $yetkiliYetki['duzenle'])) {
                    $yetkiliSatirlari = (array)($_POST['yetkili'] ?? []);
                    $yetkililer = FirmaYetkili::dogrula($db, $firmaid, $yetkiliSatirlari, $yetkiliYetki, $maxKullanici, $user['kullanici_id']);
                    if ($yetkililer['hata'] === null && $yetkililer['isler'] && !$yetkiliKapsamda($firmaid, $ustFirmaId)) {
                        $yetkililer['hata'] = 'Bu firmanın personeli için yetkiniz yok!';
                    }
                    if ($yetkililer['hata'] !== null) {
                        echo json_encode(['success' => false, 'message' => $yetkililer['hata']]);
                        break;
                    }
                }

                // Tarihli pasife alma: tarih gelince cron (firma_pasif_tarihi) firmayı pasife alır
                $firmaDurum = isset($_POST['firma_durum']) ? 1 : 0;
                $pasifTarihi = trim($_POST['firma_pasif_tarihi'] ?? '');
                if ($pasifTarihi !== '') {
                    $dt = DateTime::createFromFormat('!Y-m-d', $pasifTarihi);
                    if (!$dt || $dt->format('Y-m-d') !== $pasifTarihi) {
                        echo json_encode(['success' => false, 'message' => 'Pasife alınma tarihi geçersiz!']);
                        break;
                    }
                    if ($firmaDurum === 1 && $pasifTarihi <= date('Y-m-d')) {
                        echo json_encode(['success' => false, 'message' => 'Pasife alınma tarihi bugün veya geçmişte; firmayı hemen pasife almak için Aktif işaretini kaldırın.']);
                        break;
                    }
                }

                // SMS bölümü (isteğe bağlı): doldurulursa aktivasyon süreci başlar
                $smsOperatorId   = (int)($_POST['sms_operator_id'] ?? 0);
                $smsKullaniciAdi = trim($_POST['sms_kullanici_adi'] ?? '');
                $smsGonderici    = trim($_POST['sms_gonderici'] ?? '');
                $smsAcilacak     = $smsOperatorId > 0 || $smsKullaniciAdi !== '' || $smsGonderici !== '';
                if ($smsAcilacak) {
                    if (!$smsEkleyebilir) {
                        echo json_encode(['success' => false, 'message' => 'SMS hesabı ekleme yetkiniz yok!']);
                        break;
                    }
                    if ($pasifTarihi !== '') {
                        echo json_encode(['success' => false, 'message' => 'Pasife alınma tarihi girilen firmada SMS aktivasyon süreci başlatılamaz, SMS bölümünü boş bırakın.']);
                        break;
                    }
                    if ($firmaid > 0 && $db->fetchOne("SELECT TOP 1 sms_hesap_id FROM SmsHesaplari WHERE sms_hesap_firma_id = ?", [$firmaid])) {
                        echo json_encode(['success' => false, 'message' => 'Firmanın SMS hesabı zaten var, SMS Hesapları sayfasından düzenleyin.']);
                        break;
                    }
                    $smsHata = SmsAktivasyon::yeniHesapHatasi($db, $smsOperatorId, $smsKullaniciAdi, $smsGonderici);
                    if ($smsHata !== null) {
                        echo json_encode(['success' => false, 'message' => $smsHata]);
                        break;
                    }
                }

                $data = [
                    'firma_ust_firma_id'         => $ustFirmaId,
                    'firma_adi'                  => $firmaAdi,
                    'firma_tur_id'               => $firmaTurId,
                    'firma_sektor_id'            => $sektorId,
                    'firma_vkn_tc'               => $vknTc,
                    'firma_ticari_unvan'         => trim($_POST['firma_ticari_unvan'] ?? '') ?: null,
                    'firma_adres'                => $adresMetni ?: null,
                    'firma_telefon'              => trim($_POST['firma_telefon'] ?? '') ?: null,
                    'firma_internet_sitesi'      => trim($_POST['firma_internet_sitesi'] ?? '') ?: null,
                    'firma_kep_adresi'           => $kepAdresi ?: null,
                    'firma_email'                => $email ?: null,
                    'firma_il_id'                => $ilId,
                    'firma_basvuru_formu_linki'  => trim($_POST['firma_basvuru_formu_linki'] ?? '') ?: null,
                    'firma_max_alt_firma_sayisi' => $maxAlt,
                    'firma_max_kullanici_sayisi' => $maxKullanici,
                    'firma_durum'                => $firmaDurum,
                    'firma_pasif_tarihi'         => $pasifTarihi ?: null,
                ];

                // İptal Dilekçesi firma kaydından önce yüklenir: dosya hatalıysa firma da kaydedilmez
                $dilekceGeldi = ($_FILES['iptal_dilekcesi']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
                if ($firmaid > 0 && $pasifTarihi !== '' && $dilekceGeldi) {
                    if (!$iptalBelgeTipi) {
                        echo json_encode(['success' => false, 'message' => 'İptal dilekçesi yükleme yetkiniz yok!']);
                        break;
                    }

                    // Aktif dilekçe varsa dosyası yenilenir, diğer bilgileri korunur
                    $iptalBelge = $iptalBelgesiGetir($firmaid) ?: [];
                    $belgeSonuc = BelgeServis::kaydet($db, $firmaScopeIds, $belgePermissions, $user['kullanici_id'], [
                        'firma_belge_id'                   => $iptalBelge['firma_belge_id'] ?? 0,
                        'firma_id'                         => $firmaid,
                        'belge_tipi_id'                    => $iptalBelgeTipi['belge_tipi_id'],
                        'firma_belge_baslik'               => $iptalBelge['firma_belge_baslik'] ?? '',
                        'firma_belge_aciklama'             => $iptalBelge['firma_belge_aciklama'] ?? '',
                        'firma_belge_gecerlilik_baslangic' => substr($iptalBelge['firma_belge_gecerlilik_baslangic'] ?? '', 0, 10),
                        'firma_belge_gecerlilik_bitis'     => substr($iptalBelge['firma_belge_gecerlilik_bitis'] ?? '', 0, 10),
                        'firma_belge_durum'                => 1,
                    ], ['belge_dosya' => $_FILES['iptal_dilekcesi']], true);

                    if (!$belgeSonuc['success']) {
                        echo json_encode(['success' => false, 'message' => 'İptal dilekçesi: ' . $belgeSonuc['message']]);
                        break;
                    }
                }

                // Firma, adres, yetkililer ve SMS hesabı birlikte yazılır; biri hata verirse hepsi geri alınır
                $conn = $db->getConnection();
                if (!sqlsrv_begin_transaction($conn)) {
                    throw new Exception('İşlem başlatılamadı');
                }
                try {
                    if ($firmaid > 0) {
                        $data['firma_guncelleme_tarihi'] = date('Y-m-d H:i:s');
                        $data['firma_guncelleyen_kullanici_id'] = $user['kullanici_id'];

                        $result = $db->update('Firmalar', $data, ['firma_id' => $firmaid]);
                        $mesaj = $result ? 'Firma başarıyla güncellendi' : 'Güncelleme hatası';
                    } else {
                        $data['firma_olusturma_tarihi'] = date('Y-m-d H:i:s');
                        $data['firma_olusturan_kullanici_id'] = $user['kullanici_id'];

                        $result = $db->insert('Firmalar', $data);
                        $mesaj = $result ? 'Firma başarıyla eklendi' : 'Ekleme hatası';
                    }

                    if (!$result) {
                        throw new Exception($mesaj);
                    }
                    FirmaAdres::kaydet($db, $firmaid > 0 ? $firmaid : (int)$result, $adres['veri'], $user['kullanici_id']);
                    if ($yetkililer && $yetkiliKapsamda($firmaid, $ustFirmaId)
                        && FirmaYetkili::kaydet($db, $firmaid > 0 ? $firmaid : (int)$result, $yetkililer['isler'], (string)($_POST['yetkili_imza'] ?? ''), $yetkiliSatirlari, $user['kullanici_id'])) {
                        $mesaj .= ', birden fazla aktif yetkili var, imza yetkilisini seçin';
                    }
                    if ($adresOlusturuldu) {
                        $mesaj .= ', boş olan Adres alanı adres bilgilerinden oluşturuldu';
                    }

                    if ($smsAcilacak) {
                        SmsAktivasyon::hesapAc($db, $firmaid > 0 ? $firmaid : (int)$result, $smsOperatorId, $smsKullaniciAdi, $smsGonderici, $user['kullanici_id']);
                        $mesaj .= ', SMS aktivasyon süreci başladı';
                    }
                    if (!sqlsrv_commit($conn)) {
                        throw new Exception('İşlem tamamlanamadı');
                    }
                } catch (Throwable $e) {
                    sqlsrv_rollback($conn);
                    throw $e;
                }
                echo json_encode(['success' => $result, 'message' => $mesaj]);
                break;

            case 'delete':
                // Yetki kontrolü
                if (!$permissions['can_delete']) {
                    echo json_encode(['success' => false, 'message' => 'Silme Yetkiniz yok!']);
                    break;
                }

                $firmaid = $_POST['firma_id'] ?? 0;

                // Kapsam kontrolü
                if (!$firmaKapsamdaMi($firmaid)) {
                    echo json_encode(['success' => false, 'message' => 'Bu firmaya erişim yetkiniz yok!']);
                    break;
                }

                // Kullanım kontrolleri
                $checks = [];

                $altcount = $db->fetchOne("SELECT count(*) as count FROM Firmalar WHERE firma_ust_firma_id = ?", [$firmaid])['count'] ?? 0;
                if ($altcount > 0) {
                    $checks[] = "$altcount alt firma";
                }

                $kullanicicount = $db->fetchOne("SELECT count(*) as count FROM kullanicilar WHERE kullanici_firma_id = ?", [$firmaid])['count'] ?? 0;
                if ($kullanicicount > 0) {
                    $checks[] = "$kullanicicount kullanıcı";
                }

                $sabloncount = $db->fetchOne("SELECT count(*) as count FROM dbo.tanim_EvrakSablonlari WHERE evrak_sablon_firma_id = ?", [$firmaid])['count'] ?? 0;
                if ($sabloncount > 0) {
                    $checks[] = "$sabloncount firmaya özel evrak şablonu";
                }

                // Kullaniliyorsa silinemez
                if (!empty($checks)) {
                    $message = "Bu firma silinemez! Şu kayıtlarda kullanılıyor: " . implode(', ', $checks);
                    echo json_encode(['success' => false, 'message' => $message]);
                    break;
                }

                // Adres ve VERBİS kontrol kayıtları firmaya bağlıdır, birlikte silinir
                $conn = $db->getConnection();
                if (!sqlsrv_begin_transaction($conn)) {
                    throw new Exception('İşlem başlatılamadı');
                }
                try {
                    $db->delete('dbo.Firma_Adresleri', ['firma_id' => $firmaid]);
                    $db->delete('dbo.Firma_VerbisKontrolleri', ['firma_id' => $firmaid]);
                    $result = $db->delete('Firmalar', ['firma_id' => $firmaid]);
                    if (!sqlsrv_commit($conn)) {
                        throw new Exception('İşlem tamamlanamadı');
                    }
                } catch (Throwable $e) {
                    sqlsrv_rollback($conn);
                    throw $e;
                }
                echo json_encode(['success' => true, 'message' => $result ? 'Firma başarıyla silindi' : 'Silme hatası']);
                break;

            case 'stats':
                // Sayaçlar da kullanıcının kapsamına göre hesaplanır
                [$scopeSql, $scopeParams] = PageAuth::firmaScopeWhere($firmaScopeIds, 'firma_id');

                $statsWhere = $scopeSql;
                $statsParams = $scopeParams;

                if ($sadeceKendiKayitlari) {
                    $statsWhere .= " AND firma_olusturan_kullanici_id = ?";
                    $statsParams[] = $user['kullanici_id'];
                }

                $stats = [
                    'toplam' => $db->fetchOne("SELECT count(*) as count FROM Firmalar WHERE $statsWhere", $statsParams)['count'] ?? 0,
                    'aktif'  => $db->fetchOne("SELECT count(*) as count FROM Firmalar WHERE $statsWhere AND firma_durum = 1", $statsParams)['count'] ?? 0,
                    'ana'    => $db->fetchOne("SELECT count(*) as count FROM Firmalar WHERE $statsWhere AND firma_ust_firma_id IS NULL", $statsParams)['count'] ?? 0,
                    'alt'    => $db->fetchOne("SELECT count(*) as count FROM Firmalar WHERE $statsWhere AND firma_ust_firma_id IS NOT NULL", $statsParams)['count'] ?? 0
                ];
                echo json_encode(['success' => true, 'data' => $stats]);
                break;

            case 'verbis_getir':
            case 'verbis_kaydet':
                if (!$verbisErisimi || ($action === 'verbis_kaydet' && !$permissions['can_edit'])) {
                    echo json_encode(['success' => false, 'message' => 'VERBİS işlemi yetkiniz yok!']);
                    break;
                }
                $verbisFirmaId = (int)($_POST['firma_id'] ?? 0);
                echo json_encode($action === 'verbis_getir'
                    ? VerbisServis::getir($db, $verbisFirmaId)
                    : VerbisServis::kaydet($db, $verbisFirmaId, $_POST, $user['kullanici_id']));
                break;

            // ---------------------------------------------------------------
            // Belge modalı işlemleri (Firma Belgeleri sayfası yetkileriyle)
            // ---------------------------------------------------------------
            case 'belge_list':
                if (!$belgeErisimi) {
                    echo json_encode(['success' => false, 'message' => 'Belge görüntüleme yetkiniz yok!']);
                    break;
                }

                $belgeFirmaId = (int)($_POST['firma_id'] ?? 0);
                if (!$firmaKapsamdaMi($belgeFirmaId)) {
                    echo json_encode(['success' => false, 'message' => 'Bu firmaya erişim yetkiniz yok!']);
                    break;
                }

                echo json_encode([
                    'success' => true,
                    'data' => BelgeServis::listele($db, $firmaScopeIds, ['firma_id' => $belgeFirmaId]),
                    'zorunlu' => BelgeServis::zorunluBelgeDurumu($db, $belgeFirmaId)
                ]);
                break;

            case 'belge_tanimlari':
                if (!$belgeErisimi) {
                    echo json_encode(['success' => false, 'message' => 'Belge görüntüleme yetkiniz yok!']);
                    break;
                }

                echo json_encode([
                    'success' => true,
                    'tipler' => BelgeServis::belgeTipleri($db),
                    'onay_durumlari' => BelgeServis::onayDurumlari($db)
                ]);
                break;

            case 'belge_get':
                if (!$belgeErisimi) {
                    echo json_encode(['success' => false, 'message' => 'Belge görüntüleme yetkiniz yok!']);
                    break;
                }
                echo json_encode(BelgeServis::getir($db, $firmaScopeIds, $_POST['firma_belge_id'] ?? 0));
                break;

            case 'belge_kaydet':
                if (!$belgeErisimi) {
                    echo json_encode(['success' => false, 'message' => 'Belge işlemi yetkiniz yok!']);
                    break;
                }
                echo json_encode(BelgeServis::kaydet($db, $firmaScopeIds, $belgePermissions, $user['kullanici_id'], $_POST, $_FILES));
                break;

            case 'belge_onay':
                if (!$belgeErisimi) {
                    echo json_encode(['success' => false, 'message' => 'Belge işlemi yetkiniz yok!']);
                    break;
                }
                echo json_encode(BelgeServis::onayKaydet($db, $firmaScopeIds, $belgePermissions, $user['kullanici_id'], $_POST));
                break;

            case 'belge_sil':
                if (!$belgeErisimi) {
                    echo json_encode(['success' => false, 'message' => 'Belge işlemi yetkiniz yok!']);
                    break;
                }
                echo json_encode(BelgeServis::sil($db, $firmaScopeIds, $belgePermissions, $_POST['firma_belge_id'] ?? 0));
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
        .status-badge {
            padding: 0.25rem 0.5rem;
            border-radius: 0.25rem;
            font-size: 0.875rem;
        }
        .status-active { background-color: #d4edda; color: #155724; }
        .status-inactive { background-color: #f8d7da; color: #721c24; }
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
                                <span class="info-box-icon"><i class="bi bi-buildings"></i></span>
                                <div class="info-box-content">
                                    <span class="info-box-text">Toplam Firma</span>
                                    <span class="info-box-number" id="stat-toplam">0</span>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="info-box text-bg-success">
                                <span class="info-box-icon"><i class="bi bi-check-circle"></i></span>
                                <div class="info-box-content">
                                    <span class="info-box-text">Aktif Firma</span>
                                    <span class="info-box-number" id="stat-aktif">0</span>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="info-box text-bg-info">
                                <span class="info-box-icon"><i class="bi bi-building"></i></span>
                                <div class="info-box-content">
                                    <span class="info-box-text">Ana Firma</span>
                                    <span class="info-box-number" id="stat-ana">0</span>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="info-box text-bg-warning">
                                <span class="info-box-icon"><i class="bi bi-diagram-3"></i></span>
                                <div class="info-box-content">
                                    <span class="info-box-text">Alt Firma</span>
                                    <span class="info-box-number" id="stat-alt">0</span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Filtre Karti -->
                    <div class="card card-primary card-outline mb-3">
                        <div class="card-header">
                            <h3 class="card-title">
                                <i class="bi bi-funnel"></i> Filtrele
                            </h3>
                            <div class="card-tools">
                                <button type="button" class="btn btn-tool" data-bs-toggle="collapse" data-bs-target="#filterCard" aria-expanded="false">
                                    <i class="bi bi-chevron-down"></i>
                                </button>
                            </div>
                        </div>
                        <div class="card-body collapse" id="filterCard">
                            <form id="filterForm">
                                <div class="row g-3">
                                    <div class="col-md-4">
                                        <label class="form-label">Ara</label>
                                        <input type="text" class="form-control" name="search" id="filter_search" placeholder="Firma adı, unvan, VKN/TC, e-posta, yetkili...">
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label">Üst Firma</label>
                                        <select class="form-select select2-filter" name="ust_firma_id" id="filter_ust_firma_id">
                                            <option value="">Tümü</option>
                                        </select>
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label">Tip</label>
                                        <select class="form-select select2-filter" name="tip" id="filter_tip">
                                            <option value="">Tümü</option>
                                            <option value="ana">Ana Firma</option>
                                            <option value="alt">Alt Firma</option>
                                        </select>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label">Durum</label>
                                        <select class="form-select select2-filter" name="status" id="filter_status">
                                            <option value="">Tümü</option>
                                            <option value="1">Aktif</option>
                                            <option value="0">Pasif</option>
                                        </select>
                                    </div>
                                    <?php if ($belgeErisimi): ?>
                                    <div class="col-md-3">
                                        <label class="form-label">Belge Durumu</label>
                                        <select class="form-select select2-filter" name="belge_durumu" id="filter_belge_durumu">
                                            <option value="">Tümü</option>
                                            <option value="eksik">Eksik Zorunlu Belge</option>
                                            <option value="suresi_dolan">Süresi Dolan / Dolacak</option>
                                            <option value="bekleyen">Onay Bekleyen</option>
                                            <option value="tam">Belgeleri Tam</option>
                                        </select>
                                    </div>
                                    <?php if ($smsErisimi): ?>
                                    <div class="col-md-3">
                                        <label class="form-label">SMS Aktivasyonu</label>
                                        <select class="form-select select2-filter" name="asama" id="filter_asama">
                                            <option value="">Tümü</option>
                                            <option value="surecte">Süreçte olanlar</option>
                                            <option value="hatirlatma">Hatırlatması gelenler</option>
                                            <?php foreach ($asamalar as $a): ?>
                                            <option value="<?= (int)$a['sms_hesap_asama_id'] ?>"><?= htmlspecialchars($a['sms_hesap_asama_adi']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <?php endif; ?>
                                    <?php endif; ?>
                                    <?php if ($verbisErisimi): ?>
                                    <div class="col-md-3">
                                        <label class="form-label">VERBİS</label>
                                        <select class="form-select select2-filter" name="verbis" id="filter_verbis">
                                            <option value="">Tümü</option>
                                            <option value="yok">Kontrol edilmedi</option>
                                            <option value="zamani">Kontrol zamanı gelenler</option>
                                            <?php foreach ($verbisDurumlari as $v): ?>
                                            <option value="<?= (int)$v['id'] ?>"><?= htmlspecialchars($v['adi']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <?php endif; ?>
                                    <div class="col-md-12">
                                        <button type="submit" class="btn btn-primary">
                                            <i class="bi bi-search"></i> Filtrele
                                        </button>
                                        <button type="button" class="btn btn-secondary" id="clearfilters">
                                            <i class="bi bi-x-circle"></i> Temizle
                                        </button>
                                    </div>
                                </div>
                            </form>
                        </div>
                    </div>

                    <!-- Ana içerik -->
                    <div class="card">
                        <div class="card-header">
                            <h3 class="card-title">Firma Listesi</h3>
                            <div class="card-tools">
                                <?php if ($permissions['can_add']): ?>
                                <button type="button" class="btn btn-primary btn-sm" onclick="yeniFirma()">
                                    <i class="bi bi-plus-circle"></i> Yeni Firma Ekle
                                </button>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="card-body">
                            <table id="firmaTable" class="table table-bordered table-striped table-hover">
                                <thead>
                                    <tr>
                                        <th>Firma Adı</th>
                                        <th>Ticari Unvan</th>
                                        <th>SMS Kredisi</th>
                                        <?php if ($smsErisimi): ?>
                                        <th>Aktivasyon</th>
                                        <?php endif; ?>
                                        <th>Alt Firma</th>
                                        <th>Kullanıcı</th>
                                        <?php if ($belgeErisimi): ?>
                                        <th>Belgeler</th>
                                        <?php endif; ?>
                                        <?php if ($verbisErisimi): ?>
                                        <th>VERBİS</th>
                                        <?php endif; ?>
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
        </main>

        <?php include __DIR__ . '/../includes/footer.php'; ?>
    </div>

    <?php
    // Firma alanlarının kullanıldığı yerler: evrak/form değişkenleri (tanim_EvrakDegiskenleri) + sertifika
    $alanKullanim = [];
    foreach (EvrakSetServis::degiskenler($db) as $d) {
        if ($d['evrak_degisken_kaynak'] !== 'firma') {
            continue;
        }
        $kod = '{{' . $d['evrak_degisken_kod'] . '}}';
        $alan = $d['evrak_degisken_kaynak_alan'];
        $alanKullanim[EvrakSetServis::FIRMA_ALANLARI[$alan]['kolon'] ?? $alan][] = "Evrak setleri ve form onay metinlerinde $kod yer tutucusuyla kullanılır";
        if ($d['evrak_degisken_yedek_alan']) {
            $alanKullanim[$d['evrak_degisken_yedek_alan']][] = "$kod boşsa onun yerine kullanılır";
        }
    }
    foreach (SertifikaServis::FIRMA_ALANLARI as $alan => $aciklama) {
        $alanKullanim[$alan][] = $aciklama;
    }
    $alanBilgi = function ($alan) use ($alanKullanim) {
        if (empty($alanKullanim[$alan])) {
            return '';
        }
        $metin = implode('<br>', array_map(fn($s) => '• ' . htmlspecialchars($s), $alanKullanim[$alan]));
        return ' <i class="bi bi-info-circle text-info" data-bs-toggle="tooltip" data-bs-html="true" data-bs-placement="right" title="'
            . htmlspecialchars($metin) . '"></i>';
    };
    ?>
    <!-- Firma Modal -->
    <div class="modal fade" id="firmaModal" tabindex="-1" aria-labelledby="firmaModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="firmaModalLabel">Yeni Firma Ekle</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form id="firmaForm">
                    <div class="modal-body">
                        <input type="hidden" id="firma_id" name="firma_id" value="">

                        <?php if ($panelBulabilir): ?>
                        <div class="d-none mb-3" id="panelBulAlani">
                            <div class="text-end">
                                <button type="button" class="btn btn-sm btn-outline-primary" id="btnPanelBul" title="SMS kullanıcı adıyla operatör panelinde arar, boş alanları doldurur, farklı olanları gösterir">
                                    <i class="bi bi-search"></i> Eksikleri Panelden Bul
                                </button>
                            </div>
                            <div class="small mt-2" id="panelBulSonuc"></div>
                            <div class="small mt-2" id="panelEvrakSonuc"></div>
                        </div>
                        <?php endif; ?>

                        <div class="row g-3">
                            <div class="col-md-6">
                                <label for="firma_adi" class="form-label">Firma Adı <span class="text-danger">*</span><?= $alanBilgi('firma_adi') ?></label>
                                <input type="text" class="form-control" id="firma_adi" name="firma_adi" maxlength="200" required>
                            </div>

                            <div class="col-md-6">
                                <label for="firma_vkn_tc" class="form-label">VKN / TC Kimlik No<?= $alanBilgi('firma_vkn_tc') ?></label>
                                <input type="text" class="form-control" id="firma_vkn_tc" name="firma_vkn_tc" maxlength="11" inputmode="numeric" placeholder="10 veya 11 haneli">
                            </div>

                            <div class="col-md-12">
                                <label for="firma_ticari_unvan" class="form-label">Firma Ticari Unvanı<?= $alanBilgi('firma_ticari_unvan') ?></label>
                                <input type="text" class="form-control" id="firma_ticari_unvan" name="firma_ticari_unvan" maxlength="300">
                            </div>

                            <div class="col-md-4">
                                <label for="firma_tur_id" class="form-label">Firma Türü <span class="text-danger">*</span></label>
                                <select class="form-select" id="firma_tur_id" name="firma_tur_id" required style="width: 100%;">
                                    <option value=""></option>
                                    <?php foreach ($db->fetchAll("SELECT firma_tur_id, firma_tur_adi FROM dbo.tanim_FirmaTurleri WHERE Durum = 1 ORDER BY firma_tur_sira_no") as $tur): ?>
                                    <option value="<?= (int)$tur['firma_tur_id'] ?>"><?= htmlspecialchars($tur['firma_tur_adi']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-text">İstenen evraklar buna göre belirlenir</div>
                            </div>

                            <div class="col-md-4">
                                <label for="firma_sektor_id" class="form-label">Sektör</label>
                                <select class="form-select" id="firma_sektor_id" name="firma_sektor_id" style="width: 100%;">
                                    <option value=""></option>
                                    <?php foreach ($db->fetchAll("
                                        SELECT kvkk_secenek_id, kvkk_secenek_adi, Durum FROM dbo.tanim_KvkkSecenekler
                                        WHERE kvkk_secenek_tip = 'sektor'
                                          AND (Durum = 1 OR kvkk_secenek_id IN (SELECT firma_sektor_id FROM dbo.Firmalar WHERE firma_sektor_id IS NOT NULL))
                                        ORDER BY kvkk_secenek_sira_no, kvkk_secenek_adi
                                    ") as $sektor): ?>
                                    <option value="<?= (int)$sektor['kvkk_secenek_id'] ?>"><?= htmlspecialchars($sektor['kvkk_secenek_adi']) ?><?= $sektor['Durum'] ? '' : ' (pasif)' ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-text">Firmanın ana faaliyet alanı</div>
                            </div>

                            <div class="col-md-4">
                                <label for="firma_ust_firma_id" class="form-label">Üst Firma</label>
                                <select class="form-select" id="firma_ust_firma_id" name="firma_ust_firma_id" style="width: 100%;">
                                    <option value="">Yok (Ana Firma)</option>
                                </select>
                            </div>

                            <?php if ($smsEkleyebilir): ?>
                            <fieldset class="col-md-12" id="smsBolumu">
                            <div class="border rounded p-3">
                                <h6><i class="bi bi-chat-dots"></i> SMS Hesabı <small class="text-muted">(isteğe bağlı)</small></h6>
                                <div class="row g-3">
                                    <div class="col-md-4">
                                        <label for="sms_operator_id" class="form-label">Operatör</label>
                                        <select class="form-select" id="sms_operator_id" name="sms_operator_id" style="width: 100%;">
                                            <option value=""></option>
                                            <?php foreach ($db->fetchAll("SELECT sms_operator_id, sms_operator_adi FROM SmsOperatorleri WHERE Durum = 1 ORDER BY sms_operator_sira, sms_operator_adi") as $op): ?>
                                            <option value="<?= (int)$op['sms_operator_id'] ?>"><?= htmlspecialchars($op['sms_operator_adi']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-4">
                                        <label for="sms_kullanici_adi" class="form-label">Kullanıcı Adı</label>
                                        <input type="text" class="form-control" id="sms_kullanici_adi" name="sms_kullanici_adi" maxlength="150" autocomplete="off">
                                    </div>
                                    <div class="col-md-4">
                                        <label for="sms_gonderici" class="form-label">Gönderici Başlığı</label>
                                        <input type="text" class="form-control" id="sms_gonderici" name="sms_gonderici" maxlength="20" autocomplete="off">
                                    </div>
                                </div>
                                <div class="form-text">Doldurulursa hesap pasif eklenir ve SMS Hesapları'nda aktivasyon süreci başlar.</div>
                            </div>
                            </fieldset>
                            <?php endif; ?>

                            <div class="col-md-12">
                                <label for="firma_adres" class="form-label">Adres<?= $alanBilgi('firma_adres') ?></label>
                                <textarea class="form-control" id="firma_adres" name="firma_adres" rows="2" maxlength="500"></textarea>
                                <div class="form-text">Evraklara basılan adres. Boş bırakılırsa aşağıdaki bilgilerden oluşturulur.</div>
                            </div>

                            <div class="col-md-4">
                                <label for="firma_il_id" class="form-label">İl<?= $alanBilgi('firma_il_id') ?></label>
                                <select class="form-select" id="firma_il_id" name="firma_il_id" style="width: 100%;">
                                    <option value=""></option>
                                    <?php foreach ($db->fetchAll("SELECT il_id, il_adi FROM tanim_Iller WHERE il_durum = 1 ORDER BY il_adi") as $il): ?>
                                    <option value="<?= (int)$il['il_id'] ?>"><?= htmlspecialchars($il['il_adi']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="col-md-4">
                                <label for="firma_adres_ilce_id" class="form-label">İlçe</label>
                                <select class="form-select" id="firma_adres_ilce_id" name="firma_adres_ilce_id" style="width: 100%;">
                                    <option value=""></option>
                                </select>
                            </div>

                            <?php foreach (['firma_adres_mahalle' => 4, 'firma_adres_cadde_sokak' => 6, 'firma_adres_dis_kapi_no' => 3, 'firma_adres_ic_kapi_no' => 3, 'firma_adres_posta_kodu' => 4] as $kolon => $genislik): ?>
                            <div class="col-md-<?= $genislik ?>">
                                <label for="<?= $kolon ?>" class="form-label"><?= htmlspecialchars(FirmaAdres::ALANLAR[$kolon][0]) ?></label>
                                <input type="text" class="form-control firma-adres-alan" id="<?= $kolon ?>" name="<?= $kolon ?>" maxlength="<?= FirmaAdres::ALANLAR[$kolon][1] ?>">
                            </div>
                            <?php endforeach; ?>

                            <div class="col-md-8">
                                <label for="firma_adres_adres_kodu" class="form-label">Adres Kodu (10 hane veya konum)</label>
                                <div class="input-group">
                                    <input type="text" class="form-control firma-adres-alan" id="firma_adres_adres_kodu" name="firma_adres_adres_kodu" maxlength="<?= FirmaAdres::ALANLAR['firma_adres_adres_kodu'][1] ?>">
                                    <?php if ($paneleGonderebilir): ?>
                                    <button type="button" class="btn btn-outline-primary" id="btnFirmaKonumSec"><i class="bi bi-geo-alt"></i> Konum Seç</button>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <div class="col-md-6">
                                <label for="firma_telefon" class="form-label">Firma Telefon<?= $alanBilgi('firma_telefon') ?></label>
                                <input type="text" class="form-control" id="firma_telefon" name="firma_telefon" maxlength="20">
                            </div>

                            <div class="col-md-6">
                                <label for="firma_internet_sitesi" class="form-label">İnternet Sitesi<?= $alanBilgi('firma_internet_sitesi') ?></label>
                                <input type="text" class="form-control" id="firma_internet_sitesi" name="firma_internet_sitesi" maxlength="255" placeholder="https://">
                            </div>

                            <div class="col-md-6">
                                <label for="firma_email" class="form-label">Firma E-posta<?= $alanBilgi('firma_email') ?></label>
                                <input type="email" class="form-control" id="firma_email" name="firma_email" maxlength="255">
                            </div>

                            <div class="col-md-6">
                                <label for="firma_kep_adresi" class="form-label">KEP Adresi<?= $alanBilgi('firma_kep_adresi') ?></label>
                                <input type="email" class="form-control" id="firma_kep_adresi" name="firma_kep_adresi" maxlength="255" placeholder="Varsa">
                            </div>

                            <div class="col-md-6">
                                <label for="firma_basvuru_formu_linki" class="form-label">İlgili Kişi Başvuru Formu Linki<?= $alanBilgi('firma_basvuru_formu_linki') ?></label>
                                <input type="text" class="form-control" id="firma_basvuru_formu_linki" name="firma_basvuru_formu_linki" maxlength="500" placeholder="https://">
                            </div>

                            <?php if ($yetkiliBolumu): ?>
                            <div class="col-md-12" id="yetkiliBolumu">
                                <div class="border rounded p-3">
                                    <input type="hidden" name="yetkili_bolumu" value="1">
                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <h6 class="mb-0"><i class="bi bi-person-badge"></i> Yetkili Personel</h6>
                                        <?php if ($yetkiliYetki['ekle']): ?>
                                        <button type="button" class="btn btn-sm btn-outline-primary" id="btnYetkiliEkle"><i class="bi bi-person-plus"></i> Yetkili Ekle</button>
                                        <?php endif; ?>
                                    </div>
                                    <div class="small text-warning-emphasis mb-2 d-none" id="yetkiliUyari"></div>
                                    <div id="yetkiliSatirlari"></div>
                                    <div class="form-text">Yetki devrinde eski yetkiliyi pasife alıp yenisini ekleyin. Yeni hesabın giriş bilgisi gönderilmez, Personel Yönetimi'nden iletilir.</div>
                                </div>
                            </div>
                            <?php endif; ?>

                            <div class="col-md-6">
                                <label for="firma_max_alt_firma_sayisi" class="form-label">Maksimum Alt Firma Sayısı</label>
                                <input type="number" class="form-control" id="firma_max_alt_firma_sayisi" name="firma_max_alt_firma_sayisi" min="0" value="0">
                                <div class="form-text">0 = Sınırsız</div>
                            </div>

                            <div class="col-md-6">
                                <label for="firma_max_kullanici_sayisi" class="form-label">Maksimum Kullanıcı Sayısı</label>
                                <input type="number" class="form-control" id="firma_max_kullanici_sayisi" name="firma_max_kullanici_sayisi" min="0" value="0">
                                <div class="form-text">0 = Sınırsız</div>
                            </div>

                            <div class="col-md-12">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" id="firma_durum" name="firma_durum" checked>
                                    <label class="form-check-label" for="firma_durum">Aktif</label>
                                </div>
                            </div>

                            <div class="col-md-6">
                                <label for="firma_pasif_tarihi" class="form-label">Pasife Alınma Tarihi</label>
                                <input type="date" class="form-control" id="firma_pasif_tarihi" name="firma_pasif_tarihi">
                                <div class="form-text">Bu tarihte firma otomatik pasife alınır; formlar, API ve giriş kapanır.</div>
                            </div>

                            <?php if ($iptalBelgeTipi):
                                $iptalFormatlar = array_filter(array_map('trim', explode(',', $iptalBelgeTipi['belge_tipi_izinli_formatlar'] ?? '')));
                            ?>
                            <div class="col-md-6 d-none" id="iptalDilekcesiAlani">
                                <label for="iptal_dilekcesi" class="form-label"><?= htmlspecialchars($iptalBelgeTipi['belge_tipi_adi']) ?></label>
                                <input type="file" class="form-control" id="iptal_dilekcesi" name="iptal_dilekcesi" accept="<?= htmlspecialchars(implode(',', array_map(fn($u) => '.' . $u, $iptalFormatlar))) ?>">
                                <div class="form-text">Onaylı olarak kaydedilir. <?= $iptalFormatlar ? htmlspecialchars(strtoupper(implode(', ', $iptalFormatlar))) . ' • ' : '' ?>Maksimum <?= (int)$iptalBelgeTipi['belge_tipi_max_boyut_mb'] ?> MB</div>
                                <div class="small mt-1 d-none" id="iptalDilekcesiMevcut">
                                    <i class="bi bi-paperclip"></i> Mevcut: <a href="#" target="_blank" id="iptalDilekcesiLink"></a>
                                    <span class="text-muted d-block">Yeni dosya seçerseniz eskisi silinir.</span>
                                </div>
                            </div>
                            <?php endif; ?>
                        </div>

                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                            <i class="bi bi-x-circle"></i> İptal
                        </button>
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-save"></i> Kaydet
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <?php if ($verbisErisimi): ?>
    <!-- VERBİS Kontrol Modal -->
    <div class="modal fade" id="verbisModal" tabindex="-1" aria-labelledby="verbisModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="verbisModalLabel"><i class="bi bi-shield-check"></i> VERBİS Kontrolü</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Kapat"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <div><strong>Aranacak unvan:</strong> <span id="verbis_unvan"></span></div>
                        <div><strong>Kayıtlı VERBİS ID:</strong> <span id="verbis_id" class="font-monospace"></span></div>
                    </div>
                    <?php if ($permissions['can_edit']): ?>
                    <form id="verbisForm" class="border rounded p-3 mb-3">
                        <button type="button" class="btn btn-outline-primary btn-sm mb-2" id="btnVerbisAra">
                            <i class="bi bi-box-arrow-up-right"></i> VERBİS'te Ara
                        </button>
                        <div class="form-text mt-0 mb-3">Unvan kopyalanır ve sorgu sayfası açılır. Unvanı yapıştırıp resimdeki karakterleri girin, firmayı bulunca büyüteçle detayını açın.</div>
                        <div class="row g-3">
                            <div class="col-md-4">
                                <label for="verbis_durum_id" class="form-label">Sonuç <span class="text-danger">*</span></label>
                                <select class="form-select" id="verbis_durum_id" name="verbis_durum_id">
                                    <option value=""></option>
                                    <?php foreach ($verbisDurumlari as $v): ?>
                                    <option value="<?= (int)$v['id'] ?>" data-kod="<?= htmlspecialchars($v['kod']) ?>"><?= htmlspecialchars($v['adi']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-8" id="verbis_adres_alani">
                                <label for="verbis_adres" class="form-label">Detay sayfasının adresi <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="verbis_adres" name="verbis_adres" autocomplete="off" placeholder="<?= VerbisServis::SORGU_ADRESI ?>/detay-...">
                            </div>
                            <div class="col-12">
                                <label for="verbis_aciklama" class="form-label">Açıklama</label>
                                <input type="text" class="form-control" id="verbis_aciklama" name="verbis_aciklama" maxlength="<?= VerbisServis::ACIKLAMA_UZUNLUK ?>">
                            </div>
                            <div class="col-12">
                                <button type="submit" class="btn btn-primary" id="btnVerbisKaydet"><i class="bi bi-check-circle"></i> Kontrolü Kaydet</button>
                            </div>
                        </div>
                    </form>
                    <?php endif; ?>
                    <h6>Geçmiş Kontroller</h6>
                    <div class="table-responsive">
                        <table class="table table-bordered table-sm mb-0">
                            <thead><tr><th>Tarih</th><th>Sonuç</th><th>Açıklama</th><th>Kontrol Eden</th></tr></thead>
                            <tbody id="verbisGecmis"></tbody>
                        </table>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><i class="bi bi-x-circle"></i> Kapat</button>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($belgeErisimi): ?>
    <!-- Firma Belgeleri Modal -->
    <div class="modal fade" id="belgeModal" tabindex="-1" aria-labelledby="belgeModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-xl">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="belgeModalLabel">
                        <i class="bi bi-files"></i> Firma Belgeleri
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div id="belge_zorunlu_ozet" class="mb-3"></div>

                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <h6 class="mb-0">Yüklü Belgeler</h6>
                        <div>
                            <?php if (!empty($belgePermissions['can_add'])): ?>
                            <button type="button" class="btn btn-primary btn-sm" onclick="belgeFormAc()">
                                <i class="bi bi-cloud-upload"></i> Belge Yükle
                            </button>
                            <?php endif; ?>
                            <a href="/Admin/firma-belgeleri" id="belge_tum_link" class="btn btn-outline-secondary btn-sm" title="Firma Belgeleri sayfasında aç">
                                <i class="bi bi-box-arrow-up-right"></i>
                            </a>
                        </div>
                    </div>

                    <div class="table-responsive">
                        <table class="table table-bordered table-sm table-hover mb-0" id="belgeListTable">
                            <thead>
                                <tr>
                                    <th>Belge Tipi</th>
                                    <th>Belge</th>
                                    <th>Geçerlilik</th>
                                    <th>Onay Durumu</th>
                                    <th>Yükleyen</th>
                                    <th>Durum</th>
                                    <th>İşlemler</th>
                                </tr>
                            </thead>
                            <tbody id="belgeListBody">
                                <tr><td colspan="7" class="text-center text-muted">Yükleniyor...</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                        <i class="bi bi-x-circle"></i> Kapat
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Belge Yükleme / Düzenleme Modal -->
    <div class="modal fade" id="belgeFormModal" tabindex="-1" aria-labelledby="belgeFormModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="belgeFormModalLabel">Belge Yükle</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form id="belgeForm" enctype="multipart/form-data">
                    <div class="modal-body">
                        <input type="hidden" id="belge_firma_belge_id" name="firma_belge_id" value="">
                        <input type="hidden" id="belge_firma_id" name="firma_id" value="">

                        <div class="row g-3">
                            <div class="col-md-12">
                                <label for="belge_tipi_id" class="form-label">Belge Tipi <span class="text-danger">*</span></label>
                                <select class="form-select" id="belge_tipi_id" name="belge_tipi_id" style="width: 100%;" required></select>
                                <small class="text-muted" id="belge_tipi_bilgi"></small>
                            </div>

                            <div class="col-md-12">
                                <label for="belge_dosya" class="form-label">Dosya <span class="text-danger" id="belge_dosya_zorunlu">*</span></label>
                                <input type="file" class="form-control" id="belge_dosya" name="belge_dosya[]">
                                <small class="text-muted" id="belge_dosya_yardim">Önce belge tipini seçin.</small>
                                <div id="belge_mevcut_dosya" class="mt-2 d-none">
                                    <span class="badge text-bg-secondary">
                                        <i class="bi bi-paperclip"></i> Mevcut dosya: <span id="belge_mevcut_dosya_adi"></span>
                                    </span>
                                    <small class="text-muted d-block">Yeni dosya seçerseniz eskisi silinir ve belge yeniden onaya düşer.</small>
                                </div>
                            </div>

                            <div class="col-md-12">
                                <label for="firma_belge_baslik" class="form-label">Başlık</label>
                                <input type="text" class="form-control" id="firma_belge_baslik" name="firma_belge_baslik" maxlength="200" placeholder="Boş bırakılırsa dosya adı kullanılır">
                            </div>

                            <div class="col-md-6">
                                <label for="firma_belge_gecerlilik_baslangic" class="form-label">Geçerlilik Başlangıç</label>
                                <input type="date" class="form-control" id="firma_belge_gecerlilik_baslangic" name="firma_belge_gecerlilik_baslangic">
                            </div>

                            <div class="col-md-6">
                                <label for="firma_belge_gecerlilik_bitis" class="form-label">Geçerlilik Bitiş</label>
                                <input type="date" class="form-control" id="firma_belge_gecerlilik_bitis" name="firma_belge_gecerlilik_bitis">
                                <small class="text-muted">Boş bırakılırsa belge tipinin süresine göre hesaplanır</small>
                            </div>

                            <div class="col-md-12">
                                <label for="firma_belge_aciklama" class="form-label">Açıklama</label>
                                <textarea class="form-control" id="firma_belge_aciklama" name="firma_belge_aciklama" rows="2" maxlength="500"></textarea>
                            </div>

                            <div class="col-md-12">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" role="switch" id="firma_belge_durum" name="firma_belge_durum" value="1" checked>
                                    <label class="form-check-label" for="firma_belge_durum">Aktif</label>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                            <i class="bi bi-x-circle"></i> İptal
                        </button>
                        <button type="submit" class="btn btn-primary" id="belgeKaydetBtn">
                            <i class="bi bi-save"></i> Kaydet
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Belge Onay Modal -->
    <div class="modal fade" id="belgeOnayModal" tabindex="-1" aria-labelledby="belgeOnayModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="belgeOnayModalLabel">Onay Durumu</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form id="belgeOnayForm">
                    <div class="modal-body">
                        <input type="hidden" id="onay_firma_belge_id" name="firma_belge_id" value="">

                        <div class="mb-3">
                            <label for="firma_belge_onay_durumu_id" class="form-label">Durum <span class="text-danger">*</span></label>
                            <select class="form-select" id="firma_belge_onay_durumu_id" name="firma_belge_onay_durumu_id" style="width: 100%;" required></select>
                        </div>

                        <div class="mb-3">
                            <label for="firma_belge_onay_aciklama" class="form-label">Açıklama</label>
                            <textarea class="form-control" id="firma_belge_onay_aciklama" name="firma_belge_onay_aciklama" rows="3" maxlength="500"></textarea>
                            <small class="text-muted">Reddedildi ve Revizyon İstendi durumlarında zorunludur.</small>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                            <i class="bi bi-x-circle"></i> İptal
                        </button>
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-save"></i> Kaydet
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/@popperjs/core@2.11.8/dist/umd/popper.min.js" crossorigin="anonymous"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.7/dist/js/bootstrap.min.js" crossorigin="anonymous"></script>
    <script src="/Admin/assets/js/adminlte.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.all.min.js"></script>
    <script src="/Admin/assets/js/custom.js"></script>
    <?php if ($smsErisimi) { include __DIR__ . '/../includes/sms-aktivasyon-modal.php'; } ?>

    <script>
        let firmaModal;
        let dataTable;

        function escapeHtml(text) {
            if (text === null || text === undefined) return '';
            return String(text)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');
        }

        // Sayfa yetkileri (PHP'den)
        const permissions = {
            canAdd: <?= $permissions['can_add'] ? 'true' : 'false' ?>,
            canEdit: <?= $permissions['can_edit'] ? 'true' : 'false' ?>,
            canDelete: <?= $permissions['can_delete'] ? 'true' : 'false' ?>,
            canViewPersonel: <?= $personelErisimi ? 'true' : 'false' ?>,
            canViewBelge: <?= $belgeErisimi ? 'true' : 'false' ?>,
            canViewSms: <?= $smsErisimi ? 'true' : 'false' ?>,
            canViewVerbis: <?= $verbisErisimi ? 'true' : 'false' ?>,
            smsEkle: <?= $smsEkleyebilir ? 'true' : 'false' ?>,
            formErisimi: <?= $formErisimi ? 'true' : 'false' ?>,
            evrakErisimi: <?= $evrakErisimi ? 'true' : 'false' ?>,
            belgeAdd: <?= !empty($belgePermissions['can_add']) ? 'true' : 'false' ?>,
            belgeEdit: <?= !empty($belgePermissions['can_edit']) ? 'true' : 'false' ?>,
            belgeDelete: <?= !empty($belgePermissions['can_delete']) ? 'true' : 'false' ?>
        };

        // Belge modalı durumu
        let belgeModal, belgeFormModal, belgeOnayModal;
        let aktifBelgeFirmaId = null;
        let aktifBelgeFirmaAdi = '';
        let belgeTipleri = [];
        let belgeOnayDurumlari = [];
        const firmaAdlari = {};

        let currentfilters = {};

        // Tablo araması: DataTables'ın kendi araması i/İ ve ı/I harflerini eşleştirmediği için Türkçe harfler sadeleştirilir
        const HARF_KARSILIK = { 'ı': 'i', 'ş': 's', 'ğ': 'g', 'ü': 'u', 'ö': 'o', 'ç': 'c' };
        const aramaSade = m => String(m ?? '').toLocaleLowerCase('tr').normalize('NFC').replace(/[ışğüöç]/g, h => HARF_KARSILIK[h]);
        let aramaKelimeleri = [];

        $.fn.dataTable.ext.search.push(function(settings, data, dataIndex, rowData) {
            if (settings.nTable.id !== 'firmaTable' || !aramaKelimeleri.length) return true;
            const metin = aramaSade(data.join(' ')) + ' ' + rowData.aramaMetni;
            return aramaKelimeleri.every(k => metin.includes(k));
        });

        function aramaKur() {
            // Hazır arama kapatılır, yoksa Türkçe harfli kayıtları yine eler
            $('#firmaTable').off('search.dt.DT');
            $('#firmaTable_filter input').off('.DT').attr('placeholder', 'Firma, personel, kullanıcı adı...').on('input', function() {
                aramaKelimeleri = aramaSade(this.value).split(/\s+/).filter(Boolean);
                dataTable.draw();
            });
        }

        $(document).ready(function() {
            firmaModal = new bootstrap.Modal(document.getElementById('firmaModal'));

            dataTable = $('#firmaTable').DataTable({
                language: {
                    url: '//cdn.datatables.net/plug-ins/1.13.6/i18n/tr.json'
                },
                initComplete: aramaKur,
                order: [[0, 'asc']],
                columnDefs: [
                    // Belgeler ve İşlemler (son kolon) sıralanmaz; Aktivasyon kolonu varsa Belgeler bir kayar
                    { orderable: false, targets: (permissions.canViewBelge ? [permissions.canViewSms ? 6 : 5] : []).concat(-1) }
                ],
                pageLength: 25,
                lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, "Tümü"]]
            });

            // Filtre dropdown'lari aranabilir
            $('.select2-filter').select2({
                theme: 'bootstrap-5',
                width: '100%',
                language: { noResults: () => 'Sonuç bulunamadı' }
            });

            // Modal üst firma dropdown'i aranabilir
            $('#firma_ust_firma_id').select2({
                theme: 'bootstrap-5',
                width: '100%',
                dropdownParent: $('#firmaModal'),
                placeholder: 'Üst firma seçin (boş bırakılırsa ana firma)',
                allowClear: true,
                language: { noResults: () => 'Sonuç bulunamadı' }
            });

            $('#firma_il_id').select2({
                theme: 'bootstrap-5',
                width: '100%',
                dropdownParent: $('#firmaModal'),
                placeholder: 'İl seçin',
                allowClear: true,
                language: { noResults: () => 'Sonuç bulunamadı' }
            });

            $('#firma_adres_ilce_id').select2({
                theme: 'bootstrap-5',
                width: '100%',
                dropdownParent: $('#firmaModal'),
                placeholder: 'İlçe seçin',
                allowClear: true,
                language: { noResults: () => $('#firma_il_id').val() ? 'Sonuç bulunamadı' : 'Önce il seçin' }
            });
            $('#firma_il_id').on('change', ilceleriGetir);
            $('#btnFirmaKonumSec').on('click', () => konumSecAc({
                pencere: '#firmaModal', modal: firmaModal, kod: '#firma_adres_adres_kodu', posta: '#firma_adres_posta_kodu',
                adres: () => {
                    const al = alan => $('#firma_adres_' + alan).val().trim();
                    const secili = id => $(id).val() ? $(id + ' option:selected').text().trim() : '';
                    return [(al('cadde_sokak') + ' ' + al('dis_kapi_no')).trim(), al('mahalle'), secili('#firma_adres_ilce_id'), secili('#firma_il_id')];
                }
            }));

            $('#firma_tur_id, #firma_sektor_id, #sms_operator_id').select2({
                theme: 'bootstrap-5',
                width: '100%',
                dropdownParent: $('#firmaModal'),
                placeholder: 'Seçiniz...',
                allowClear: true,
                language: { noResults: () => 'Sonuç bulunamadı' }
            });

            $('#btnPanelBul').on('click', panelBul);
            $('#btnYetkiliEkle').on('click', () => { yetkiliSatirEkle({}, null); yetkiliDurumGoster(); });
            $('#yetkiliSatirlari').on('change', '.yetkili-durum, .yetkili-imza', yetkiliDurumGoster)
                .on('click', '.yetkili-kaldir', function() { $(this).closest('.yetkili-satir').remove(); yetkiliDurumGoster(); });
            $('#firma_pasif_tarihi').on('input change', iptalDilekcesiGoster);

            // Firma alanlarının kullanıldığı yerler
            document.querySelectorAll('#firmaModal [data-bs-toggle="tooltip"]').forEach(el => new bootstrap.Tooltip(el));

            loadFirmaList();
            loadStats();
            loadFilterUstFirmalar();

            $('#firmaForm').on('submit', function(e) {
                e.preventDefault();
                saveFirma();
            });

            // Filtre form submit
            $('#filterForm').on('submit', function(e) {
                e.preventDefault();

                currentfilters = {
                    search: $('#filter_search').val(),
                    ust_firma_id: $('#filter_ust_firma_id').val(),
                    tip: $('#filter_tip').val(),
                    status: $('#filter_status').val(),
                    belge_durumu: $('#filter_belge_durumu').val(),
                    asama: $('#filter_asama').val(),
                    verbis: $('#filter_verbis').val()
                };

                Object.keys(currentfilters).forEach(key => {
                    if (!currentfilters[key]) delete currentfilters[key];
                });

                loadFirmaList();
                showToast('Filtre uygulandı', 'info');
            });

            // Filtreleri temizle
            $('#clearfilters').on('click', function() {
                $('#filterForm')[0].reset();
                $('.select2-filter').val('').trigger('change.select2');
                currentfilters = {};
                loadFirmaList();
                showToast('Filtreler temizlendi', 'info');
            });
        });

        // Alt firma hücresinden: üst firma filtresini bu firmaya ayarla
        function altFirmalariGoster(firmaId) {
            $('#filter_ust_firma_id').val(String(firmaId)).trigger('change.select2');
            $('#filter_tip, #filter_search, #filter_status, #filter_belge_durumu, #filter_asama, #filter_verbis').val('').trigger('change.select2');
            $('#filterCard').collapse('show');

            currentfilters = { ust_firma_id: String(firmaId) };
            loadFirmaList();
            showToast('Alt firmalar listeleniyor', 'info');
        }

        function loadStats() {
            $.post('', { action: 'stats' }, function(response) {
                if (response.success) {
                    $('#stat-toplam').text(response.data.toplam);
                    $('#stat-aktif').text(response.data.aktif);
                    $('#stat-ana').text(response.data.ana);
                    $('#stat-alt').text(response.data.alt);
                }
            }, 'json');
        }

        function loadFilterUstFirmalar() {
            $.post('', { action: 'ust_firma_list' }, function(response) {
                if (response.success) {
                    const $filter = $('#filter_ust_firma_id');
                    const secili = $filter.val();
                    $filter.find('option:not(:first)').remove();
                    response.data.forEach(f => {
                        $filter.append(new Option(f.firma_adi, f.firma_id));
                    });
                    $filter.val(secili).trigger('change.select2');
                }
            }, 'json');
        }

        // Modal üst firma listesini doldurur, secili degeri isaretler
        function loadUstFirmalar(haricFirmaId, seciliId, callback) {
            $.post('', { action: 'ust_firma_list', haric_firma_id: haricFirmaId || 0 }, function(response) {
                const $select = $('#firma_ust_firma_id');
                $select.find('option:not(:first)').remove();

                if (response.success) {
                    response.data.forEach(f => {
                        $select.append(new Option(f.firma_adi, f.firma_id));
                    });
                }

                $select.val(seciliId || '').trigger('change.select2');

                if (callback) callback();
            }, 'json');
        }

        function loadFirmaList() {
            $.ajax({
                url: '',
                method: 'POST',
                data: {
                    action: 'list',
                    ...currentfilters
                },
                dataType: 'json',
                success: function(data) {
                    if (data.success) {
                        renderFirmaTable(data.data);
                    } else {
                        showToast('Liste yüklenirken hata oluştu', 'error');
                    }
                },
                error: function(error) {
                    showToast('Sunucu hatası oluştu', 'error');
                }
            });
        }

        function renderFirmaTable(firmalar) {
            dataTable.clear();

            firmalar.forEach(firma => {
                let durumBadge = firma.firma_durum
                    ? '<span class="status-badge status-active">Aktif</span>'
                    : '<span class="status-badge status-inactive">Pasif</span>';
                if (firma.firma_durum && firma.firma_pasif_tarihi) {
                    const [y, a, g] = firma.firma_pasif_tarihi.split('-');
                    durumBadge += `<br><small class="badge bg-warning text-dark mt-1">${g}.${a}.${y} tarihinde pasif</small>`;
                }

                const maxAlt = parseInt(firma.firma_max_alt_firma_sayisi) || 0;
                const maxKul = parseInt(firma.firma_max_kullanici_sayisi) || 0;

                const altBilgi = `${firma.alt_firma_sayisi} / ${maxAlt > 0 ? maxAlt : '∞'}`;
                const kullaniciBilgi = `${firma.kullanici_sayisi} / ${maxKul > 0 ? maxKul : '∞'}`;

                const altRenk = (maxAlt > 0 && firma.alt_firma_sayisi >= maxAlt) ? 'bg-danger' : 'bg-secondary';
                let altBadge = `<span class="badge ${altRenk}">${altBilgi}</span>`;
                if (firma.alt_firma_sayisi > 0) {
                    altBadge = `<a href="#" onclick="altFirmalariGoster(${firma.firma_id}); return false;" class="text-decoration-none" title="Alt firmaları listele">${altBadge}</a>`;
                }

                const kulRenk = (maxKul > 0 && firma.kullanici_sayisi >= maxKul) ? 'bg-danger' : 'bg-secondary';
                let kullaniciBadge = `<span class="badge ${kulRenk}">${kullaniciBilgi}</span>`;
                if (permissions.canViewPersonel) {
                    kullaniciBadge = `<a href="/Admin/personel-yonetimi?firma_id=${firma.firma_id}" class="text-decoration-none" title="Personelleri görüntüle">${kullaniciBadge}</a>`;
                }

                const ticariUnvan = firma.firma_ticari_unvan
                    ? escapeHtml(firma.firma_ticari_unvan.length > 40 ? firma.firma_ticari_unvan.substring(0, 40) + '...' : firma.firma_ticari_unvan)
                    : '-';

                // Belge özeti: toplam aktif belge + onay durumlarına göre adetler (Firma Belgeleri kayıtlarından)
                const belgeSayisi = parseInt(firma.belge_sayisi || 0, 10);
                let onayOzet = [];
                try { onayOzet = JSON.parse(firma.belge_onay_ozet || '[]'); } catch (e) { onayOzet = []; }

                let belgeHucre = '<span class="text-muted">-</span>';
                if (belgeSayisi > 0) {
                    belgeHucre = `<span class="badge bg-secondary" title="Toplam aktif belge">${belgeSayisi}</span>`;
                    onayOzet.forEach(o => {
                        belgeHucre += ` <span class="badge text-bg-${escapeHtml(o.renk || 'secondary')}" title="${escapeHtml(o.adi)}">` +
                            `<i class="${escapeHtml(o.ikon || 'bi bi-dot')}"></i> ${parseInt(o.adet, 10)}</span>`;
                    });
                }

                if (permissions.canViewBelge) {
                    firmaAdlari[firma.firma_id] = firma.firma_adi;
                    belgeHucre = `<a href="#" onclick="belgeleriAc(${firma.firma_id}); return false;" class="text-decoration-none" title="Belgeleri yönet">${belgeHucre}</a>`;
                }

                let islemler = '';
                if (permissions.formErisimi) {
                    islemler += `
                        <a class="btn btn-sm btn-info" href="/Admin/form-yonetimi?firma_id=${firma.firma_id}" title="Form Yönetimi">
                            <i class="bi bi-ui-checks"></i>
                        </a>
                    `;
                }
                if (permissions.evrakErisimi) {
                    islemler += `
                        <a class="btn btn-sm btn-secondary" href="/Admin/evrak-seti-hazirla?firma_id=${firma.firma_id}" title="Evrak Seti Hazırla">
                            <i class="bi bi-files"></i>
                        </a>
                    `;
                }
                islemler += `
                    <button class="btn btn-sm btn-success" onclick="sertifikaIndir(${firma.firma_id}, this)" title="Sertifika İndir">
                        <i class="bi bi-award"></i>
                    </button>
                `;
                if (permissions.canEdit) {
                    islemler += `
                        <button class="btn btn-sm btn-warning" onclick="editFirma(${firma.firma_id})" title="Düzenle">
                            <i class="bi bi-pencil"></i>
                        </button>
                    `;
                }
                if (permissions.canDelete) {
                    islemler += `
                        <button class="btn btn-sm btn-danger" onclick="deleteFirma(${firma.firma_id})" title="Sil">
                            <i class="bi bi-trash"></i>
                        </button>
                    `;
                }
                if (!islemler) {
                    islemler = '<span class="text-muted">-</span>';
                }

                let smsHucre;
                if (!firma.sms_hesap_sayisi) {
                    smsHucre = '<span class="text-muted" title="Tanımlı SMS hesabı yok">-</span>';
                } else if (firma.sms_kredi === null || firma.sms_kredi === undefined) {
                    smsHucre = '<span class="badge text-bg-warning" title="Kredi henüz sorgulanmadı">Sorgulanmadı</span>';
                } else {
                    const kredi = Number(firma.sms_kredi);
                    const renk = kredi <= 0 ? 'text-bg-danger' : (kredi < 100 ? 'text-bg-warning' : 'text-bg-info');
                    smsHucre = `<span class="badge ${renk}">${kredi.toLocaleString('tr-TR')}</span>` +
                        (firma.sms_kredi_tarihi ? `<br><small class="text-muted">${escapeHtml(firma.sms_kredi_tarihi)}</small>` : '');
                }

                if (permissions.canViewSms) {
                    const smsBaslik = firma.sms_hesap_sayisi ? 'SMS hesabını görüntüle' : 'SMS hesabı tanımla';
                    smsHucre = `<a href="/Admin/sms-hesaplari?firma_id=${firma.firma_id}" class="text-decoration-none" title="${smsBaslik}">${smsHucre}</a>`;
                }

                const satir = [
                    escapeHtml(firma.firma_adi),
                    ticariUnvan,
                    smsHucre,
                    altBadge,
                    kullaniciBadge
                ];

                if (permissions.canViewSms) {
                    // SMS hesabı olmayan firmada düzenleme penceresindeki SMS bölümüne yönlendirir
                    const hesapEkle = permissions.canEdit && permissions.smsEkle && !firma.firma_pasif_tarihi
                        ? `<span class="d-none">999</span><button type="button" class="btn btn-sm btn-outline-secondary text-nowrap" onclick="editFirma(${firma.firma_id})"><i class="bi bi-plus-circle"></i> SMS Hesabı Ekle</button>`
                        : '<span class="d-none">999</span><span class="text-muted">-</span>';
                    satir.splice(3, 0, firma.sms_hesap_id ? asamaHucre(firma) : hesapEkle);
                }

                if (permissions.canViewBelge) {
                    satir.push(belgeHucre);
                }

                if (permissions.canViewVerbis) {
                    satir.push(verbisHucre(firma));
                }

                satir.push(durumBadge, islemler);
                // Tabloda görünmeyen veya kısaltılan ama aranabilen bilgiler
                satir.aramaMetni = aramaSade([firma.firma_ticari_unvan, firma.firma_vkn_tc, firma.firma_email, firma.firma_telefon, firma.arama_ek].filter(Boolean).join(' | '));
                dataTable.row.add(satir);
            });

            dataTable.draw();
        }

        // VERBİS kontrolü
        const VERBIS_RENK = { kayitli: 'success', kayitli_degil: 'danger', istisna: 'info' };
        let verbisModal, verbisFirma = null;
        const tarihTr = t => t.replace(/^(\d{4})-(\d{2})-(\d{2})/, '$3.$2.$1');
        const verbisRozet = (kod, adi) => `<span class="badge text-bg-${VERBIS_RENK[kod] || 'secondary'}">${escapeHtml(adi)}</span>`;

        function verbisHucre(firma) {
            let hucre = '<span class="badge text-bg-secondary">Kontrol edilmedi</span>';
            if (firma.verbis_durum_adi) {
                hucre = verbisRozet(firma.verbis_durum_kod, firma.verbis_durum_adi) +
                    `<br><small class="${Number(firma.verbis_kontrol_zamani) ? 'text-danger' : 'text-muted'}"` +
                    `${Number(firma.verbis_kontrol_zamani) ? ' title="Kontrol zamanı geldi"' : ''}>${tarihTr(firma.verbis_kontrol_tarihi)}</small>`;
            }
            // Gizli tarih: kolon son kontrole göre sıralansın
            return `<span class="d-none">${firma.verbis_kontrol_tarihi || '0'}</span>` +
                `<a href="#" onclick="verbisAc(${firma.firma_id}); return false;" class="text-decoration-none" title="VERBİS kontrolleri">${hucre}</a>`;
        }

        function verbisAc(firmaId) {
            $.post('', { action: 'verbis_getir', firma_id: firmaId }, function(r) {
                if (!r.success) {
                    showToast(r.message, 'error');
                    return;
                }
                verbisFirma = { id: firmaId, unvan: (r.data.firma_ticari_unvan || '').trim() || r.data.firma_adi };
                $('#verbisModalLabel').html('<i class="bi bi-shield-check"></i> VERBİS Kontrolü — ' + escapeHtml(r.data.firma_adi));
                $('#verbis_unvan').text(verbisFirma.unvan);
                $('#verbis_id').text(r.data.firma_verbis_id || '-');
                $('#verbisGecmis').html(r.data.gecmis.map(g => `<tr>
                        <td class="text-nowrap">${tarihTr(g.tarih)}</td>
                        <td>${verbisRozet(g.kod, g.durum)}</td>
                        <td class="text-break">${escapeHtml(g.aciklama || '-')}</td>
                        <td>${escapeHtml(g.kullanici || '-')}</td>
                    </tr>`).join('') || '<tr><td colspan="4" class="text-center text-muted">Henüz kontrol yapılmadı</td></tr>');
                if (permissions.canEdit) {
                    $('#verbisForm')[0].reset();
                    $('#verbis_durum_id').val('').trigger('change');
                }
                verbisModal.show();
            }, 'json').fail(() => showToast('Sunucu hatası oluştu', 'error'));
        }

        function verbisAra() {
            const kopya = navigator.clipboard ? navigator.clipboard.writeText(verbisFirma.unvan) : Promise.reject();
            window.open(<?= json_encode(VerbisServis::SORGU_ADRESI) ?>, '_blank', 'noopener');
            kopya.then(() => showToast('Unvan kopyalandı', 'success'), () => showToast('Unvan kopyalanamadı, elle yazın', 'warning'));
        }

        function verbisKaydet(idOnay) {
            const $dugme = $('#btnVerbisKaydet').prop('disabled', true);
            const veri = $('#verbisForm').serialize() + '&' + $.param({ action: 'verbis_kaydet', firma_id: verbisFirma.id, id_onay: idOnay ? 1 : '' });
            $.post('', veri, function(r) {
                if (r.success) {
                    verbisModal.hide();
                    showToast(r.message, 'success');
                    loadFirmaList();
                } else if (r.onay_gerekli) {
                    confirmAction('ID uyuşmuyor, yine de kaydedilsin mi?', r.message, () => verbisKaydet(true));
                } else {
                    showToast(r.message, 'error');
                }
            }, 'json').fail(() => showToast('Sunucu hatası oluştu', 'error')).always(() => $dugme.prop('disabled', false));
        }

        $(document).ready(function() {
            if (!permissions.canViewVerbis) return;
            verbisModal = new bootstrap.Modal(document.getElementById('verbisModal'));
            $('#verbis_durum_id').select2({
                theme: 'bootstrap-5',
                width: '100%',
                dropdownParent: $('#verbisModal'),
                placeholder: 'Seçiniz...',
                language: { noResults: () => 'Sonuç bulunamadı' }
            }).on('change', function() {
                // Detay adresi yalnız kayıtlı sonucunda istenir
                $('#verbis_adres_alani').toggle($(this).find(':selected').data('kod') === 'kayitli');
            });
            $('#btnVerbisAra').on('click', verbisAra);
            $('#verbisForm').on('submit', function(e) {
                e.preventDefault();
                verbisKaydet(false);
            });
        });

        // Aktivasyon penceresi (sms-aktivasyon-modal.php) kaydettiğinde liste yenilenir
        function asamaYenile() {
            loadFirmaList();
        }

        function resetForm() {
            document.getElementById('firmaForm').reset();
            document.getElementById('firma_id').value = '';
            document.getElementById('firma_max_alt_firma_sayisi').value = 0;
            document.getElementById('firma_max_kullanici_sayisi').value = 0;
            document.getElementById('firma_durum').checked = true;
            $('#firma_ust_firma_id').val('').trigger('change.select2');
            $('#firma_il_id, #firma_tur_id, #firma_sektor_id, #sms_operator_id').val('').trigger('change.select2');
            ilceDoldur([], '');
            yetkilileriGoster([], null);
            $('#smsBolumu').removeClass('d-none').prop('disabled', false);
            document.getElementById('firmaModalLabel').textContent = 'Yeni Firma Ekle';
            panelAcilis++;
            $('#panelBulAlani').addClass('d-none');
            $('#panelBulSonuc, #panelEvrakSonuc').empty();
            $('#btnPanelBul').prop('disabled', false).html(PANEL_BUL_METNI);
            $('#firmaForm .panelden').remove();
            $('#iptalDilekcesiMevcut').addClass('d-none');
            iptalDilekcesiGoster();
        }

        // İptal Dilekçesi alanı yalnız düzenlemede ve pasife alınma tarihi doluyken görünür
        function iptalDilekcesiGoster() {
            const goster = !!$('#firma_id').val() && !!$('#firma_pasif_tarihi').val();
            $('#iptalDilekcesiAlani').toggleClass('d-none', !goster);
            if (!goster) $('#iptal_dilekcesi').val('');
        }

        // ---- Yetkili personel: departman kodu "yetkili" olan hesaplar ----
        const YETKILI_ALANLARI = <?= json_encode(FirmaYetkili::ALANLAR, JSON_UNESCAPED_UNICODE) ?>;
        const YETKILI_YETKI = <?= json_encode($yetkiliYetki) ?>;
        let yetkiliSira = 0;

        // liste null: bu firmanın personeli kullanıcının kapsamında değil
        function yetkilileriGoster(liste, imzaId) {
            $('#yetkiliBolumu').toggleClass('d-none', liste === null).find('input').prop('disabled', liste === null);
            $('#yetkiliSatirlari').empty();
            (liste || []).forEach(y => yetkiliSatirEkle(y, imzaId));
            yetkiliDurumGoster();
        }

        function yetkiliSatirEkle(y, imzaId) {
            const anahtar = y.id ? 'm' + y.id : 'y' + (++yetkiliSira);
            const ad = alan => `yetkili[${anahtar}][${alan}]`;
            const $satir = $('<div class="yetkili-satir border-top pt-2 mb-2">');
            const $ust = $('<div class="d-flex flex-wrap align-items-center gap-3 mb-2">').append(
                `<div class="form-check form-switch mb-0 yetkili-imza-alani"><input class="form-check-input yetkili-imza" type="radio" role="switch" id="imza_${anahtar}" name="yetkili_imza" value="${anahtar}">` +
                `<label class="form-check-label" for="imza_${anahtar}">İmza yetkilisi</label></div>`);
            if (y.id) {
                $satir.append(`<input type="hidden" name="${ad('id')}" value="${Number(y.id)}">`, `<input type="hidden" name="${ad('durum')}" value="0">`);
                $ust.append(`<div class="form-check form-switch mb-0"><input class="form-check-input yetkili-durum" type="checkbox" role="switch" id="durum_${anahtar}" name="${ad('durum')}" value="1">` +
                    `<label class="form-check-label" for="durum_${anahtar}">Aktif</label></div>`, '<span class="badge text-bg-secondary yetkili-eski">Eski yetkili</span>');
                $ust.find('.yetkili-durum').prop('checked', Number(y.durum) === 1);
            } else {
                $ust.append('<span class="badge text-bg-info">Yeni hesap</span>', '<button type="button" class="btn btn-sm btn-outline-secondary yetkili-kaldir ms-auto"><i class="bi bi-x"></i> Kaldır</button>');
            }
            const $alanlar = $('<div class="row g-2">');
            Object.entries(YETKILI_ALANLARI).forEach(([alan, [, etiket, uzunluk, genislik, tip]]) => {
                $alanlar.append($(`<div class="col-md-${genislik}">`).append(
                    `<label class="form-label mb-1" for="${alan}_${anahtar}">${etiket}</label>`,
                    $(`<input type="${tip}" class="form-control form-control-sm yetkili-alan" data-alan="${alan}" id="${alan}_${anahtar}" name="${ad(alan)}" maxlength="${uzunluk}" autocomplete="off">`).val(y[alan] || '')));
            });
            $satir.append($ust, $alanlar).appendTo('#yetkiliSatirlari');
            $ust.find('.yetkili-imza').prop('checked', !!y.id && Number(imzaId) === Number(y.id));
            if (y.id && !YETKILI_YETKI.duzenle) $satir.find('input').prop('disabled', true);
        }

        // İmza yetkilisi yalnız birden fazla aktif yetkili varken seçilir
        function yetkiliDurumGoster() {
            const $satirlar = $('.yetkili-satir');
            const aktifMi = el => { const $d = $(el).find('.yetkili-durum'); return !$d.length || $d.prop('checked'); };
            const aktifSayisi = $satirlar.filter((i, el) => aktifMi(el)).length;
            $satirlar.each(function() {
                const aktif = aktifMi(this);
                $(this).toggleClass('opacity-50', !aktif).find('.yetkili-eski').toggleClass('d-none', aktif);
                $(this).find('.yetkili-imza-alani').toggleClass('d-none', !aktif || aktifSayisi < 2);
                if (!aktif) $(this).find('.yetkili-imza').prop('checked', false);
                $(this).find('.yetkili-alan').prop('readonly', !aktif);
            });
            const uyari = !aktifSayisi && $('#firma_id').val() ? 'Aktif yetkili yok, yeni yetkili ekleyin.'
                : (aktifSayisi > 1 && !$('.yetkili-imza:checked').length ? 'Birden fazla aktif yetkili var, imza yetkilisini seçin.' : '');
            $('#yetkiliUyari').text(uyari).toggleClass('d-none', !uyari);
        }

        // Paneldeki yetkiliyi aynı kişinin satırına işler; kişi bizde yoksa bilgiler karıştırılmaz, karar kullanıcıya bırakılır.
        // Dönüş: { dolan, not }
        function panelYetkilisi(k, farklar, isaretle, sade) {
            const panelAdi = k ? `${k.ad} ${k.soyad}`.trim() : '';
            if (!panelAdi) return { dolan: 0, not: '' };
            const alanEl = (satir, alan) => $(satir).find(`[data-alan="${alan}"]`);
            const al = (satir, alan) => String(alanEl(satir, alan).val() || '').trim();
            const adi = satir => `${al(satir, 'ad')} ${al(satir, 'soyad')}`.trim();
            const yaz = (satir, alan, deger) => { alanEl(satir, alan).val(deger).trigger('change'); if (deger) isaretle(alanEl(satir, alan).attr('id')); };
            const goster = (alan, d) => alan === 'dogum' ? d.split('-').reverse().join('.') : d;
            const alanlar = Object.keys(YETKILI_ALANLARI).filter(alan => k[alan]);
            const ayni = satirlar => {
                const tc = satirlar.filter(s => k.tc && al(s, 'tc') === k.tc);
                return tc.length ? tc : satirlar.filter(s => sade('', adi(s)) === sade('', panelAdi));
            };

            const dolu = $('.yetkili-satir').get().filter(adi);
            const aktifMi = s => { const $d = $(s).find('.yetkili-durum'); return !$d.length || $d.prop('checked'); };
            const aktifler = dolu.filter(aktifMi);
            let bulunan = ayni(aktifler);
            if (bulunan.length > 1) bulunan = bulunan.filter(s => $(s).find('.yetkili-imza').prop('checked'));
            if (bulunan.length === 1) {
                const satir = bulunan[0];
                if (alanEl(satir, 'ad').prop('disabled')) return { dolan: 0, not: '' };
                let dolan = 0;
                alanlar.forEach(alan => {
                    const biz = al(satir, alan), tur = alan === 'telefon' ? 'firma_telefon' : '';
                    if (biz === '') {
                        yaz(satir, alan, k[alan]);
                        dolan++;
                    } else if (sade(tur, biz) !== sade(tur, k[alan])) {
                        farklar.push({ etiket: `Yetkili ${YETKILI_ALANLARI[alan][1]}`, biz: goster(alan, biz), panel: goster(alan, k[alan]), al: () => yaz(satir, alan, k[alan]) });
                    }
                });
                return { dolan, not: '' };
            }
            if (ayni(aktifler).length > 1) return { dolan: 0, not: `${panelAdi} adıyla birden fazla aktif yetkili var; imza yetkilisini seçip yeniden arayın.` };
            if (ayni(dolu).length) return { dolan: 0, not: `Paneldeki yetkili ${panelAdi} bizde pasif, kişi bilgileri alınmadı.` };

            const ekle = () => {
                let bos = $('.yetkili-satir').get().find(s => !$(s).find('.yetkili-durum').length && !$(s).find('.yetkili-alan').get().some(e => e.value.trim()));
                if (!bos) {
                    yetkiliSatirEkle({}, null);
                    bos = $('.yetkili-satir').last();
                }
                alanlar.forEach(alan => yaz(bos, alan, k[alan]));
                yetkiliDurumGoster();
                return alanlar.length;
            };
            if (!aktifler.length) {
                return YETKILI_YETKI.ekle ? { dolan: ekle(), not: 'Yeni yetkilinin e-postasını yazın, panelden alınmaz.' }
                    : { dolan: 0, not: `Paneldeki yetkili ${panelAdi} bizde yok, personel ekleme yetkiniz olmadığı için eklenmedi.` };
            }
            const dugmeler = [];
            if (YETKILI_YETKI.ekle) dugmeler.push(['Yeni yetkili ekle', ekle]);
            // Hesap başka kişiye dönüştüğü için eski kişinin kimlik bilgileri de temizlenir
            if (aktifler.length === 1 && !alanEl(aktifler[0], 'ad').prop('disabled')) {
                dugmeler.push(['Bu hesaba yaz', () => {
                    ['ad', 'soyad', 'tc', 'seri', 'dogum', 'baba', 'ana'].forEach(alan => yaz(aktifler[0], alan, k[alan] || ''));
                    if (k.telefon) yaz(aktifler[0], 'telefon', k.telefon);
                }]);
            }
            farklar.push({ etiket: 'Yetkili', biz: aktifler.map(adi).join(', '), panel: panelAdi, dugmeler });
            return { dolan: 0, not: '' };
        }

        function ilceDoldur(ilceler, secili) {
            $('#firma_adres_ilce_id').empty().append(new Option('', ''), ilceler.map(i => new Option(i.ilce_adi, i.ilce_id)))
                .val(secili || '').trigger('change.select2');
        }

        function ilceleriGetir() {
            const ilId = $('#firma_il_id').val();
            ilceDoldur([], '');
            if (!ilId) return;
            $.post('', { action: 'ilceler', il_id: ilId }, r => {
                // Beklerken il değiştiyse geç gelen liste kullanılmaz
                if (r.success && $('#firma_il_id').val() === ilId) ilceDoldur(r.data, '');
            }, 'json').fail(() => showToast('İlçeler yüklenemedi', 'error'));
        }

        // Operatör panelindeki bilgilerle karşılaştırır: boş alanı doldurur, farklı olanı seçime bırakır.
        // Kaydet'e basılmadan kayıt yazılmaz
        const PANEL_BUL_METNI = '<i class="bi bi-search"></i> Eksikleri Panelden Bul';
        const PANEL_EVRAK = <?= json_encode($panelEvrakAlabilir) ?>;
        let panelAcilis = 0;   // pencere başka firmayla açılırsa geç gelen yanıt uygulanmaz

        function panelBul() {
            const acilis = panelAcilis;
            const $btn = $('#btnPanelBul').prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> Aranıyor...');
            $('#panelEvrakSonuc').empty();
            $.ajax({
                url: '', method: 'POST', dataType: 'json',
                data: { action: 'panel_bul', firma_id: document.getElementById('firma_id').value },
                success: function(data) {
                    if (acilis !== panelAcilis) return;
                    if (!data.success) {
                        $('#panelBulSonuc').html(`<span class="text-danger"><i class="bi bi-x-circle"></i> ${escapeHtml(data.message)}</span>`);
                        if (data.oturum_kapali) panelOturumAc(data.sms_hesap_id, () => { if (acilis === panelAcilis) panelBul(); });
                        return;
                    }
                    if (PANEL_EVRAK) panelEvrakBul();
                    const p = data.data;
                    const farklar = [];
                    let dolan = 0;
                    $('#firmaForm .panelden').remove();
                    const isaretle = alan => $(`label[for="${alan}"]`).append(' <span class="badge text-bg-success panelden">Panelden</span>');
                    const etiketAl = alan => $(`label[for="${alan}"]`).contents().first().text().trim();
                    const sade = (alan, d) => alan === 'firma_telefon' ? d.replace(/\D/g, '').slice(-10) : d.toLocaleUpperCase('tr').replace(/\s+/g, ' ').trim();

                    // İl ve ilçe birlikte değerlendirilir
                    const { firma_il_id: ilId, firma_adres_ilce_id: ilceId, ...digerleri } = p.alanlar;
                    if (ilId) {
                        const bizIl = $('#firma_il_id').val() || '', bizIlce = $('#firma_adres_ilce_id').val() || '';
                        const ilAyni = bizIl === String(ilId);
                        const al = () => {
                            $('#firma_il_id').val(ilId).trigger('change.select2');
                            ilceDoldur(p.ilceler, ilceId);
                            isaretle('firma_il_id');
                            if (ilceId) isaretle('firma_adres_ilce_id');
                        };
                        if (!bizIl || (ilAyni && !bizIlce && ilceId)) {
                            al();
                            dolan++;
                        } else if (!ilAyni || (ilceId && bizIlce !== String(ilceId))) {
                            farklar.push({ etiket: 'İl / İlçe', al,
                                biz: [bizIlce && $('#firma_adres_ilce_id option:selected').text(), $('#firma_il_id option:selected').text().trim()].filter(Boolean).join(' / '),
                                panel: [p.ilce_adi, p.il_adi].filter(Boolean).join(' / ') });
                        }
                    }
                    Object.entries(digerleri).forEach(([alan, deger]) => {
                        const $el = $('#' + alan), biz = String($el.val() || '').trim();
                        if (!deger) return;
                        const al = () => { $el.val(deger).trigger('change'); isaretle(alan); };
                        if (biz === '') {
                            al();
                            dolan++;
                        } else if (sade(alan, biz) !== sade(alan, deger)) {
                            farklar.push({ etiket: etiketAl(alan), biz, panel: deger, al });
                        }
                    });
                    const yetkili = panelYetkilisi(p.yetkili, farklar, isaretle, sade);
                    dolan += yetkili.dolan;
                    $('#panelBulSonuc').html(`<i class="bi bi-check-circle text-success"></i> <b>${escapeHtml(p.kullanici_adi)}</b> → ${escapeHtml(p.unvan || '-')}: `
                        + (dolan ? `${dolan} alan dolduruldu, kontrol edip kaydedin.` : 'doldurulacak boş alan yok.')
                        + (p.vkn_firma && !$('#firma_vkn_tc').val() ? `<div class="text-warning"><i class="bi bi-exclamation-triangle"></i> VKN/TC doldurulmadı, ${escapeHtml(p.vkn_firma)} firmasında kayıtlı.</div>` : '')
                        + (yetkili.not ? `<div class="text-warning-emphasis"><i class="bi bi-info-circle"></i> ${escapeHtml(yetkili.not)}</div>` : ''));
                    if (farklar.length) {
                        $('#panelBulSonuc').append('<div class="mt-2 fw-semibold">Paneldeki bilgi farklı:</div>', $('<div class="table-responsive">').append(
                            $('<table class="table table-sm table-bordered align-middle mb-0">').append('<thead><tr><th>Alan</th><th>Bizde</th><th>Panelde</th><th></th></tr></thead>',
                                $('<tbody>').append(farklar.map(f => $('<tr>').append($('<td>').text(f.etiket), $('<td>').text(f.biz), $('<td>').text(f.panel),
                                    $('<td class="text-end text-nowrap">').append((f.dugmeler || [['Paneldekini al', f.al]]).map(([metin, islem]) =>
                                        $('<button type="button" class="btn btn-sm btn-outline-primary ms-1">').text(metin).on('click', function() {
                                            islem();
                                            $(this).parent().html('<span class="text-success"><i class="bi bi-check-circle"></i> Alındı</span>');
                                        })))))))));
                    }
                },
                error: function() {
                    if (acilis === panelAcilis) showToast('Panelde arama sırasında hata oluştu', 'error');
                },
                complete: function() {
                    if (acilis === panelAcilis) $btn.prop('disabled', false).html(PANEL_BUL_METNI);
                }
            });
        }

        // Panelde olup firmada olmayan evrakları listeler; seçilenler Kaydet'ten sonra indirilir
        function panelEvrakBul() {
            const acilis = panelAcilis;
            const $alan = $('#panelEvrakSonuc').html('<span class="spinner-border spinner-border-sm"></span> Evraklara bakılıyor...');
            const hata = mesaj => $alan.html(`<span class="text-danger"><i class="bi bi-x-circle"></i> Evraklar: ${escapeHtml(mesaj)}</span>`);
            $.post('', { action: 'panel_evrak_bul', firma_id: $('#firma_id').val() }, r => {
                if (acilis !== panelAcilis) return;
                if (!r.success) return hata(r.message);
                if (!r.evraklar.length) {
                    $alan.html('<i class="bi bi-check-circle text-success"></i> Panelde bizde eksik olan evrak yok.');
                    return;
                }
                $alan.html('<div class="fw-semibold mb-1">Panelde olup bizde olmayan evraklar (seçilenler Kaydet deyince eklenir):</div>'
                    + r.evraklar.map(e => `<div class="form-check form-switch">
                        <input class="form-check-input panel-evrak" type="checkbox" role="switch" id="panelEvrak${e.belge_tipi_id}" value="${e.belge_tipi_id}" ${e.engel ? 'disabled' : 'checked'}>
                        <label class="form-check-label" for="panelEvrak${e.belge_tipi_id}">${escapeHtml(e.ad)}
                            <span class="text-muted">${escapeHtml(e.uzanti.toUpperCase())}${e.boyut ? ', ' + belgeBoyutFormatla(e.boyut) : ''}</span>
                            ${e.engel ? `<span class="text-danger">${escapeHtml(e.engel)}</span>` : ''}</label>
                    </div>`).join(''));
            }, 'json').fail(() => { if (acilis === panelAcilis) hata('Sunucuya ulaşılamadı'); });
        }

        // Firma kaydedildikten sonra çalışır; pencere kapalıdır, sonuç bildirimle gösterilir
        function panelEvrakAl(firmaId, tipler) {
            showToast(`${tipler.length} evrak panelden alınıyor...`, 'info');
            $.post('', { action: 'panel_evrak_al', firma_id: firmaId, belge_tipi_idleri: tipler }, r => {
                showToast(r.message, r.success ? 'success' : 'error');
                if (r.alinamayan && r.alinamayan.length) showToast('Alınamayan: ' + r.alinamayan.join(' | '), 'warning');
                if (r.success) loadFirmaList();
            }, 'json').fail(() => showToast('Evraklar panelden alınamadı', 'error'));
        }

        function yeniFirma() {
            resetForm();
            if (YETKILI_YETKI.ekle) yetkiliSatirEkle({}, null);
            yetkiliDurumGoster();
            loadUstFirmalar(0, '', function() {
                firmaModal.show();
            });
        }

        function saveFirma() {
            const formData = new FormData(document.getElementById('firmaForm'));
            formData.append('action', 'save');
            const evrakFirmaId = $('#firma_id').val();
            const evraklar = $('.panel-evrak:checked').map((i, e) => e.value).get();

            $.ajax({
                url: '',
                method: 'POST',
                data: formData,
                processData: false,
                contentType: false,
                dataType: 'json',
                success: function(data) {
                    if (data.success) {
                        showToast(data.message, 'success');
                        firmaModal.hide();
                        loadFirmaList();
                        loadStats();
                        loadFilterUstFirmalar();
                        if (evraklar.length) panelEvrakAl(evrakFirmaId, evraklar);
                    } else {
                        showToast(data.message, 'error');
                    }
                },
                error: function(error) {
                    showToast('Kayıt sırasında hata oluştu', 'error');
                }
            });
        }

        function editFirma(firmaid) {
            $.ajax({
                url: '',
                method: 'POST',
                data: { action: 'get', firma_id: firmaid },
                dataType: 'json',
                success: function(data) {
                    if (data.success && data.data) {
                        const firma = data.data;

                        resetForm();

                        document.getElementById('firma_id').value = firma.firma_id;
                        document.getElementById('firma_adi').value = firma.firma_adi || '';
                        document.getElementById('firma_vkn_tc').value = firma.firma_vkn_tc || '';
                        document.getElementById('firma_ticari_unvan').value = firma.firma_ticari_unvan || '';
                        document.getElementById('firma_adres').value = firma.firma_adres || '';
                        document.getElementById('firma_telefon').value = firma.firma_telefon || '';
                        document.getElementById('firma_internet_sitesi').value = firma.firma_internet_sitesi || '';
                        document.getElementById('firma_email').value = firma.firma_email || '';
                        document.getElementById('firma_kep_adresi').value = firma.firma_kep_adresi || '';
                        $('#firma_il_id').val(firma.firma_il_id || '').trigger('change.select2');
                        ilceDoldur(firma.ilceler, firma.firma_adres_ilce_id);
                        yetkilileriGoster(firma.yetkililer, firma.firma_yetkili_kullanici_id);
                        $('.firma-adres-alan').each(function() { this.value = firma[this.name] || ''; });
                        $('#firma_tur_id').val(firma.firma_tur_id || '').trigger('change.select2');
                        $('#firma_sektor_id').val(firma.firma_sektor_id || '').trigger('change.select2');
                        $('#smsBolumu').toggleClass('d-none', firma.sms_hesap_var).prop('disabled', firma.sms_hesap_var);
                        document.getElementById('firma_basvuru_formu_linki').value = firma.firma_basvuru_formu_linki || '';
                        document.getElementById('firma_max_alt_firma_sayisi').value = firma.firma_max_alt_firma_sayisi ?? 0;
                        document.getElementById('firma_max_kullanici_sayisi').value = firma.firma_max_kullanici_sayisi ?? 0;
                        document.getElementById('firma_durum').checked = firma.firma_durum == 1;
                        document.getElementById('firma_pasif_tarihi').value = firma.firma_pasif_tarihi_str || '';
                        if (firma.iptal_belge_id) {
                            $('#iptalDilekcesiLink').text(firma.iptal_belge_dosya_adi || 'Dosya yok')
                                .attr('href', `/admin/belge-indir.php?id=${firma.iptal_belge_id}&onizle=1`);
                            $('#iptalDilekcesiMevcut').removeClass('d-none');
                        }
                        iptalDilekcesiGoster();

                        document.getElementById('firmaModalLabel').textContent = 'Firma Düzenle';
                        $('#panelBulAlani').removeClass('d-none');

                        // Kendisi ve alt firmalari haric listeyi yukle
                        loadUstFirmalar(firma.firma_id, firma.firma_ust_firma_id || '', function() {
                            firmaModal.show();
                        });
                    }
                },
                error: function(error) {
                    showToast('Kayıt yüklenirken hata oluştu', 'error');
                }
            });
        }

        // Sertifika anlık üretilir: başarıda PDF iner, eksik adres/sözleşmede sunucunun mesajı gösterilir
        function sertifikaIndir(firmaid, btn) {
            btn.disabled = true;
            fetch('/admin/sertifika-indir.php?firma_id=' + firmaid, { credentials: 'same-origin' })
                .then(function(yanit) {
                    if ((yanit.headers.get('Content-Type') || '').indexOf('application/pdf') !== 0) {
                        return yanit.json().then(function(veri) { throw new Error(veri.message || 'Sertifika üretilemedi'); });
                    }
                    const ad = /filename="([^"]+)"/.exec(yanit.headers.get('Content-Disposition') || '');
                    return yanit.blob().then(function(dosya) {
                        const baglanti = document.createElement('a');
                        baglanti.href = URL.createObjectURL(dosya);
                        baglanti.download = ad ? ad[1] : 'KVKK_Sertifika.pdf';
                        document.body.appendChild(baglanti);
                        baglanti.click();
                        baglanti.remove();
                        setTimeout(function() { URL.revokeObjectURL(baglanti.href); }, 1000);
                    });
                })
                .catch(function(hata) {
                    showToast(hata.message || 'Sertifika üretilemedi', 'error');
                })
                .finally(function() {
                    btn.disabled = false;
                });
        }

        function deleteFirma(firmaid) {
            confirmAction(
                'Bu firmayı silmek istediğinize emin misiniz?',
                'Bu işlem geri alınamaz!',
                function() {
                    $.ajax({
                        url: '',
                        method: 'POST',
                        data: { action: 'delete', firma_id: firmaid },
                        dataType: 'json',
                        success: function(data) {
                            if (data.success) {
                                showSuccess('Silindi!', data.message);
                                loadFirmaList();
                                loadStats();
                                loadFilterUstFirmalar();
                            } else {
                                showError('Hata!', data.message);
                            }
                        },
                        error: function(error) {
                            showError('Bağlantı Hatası!', 'Sunucuya ulaşılamıyor.');
                        }
                    });
                }
            );
        }

        // ===================================================================
        // Firma Belgeleri (modal içi yönetim)
        // ===================================================================

        function belgeBoyutFormatla(byte) {
            byte = parseFloat(byte || 0);
            const birimler = ['B', 'KB', 'MB', 'GB'];
            let i = 0;
            while (byte >= 1024 && i < birimler.length - 1) {
                byte /= 1024;
                i++;
            }
            return (i === 0 ? Math.round(byte) : byte.toFixed(1)) + ' ' + birimler[i];
        }

        function belgeTarihFormatla(datestring) {
            if (!datestring) return null;
            const parcalar = String(datestring).substring(0, 10).split('-');
            if (parcalar.length !== 3) return null;
            return parcalar[2] + '.' + parcalar[1] + '.' + parcalar[0];
        }

        // Belge tanımlarını (tip + onay durumu) bir kez yükler
        function belgeTanimlariYukle(callback) {
            if (belgeTipleri.length > 0) {
                if (typeof callback === 'function') callback();
                return;
            }

            $.post('', { action: 'belge_tanimlari' }, function(response) {
                if (response.success) {
                    belgeTipleri = response.tipler || [];
                    belgeOnayDurumlari = response.onay_durumlari || [];

                    const $tip = $('#belge_tipi_id');
                    $tip.empty().append(new Option('Seçiniz...', '', false, false));
                    belgeTipleri.forEach(t => $tip.append(new Option(t.belge_tipi_adi, t.belge_tipi_id, false, false)));

                    const $onay = $('#firma_belge_onay_durumu_id');
                    $onay.empty();
                    belgeOnayDurumlari.forEach(d => $onay.append(new Option(d.onay_durumu_adi, d.onay_durumu_id, false, false)));
                }
                if (typeof callback === 'function') callback();
            }, 'json');
        }

        function belgeleriAc(firmaId) {
            aktifBelgeFirmaId = firmaId;
            aktifBelgeFirmaAdi = firmaAdlari[firmaId] || '';

            $('#belgeModalLabel').html('<i class="bi bi-files"></i> Firma Belgeleri — ' + escapeHtml(aktifBelgeFirmaAdi));
            $('#belge_tum_link').attr('href', '/Admin/firma-belgeleri?firma_id=' + firmaId);
            $('#belgeListBody').html('<tr><td colspan="7" class="text-center text-muted">Yükleniyor...</td></tr>');
            $('#belge_zorunlu_ozet').empty();

            belgeTanimlariYukle(function() {
                belgeListesiYukle();
                belgeModal.show();
            });
        }

        function belgeListesiYukle() {
            $.post('', { action: 'belge_list', firma_id: aktifBelgeFirmaId }, function(response) {
                if (!response.success) {
                    $('#belgeListBody').html(`<tr><td colspan="7" class="text-center text-danger">${escapeHtml(response.message)}</td></tr>`);
                    return;
                }

                belgeZorunluOzetCiz(response.zorunlu || []);
                belgeTablosuCiz(response.data || []);
            }, 'json');
        }

        // Zorunlu belge tiplerinin firmada bulunup bulunmadığını gösterir
        function belgeZorunluOzetCiz(zorunlular) {
            if (!zorunlular.length) {
                $('#belge_zorunlu_ozet').empty();
                return;
            }

            let html = '<div class="d-flex flex-wrap gap-2 align-items-center"><small class="text-muted me-1">Zorunlu belgeler:</small>';
            zorunlular.forEach(z => {
                const varMi = parseInt(z.belge_sayisi || 0, 10) > 0;
                html += `
                    <span class="badge ${varMi ? 'bg-success' : 'bg-danger'}">
                        <i class="bi ${varMi ? 'bi-check-lg' : 'bi-exclamation-triangle'}"></i>
                        ${escapeHtml(z.belge_tipi_adi)}
                    </span>
                `;
            });
            html += '</div>';
            $('#belge_zorunlu_ozet').html(html);
        }

        function belgeTablosuCiz(belgeler) {
            if (!belgeler.length) {
                $('#belgeListBody').html('<tr><td colspan="7" class="text-center text-muted">Bu firmaya ait belge yok</td></tr>');
                return;
            }

            let html = '';
            belgeler.forEach(b => {
                const ikon = b.belge_tipi_ikon
                    ? `<i class="${escapeHtml(b.belge_tipi_ikon)} me-1"></i>`
                    : '<i class="bi bi-file-earmark me-1"></i>';

                const dosyaVar = !!b.firma_belge_dosya_adi;
                const baslik = b.firma_belge_baslik || b.firma_belge_dosya_adi || b.belge_tipi_adi;

                // Geçerlilik
                let gecerlilik;
                const bitis = belgeTarihFormatla(b.firma_belge_gecerlilik_bitis);
                if (!bitis) {
                    gecerlilik = '<span class="text-muted">Süresiz</span>';
                } else {
                    const kalan = b.kalan_gun === null ? null : parseInt(b.kalan_gun, 10);
                    let renk = 'success';
                    let ek = '';
                    if (kalan !== null && kalan < 0) {
                        renk = 'danger';
                        ek = `<br><small>${Math.abs(kalan)} gün önce doldu</small>`;
                    } else if (kalan !== null && kalan <= 30) {
                        renk = 'warning text-dark';
                        ek = `<br><small>${kalan} gün kaldı</small>`;
                    }
                    gecerlilik = `<span class="badge bg-${renk}">${bitis}</span>${ek}`;
                }

                let onay = `<span class="badge text-bg-${escapeHtml(b.onay_durumu_renk || 'secondary')}">
                        <i class="${escapeHtml(b.onay_durumu_ikon || 'bi bi-dot')}"></i> ${escapeHtml(b.onay_durumu_adi)}
                    </span>`;
                if (b.firma_belge_onay_aciklama) {
                    onay += `<br><small class="text-muted">${escapeHtml(b.firma_belge_onay_aciklama.length > 40 ? b.firma_belge_onay_aciklama.substring(0, 40) + '...' : b.firma_belge_onay_aciklama)}</small>`;
                }

                let islemler = dosyaVar ? `
                    <a class="btn btn-sm btn-info" href="/admin/belge-indir.php?id=${b.firma_belge_id}&onizle=1" target="_blank" title="Önizle">
                        <i class="bi bi-eye"></i>
                    </a>
                    <a class="btn btn-sm btn-success" href="/admin/belge-indir.php?id=${b.firma_belge_id}" title="İndir">
                        <i class="bi bi-download"></i>
                    </a>
                ` : '';
                if (permissions.belgeEdit) {
                    islemler += `
                        <button class="btn btn-sm btn-primary" onclick="belgeOnayAc(${b.firma_belge_id}, ${b.firma_belge_onay_durumu_id})" title="Onay Durumu">
                            <i class="bi bi-clipboard-check"></i>
                        </button>
                        <button class="btn btn-sm btn-warning" onclick="belgeDuzenle(${b.firma_belge_id})" title="Düzenle">
                            <i class="bi bi-pencil"></i>
                        </button>
                    `;
                }
                if (permissions.belgeDelete) {
                    islemler += `
                        <button class="btn btn-sm btn-danger" onclick="belgeSil(${b.firma_belge_id})" title="Sil">
                            <i class="bi bi-trash"></i>
                        </button>
                    `;
                }

                html += `
                    <tr>
                        <td>${ikon}${escapeHtml(b.belge_tipi_adi)}</td>
                        <td>
                            <strong>${escapeHtml(baslik)}</strong><br>
                            <small class="text-muted">
                                ${dosyaVar
                                    ? `<span class="badge bg-secondary">${escapeHtml((b.firma_belge_dosya_uzanti || '').toUpperCase())}</span>
                                       ${escapeHtml(b.firma_belge_dosya_adi)} · ${belgeBoyutFormatla(b.firma_belge_dosya_boyut)}`
                                    : '<span class="badge text-bg-light border"><i class="bi bi-file-earmark-x"></i> Dosya yok</span>'}
                            </small>
                        </td>
                        <td>${gecerlilik}</td>
                        <td>${onay}</td>
                        <td>${escapeHtml(b.yukleyen_kullanici || '-')}</td>
                        <td>${b.firma_belge_durum
                                ? '<span class="status-badge status-active">Aktif</span>'
                                : '<span class="status-badge status-inactive">Pasif</span>'}</td>
                        <td>${islemler}</td>
                    </tr>
                `;
            });

            $('#belgeListBody').html(html);
        }

        function belgeTipiBilgisiGoster(belgeTipiId) {
            const tip = belgeTipleri.find(t => String(t.belge_tipi_id) === String(belgeTipiId));
            if (!tip) {
                $('#belge_tipi_bilgi').text('');
                $('#belge_dosya_yardim').text('Önce belge tipini seçin.');
                $('#belge_dosya').attr('accept', '').prop('multiple', false);
                return;
            }

            // Çoklu seçim tip izin veriyorsa; düzenlemede ilk dosya mevcudun yerine geçer
            const coklu = tip.belge_tipi_coklu_yukleme == 1;
            const duzenleme = !!$('#belge_firma_belge_id').val();
            $('#belge_dosya').prop('multiple', coklu);

            const formatlar = (tip.belge_tipi_izinli_formatlar || '').split(',').map(f => f.trim()).filter(f => f);

            let bilgi = [];
            if (tip.belge_tipi_zorunlu == 1) bilgi.push('Zorunlu belge');
            bilgi.push(tip.belge_tipi_coklu_yukleme == 1 ? 'Çoklu yükleme açık' : 'Firma başına tek aktif belge');
            if (tip.belge_tipi_gecerlilik_ay) bilgi.push(tip.belge_tipi_gecerlilik_ay + ' ay geçerli');
            $('#belge_tipi_bilgi').text(bilgi.join(' • '));

            // Dosya gerektirmeyen tipte yıldız gizlenir; düzenlemede zaten gizli
            const dosyaGerekli = tip.belge_tipi_dosya_zorunlu != 0;
            $('#belge_dosya_zorunlu').toggleClass('d-none', !dosyaGerekli || duzenleme);

            $('#belge_dosya_yardim').text(
                (dosyaGerekli ? '' : 'Bu belge tipinde dosya isteğe bağlıdır • ') +
                'İzinli formatlar: ' + (formatlar.length ? formatlar.join(', ').toUpperCase() : 'Tüm tanımlı formatlar') +
                ' • Maksimum ' + tip.belge_tipi_max_boyut_mb + ' MB' +
                (coklu ? ' • Birden fazla dosya seçebilirsiniz' : '') +
                (coklu && duzenleme ? ' (ilk dosya mevcut dosyanın yerine geçer, diğerleri yeni belge olarak eklenir)' : '')
            );
            $('#belge_dosya').attr('accept', formatlar.map(f => '.' + f).join(','));
        }

        function belgeGecerlilikBitisHesapla() {
            const tip = belgeTipleri.find(t => String(t.belge_tipi_id) === String($('#belge_tipi_id').val()));
            const baslangic = $('#firma_belge_gecerlilik_baslangic').val();

            if (!tip || !tip.belge_tipi_gecerlilik_ay || !baslangic) return;
            if ($('#firma_belge_gecerlilik_bitis').val()) return;

            const d = new Date(baslangic);
            if (isNaN(d.getTime())) return;

            d.setMonth(d.getMonth() + parseInt(tip.belge_tipi_gecerlilik_ay, 10));
            $('#firma_belge_gecerlilik_bitis').val(d.toISOString().substring(0, 10));
        }

        function belgeFormAc() {
            document.getElementById('belgeForm').reset();
            document.getElementById('belge_firma_belge_id').value = '';
            document.getElementById('belge_firma_id').value = aktifBelgeFirmaId;
            document.getElementById('belgeFormModalLabel').textContent = 'Belge Yükle — ' + aktifBelgeFirmaAdi;
            $('#belge_tipi_id').val('').trigger('change.select2');
            $('#belge_mevcut_dosya').addClass('d-none');
            $('#belge_dosya_zorunlu').removeClass('d-none');
            $('#belge_tipi_bilgi').text('');
            $('#belge_dosya_yardim').text('Önce belge tipini seçin.');
            $('#belge_dosya').prop('multiple', false);
            belgeFormModal.show();
        }

        function belgeDuzenle(belgeId) {
            $.post('', { action: 'belge_get', firma_belge_id: belgeId }, function(response) {
                if (!response.success || !response.data) {
                    showToast(response.message || 'Belge yüklenemedi', 'error');
                    return;
                }

                const b = response.data;

                document.getElementById('belge_firma_belge_id').value = b.firma_belge_id;
                document.getElementById('belge_firma_id').value = b.firma_id;
                document.getElementById('firma_belge_baslik').value = b.firma_belge_baslik || '';
                document.getElementById('firma_belge_aciklama').value = b.firma_belge_aciklama || '';
                document.getElementById('firma_belge_gecerlilik_baslangic').value = b.firma_belge_gecerlilik_baslangic || '';
                document.getElementById('firma_belge_gecerlilik_bitis').value = b.firma_belge_gecerlilik_bitis || '';
                document.getElementById('firma_belge_durum').checked = b.firma_belge_durum == 1;
                document.getElementById('belge_dosya').value = '';

                $('#belge_tipi_id').val(b.belge_tipi_id).trigger('change.select2');
                belgeTipiBilgisiGoster(b.belge_tipi_id);

                $('#belge_mevcut_dosya_adi').text(b.firma_belge_dosya_adi || 'Dosya yok');
                $('#belge_mevcut_dosya').removeClass('d-none');
                $('#belge_dosya_zorunlu').addClass('d-none');

                document.getElementById('belgeFormModalLabel').textContent = 'Belge Düzenle';
                belgeFormModal.show();
            }, 'json');
        }

        function belgeKaydet() {
            const formData = new FormData(document.getElementById('belgeForm'));
            formData.append('action', 'belge_kaydet');

            const $btn = $('#belgeKaydetBtn');
            $btn.prop('disabled', true).html('<i class="bi bi-hourglass-split"></i> Yükleniyor...');

            $.ajax({
                url: '',
                method: 'POST',
                data: formData,
                processData: false,
                contentType: false,
                dataType: 'json',
                success: function(data) {
                    if (data.success) {
                        showToast(data.message, 'success');
                        belgeFormModal.hide();
                        belgeListesiYukle();
                        loadFirmaList();
                    } else {
                        showToast(data.message, 'error');
                    }
                },
                error: function() {
                    showToast('Kayıt sırasında hata oluştu', 'error');
                },
                complete: function() {
                    $btn.prop('disabled', false).html('<i class="bi bi-save"></i> Kaydet');
                }
            });
        }

        function belgeOnayAc(belgeId, mevcutDurumId) {
            document.getElementById('onay_firma_belge_id').value = belgeId;
            document.getElementById('firma_belge_onay_aciklama').value = '';
            $('#firma_belge_onay_durumu_id').val(mevcutDurumId).trigger('change.select2');
            belgeOnayModal.show();
        }

        function belgeOnayKaydet() {
            const formData = new FormData(document.getElementById('belgeOnayForm'));
            formData.append('action', 'belge_onay');

            $.ajax({
                url: '',
                method: 'POST',
                data: formData,
                processData: false,
                contentType: false,
                dataType: 'json',
                success: function(data) {
                    if (data.success) {
                        showToast(data.message, 'success');
                        belgeOnayModal.hide();
                        belgeListesiYukle();
                        loadFirmaList();
                    } else {
                        showToast(data.message, 'error');
                    }
                },
                error: function() {
                    showToast('İşlem sırasında hata oluştu', 'error');
                }
            });
        }

        function belgeSil(belgeId) {
            confirmAction(
                'Bu belgeyi silmek istediğinize emin misiniz?',
                'Dosya sunucudan da silinecek, bu işlem geri alınamaz!',
                function() {
                    $.post('', { action: 'belge_sil', firma_belge_id: belgeId }, function(data) {
                        if (data.success) {
                            showSuccess('Silindi!', data.message);
                            belgeListesiYukle();
                            loadFirmaList();
                        } else {
                            showError('Hata!', data.message);
                        }
                    }, 'json');
                }
            );
        }

        // Belge modallarının kurulumu
        $(document).ready(function() {
            if (!permissions.canViewBelge) return;

            belgeModal = new bootstrap.Modal(document.getElementById('belgeModal'));
            belgeFormModal = new bootstrap.Modal(document.getElementById('belgeFormModal'));
            belgeOnayModal = new bootstrap.Modal(document.getElementById('belgeOnayModal'));

            $('#belge_tipi_id').select2({
                theme: 'bootstrap-5',
                width: '100%',
                placeholder: 'Belge tipi seçin...',
                dropdownParent: $('#belgeFormModal')
            });

            $('#firma_belge_onay_durumu_id').select2({
                theme: 'bootstrap-5',
                width: '100%',
                placeholder: 'Seçiniz...',
                dropdownParent: $('#belgeOnayModal')
            });

            $('#belge_tipi_id').on('change', function() {
                belgeTipiBilgisiGoster($(this).val());
                belgeGecerlilikBitisHesapla();
            });

            $('#firma_belge_gecerlilik_baslangic').on('change', belgeGecerlilikBitisHesapla);

            $('#belgeForm').on('submit', function(e) {
                e.preventDefault();
                belgeKaydet();
            });

            $('#belgeOnayForm').on('submit', function(e) {
                e.preventDefault();
                belgeOnayKaydet();
            });
        });
    </script>
</body>
</html>
