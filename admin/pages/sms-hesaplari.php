<?php
/**
 * Admin Panel - SMS Hesapları
 *
 * Firma bazlı SMS operatör hesaplarını (kullanıcı adı, şifre, gönderici başlığı) yönetir.
 */

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../includes/PageAuth.php';
require_once __DIR__ . '/../includes/SmsApi.php';
require_once __DIR__ . '/../includes/SmsPanel.php';
require_once __DIR__ . '/../includes/SmsAktivasyon.php';
require_once __DIR__ . '/../includes/SmsPanelGonderim.php';
require_once __DIR__ . '/../includes/SmsPanelSozlesme.php';
require_once __DIR__ . '/../includes/BelgeServis.php';
require_once __DIR__ . '/../includes/WhatsappBot.php';
require_once __DIR__ . '/../includes/TelefonHelper.php';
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

$pageTitle = $pageinfo['sayfalar_sayfa_adi'] ?? 'SMS Hesapları';
$menuAdi = $pageinfo['menu_adi'] ?? null;

// Sayfa yetkilerini kontrol et
$permissions = PageAuth::checkPagePermissions($user['kullanici_id'], $user['departman_id'], $currentPagefile);

if (!$permissions['has_access']) {
    PageAuth::accessDenied($permissions['error'] ?? 'Bu sayfaya erişim yetkiniz yok!');
}

// Kullanıcının görebileceği firmalar
$firmaScopeIds = PageAuth::firmaScopeIds($permissions, $user['firma_id'] ?? null);
$firmaKapsamdaMi = function ($firmaId) use ($firmaScopeIds) {
    if ($firmaScopeIds === null) {
        return true;
    }
    return in_array((int)$firmaId, $firmaScopeIds, true);
};

$siteAyarlari = $db->fetchOne("SELECT TOP 1 site_ayarlari_site_title FROM dbo.tanim_site_ayarlari ORDER BY site_ayarlari_id DESC");
$siteTitle = $siteAyarlari['site_ayarlari_site_title'] ?? 'Örnek Yazılım Portal';

// Test SMS alıcısı için varsayılan: oturumdaki kullanıcının telefonu
$kullaniciTelefon = $db->fetchOne("SELECT kullanici_telefon FROM kullanicilar WHERE kullanici_id = ?", [$user['kullanici_id']])['kullanici_telefon'] ?? '';

// Bayi kredisinden yükleme yapılır: yalnız tüm firmaları gören yöneticiler
$krediYukleyebilir = $firmaScopeIds === null && $permissions['can_edit'];

// KVKK grubuna mesaj şirket WhatsApp hattından gider: aynı yöneticiler
$grubaGonderebilir = $krediYukleyebilir;
$paneleGonderebilir = $krediYukleyebilir;

// AJAX işlemleri
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');

    $action = $_POST['action'] ?? '';

    try {
        [$scopeSql, $scopeParams] = PageAuth::firmaScopeWhere($firmaScopeIds, 'h.sms_hesap_firma_id');

        switch ($action) {
            case 'list':
                $search   = $_POST['search'] ?? '';
                $firmaId  = $_POST['firma_id'] ?? '';
                $operator = $_POST['operator_id'] ?? '';
                $status   = $_POST['status'] ?? '';
                $asama    = $_POST['asama'] ?? '';

                $whereConditions = [$scopeSql];
                $params = $scopeParams;

                if ($search) {
                    $whereConditions[] = "(h.sms_hesap_kullanici_adi LIKE ? OR h.sms_hesap_gonderici LIKE ? OR f.firma_adi LIKE ?)";
                    $params[] = "%$search%";
                    $params[] = "%$search%";
                    $params[] = "%$search%";
                }
                if ($firmaId !== '') {
                    $whereConditions[] = "h.sms_hesap_firma_id = ?";
                    $params[] = (int)$firmaId;
                }
                if ($operator !== '') {
                    $whereConditions[] = "h.sms_hesap_operator_id = ?";
                    $params[] = (int)$operator;
                }
                if ($status !== '') {
                    $whereConditions[] = "h.Durum = ?";
                    $params[] = (int)$status;
                }
                if ($asama !== '') {
                    [$asamaSql, $asamaParams] = SmsAktivasyon::filtreSql($asama);
                    $whereConditions[] = $asamaSql;
                    $params = array_merge($params, $asamaParams);
                }

                $whereClause = implode(" AND ", $whereConditions);

                $hesaplar = $db->fetchAll("
                    SELECT
                        h.sms_hesap_id,
                        h.sms_hesap_firma_id,
                        h.sms_hesap_operator_id,
                        h.sms_hesap_kullanici_adi,
                        h.sms_hesap_gonderici,
                        h.sms_hesap_varsayilan,
                        h.sms_hesap_webhook_url,
                        h.sms_hesap_ticari,
                        h.sms_hesap_encoding,
                        h.sms_hesap_gecerlilik,
                        h.sms_hesap_gunluk_limit,
                        h.sms_hesap_kredi,
                        CONVERT(VARCHAR(19), h.sms_hesap_kredi_tarihi, 120) as sms_hesap_kredi_tarihi,
                        h.sms_hesap_son_test_durum,
                        CONVERT(VARCHAR(19), h.sms_hesap_son_test_tarihi, 120) as sms_hesap_son_test_tarihi,
                        h.sms_hesap_son_test_mesaj,
                        h.sms_hesap_aciklama,
                        h.Durum,
                        " . SmsAktivasyon::KOLON_SQL . ",
                        f.firma_adi,
                        o.sms_operator_adi,
                        o.sms_operator_kod,
                        o.Durum as operator_durum
                    FROM SmsHesaplari h
                    INNER JOIN Firmalar f ON h.sms_hesap_firma_id = f.firma_id
                    INNER JOIN SmsOperatorleri o ON h.sms_hesap_operator_id = o.sms_operator_id
                    LEFT JOIN dbo.tanim_SmsHesapAsamalari a ON h.sms_hesap_asama_id = a.sms_hesap_asama_id
                    WHERE $whereClause
                    ORDER BY f.firma_adi, h.sms_hesap_varsayilan DESC, h.sms_hesap_kullanici_adi
                ", $params);

                echo json_encode(['success' => true, 'data' => $hesaplar]);
                break;

            case 'firma_list':
                [$fSql, $fParams] = PageAuth::firmaScopeWhere($firmaScopeIds, 'firma_id');
                $firmalar = $db->fetchAll("
                    SELECT firma_id, firma_adi
                    FROM Firmalar
                    WHERE firma_durum = 1 AND $fSql
                    ORDER BY firma_adi
                ", $fParams);
                echo json_encode(['success' => true, 'data' => $firmalar]);
                break;

            case 'operator_list':
                $operatorler = $db->fetchAll("
                    SELECT sms_operator_id, sms_operator_adi, sms_operator_kod, sms_operator_gonderici_zorunlu
                    FROM SmsOperatorleri
                    WHERE Durum = 1
                    ORDER BY sms_operator_sira, sms_operator_adi
                ");
                echo json_encode(['success' => true, 'data' => $operatorler]);
                break;

            case 'get':
                $id = (int)($_POST['sms_hesap_id'] ?? 0);
                $hesap = $db->fetchOne("SELECT * FROM SmsHesaplari WHERE sms_hesap_id = ?", [$id]);

                if (!$hesap || !$firmaKapsamdaMi($hesap['sms_hesap_firma_id'])) {
                    echo json_encode(['success' => false, 'message' => 'Kayıt bulunamadı!']);
                    break;
                }

                // Şifre istemciye gönderilmez
                unset($hesap['sms_hesap_sifre']);
                echo json_encode(['success' => true, 'data' => $hesap]);
                break;

            case 'save':
                $id = (int)($_POST['sms_hesap_id'] ?? 0);

                if ($id > 0 && !$permissions['can_edit']) {
                    echo json_encode(['success' => false, 'message' => 'Düzenleme yetkiniz yok!']);
                    break;
                }
                if ($id == 0 && !$permissions['can_add']) {
                    echo json_encode(['success' => false, 'message' => 'Ekleme yetkiniz yok!']);
                    break;
                }

                $firmaId = (int)($_POST['sms_hesap_firma_id'] ?? 0);
                if ($firmaId <= 0 || !$firmaKapsamdaMi($firmaId)) {
                    echo json_encode(['success' => false, 'message' => 'Geçerli bir firma seçmelisiniz!']);
                    break;
                }

                $operatorId = (int)($_POST['sms_hesap_operator_id'] ?? 0);
                $operator = $db->fetchOne("SELECT * FROM SmsOperatorleri WHERE sms_operator_id = ?", [$operatorId]);
                if (!$operator) {
                    echo json_encode(['success' => false, 'message' => 'Geçerli bir operatör seçmelisiniz!']);
                    break;
                }

                $kullaniciAdi = trim($_POST['sms_hesap_kullanici_adi'] ?? '');
                if ($kullaniciAdi === '') {
                    echo json_encode(['success' => false, 'message' => 'Kullanıcı adı boş olamaz!']);
                    break;
                }

                $sifre = (string)($_POST['sms_hesap_sifre'] ?? '');
                if ($id == 0 && $sifre === '') {
                    echo json_encode(['success' => false, 'message' => 'Şifre boş olamaz!']);
                    break;
                }

                $gonderici = trim($_POST['sms_hesap_gonderici'] ?? '');
                if ($operator['sms_operator_gonderici_zorunlu'] && $gonderici === '') {
                    echo json_encode(['success' => false, 'message' => 'Bu operatörde gönderici başlığı zorunludur!']);
                    break;
                }

                // Aynı firmada aynı operatör için aynı kullanıcı adı iki kez olamaz
                $mukerrer = $db->fetchOne("
                    SELECT count(*) as count FROM SmsHesaplari
                    WHERE sms_hesap_firma_id = ? AND sms_hesap_operator_id = ? AND sms_hesap_kullanici_adi = ? AND sms_hesap_id <> ?
                ", [$firmaId, $operatorId, $kullaniciAdi, $id])['count'] ?? 0;
                if ($mukerrer > 0) {
                    echo json_encode(['success' => false, 'message' => 'Bu firma ve operatör için aynı kullanıcı adı zaten tanımlı!']);
                    break;
                }

                $varsayilan = isset($_POST['sms_hesap_varsayilan']) ? 1 : 0;
                $durum = isset($_POST['Durum']) ? 1 : 0;

                $encoding = $_POST['sms_hesap_encoding'] ?? '';
                $gecerlilik = $_POST['sms_hesap_gecerlilik'] ?? '';
                $gunlukLimit = $_POST['sms_hesap_gunluk_limit'] ?? '';

                $data = [
                    'sms_hesap_firma_id'      => $firmaId,
                    'sms_hesap_operator_id'   => $operatorId,
                    'sms_hesap_kullanici_adi' => $kullaniciAdi,
                    'sms_hesap_gonderici'     => $gonderici ?: null,
                    'sms_hesap_varsayilan'    => $varsayilan,
                    'sms_hesap_webhook_url'   => trim($_POST['sms_hesap_webhook_url'] ?? '') ?: null,
                    'sms_hesap_ticari'        => isset($_POST['sms_hesap_ticari']) ? 1 : 0,
                    'sms_hesap_otp_kullan'    => isset($_POST['sms_hesap_otp_kullan']) ? 1 : 0,
                    'sms_hesap_encoding'      => ($encoding === '' ? null : (int)$encoding),
                    'sms_hesap_gecerlilik'    => ($gecerlilik === '' ? null : (int)$gecerlilik),
                    'sms_hesap_gunluk_limit'  => ($gunlukLimit === '' ? null : (int)$gunlukLimit),
                    'sms_hesap_aciklama'      => trim($_POST['sms_hesap_aciklama'] ?? '') ?: null,
                    'Durum'                   => $durum,
                ];

                // Süreçte açılan hesabın şifresi sonradan girilir; şifresiz hesap aktif olamaz
                if ($id > 0 && $durum && $sifre === '') {
                    $kayitliSifre = $db->fetchOne("SELECT sms_hesap_sifre FROM SmsHesaplari WHERE sms_hesap_id = ?", [$id])['sms_hesap_sifre'] ?? '';
                    if ($kayitliSifre === '') {
                        echo json_encode(['success' => false, 'message' => 'Hesabın şifresi yok; şifre girmeden aktif edilemez!']);
                        break;
                    }
                }

                // Şifre yalnızca doldurulduysa güncellenir
                if ($sifre !== '') {
                    $data['sms_hesap_sifre'] = $sifre;
                }

                // Filtreli benzersiz indeks: firmada tek varsayılan aktif hesap
                if ($varsayilan && $durum) {
                    $db->execute("
                        UPDATE SmsHesaplari SET sms_hesap_varsayilan = 0
                        WHERE sms_hesap_firma_id = ? AND sms_hesap_id <> ?
                    ", [$firmaId, $id]);
                }

                if ($id > 0) {
                    $mevcut = $db->fetchOne("SELECT sms_hesap_firma_id FROM SmsHesaplari WHERE sms_hesap_id = ?", [$id]);
                    if (!$mevcut || !$firmaKapsamdaMi($mevcut['sms_hesap_firma_id'])) {
                        echo json_encode(['success' => false, 'message' => 'Bu kaydı düzenleme yetkiniz yok!']);
                        break;
                    }

                    $data['GuncellemeTarihi'] = date('Y-m-d H:i:s');
                    $data['GuncelleyenKullanici'] = $user['kullanici_id'];

                    $result = $db->update('SmsHesaplari', $data, ['sms_hesap_id' => $id]);
                    echo json_encode(['success' => $result, 'message' => $result ? 'SMS hesabı başarıyla güncellendi' : 'Güncelleme hatası']);
                } else {
                    $data['OlusturmaTarihi'] = date('Y-m-d H:i:s');
                    $data['OlusturanKullanici'] = $user['kullanici_id'];

                    $result = $db->insert('SmsHesaplari', $data);
                    echo json_encode(['success' => (bool)$result, 'message' => $result ? 'SMS hesabı başarıyla eklendi' : 'Ekleme hatası']);
                }
                break;

            case 'test':
                $id = (int)($_POST['sms_hesap_id'] ?? 0);
                $hesap = SmsApi::hesapGetir($id);

                if (!$hesap || !$firmaKapsamdaMi($hesap['sms_hesap_firma_id'])) {
                    echo json_encode(['success' => false, 'message' => 'Kayıt bulunamadı!']);
                    break;
                }

                if ((string)$hesap['sms_hesap_sifre'] === '') {
                    echo json_encode(['success' => false, 'message' => 'Hesabın şifresi girilmemiş!']);
                    break;
                }

                $sonuc = SmsApi::kredi($hesap);
                $mesaj = $sonuc['success']
                    ? ('Bağlantı başarılı' . ($sonuc['kredi'] !== null ? ' - Kredi: ' . $sonuc['kredi'] : ''))
                    : $sonuc['message'];

                SmsApi::testKaydet($id, $sonuc['success'], $mesaj, $sonuc['kredi']);

                // Test sonucuna göre hesap durumu: başarılı → aktif, hatalı → pasif (düzenleme yetkisi gerekir)
                // Aktivasyon sürecindeki hesabın durumunu yalnız test SMS'i değiştirir
                $durumMesaj = '';
                $yeniDurum = $sonuc['success'] ? 1 : 0;
                $surecte = !in_array((int)$hesap['sms_hesap_asama_id'], [0, SmsAktivasyon::asamaId($db, SmsAktivasyon::TAMAMLANDI)], true);
                if ($permissions['can_edit'] && !$surecte && (int)$hesap['Durum'] !== $yeniDurum) {
                    $durumData = [
                        'Durum'                => $yeniDurum,
                        'GuncellemeTarihi'     => date('Y-m-d H:i:s'),
                        'GuncelleyenKullanici' => $user['kullanici_id'],
                    ];

                    // Firmada aktif varsayılan hesap varsa mevcut varsayılan korunur (UX_SmsHesaplari_FirmaVarsayilan)
                    if ($yeniDurum && $hesap['sms_hesap_varsayilan']) {
                        $digerVarsayilan = $db->fetchOne("
                            SELECT TOP 1 sms_hesap_id FROM SmsHesaplari
                            WHERE sms_hesap_firma_id = ? AND sms_hesap_id <> ? AND sms_hesap_varsayilan = 1 AND Durum = 1
                        ", [$hesap['sms_hesap_firma_id'], $id]);
                        if ($digerVarsayilan) {
                            $durumData['sms_hesap_varsayilan'] = 0;
                        }
                    }

                    $db->update('SmsHesaplari', $durumData, ['sms_hesap_id' => $id]);
                    $durumMesaj = $yeniDurum ? 'Hesap aktif edildi.' : 'Hesap pasife alındı.';
                }

                echo json_encode([
                    'success' => $sonuc['success'],
                    'message' => $mesaj . ($durumMesaj ? ' — ' . $durumMesaj : ''),
                    'kredi'   => $sonuc['kredi'],
                    'yanit'   => mb_substr((string)$sonuc['ham'], 0, 1000, 'UTF-8'),
                ]);
                break;

            case 'kredi_bilgi':
            case 'kredi_hazirla':
                if (!$krediYukleyebilir) {
                    echo json_encode(['success' => false, 'message' => 'Kredi yükleme yetkiniz yok!']);
                    break;
                }

                $id = (int)($_POST['sms_hesap_id'] ?? 0);
                $hesap = SmsApi::hesapGetir($id);
                if (!$hesap) {
                    echo json_encode(['success' => false, 'message' => 'Kayıt bulunamadı!']);
                    break;
                }

                $panel = SmsPanel::getir($hesap['sms_hesap_operator_id']);
                if (!$panel) {
                    echo json_encode(['success' => false, 'message' => 'Bu operatör için panel bağlantısı tanımlı değil!']);
                    break;
                }

                $bilgi = SmsPanel::hesapBilgi($panel, $hesap['sms_hesap_kullanici_adi']);
                if (!$bilgi['success']) {
                    echo json_encode($bilgi);
                    break;
                }

                $panelHesap = $bilgi['hesap'];
                $uuid = $panelHesap['uuid'];
                unset($panelHesap['uuid']);

                if ($action === 'kredi_bilgi') {
                    echo json_encode(['success' => true, 'data' => $panelHesap]);
                    break;
                }

                $miktar = filter_var($_POST['miktar'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999999999]]);
                $tahsilat = $_POST['tahsilat'] ?? '';
                $aciklama = trim($_POST['aciklama'] ?? '');
                $hataMesaj = null;
                if ($miktar === false) {
                    $hataMesaj = 'Geçerli bir miktar girin!';
                } elseif (!in_array($tahsilat, ['0', '1'], true)) {
                    $hataMesaj = 'Tahsilat durumunu seçin!';
                } elseif (mb_strlen($aciklama, 'UTF-8') > 250) {
                    $hataMesaj = 'Açıklama en fazla 250 karakter olabilir!';
                } elseif ($panelHesap['durum'] !== SmsPanel::HESAP_ONAYLI) {
                    $hataMesaj = 'Hesap panelde onaylı değil (' . $panelHesap['durum_adi'] . '), kredi yüklenemez!';
                } elseif ($panelHesap['bayi_kredi'] !== null && $panelHesap['bayi_kredi'] < $miktar) {
                    $hataMesaj = 'Bayi kredisi yetersiz! Kalan: ' . number_format($panelHesap['bayi_kredi'], 0, ',', '.');
                }
                if ($hataMesaj !== null) {
                    echo json_encode(['success' => false, 'message' => $hataMesaj]);
                    break;
                }

                // Tek kullanımlık onay: çift tıklama veya sayfa yenileme ikinci yükleme yapmasın
                $onayKodu = bin2hex(random_bytes(16));
                $_SESSION['sms_kredi_onay'] = [
                    'kod' => $onayKodu, 'zaman' => time(), 'hesap_id' => $id, 'uuid' => $uuid,
                    'miktar' => $miktar, 'tahsilat' => $tahsilat === '1', 'aciklama' => $aciklama, 'once' => $panelHesap['kredi'],
                ];

                echo json_encode(['success' => true, 'data' => $panelHesap + [
                    'miktar'    => $miktar,
                    'tahsilat'  => $tahsilat === '1',
                    'fiyat'     => SmsPanel::krediFiyat($panel, $uuid, $miktar),
                    'onay_kodu' => $onayKodu,
                ]]);
                break;

            case 'kredi_yukle':
                if (!$krediYukleyebilir) {
                    echo json_encode(['success' => false, 'message' => 'Kredi yükleme yetkiniz yok!']);
                    break;
                }

                $onay = $_SESSION['sms_kredi_onay'] ?? null;
                unset($_SESSION['sms_kredi_onay']);
                if (!$onay || !hash_equals($onay['kod'], (string)($_POST['onay_kodu'] ?? '')) || time() - $onay['zaman'] > 300) {
                    echo json_encode(['success' => false, 'message' => 'Onay geçersiz veya süresi dolmuş, işlemi yeniden başlatın.']);
                    break;
                }

                $hesap = SmsApi::hesapGetir($onay['hesap_id']);
                $panel = $hesap ? SmsPanel::getir($hesap['sms_hesap_operator_id']) : null;
                if (!$panel) {
                    echo json_encode(['success' => false, 'message' => 'Kayıt bulunamadı!']);
                    break;
                }

                ignore_user_abort(true);
                $sonuc = SmsPanel::krediYukle($panel, $onay['uuid'], $onay['miktar'], $onay['tahsilat'], $onay['aciklama']);

                // Panele ulaşılamadıysa işlem yapılmış olabilir; bakiye her durumda yeniden okunur
                $bilgi = SmsPanel::hesapBilgi($panel, $hesap['sms_hesap_kullanici_adi']);
                $sonra = $bilgi['success'] ? $bilgi['hesap']['kredi'] : null;
                if ($sonra !== null) {
                    $db->update('SmsHesaplari', [
                        'sms_hesap_kredi'        => $sonra,
                        'sms_hesap_kredi_tarihi' => date('Y-m-d H:i:s'),
                    ], ['sms_hesap_id' => $onay['hesap_id']]);
                }

                $belirsiz = !$sonuc['success'] && ($sonuc['http_kod'] === 0 || $sonuc['http_kod'] >= 500);
                $ozet = $onay['miktar'] . ' kredi, ' . ($onay['tahsilat'] ? 'tahsil edildi' : 'tahsil edilmedi')
                    . ', bakiye ' . $onay['once'] . ' -> ' . ($sonra ?? 'okunamadı');
                $logYazildi = Auth::kullaniciLogKaydet($db, 'sms_kredi_yukleme', $user['kullanici_id'], $_SESSION['user_email'] ?? null, mb_substr(
                    $hesap['sms_hesap_kullanici_adi'] . ' (Hesap ID: ' . $onay['hesap_id'] . '): ' . $ozet . ' - '
                    . ($sonuc['success'] ? 'başarılı' : ($belirsiz ? 'BELİRSİZ: ' : 'hata: ') . $sonuc['message'])
                    . ($onay['aciklama'] !== '' ? ' - Açıklama: ' . $onay['aciklama'] : ''), 0, 500, 'UTF-8'));

                if ($sonuc['success']) {
                    $mesaj = $onay['miktar'] . ' kredi yüklendi. ' . ($sonra !== null ? 'Yeni bakiye: ' . number_format($sonra, 0, ',', '.') : 'Yeni bakiye okunamadı, panelden kontrol edin.');
                } elseif ($belirsiz) {
                    $mesaj = 'Panelden yanıt alınamadı, yükleme yapılmış olabilir. Önceki bakiye: ' . $onay['once']
                        . ', şimdiki: ' . ($sonra ?? 'okunamadı') . '. Tekrar yüklemeden önce panelde kredi hareketlerini kontrol edin.';
                } else {
                    $mesaj = 'Kredi yüklenemedi: ' . $sonuc['message'];
                }
                if (!$logYazildi) {
                    $mesaj .= ' Uyarı: İşlem log kaydına yazılamadı.';
                }
                echo json_encode(['success' => $sonuc['success'], 'message' => $mesaj]);
                break;

            case 'test_hesap_list':
                // Test SMS modalındaki hesap seçimi: kapsamdaki aktif hesaplar ve test aşamasındakiler
                $hesaplar = $db->fetchAll("
                    SELECT h.sms_hesap_id, h.sms_hesap_kullanici_adi, h.sms_hesap_gonderici,
                           h.sms_hesap_kredi, CONVERT(VARCHAR(16), h.sms_hesap_kredi_tarihi, 120) as sms_hesap_kredi_tarihi,
                           f.firma_adi, o.sms_operator_adi
                    FROM SmsHesaplari h
                    INNER JOIN Firmalar f ON h.sms_hesap_firma_id = f.firma_id
                    INNER JOIN SmsOperatorleri o ON h.sms_hesap_operator_id = o.sms_operator_id
                    WHERE (h.Durum = 1 OR (h.sms_hesap_asama_id = ? AND " . SmsAktivasyon::IPTAL_DEGIL_SQL . ")) AND $scopeSql
                    ORDER BY f.firma_adi, h.sms_hesap_varsayilan DESC, h.sms_hesap_kullanici_adi
                ", array_merge([SmsAktivasyon::asamaId($db, SmsAktivasyon::TEST_EDILECEK)], $scopeParams));
                echo json_encode(['success' => true, 'data' => $hesaplar]);
                break;

            case 'test_sms':
                // Gerçek SMS gönderir, kredi düşer: düzenleme yetkisi gerekir
                if (!$permissions['can_edit']) {
                    echo json_encode(['success' => false, 'message' => 'Test SMS gönderme yetkiniz yok!']);
                    break;
                }

                $id = (int)($_POST['sms_hesap_id'] ?? 0);
                $hesap = SmsApi::hesapGetir($id);
                if (!$hesap || !$firmaKapsamdaMi($hesap['sms_hesap_firma_id'])) {
                    echo json_encode(['success' => false, 'message' => 'Hesap bulunamadı!']);
                    break;
                }

                if ((string)$hesap['sms_hesap_sifre'] === '') {
                    echo json_encode(['success' => false, 'message' => 'Hesabın şifresi girilmemiş; önce düzenleyip şifreyi yazın.']);
                    break;
                }

                // Birden fazla alıcı: telefon[] dizisi (tekrarlar ayıklanır)
                $hamTelefonlar = $_POST['telefon'] ?? [];
                if (!is_array($hamTelefonlar)) {
                    $hamTelefonlar = [$hamTelefonlar];
                }
                $telefonlar = [];
                $telefonHata = null;
                foreach ($hamTelefonlar as $ham) {
                    if (trim((string)$ham) === '') {
                        continue;
                    }
                    $tel = telefonNormalizeEtGuvenli($ham, $telefonHata);
                    if ($tel === null) {
                        break;
                    }
                    $telefonlar[$tel] = $tel;
                }
                if ($telefonHata || !$telefonlar) {
                    echo json_encode(['success' => false, 'message' => $telefonHata ?: 'Telefon numarası boş olamaz!']);
                    break;
                }
                if (count($telefonlar) > 5) {
                    echo json_encode(['success' => false, 'message' => 'En fazla 5 numaraya test SMS gönderilebilir!']);
                    break;
                }

                $mesaj = trim((string)($_POST['mesaj'] ?? ''));

                // {kredi} değişkeni: gönderimden hemen önce operatörden canlı kredi sorgulanır
                $krediBilgi = null;
                if (mb_stripos($mesaj, '{kredi}', 0, 'UTF-8') !== false) {
                    $krediSonuc = SmsApi::kredi($hesap);
                    if ($krediSonuc['success'] && $krediSonuc['kredi'] !== null) {
                        SmsApi::testKaydet($id, true, 'Bağlantı başarılı - Kredi: ' . $krediSonuc['kredi'], $krediSonuc['kredi']);
                        $krediBilgi = $krediSonuc['kredi'];
                    } else {
                        $krediBilgi = $hesap['sms_hesap_kredi'] ?? null;
                    }
                    $krediMetin = $krediBilgi !== null ? number_format((float)$krediBilgi, 0, ',', '.') : 'bilinmiyor';
                    $mesaj = str_ireplace('{kredi}', $krediMetin, $mesaj);
                }
                if ($mesaj === '') {
                    echo json_encode(['success' => false, 'message' => 'Mesaj boş olamaz!']);
                    break;
                }
                if (mb_strlen($mesaj, 'UTF-8') > 918) {
                    echo json_encode(['success' => false, 'message' => 'Mesaj en fazla 918 karakter olabilir!']);
                    break;
                }

                $logEk = [
                    'smslog_kullanici_id' => (int)$user['kullanici_id'],
                    'smslog_amac'         => 'test',
                ];

                $otp = ($_POST['tip'] ?? '') === 'otp';
                $sonuclar = [];
                $basarili = 0;
                foreach ($telefonlar as $telefon) {
                    $sonuc = $otp
                        ? SmsApi::otpGonder($hesap, $telefon, $mesaj, $logEk)
                        : SmsApi::gonder($hesap, $telefon, $mesaj, 'Test', $logEk);
                    if (!empty($sonuc['success'])) {
                        $basarili++;
                    }
                    $sonuclar[] = [
                        'telefon'  => $telefon,
                        'success'  => !empty($sonuc['success']),
                        'message'  => !empty($sonuc['success']) ? 'Gönderildi' : ($sonuc['message'] ?? 'Gönderim başarısız'),
                        'cozum'    => $sonuc['cozum'] ?? null,
                        'http_kod' => $sonuc['http_kod'] ?? null,
                        'log_id'   => $sonuc['log_id'] ?? null,
                        'yanit'    => mb_substr((string)($sonuc['ham'] ?? ''), 0, 1000, 'UTF-8'),
                    ];
                }

                $toplam = count($telefonlar);
                // Hata durumunda başlığın operatördeki onay durumuna bakılır
                $aciklama = $basarili < $toplam ? SmsApi::gondericiSorunu($hesap) : null;

                // Aktivasyon süreci: süreçte olsun olmasın en az bir SMS giderse hesap Tamamlandı olur;
                // test aşamasında hiç gitmezse evrak aşamasına döner. Operatöre ulaşılamadıysa (http_kod 0) aşama değişmez.
                // İptal firmada (pasife alınma tarihi girilmiş) süreç işletilmez.
                $testAsamasinda = (int)$hesap['sms_hesap_asama_id'] === SmsAktivasyon::asamaId($db, SmsAktivasyon::TEST_EDILECEK);
                $evrakAsamasi   = SmsAktivasyon::asamaId($db, SmsAktivasyon::EVRAK_BEKLENIYOR);
                $tamamlandi     = (int)$hesap['sms_hesap_asama_id'] === SmsAktivasyon::asamaId($db, SmsAktivasyon::TAMAMLANDI);
                $reddedildi     = $basarili === 0 && !array_filter($sonuclar, fn($s) => empty($s['http_kod']));
                $surec = null;
                $evrakOner = false;
                try {
                    if (SmsAktivasyon::iptalMi($db, $hesap['sms_hesap_firma_id'])) {
                        // Aşama ve hesap durumu olduğu gibi kalır
                    } elseif (!$tamamlandi && $basarili > 0) {
                        $belgeAdet = SmsAktivasyon::bitir($db, $hesap, $user['kullanici_id']);
                        $surec = 'Aktivasyon tamamlandı, hesap aktif.' . ($belgeAdet ? " $belgeAdet belge onaylandı." : '');
                    } elseif ($testAsamasinda && $reddedildi) {
                        SmsAktivasyon::asamaYaz($db, $hesap, $evrakAsamasi, null, $user['kullanici_id']);
                        $surec = 'SMS gitmediği için hesap "Evrak bekleniyor" aşamasına döndü.';
                    } elseif ($reddedildi && ($tamamlandi || empty($hesap['sms_hesap_asama_id']))) {
                        $evrakOner = true;
                    }
                } catch (Throwable $e) {
                    $surec = 'Test sonucu alındı ama aşama güncellenemedi: ' . $e->getMessage();
                }

                echo json_encode([
                    'success'  => $basarili === $toplam,
                    'message'  => $basarili === $toplam
                        ? "Test SMS gönderildi ($toplam numara)"
                        : "$basarili / $toplam numaraya gönderildi",
                    'aciklama' => $aciklama,
                    'surec'    => $surec,
                    'evrak_oner' => $evrakOner,
                    'kredi'    => $krediBilgi,
                    'mesaj'    => $mesaj,
                    'sonuclar' => $sonuclar,
                ]);
                break;

            case 'gruba_gonder':
                if (!$grubaGonderebilir) {
                    echo json_encode(['success' => false, 'message' => 'Gruba mesaj gönderme yetkiniz yok!']);
                    break;
                }
                $metin = trim(str_replace("\r\n", "\n", (string)($_POST['mesaj'] ?? '')));
                if ($metin === '' || mb_strlen($metin, 'UTF-8') > 1000) {
                    echo json_encode(['success' => false, 'message' => 'Mesaj boş olamaz, en fazla 1000 karakter olabilir!']);
                    break;
                }

                $pdf = null;
                $dosya = $_FILES['ek'] ?? null;
                if ($dosya && $dosya['error'] !== UPLOAD_ERR_NO_FILE) {
                    $pdf = $dosya['error'] === UPLOAD_ERR_OK ? (string)file_get_contents($dosya['tmp_name']) : '';
                    if (strncmp($pdf, '%PDF', 4) !== 0) {
                        echo json_encode(['success' => false, 'message' => 'Ek yüklenemedi: yalnız PDF, en fazla ' . ini_get('upload_max_filesize') . 'B olabilir!']);
                        break;
                    }
                }

                WhatsappBot::grubaGonder($db, (int)$user['kullanici_id'], $metin, $pdf, basename((string)($dosya['name'] ?? '')));
                echo json_encode(['success' => true, 'message' => 'Mesaj gruba gönderildi']);
                break;

            case 'panel_oturum_baglan':
            case 'panel_oturum_kod_iste':
            case 'panel_oturum_kod_dogrula':
                if (!$paneleGonderebilir) {
                    echo json_encode(['success' => false, 'message' => 'Panele bağlanma yetkiniz yok!']);
                    break;
                }

                $hesap = $db->fetchOne("SELECT sms_hesap_operator_id FROM SmsHesaplari WHERE sms_hesap_id = ?", [(int)($_POST['sms_hesap_id'] ?? 0)]);
                $panel = $hesap ? SmsPanel::getir($hesap['sms_hesap_operator_id']) : null;
                if (!$panel) {
                    echo json_encode(['success' => false, 'message' => $hesap ? 'Bu operatör için panel bağlantısı tanımlı değil!' : 'Hesap bulunamadı!']);
                    break;
                }

                if ($action === 'panel_oturum_baglan') {
                    // Bu arada başka kullanıcı bağlanmış olabilir, gereksiz kod istenmez
                    echo json_encode(SmsPanel::durum($panel)['bagli']
                        ? ['success' => true, 'asama' => 'bagli', 'message' => 'Panele bağlanıldı']
                        : SmsPanel::girisBaslat($panel));
                } elseif ($action === 'panel_oturum_kod_iste') {
                    echo json_encode(SmsPanel::kodIste($panel, (string)($_POST['numara_id'] ?? '')));
                } else {
                    $kod = trim($_POST['kod'] ?? '');
                    echo json_encode(preg_match('/^\d{4,6}$/', $kod)
                        ? SmsPanel::kodDogrula($panel, $kod)
                        : ['success' => false, 'message' => 'SMS ile gelen kodu girin!']);
                }
                break;

            case 'panel_form':
            case 'panel_sozlesme_pdf':
            case 'panel_sozlesme':
            case 'panel_evrak':
            case 'panel_onay':
                if (!$paneleGonderebilir) {
                    echo json_encode(['success' => false, 'message' => 'Panele gönderme yetkiniz yok!']);
                    break;
                }

                $id = (int)($_POST['sms_hesap_id'] ?? 0);
                $hesap = $db->fetchOne("
                    SELECT h.sms_hesap_id, h.sms_hesap_kullanici_adi, h.sms_hesap_operator_id, h.sms_hesap_firma_id,
                           f.*, i.il_adi, t.firma_tur_kod, c.ilce_adi,
                           fa.firma_adres_mahalle, fa.firma_adres_cadde_sokak, fa.firma_adres_dis_kapi_no,
                           fa.firma_adres_ic_kapi_no, fa.firma_adres_posta_kodu, fa.firma_adres_adres_kodu
                    FROM SmsHesaplari h
                    INNER JOIN Firmalar f ON h.sms_hesap_firma_id = f.firma_id
                    LEFT JOIN dbo.tanim_Iller i ON f.firma_il_id = i.il_id
                    LEFT JOIN dbo.tanim_FirmaTurleri t ON f.firma_tur_id = t.firma_tur_id
                    LEFT JOIN dbo.Firma_Adresleri fa ON f.firma_id = fa.firma_id
                    LEFT JOIN dbo.tanim_Ilceler c ON fa.firma_adres_ilce_id = c.ilce_id
                    WHERE h.sms_hesap_id = ?
                ", [$id]);
                $panel = $hesap ? SmsPanel::getir($hesap['sms_hesap_operator_id']) : null;
                if (!$panel) {
                    echo json_encode(['success' => false, 'message' => $hesap ? 'Bu operatör için panel bağlantısı tanımlı değil!' : 'Hesap bulunamadı!']);
                    break;
                }

                if ($action === 'panel_form') {
                    $sonuc = SmsPanelGonderim::hazirla($db, $panel, $hesap['sms_hesap_kullanici_adi'], $hesap);
                    // Dosya yolu tarayıcıya gönderilmez
                    foreach ($sonuc['data']['evraklar'] ?? [] as $i => $e) {
                        unset($sonuc['data']['evraklar'][$i]['firma_belge_dosya_yolu']);
                    }
                    echo json_encode($sonuc);
                    break;
                }

                if ($action === 'panel_sozlesme_pdf') {
                    $sonuc = SmsPanelSozlesme::pdf($panel, $hesap['sms_hesap_kullanici_adi']);
                    if ($sonuc['success']) {
                        $sonuc['icerik'] = base64_encode($sonuc['icerik']);
                    }
                    echo json_encode($sonuc);
                    break;
                }

                // Yazmadan önce panelin güncel kaydı okunur; onaya gönderilmiş sözleşmeye dokunulmaz
                $okunan = SmsPanel::sozlesmeOku($panel, $hesap['sms_hesap_kullanici_adi']);
                if (!$okunan['success']) {
                    echo json_encode(['success' => false, 'message' => $okunan['message'], 'oturum_kapali' => !empty($okunan['oturum_kapali'])]);
                    break;
                }
                $panelDurum = (int)($okunan['sozlesme']['status'] ?? 0);
                if ($panelDurum >= SmsPanelGonderim::SOZLESME_ONAYDA) {
                    echo json_encode(['success' => false, 'message' => 'Sözleşme panelde onaya gönderilmiş veya onaylanmış, değiştirilemez!']);
                    break;
                }

                $panelLog = function ($ozet) use ($db, $user, $hesap, $id) {
                    return Auth::kullaniciLogKaydet($db, 'sms_panel_gonderim', $user['kullanici_id'], $_SESSION['user_email'] ?? null,
                        mb_substr($hesap['sms_hesap_kullanici_adi'] . " (Hesap ID: $id): $ozet", 0, 500, 'UTF-8'))
                        ? '' : ' Uyarı: İşlem log kaydına yazılamadı.';
                };
                // Yanıt alınamayan istek panelde işlenmiş olabilir
                $panelSonuc = function ($sonuc) {
                    if ($sonuc['success']) {
                        return 'başarılı';
                    }
                    return ($sonuc['http_kod'] === 0 || $sonuc['http_kod'] >= 500 ? 'yanıt alınamadı, işlenmiş olabilir, panelden kontrol edin: ' : 'panel reddetti: ') . $sonuc['message'];
                };
                $kadi = $hesap['sms_hesap_kullanici_adi'];
                $uuid = $okunan['uuid'];

                if ($action === 'panel_sozlesme') {
                    $form = SmsPanelGonderim::dogrula($_POST, SmsPanel::ilceler($panel));
                    if ($form['hata'] !== null) {
                        echo json_encode(['success' => false, 'message' => $form['hata']]);
                        break;
                    }
                    if (!in_array($okunan['sozlesme']['identityType'] ?? null, [null, '', 'TCKK'], true)) {
                        echo json_encode(['success' => false, 'message' => 'Paneldeki kimlik tipi yeni T.C. kimlik kartı değil; bu hesabı panelden elle doldurun!']);
                        break;
                    }
                    $kayit = SmsPanelGonderim::sozlesmeKaydi($okunan['sozlesme'], $form['alanlar']);
                    $sonuc = SmsPanel::musteriOlarak($panel, $uuid, $kadi, function () use ($panel, $uuid, $kadi, $kayit) {
                        $sonuc = SmsPanel::sozlesmeYaz($panel, $uuid, $kayit);
                        // Panel kaydetmediğinde de başarılı dönebiliyor; kayıt yeniden okunup karşılaştırılır
                        if ($sonuc['success']) {
                            $yeni = SmsPanel::sozlesmeOku($panel, $kadi, $uuid)['sozlesme'] ?? [];
                            if (($yeni['address'] ?? null) !== $kayit['address'] || ($yeni['statusChangeTime'] ?? null) !== $kayit['statusChangeTime']) {
                                $sonuc = ['success' => false, 'http_kod' => 200, 'message' => 'istek kabul edildi ama kayıt panelde değişmedi'];
                            }
                        }
                        return $sonuc;
                    });
                    $mesaj = 'Sözleşme bilgileri: ' . $panelSonuc($sonuc);
                    echo json_encode(['success' => $sonuc['success'], 'message' => $mesaj . $panelLog($mesaj)]);
                    break;
                }

                if ($action === 'panel_onay') {
                    if ($panelDurum !== SmsPanelGonderim::SOZLESME_DOLDURULDU) {
                        echo json_encode(['success' => false, 'message' => 'Önce sözleşme bilgilerini gönderin!']);
                        break;
                    }
                    if (!SmsPanelGonderim::sozlesmeVar(SmsPanelGonderim::evraklar($db, $hesap['sms_hesap_firma_id']))) {
                        echo json_encode(['success' => false, 'message' => 'Firmanın evrakları arasında imzalı sözleşme yok, onaya gönderilemez!']);
                        break;
                    }
                    // İmzalı sözleşme panelde de yüklü olmalı; onaydan sonra evrak eklenemez
                    $sonuc = SmsPanel::musteriOlarak($panel, $uuid, $kadi, function () use ($panel, $uuid) {
                        return in_array(SmsPanelGonderim::EVRAK_TIPLERI['SOZLESME'], SmsPanel::evrakTipleri($panel, $uuid), true)
                            ? SmsPanel::onayaGonder($panel, $uuid)
                            : ['success' => false, 'http_kod' => 200, 'message' => 'imzalı sözleşme panelde yüklü değil, önce Evrakları Yükle ile gönderin', 'gonderilmedi' => true];
                    });
                    if (!empty($sonuc['gonderilmedi'])) {
                        echo json_encode(['success' => false, 'message' => 'Onaya gönderilmedi: ' . $sonuc['message']]);
                        break;
                    }
                    $mesaj = 'Onaya gönderme: ' . $panelSonuc($sonuc);
                    $asamaMesaji = '';
                    if ($sonuc['success']) {
                        // Sözleşme gönderildi; aşama yazılamasa da sonuç başarılıdır
                        try {
                            $yeniAsama = SmsAktivasyon::operatorKontroluneGecir($db, $id, $user['kullanici_id']);
                            $asamaMesaji = $yeniAsama !== null ? ". Yeni aşama: $yeniAsama." : '';
                        } catch (Throwable $e) {
                            error_log("SMS aktivasyon aşaması yazılamadı (Hesap ID: $id): " . $e->getMessage());
                            $asamaMesaji = '. Uyarı: Aktivasyon aşaması değiştirilemedi, elle seçin.';
                        }
                    }
                    echo json_encode(['success' => $sonuc['success'], 'message' => $mesaj . $asamaMesaji . $panelLog($mesaj)]);
                    break;
                }

                $secilen = array_map('intval', (array)($_POST['belge'] ?? []));
                $belgeler = array_filter(SmsPanelGonderim::evraklar($db, $hesap['sms_hesap_firma_id']),
                    fn($b) => in_array((int)$b['firma_belge_id'], $secilen, true));
                if (!$belgeler) {
                    echo json_encode(['success' => false, 'message' => 'Yüklenecek evrak seçin!']);
                    break;
                }
                // Dosyaların tümü hazırlanmadan yükleme başlamaz
                $dosyalar = SmsPanelGonderim::evrakDosyalari($belgeler);
                $satirlar = [];
                $sonuc = SmsPanel::musteriOlarak($panel, $uuid, $kadi, function () use ($panel, $uuid, $dosyalar, $panelSonuc, &$satirlar) {
                    $hatali = 0;
                    foreach ($dosyalar as $d) {
                        $sonuc = SmsPanel::evrakYukle($panel, $uuid, $d['tip'], $d['icerik'], $d['mime'], $d['dosya_adi']);
                        if ($sonuc['success'] && !in_array($d['tip'], SmsPanel::evrakTipleri($panel, $uuid), true)) {
                            $sonuc = ['success' => false, 'http_kod' => 200, 'message' => 'istek kabul edildi ama evrak panelde görünmüyor'];
                        }
                        $satirlar[] = $d['ad'] . ': ' . $panelSonuc($sonuc);
                        $hatali += $sonuc['success'] ? 0 : 1;
                    }
                    return ['success' => $hatali === 0];
                });
                $mesaj = $satirlar ? implode(' · ', $satirlar) : 'Evrak yüklenmedi: ' . $sonuc['message'];
                echo json_encode(['success' => $sonuc['success'], 'message' => $mesaj . $panelLog('Evrak - ' . $mesaj)]);
                break;

            case 'asama_detay':
            case 'asama_kaydet':
                if (!$permissions['can_edit']) {
                    echo json_encode(['success' => false, 'message' => 'Düzenleme yetkiniz yok!']);
                    break;
                }

                $id = (int)($_POST['sms_hesap_id'] ?? 0);
                $hesap = $db->fetchOne("
                    SELECT h.sms_hesap_id, h.sms_hesap_firma_id, h.sms_hesap_kullanici_adi, h.sms_hesap_asama_id,
                           CONVERT(VARCHAR(10), h.sms_hesap_hatirlatma_tarihi, 23) as hatirlatma,
                           CASE WHEN h.sms_hesap_sifre = '' THEN 0 ELSE 1 END as sifre_var,
                           f.firma_adi, f.firma_email, f.firma_kep_adresi, f.firma_internet_sitesi, t.firma_tur_adi,
                           o.sms_operator_eposta
                    FROM SmsHesaplari h
                    INNER JOIN Firmalar f ON h.sms_hesap_firma_id = f.firma_id
                    LEFT JOIN SmsOperatorleri o ON h.sms_hesap_operator_id = o.sms_operator_id
                    LEFT JOIN dbo.tanim_FirmaTurleri t ON f.firma_tur_id = t.firma_tur_id
                    WHERE h.sms_hesap_id = ?
                ", [$id]);
                if (!$hesap || !$firmaKapsamdaMi($hesap['sms_hesap_firma_id'])) {
                    echo json_encode(['success' => false, 'message' => 'Hesap bulunamadı!']);
                    break;
                }

                if (SmsAktivasyon::iptalMi($db, $hesap['sms_hesap_firma_id'])) {
                    echo json_encode(['success' => false, 'message' => 'Firmanın pasife alınma tarihi girilmiş, aktivasyon süreci işletilmez!']);
                    break;
                }

                if ($action === 'asama_detay') {
                    $hesap['belgeler'] = BelgeServis::zorunluBelgeDurumu($db, $hesap['sms_hesap_firma_id']);
                    echo json_encode(['success' => true, 'data' => $hesap]);
                    break;
                }

                $asamaId = (int)($_POST['sms_hesap_asama_id'] ?? 0) ?: null;
                if ($asamaId !== null && !in_array($asamaId, array_map('intval', array_column(SmsAktivasyon::asamalar($db), 'sms_hesap_asama_id')), true)) {
                    echo json_encode(['success' => false, 'message' => 'Geçersiz aşama!']);
                    break;
                }
                if ($asamaId !== (int)$hesap['sms_hesap_asama_id'] && $asamaId === SmsAktivasyon::asamaId($db, SmsAktivasyon::TAMAMLANDI)) {
                    echo json_encode(['success' => false, 'message' => 'Tamamlandı elle seçilemez, test SMS\'i gidince kendiliğinden yazılır!']);
                    break;
                }
                $hatirlatma = trim((string)($_POST['hatirlatma'] ?? '')) ?: null;
                if ($hatirlatma !== null) {
                    $dt = DateTime::createFromFormat('!Y-m-d', $hatirlatma);
                    if (!$dt || $dt->format('Y-m-d') !== $hatirlatma) {
                        echo json_encode(['success' => false, 'message' => 'Hatırlatma tarihi geçersiz!']);
                        break;
                    }
                }

                SmsAktivasyon::asamaYaz($db, $hesap, $asamaId, $hatirlatma, $user['kullanici_id']);
                echo json_encode(['success' => true, 'message' => $asamaId === null ? 'Hesap süreçten çıkarıldı' : 'Aşama kaydedildi']);
                break;

            case 'asama_mesaj_kaydet':
                if (!$grubaGonderebilir) {
                    echo json_encode(['success' => false, 'message' => 'Mesaj şablonu düzenleme yetkiniz yok!']);
                    break;
                }
                $asamaId = (int)($_POST['sms_hesap_asama_id'] ?? 0);
                if (!in_array($asamaId, array_map('intval', array_column(SmsAktivasyon::asamalar($db), 'sms_hesap_asama_id')), true)) {
                    echo json_encode(['success' => false, 'message' => 'Aşama seçin!']);
                    break;
                }
                $sablon = trim(str_replace("\r\n", "\n", (string)($_POST['mesaj'] ?? '')));
                $operatorSablon = trim(str_replace("\r\n", "\n", (string)($_POST['operator_mesaj'] ?? '')));
                if (max(mb_strlen($sablon, 'UTF-8'), mb_strlen($operatorSablon, 'UTF-8')) > 1000) {
                    echo json_encode(['success' => false, 'message' => 'Mesaj en fazla 1000 karakter olabilir!']);
                    break;
                }
                preg_match_all('/\{[^{}]*\}/u', $sablon . "\n" . $operatorSablon, $kullanilan);
                $tanimsiz = array_diff($kullanilan[0], array_keys(SmsAktivasyon::MESAJ_ALANLARI));
                if ($tanimsiz) {
                    echo json_encode(['success' => false, 'message' => 'Tanımsız alan: ' . implode(', ', $tanimsiz)]);
                    break;
                }

                $db->update('dbo.tanim_SmsHesapAsamalari', [
                    'sms_hesap_asama_mesaj'          => $sablon !== '' ? $sablon : null,
                    'sms_hesap_asama_operator_mesaj' => $operatorSablon !== '' ? $operatorSablon : null,
                    'GuncellemeTarihi'               => date('Y-m-d H:i:s'),
                    'GuncelleyenKullanici'           => $user['kullanici_id'],
                ], ['sms_hesap_asama_id' => $asamaId]);
                echo json_encode(['success' => true, 'message' => 'Mesaj şablonları kaydedildi', 'mesaj' => $sablon, 'operator_mesaj' => $operatorSablon]);
                break;

            case 'gonderici_getir':
                // Kayıtlı hesap üzerinden operatörden başlıkları çeker
                $id = (int)($_POST['sms_hesap_id'] ?? 0);
                $hesap = SmsApi::hesapGetir($id);

                if (!$hesap || !$firmaKapsamdaMi($hesap['sms_hesap_firma_id'])) {
                    echo json_encode(['success' => false, 'message' => 'Önce hesabı kaydedin!']);
                    break;
                }

                $sonuc = SmsApi::gondericiListesi($hesap);
                echo json_encode([
                    'success' => $sonuc['success'],
                    'message' => $sonuc['success'] ? 'Başlıklar alındı' : $sonuc['message'],
                    'data'    => $sonuc['gondericiler'] ?? [],
                    'detay'   => $sonuc['gondericiDetay'] ?? [],
                ]);
                break;

            case 'toggle_status':
                if (!$permissions['can_edit']) {
                    echo json_encode(['success' => false, 'message' => 'Düzenleme yetkiniz yok!']);
                    break;
                }

                $id = (int)($_POST['sms_hesap_id'] ?? 0);
                $mevcut = $db->fetchOne("SELECT sms_hesap_firma_id, sms_hesap_sifre, Durum FROM SmsHesaplari WHERE sms_hesap_id = ?", [$id]);
                if (!$mevcut || !$firmaKapsamdaMi($mevcut['sms_hesap_firma_id'])) {
                    echo json_encode(['success' => false, 'message' => 'Hesap bulunamadı!']);
                    break;
                }

                $yeniDurum = $mevcut['Durum'] ? 0 : 1;
                if ($yeniDurum && (string)$mevcut['sms_hesap_sifre'] === '') {
                    echo json_encode(['success' => false, 'message' => 'Hesabın şifresi yok; şifre girmeden aktif edilemez!']);
                    break;
                }
                $db->update('SmsHesaplari', [
                    'Durum' => $yeniDurum,
                    'GuncellemeTarihi' => date('Y-m-d H:i:s'),
                    'GuncelleyenKullanici' => $user['kullanici_id'],
                ], ['sms_hesap_id' => $id]);

                echo json_encode(['success' => true, 'message' => $yeniDurum ? 'Hesap aktif edildi' : 'Hesap pasife alındı']);
                break;

            case 'delete':
                if (!$permissions['can_delete']) {
                    echo json_encode(['success' => false, 'message' => 'Silme yetkiniz yok!']);
                    break;
                }

                $id = (int)($_POST['sms_hesap_id'] ?? 0);
                $mevcut = $db->fetchOne("SELECT sms_hesap_firma_id FROM SmsHesaplari WHERE sms_hesap_id = ?", [$id]);
                if (!$mevcut || !$firmaKapsamdaMi($mevcut['sms_hesap_firma_id'])) {
                    echo json_encode(['success' => false, 'message' => 'Hesap bulunamadı!']);
                    break;
                }

                $result = $db->delete('SmsHesaplari', ['sms_hesap_id' => $id]);
                echo json_encode(['success' => true, 'message' => $result ? 'SMS hesabı silindi' : 'Silme hatası']);
                break;

            case 'stats':
                $stats = [
                    'toplam'   => $db->fetchOne("SELECT count(*) as count FROM SmsHesaplari h WHERE $scopeSql", $scopeParams)['count'] ?? 0,
                    'aktif'    => $db->fetchOne("SELECT count(*) as count FROM SmsHesaplari h WHERE h.Durum = 1 AND $scopeSql", $scopeParams)['count'] ?? 0,
                    'firma'    => $db->fetchOne("SELECT count(DISTINCT h.sms_hesap_firma_id) as count FROM SmsHesaplari h WHERE h.Durum = 1 AND $scopeSql", $scopeParams)['count'] ?? 0,
                    'kredi'    => $db->fetchOne("SELECT ISNULL(SUM(h.sms_hesap_kredi), 0) as count FROM SmsHesaplari h WHERE h.Durum = 1 AND $scopeSql", $scopeParams)['count'] ?? 0,
                ];
                echo json_encode(['success' => true, 'data' => $stats]);
                break;

            default:
                echo json_encode(['success' => false, 'message' => 'Geçersiz işlem']);
        }
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'Hata: ' . $e->getMessage()]);
    }
    exit;
}

$asamalar = SmsAktivasyon::asamalar($db);
$asamaDuzenlenebilir = $permissions['can_edit'];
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
                                <span class="info-box-icon"><i class="bi bi-person-badge"></i></span>
                                <div class="info-box-content">
                                    <span class="info-box-text">Toplam Hesap</span>
                                    <span class="info-box-number" id="stat-toplam">0</span>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="info-box text-bg-success">
                                <span class="info-box-icon"><i class="bi bi-check-circle"></i></span>
                                <div class="info-box-content">
                                    <span class="info-box-text">Aktif</span>
                                    <span class="info-box-number" id="stat-aktif">0</span>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="info-box text-bg-secondary">
                                <span class="info-box-icon"><i class="bi bi-building"></i></span>
                                <div class="info-box-content">
                                    <span class="info-box-text">Hesabı Olan Firma</span>
                                    <span class="info-box-number" id="stat-firma">0</span>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="info-box text-bg-info">
                                <span class="info-box-icon"><i class="bi bi-coin"></i></span>
                                <div class="info-box-content">
                                    <span class="info-box-text">Toplam Kredi</span>
                                    <span class="info-box-number" id="stat-kredi">0</span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Filtre Karti -->
                    <div class="card card-primary card-outline mb-3">
                        <div class="card-header">
                            <h3 class="card-title"><i class="bi bi-funnel"></i> Filtrele</h3>
                            <div class="card-tools">
                                <button type="button" class="btn btn-tool" data-bs-toggle="collapse" data-bs-target="#filterCard" aria-expanded="false">
                                    <i class="bi bi-chevron-down"></i>
                                </button>
                            </div>
                        </div>
                        <div class="card-body collapse" id="filterCard">
                            <form id="filterForm">
                                <div class="row g-3">
                                    <div class="col-md-3">
                                        <label class="form-label">Ara</label>
                                        <input type="text" class="form-control" name="search" id="filter_search" placeholder="Kullanıcı adı, gönderici başlığı, firma...">
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label">Firma</label>
                                        <select class="form-select select2-filter" name="firma_id" id="filter_firma" style="width: 100%;">
                                            <option value="">Tümü</option>
                                        </select>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label">Operatör</label>
                                        <select class="form-select select2-filter" name="operator_id" id="filter_operator" style="width: 100%;">
                                            <option value="">Tümü</option>
                                        </select>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label">Durum</label>
                                        <select class="form-select select2-filter" name="status" id="filter_status" style="width: 100%;">
                                            <option value="">Tümü</option>
                                            <option value="1">Aktif</option>
                                            <option value="0">Pasif</option>
                                        </select>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label">Aktivasyon</label>
                                        <select class="form-select select2-filter" name="asama" id="filter_asama" style="width: 100%;">
                                            <option value="">Tümü</option>
                                            <option value="surecte">Süreçte olanlar</option>
                                            <option value="hatirlatma">Hatırlatması gelenler</option>
                                            <?php foreach ($asamalar as $a): ?>
                                            <option value="<?= (int)$a['sms_hesap_asama_id'] ?>"><?= htmlspecialchars($a['sms_hesap_asama_adi']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-12">
                                        <button type="submit" class="btn btn-primary"><i class="bi bi-search"></i> Filtrele</button>
                                        <button type="button" class="btn btn-secondary" id="clearfilters"><i class="bi bi-x-circle"></i> Temizle</button>
                                    </div>
                                </div>
                            </form>
                        </div>
                    </div>

                    <!-- Ana içerik -->
                    <div class="card">
                        <div class="card-header">
                            <h3 class="card-title">SMS Hesap Listesi</h3>
                            <div class="card-tools">
                                <?php if ($grubaGonderebilir): ?>
                                <button type="button" class="btn btn-secondary btn-sm" data-bs-toggle="modal" data-bs-target="#sablonModal">
                                    <i class="bi bi-chat-left-text"></i> Mesaj Şablonları
                                </button>
                                <?php endif; ?>
                                <?php if ($permissions['can_edit']): ?>
                                <button type="button" class="btn btn-success btn-sm" onclick="testSmsAc()">
                                    <i class="bi bi-send"></i> Test SMS Gönder
                                </button>
                                <?php endif; ?>
                                <?php if ($permissions['can_add']): ?>
                                <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#hesapModal" onclick="resetForm()">
                                    <i class="bi bi-plus-circle"></i> Yeni Hesap Ekle
                                </button>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="card-body">
                            <table id="hesapTable" class="table table-bordered table-striped table-hover">
                                <thead>
                                    <tr>
                                        <th>Firma</th>
                                        <th>Operatör</th>
                                        <th>Kullanıcı Adı</th>
                                        <th>Gönderici</th>
                                        <th>Kredi</th>
                                        <th>Son Test</th>
                                        <th>Varsayılan</th>
                                        <th>Aktivasyon</th>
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

    <?php if ($grubaGonderebilir): ?>
    <!-- Mesaj Şablonları Modal -->
    <div class="modal fade" id="sablonModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-chat-left-text"></i> Mesaj Şablonları</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Kapat"></button>
                </div>
                <form id="sablonForm">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label for="sablon_asama" class="form-label">Aşama</label>
                            <select class="form-select" id="sablon_asama" name="sms_hesap_asama_id" style="width: 100%;">
                                <?php foreach ($asamalar as $i => $a): ?>
                                <option value="<?= (int)$a['sms_hesap_asama_id'] ?>"><?= ($i + 1) . '. ' . htmlspecialchars($a['sms_hesap_asama_adi']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label for="sablon_mesaj" class="form-label">Grup Mesajı</label>
                            <textarea class="form-control" id="sablon_mesaj" name="mesaj" rows="5" maxlength="1000"></textarea>
                            <small class="text-muted">Gruba Gönder ile ÖRNEKFİRMA KVKK grubuna gider.</small>
                        </div>
                        <div class="mb-3">
                            <label for="sablon_operator_mesaj" class="form-label">Operatör Mesajı</label>
                            <textarea class="form-control" id="sablon_operator_mesaj" name="operator_mesaj" rows="5" maxlength="1000"></textarea>
                            <small class="text-muted">Kopyalanıp operatöre elle iletilir. Boş bırakılan mesaj o aşamada gösterilmez.</small>
                        </div>
                        <div class="small">
                            <?php foreach (SmsAktivasyon::MESAJ_ALANLARI as $alan => $aciklama): ?>
                            <div><code><?= htmlspecialchars($alan) ?></code> <?= htmlspecialchars($aciklama) ?></div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><i class="bi bi-x-circle"></i> İptal</button>
                        <button type="submit" class="btn btn-primary" id="btnSablonKaydet"><i class="bi bi-save"></i> Kaydet</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Hesap Modal -->
    <div class="modal fade" id="hesapModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="hesapModalLabel">Yeni Hesap Ekle</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Kapat"></button>
                </div>
                <form id="hesapForm">
                    <div class="modal-body">
                        <input type="hidden" id="sms_hesap_id" name="sms_hesap_id" value="">

                        <div class="row g-3">
                            <div class="col-md-6">
                                <label for="sms_hesap_firma_id" class="form-label">Firma <span class="text-danger">*</span></label>
                                <select class="form-select" id="sms_hesap_firma_id" name="sms_hesap_firma_id" required style="width: 100%;"></select>
                            </div>
                            <div class="col-md-6">
                                <label for="sms_hesap_operator_id" class="form-label">SMS Operatörü <span class="text-danger">*</span></label>
                                <select class="form-select" id="sms_hesap_operator_id" name="sms_hesap_operator_id" required style="width: 100%;"></select>
                            </div>

                            <div class="col-md-4">
                                <label for="sms_hesap_kullanici_adi" class="form-label">Kullanıcı Adı <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="sms_hesap_kullanici_adi" name="sms_hesap_kullanici_adi" required maxlength="150" autocomplete="off">
                            </div>
                            <div class="col-md-4">
                                <label for="sms_hesap_sifre" class="form-label">Şifre <span class="text-danger" id="sifre_zorunlu">*</span></label>
                                <div class="input-group">
                                    <input type="password" class="form-control" id="sms_hesap_sifre" name="sms_hesap_sifre" maxlength="500" autocomplete="new-password">
                                    <button class="btn btn-outline-secondary" type="button" id="btnSifreGoster"><i class="bi bi-eye"></i></button>
                                </div>
                                <small class="text-muted" id="sifre_not"></small>
                            </div>
                            <div class="col-md-4">
                                <label for="sms_hesap_gonderici" class="form-label">Gönderici Başlığı</label>
                                <div class="input-group">
                                    <input type="text" class="form-control" id="sms_hesap_gonderici" name="sms_hesap_gonderici" maxlength="20" placeholder="FORM">
                                    <button class="btn btn-outline-primary" type="button" id="btnBaslikGetir" title="Operatörden başlıkları getir"><i class="bi bi-download"></i></button>
                                </div>
                                <small class="text-muted">Kayıtlı hesapta operatörden çekilebilir</small>
                            </div>

                            <div class="col-md-12">
                                <label for="sms_hesap_webhook_url" class="form-label">Webhook (Rapor) Adresi</label>
                                <input type="url" class="form-control" id="sms_hesap_webhook_url" name="sms_hesap_webhook_url" maxlength="500" placeholder="https://...">
                            </div>

                            <div class="col-md-3">
                                <label for="sms_hesap_encoding" class="form-label">Encoding</label>
                                <select class="form-select select2-modal" id="sms_hesap_encoding" name="sms_hesap_encoding" style="width: 100%;">
                                    <option value="">Operatör varsayılanı</option>
                                    <option value="0">0 - GSM</option>
                                    <option value="1">1 - Türkçe</option>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label for="sms_hesap_gecerlilik" class="form-label">Geçerlilik (dk)</label>
                                <input type="number" class="form-control" id="sms_hesap_gecerlilik" name="sms_hesap_gecerlilik" min="1" max="10080" placeholder="Operatör varsayılanı">
                            </div>
                            <div class="col-md-3">
                                <label for="sms_hesap_gunluk_limit" class="form-label">Günlük Limit</label>
                                <input type="number" class="form-control" id="sms_hesap_gunluk_limit" name="sms_hesap_gunluk_limit" min="1" placeholder="Limitsiz">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label d-block">&nbsp;</label>
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" role="switch" id="sms_hesap_ticari" name="sms_hesap_ticari" value="1">
                                    <label class="form-check-label" for="sms_hesap_ticari">Ticari İleti</label>
                                </div>
                            </div>

                            <div class="col-md-12">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" role="switch" id="sms_hesap_otp_kullan" name="sms_hesap_otp_kullan" value="1" checked>
                                    <label class="form-check-label" for="sms_hesap_otp_kullan">OTP Uç Noktasını Kullan</label>
                                </div>
                                <div class="form-text">
                                    Kapalıysa doğrulama kodları normal gönderim uç noktasından iletilir.
                                    Operatör OTP servisini bu hesap için açmadıysa kapatın.
                                </div>
                            </div>

                            <div class="col-md-12">
                                <label for="sms_hesap_aciklama" class="form-label">Açıklama</label>
                                <textarea class="form-control" id="sms_hesap_aciklama" name="sms_hesap_aciklama" rows="2" maxlength="500"></textarea>
                            </div>

                            <div class="col-md-6">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" role="switch" id="sms_hesap_varsayilan" name="sms_hesap_varsayilan" value="1">
                                    <label class="form-check-label" for="sms_hesap_varsayilan">Firmanın Varsayılan Hesabı</label>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" role="switch" id="Durum" name="Durum" value="1" checked>
                                    <label class="form-check-label" for="Durum">Aktif</label>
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

    <!-- Test SMS Modal -->
    <div class="modal fade" id="testSmsModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-send"></i> Test SMS Gönder</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Kapat"></button>
                </div>
                <form id="testSmsForm">
                    <div class="modal-body">
                        <div class="row g-3">
                            <div class="col-md-12">
                                <label for="test_hesap_id" class="form-label">SMS Hesabı <span class="text-danger">*</span></label>
                                <select class="form-select" id="test_hesap_id" name="sms_hesap_id" required style="width: 100%;"></select>
                                <small class="text-muted" id="test_kredi_bilgi"></small>
                            </div>
                            <div class="col-md-7">
                                <label for="test_telefon" class="form-label">Telefonlar <span class="text-danger">*</span></label>
                                <select class="form-select" id="test_telefon" name="telefon[]" multiple required style="width: 100%;"></select>
                                <small class="text-muted">Numarayı yazıp Enter'a basın, birden fazla eklenebilir</small>
                            </div>
                            <div class="col-md-5">
                                <label for="test_tip" class="form-label">Gönderim Tipi</label>
                                <select class="form-select" id="test_tip" name="tip" style="width: 100%;">
                                    <option value="normal">Normal SMS</option>
                                    <option value="otp">OTP (Doğrulama)</option>
                                </select>
                            </div>
                            <div class="col-md-12">
                                <label for="test_mesaj" class="form-label">Mesaj <span class="text-danger">*</span></label>
                                <textarea class="form-control" id="test_mesaj" name="mesaj" rows="4" maxlength="918" required></textarea>
                                <small class="text-muted" id="test_mesaj_sayac">0 karakter · 1 SMS</small>
                                <small class="text-muted d-block"><code>{kredi}</code> gönderim anında hesabın kalan kredisiyle değiştirilir</small>
                            </div>
                            <div class="col-md-12 d-none" id="test_sonuc"></div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><i class="bi bi-x-circle"></i> Kapat</button>
                        <button type="submit" class="btn btn-success" id="btnTestSmsGonder"><i class="bi bi-send"></i> Gönder</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <?php if ($krediYukleyebilir): ?>
    <!-- Kredi Yükleme Modal -->
    <div class="modal fade" id="krediModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-coin"></i> Kredi Yükle</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Kapat"></button>
                </div>
                <form id="krediForm" autocomplete="off">
                    <div class="modal-body">
                        <div class="alert alert-secondary py-2" id="krediBilgi"></div>
                        <div class="row g-3">
                            <div class="col-md-5">
                                <label for="kredi_miktar" class="form-label">Miktar <span class="text-danger">*</span></label>
                                <input type="number" class="form-control" id="kredi_miktar" name="miktar" min="1" max="999999999" step="1" required>
                            </div>
                            <div class="col-md-7">
                                <label for="kredi_tahsilat" class="form-label">Tahsilat <span class="text-danger">*</span></label>
                                <select class="form-select" id="kredi_tahsilat" name="tahsilat" required style="width: 100%;">
                                    <option value=""></option>
                                    <option value="1">Tahsil edildi</option>
                                    <option value="0">Tahsil edilmedi (borç yazılır)</option>
                                </select>
                            </div>
                            <div class="col-md-12">
                                <label for="kredi_aciklama" class="form-label">Açıklama</label>
                                <input type="text" class="form-control" id="kredi_aciklama" name="aciklama" maxlength="250">
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><i class="bi bi-x-circle"></i> İptal</button>
                        <button type="submit" class="btn btn-success" id="btnKrediDevam" disabled><i class="bi bi-arrow-right-circle"></i> Devam</button>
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
    <?php include __DIR__ . '/../includes/sms-aktivasyon-modal.php'; ?>

    <script>
        let hesapModal, dataTable;
        let currentfilters = {};
        let firmaListesi = [], operatorListesi = [];

        const permissions = {
            canAdd: <?= $permissions['can_add'] ? 'true' : 'false' ?>,
            canEdit: <?= $permissions['can_edit'] ? 'true' : 'false' ?>,
            canDelete: <?= $permissions['can_delete'] ? 'true' : 'false' ?>,
            krediYukle: <?= $krediYukleyebilir ? 'true' : 'false' ?>
        };

        function escapeHtml(text) {
            if (text === null || text === undefined) return '';
            return String(text)
                .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;').replace(/'/g, '&#039;');
        }

        $(document).ready(function() {
            hesapModal = new bootstrap.Modal(document.getElementById('hesapModal'));

            dataTable = $('#hesapTable').DataTable({
                language: { url: '//cdn.datatables.net/plug-ins/1.13.6/i18n/tr.json' },
                order: [[0, 'asc']],
                columnDefs: [{ orderable: false, targets: [9] }],
                pageLength: 25,
                lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, "Tümü"]]
            });

            $('.select2-filter').select2({ theme: 'bootstrap-5', width: '100%', placeholder: 'Seçiniz...', allowClear: true });
            $('#sms_hesap_firma_id, #sms_hesap_operator_id, .select2-modal').select2({
                theme: 'bootstrap-5', width: '100%', placeholder: 'Seçiniz...',
                dropdownParent: $('#hesapModal')
            });

            $('#btnSifreGoster').on('click', function() {
                const el = document.getElementById('sms_hesap_sifre');
                el.type = el.type === 'password' ? 'text' : 'password';
                $(this).find('i').toggleClass('bi-eye bi-eye-slash');
            });

            $('#btnBaslikGetir').on('click', function() {
                const id = document.getElementById('sms_hesap_id').value;
                if (!id) {
                    showToast('Başlıkları çekmek için önce hesabı kaydedin', 'warning');
                    return;
                }
                gondericiGetir(id);
            });

            // Firma Yönetimi'nden gelen bağlantı: ?firma_id=X ile açılışta filtrele
            const urlFirmaId = new URLSearchParams(window.location.search).get('firma_id');
            if (urlFirmaId) {
                currentfilters = { firma_id: urlFirmaId };
                $('#filterCard').collapse('show');
            }

            loadFirmalar(urlFirmaId);
            loadOperatorler();
            loadHesapList();
            loadStats();

            // Mesaj şablonları: seçilen aşamanın kayıtlı metni gösterilir
            const sablonGoster = () => {
                const a = asamalar.find(x => String(x.sms_hesap_asama_id) === $('#sablon_asama').val());
                $('#sablon_mesaj').val(a?.sms_hesap_asama_mesaj || '');
                $('#sablon_operator_mesaj').val(a?.sms_hesap_asama_operator_mesaj || '');
            };
            $('#sablon_asama').select2({ theme: 'bootstrap-5', width: '100%', dropdownParent: $('#sablonModal') }).on('change', sablonGoster);
            $('#sablonModal').on('show.bs.modal', sablonGoster);
            $('#sablonForm').on('submit', function(e) {
                e.preventDefault();
                const a = asamalar.find(x => String(x.sms_hesap_asama_id) === $('#sablon_asama').val());
                const $btn = $('#btnSablonKaydet').prop('disabled', true);
                $.post(ASAMA_ADRES, $(this).serialize() + '&action=asama_mesaj_kaydet', function(response) {
                    showToast(response.message, response.success ? 'success' : 'error');
                    if (response.success) {
                        a.sms_hesap_asama_mesaj = response.mesaj;
                        a.sms_hesap_asama_operator_mesaj = response.operator_mesaj;
                    }
                }, 'json').fail(() => showToast('Şablon kaydedilemedi', 'error'))
                  .always(() => $btn.prop('disabled', false));
            });

            $('#hesapForm').on('submit', function(e) {
                e.preventDefault();
                saveHesap();
            });

            $('#filterForm').on('submit', function(e) {
                e.preventDefault();
                currentfilters = {
                    search: $('#filter_search').val(),
                    firma_id: $('#filter_firma').val(),
                    operator_id: $('#filter_operator').val(),
                    status: $('#filter_status').val(),
                    asama: $('#filter_asama').val()
                };
                Object.keys(currentfilters).forEach(k => { if (!currentfilters[k]) delete currentfilters[k]; });
                loadHesapList();
                showToast('Filtre uygulandı', 'info');
            });

            $('#clearfilters').on('click', function() {
                $('#filterForm')[0].reset();
                $('#filter_firma, #filter_operator, #filter_status, #filter_asama').val('').trigger('change.select2');
                currentfilters = {};
                loadHesapList();
                showToast('Filtreler temizlendi', 'info');
            });
        });

        function loadFirmalar(seciliFirmaId) {
            $.post('', { action: 'firma_list' }, function(response) {
                if (response.success) {
                    firmaListesi = response.data;
                    const $filtre = $('#filter_firma');
                    const $modal = $('#sms_hesap_firma_id');
                    $modal.empty().append(new Option('Seçiniz...', '', false, false));

                    firmaListesi.forEach(f => {
                        $filtre.append(new Option(f.firma_adi, f.firma_id, false, false));
                        $modal.append(new Option(f.firma_adi, f.firma_id, false, false));
                    });

                    if (seciliFirmaId) {
                        $filtre.val(String(seciliFirmaId));
                    }

                    $filtre.trigger('change.select2');
                    $modal.trigger('change.select2');
                }
            }, 'json');
        }

        function loadOperatorler() {
            $.post('', { action: 'operator_list' }, function(response) {
                if (response.success) {
                    operatorListesi = response.data;
                    const $filtre = $('#filter_operator');
                    const $modal = $('#sms_hesap_operator_id');
                    $modal.empty().append(new Option('Seçiniz...', '', false, false));

                    operatorListesi.forEach(o => {
                        $filtre.append(new Option(o.sms_operator_adi, o.sms_operator_id, false, false));
                        $modal.append(new Option(o.sms_operator_adi, o.sms_operator_id, false, false));
                    });

                    $filtre.trigger('change.select2');
                    $modal.trigger('change.select2');
                }
            }, 'json');
        }

        function loadStats() {
            $.post('', { action: 'stats' }, function(response) {
                if (response.success) {
                    $('#stat-toplam').text(response.data.toplam);
                    $('#stat-aktif').text(response.data.aktif);
                    $('#stat-firma').text(response.data.firma);
                    $('#stat-kredi').text(Number(response.data.kredi || 0).toLocaleString('tr-TR'));
                }
            }, 'json');
        }

        function loadHesapList() {
            $.ajax({
                url: '', method: 'POST', dataType: 'json',
                data: { action: 'list', ...currentfilters },
                success: function(data) {
                    if (data.success) {
                        renderTable(data.data);
                    } else {
                        showToast(data.message || 'Liste yüklenirken hata oluştu', 'error');
                    }
                },
                error: function() { showToast('Sunucu hatası oluştu', 'error'); }
            });
        }

        function renderTable(hesaplar) {
            dataTable.clear();

            hesaplar.forEach(h => {
                const durumBadge = h.Durum
                    ? '<span class="status-badge status-active">Aktif</span>'
                    : '<span class="status-badge status-inactive">Pasif</span>';

                const aciklama = h.sms_hesap_aciklama
                    ? `<br><small class="text-muted">${escapeHtml(h.sms_hesap_aciklama.substring(0, 50))}</small>`
                    : '';

                const operator = escapeHtml(h.sms_operator_adi) +
                    (h.operator_durum ? '' : ' <span class="badge text-bg-danger">Pasif</span>') + aciklama;

                const kredi = (h.sms_hesap_kredi !== null && h.sms_hesap_kredi !== undefined)
                    ? `<span class="badge text-bg-info">${Number(h.sms_hesap_kredi).toLocaleString('tr-TR')}</span>` +
                      (h.sms_hesap_kredi_tarihi ? `<br><small class="text-muted">${escapeHtml(h.sms_hesap_kredi_tarihi)}</small>` : '')
                    : '<span class="text-muted">-</span>';

                let sonTest = '<span class="text-muted">-</span>';
                if (h.sms_hesap_son_test_tarihi) {
                    const ikon = h.sms_hesap_son_test_durum
                        ? '<i class="bi bi-check-circle-fill text-success"></i>'
                        : '<i class="bi bi-x-circle-fill text-danger"></i>';
                    sonTest = `${ikon} <small>${escapeHtml(h.sms_hesap_son_test_tarihi)}</small>` +
                        (h.sms_hesap_son_test_mesaj ? `<br><small class="text-muted">${escapeHtml(h.sms_hesap_son_test_mesaj.substring(0, 45))}</small>` : '');
                }

                const varsayilan = h.sms_hesap_varsayilan
                    ? '<span class="badge text-bg-success"><i class="bi bi-star-fill"></i> Varsayılan</span>'
                    : '<span class="text-muted">-</span>';

                let islemler = `<button class="btn btn-sm btn-info" onclick="testEt(${h.sms_hesap_id})" title="Bağlantı Testi / Kredi Sorgula"><i class="bi bi-plug"></i></button>`;
                if (permissions.canEdit && (h.Durum || (h.sms_hesap_asama_kod === 'TEST_EDILECEK' && !h.iptal_tarihi))) {
                    islemler += ` <button class="btn btn-sm btn-success" onclick="testSmsAc(${h.sms_hesap_id})" title="Test SMS Gönder"><i class="bi bi-send"></i></button>`;
                }
                if (permissions.krediYukle) {
                    islemler += ` <button class="btn btn-sm btn-primary" onclick="krediAc(${h.sms_hesap_id})" title="Kredi Yükle"><i class="bi bi-coin"></i></button>`;
                }
                if (permissions.canEdit) {
                    islemler += `
                        <button class="btn btn-sm btn-warning" onclick="editHesap(${h.sms_hesap_id})" title="Düzenle"><i class="bi bi-pencil"></i></button>
                        <button class="btn btn-sm btn-secondary" onclick="toggleStatus(${h.sms_hesap_id})" title="${h.Durum ? 'Pasife Al' : 'Aktif Et'}"><i class="bi ${h.Durum ? 'bi-toggle-on' : 'bi-toggle-off'}"></i></button>`;
                }
                if (permissions.canDelete) {
                    islemler += `<button class="btn btn-sm btn-danger" onclick="deleteHesap(${h.sms_hesap_id})" title="Sil"><i class="bi bi-trash"></i></button>`;
                }

                dataTable.row.add([
                    escapeHtml(h.firma_adi),
                    operator,
                    `<code>${escapeHtml(h.sms_hesap_kullanici_adi)}</code>`,
                    h.sms_hesap_gonderici ? `<span class="badge text-bg-secondary">${escapeHtml(h.sms_hesap_gonderici)}</span>` : '<span class="text-muted">-</span>',
                    kredi,
                    sonTest,
                    varsayilan,
                    asamaHucre(h),
                    durumBadge,
                    islemler
                ]);
            });

            dataTable.draw();
        }

        function resetForm() {
            document.getElementById('hesapForm').reset();
            document.getElementById('sms_hesap_id').value = '';
            document.getElementById('hesapModalLabel').textContent = 'Yeni Hesap Ekle';
            document.getElementById('sms_hesap_otp_kullan').checked = true;
            document.getElementById('sifre_zorunlu').style.display = '';
            document.getElementById('sifre_not').textContent = '';
            document.getElementById('sms_hesap_sifre').type = 'password';
            $('#sms_hesap_firma_id, #sms_hesap_operator_id').val('').trigger('change.select2');
            $('#sms_hesap_encoding').val('').trigger('change.select2');
        }

        function saveHesap() {
            const formData = new FormData(document.getElementById('hesapForm'));
            formData.append('action', 'save');

            $.ajax({
                url: '', method: 'POST', data: formData,
                processData: false, contentType: false, dataType: 'json',
                success: function(data) {
                    if (data.success) {
                        showToast(data.message, 'success');
                        hesapModal.hide();
                        loadHesapList();
                        loadStats();
                    } else {
                        showToast(data.message, 'error');
                    }
                },
                error: function() { showToast('Kayıt sırasında hata oluştu', 'error'); }
            });
        }

        function editHesap(id) {
            $.ajax({
                url: '', method: 'POST', dataType: 'json',
                data: { action: 'get', sms_hesap_id: id },
                success: function(data) {
                    if (data.success && data.data) {
                        const h = data.data;

                        document.getElementById('sms_hesap_id').value = h.sms_hesap_id;
                        document.getElementById('sms_hesap_kullanici_adi').value = h.sms_hesap_kullanici_adi || '';
                        document.getElementById('sms_hesap_sifre').value = '';
                        document.getElementById('sms_hesap_gonderici').value = h.sms_hesap_gonderici || '';
                        document.getElementById('sms_hesap_webhook_url').value = h.sms_hesap_webhook_url || '';
                        document.getElementById('sms_hesap_gecerlilik').value = h.sms_hesap_gecerlilik || '';
                        document.getElementById('sms_hesap_gunluk_limit').value = h.sms_hesap_gunluk_limit || '';
                        document.getElementById('sms_hesap_aciklama').value = h.sms_hesap_aciklama || '';

                        document.getElementById('sms_hesap_ticari').checked = h.sms_hesap_ticari == 1;
                        document.getElementById('sms_hesap_otp_kullan').checked = h.sms_hesap_otp_kullan == 1;
                        document.getElementById('sms_hesap_varsayilan').checked = h.sms_hesap_varsayilan == 1;
                        document.getElementById('Durum').checked = h.Durum == 1;

                        $('#sms_hesap_firma_id').val(h.sms_hesap_firma_id).trigger('change.select2');
                        $('#sms_hesap_operator_id').val(h.sms_hesap_operator_id).trigger('change.select2');
                        $('#sms_hesap_encoding').val(h.sms_hesap_encoding === null ? '' : String(h.sms_hesap_encoding)).trigger('change.select2');

                        document.getElementById('sifre_zorunlu').style.display = 'none';
                        document.getElementById('sifre_not').textContent = 'Boş bırakılırsa mevcut şifre korunur';
                        document.getElementById('hesapModalLabel').textContent = 'Hesap Düzenle';
                        hesapModal.show();
                    } else {
                        showToast(data.message || 'Kayıt bulunamadı', 'error');
                    }
                },
                error: function() { showToast('Kayıt yüklenirken hata oluştu', 'error'); }
            });
        }

        function testEt(id) {
            showToast('Operatöre bağlanılıyor...', 'info');

            $.ajax({
                url: '', method: 'POST', dataType: 'json',
                data: { action: 'test', sms_hesap_id: id },
                success: function(data) {
                    if (data.success) {
                        showSuccess('Bağlantı Başarılı!', data.message);
                    } else {
                        showError('Bağlantı Başarısız!', data.message);
                    }
                    loadHesapList();
                    loadStats();
                },
                error: function() { showError('Bağlantı Hatası!', 'Sunucuya ulaşılamıyor.'); }
            });
        }

        // ---- Kredi yükleme ----
        let krediModal, krediHesapId = null;

        $(function() {
            if (!permissions.krediYukle) return;
            krediModal = new bootstrap.Modal(document.getElementById('krediModal'));
            $('#kredi_tahsilat').select2({ theme: 'bootstrap-5', width: '100%', placeholder: 'Seçiniz...', dropdownParent: $('#krediModal') });
            $('#krediForm').on('submit', function(e) {
                e.preventDefault();
                krediHazirla();
            });
        });

        const sayiTr = s => s === null || s === undefined ? 'okunamadı' : Number(s).toLocaleString('tr-TR');
        const tlTr = s => s === null || s === undefined ? 'okunamadı' : Number(s).toLocaleString('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' TL';

        function krediAc(id) {
            krediHesapId = id;
            document.getElementById('krediForm').reset();
            $('#kredi_tahsilat').val('').trigger('change.select2');
            $('#btnKrediDevam').prop('disabled', true);
            $('#krediBilgi').attr('class', 'alert alert-secondary py-2').text('Panelden hesap bilgisi alınıyor...');
            krediModal.show();

            $.ajax({
                url: '', method: 'POST', dataType: 'json',
                data: { action: 'kredi_bilgi', sms_hesap_id: id },
                success: function(data) {
                    if (krediHesapId !== id) return;
                    if (!data.success) {
                        $('#krediBilgi').attr('class', 'alert alert-danger py-2').text(data.message);
                        if (data.oturum_kapali) panelOturumAc(id, () => { if (krediHesapId === id) krediAc(id); });
                        return;
                    }
                    const h = data.data;
                    $('#krediBilgi').html(`<b>${escapeHtml(h.unvan)}</b> (<code>${escapeHtml(h.kullanici_adi)}</code>)<br>
                        Durum: ${escapeHtml(h.durum_adi)} · Kredi: <b>${sayiTr(h.kredi)}</b> · Borç: ${tlTr(h.borc)}<br>
                        Bayi kredisi: ${sayiTr(h.bayi_kredi)}`);
                    $('#btnKrediDevam').prop('disabled', false);
                },
                error: function() {
                    if (krediHesapId === id) $('#krediBilgi').attr('class', 'alert alert-danger py-2').text('Sunucuya ulaşılamıyor.');
                }
            });
        }

        function krediHazirla() {
            const $btn = $('#btnKrediDevam').prop('disabled', true);
            $.ajax({
                url: '', method: 'POST', dataType: 'json',
                data: $('#krediForm').serialize() + '&action=kredi_hazirla&sms_hesap_id=' + krediHesapId,
                success: function(data) {
                    if (data.oturum_kapali) {
                        const id = krediHesapId;
                        panelOturumAc(id, () => { if (krediHesapId === id) krediHazirla(); });
                        return;
                    }
                    if (!data.success) {
                        showToast(data.message, 'error');
                        return;
                    }
                    const h = data.data;
                    krediModal.hide();
                    confirmAction(
                        `${sayiTr(h.miktar)} kredi yüklensin mi?`,
                        `${h.unvan} (${h.kullanici_adi}) · Bakiye: ${sayiTr(h.kredi)} → ${sayiTr(Number(h.kredi) + Number(h.miktar))} · Ücret: ${tlTr(h.fiyat)} · ${h.tahsilat ? 'Tahsil edildi' : 'Tahsil edilmedi, borç yazılır'}`,
                        () => krediYukle(h.onay_kodu)
                    );
                },
                error: function() { showToast('Sunucu hatası oluştu', 'error'); },
                complete: function() { $btn.prop('disabled', false); }
            });
        }

        function krediYukle(onayKodu) {
            showToast('Kredi yükleniyor...', 'info');
            $.ajax({
                url: '', method: 'POST', dataType: 'json',
                data: { action: 'kredi_yukle', onay_kodu: onayKodu },
                success: function(data) {
                    if (data.success) {
                        showSuccess('Kredi Yüklendi!', data.message);
                    } else {
                        showError('Kredi Yüklenemedi!', data.message);
                    }
                    loadHesapList();
                    loadStats();
                },
                error: function() {
                    showError('Bağlantı Hatası!', 'Sonuç alınamadı, yükleme yapılmış olabilir. Tekrar yüklemeden önce bakiyeyi kontrol edin.');
                    loadHesapList();
                }
            });
        }

        // Aktivasyon penceresi (sms-aktivasyon-modal.php) kaydettiğinde liste yenilenir
        function asamaYenile() {
            loadHesapList();
        }

        // Test SMS'i gitmeyen, süreçte olmayan hesap tek tuşla evrak aşamasına alınır
        function evrakaAl(id, btn) {
            const a = asamalar.find(x => x.sms_hesap_asama_kod === 'EVRAK_BEKLENIYOR');
            asamaKaydet({ action: 'asama_kaydet', sms_hesap_id: id, sms_hesap_asama_id: a.sms_hesap_asama_id }, () => $(btn).remove());
        }

        // ---- Test SMS ----
        let testSmsModal;
        const testMesajVarsayilan = <?= json_encode('Bu bir test mesajıdır. ' . $siteTitle . ' - Kalan kredi: {kredi}', JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
        const testKullaniciTelefon = <?= json_encode((string)$kullaniciTelefon, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
        const TEST_TEL_ANAHTAR = 'smsTestTelefonlar';
        let testHesapKredi = {};

        // Son kullanılan alıcılar tarayıcıda hatırlanır; ilk açılışta oturumdaki kullanıcının telefonu gelir
        function testTelefonlariYukle() {
            let liste = [];
            try { liste = JSON.parse(localStorage.getItem(TEST_TEL_ANAHTAR) || '[]'); } catch (e) { liste = []; }
            if (!Array.isArray(liste) || liste.length === 0) {
                liste = testKullaniciTelefon ? [testKullaniciTelefon] : [];
            }
            const $t = $('#test_telefon').empty();
            liste.forEach(tel => $t.append(new Option(tel, tel, true, true)));
            $t.trigger('change');
        }

        function testTelefonlariKaydet() {
            try { localStorage.setItem(TEST_TEL_ANAHTAR, JSON.stringify($('#test_telefon').val() || [])); } catch (e) {}
        }

        function testKrediGoster() {
            const h = testHesapKredi[$('#test_hesap_id').val()];
            $('#test_kredi_bilgi').html(h && h.kredi !== null && h.kredi !== undefined
                ? `<i class="bi bi-coin"></i> Son bilinen kredi: <b>${Number(h.kredi).toLocaleString('tr-TR')}</b>${h.tarih ? ' (' + escapeHtml(h.tarih) + ')' : ''}`
                : '<i class="bi bi-coin"></i> Kredi bilgisi yok');
        }

        $(function() {
            testSmsModal = new bootstrap.Modal(document.getElementById('testSmsModal'));

            $('#test_hesap_id, #test_tip').select2({
                theme: 'bootstrap-5', width: '100%', placeholder: 'Seçiniz...',
                dropdownParent: $('#testSmsModal')
            });

            $('#test_telefon').select2({
                theme: 'bootstrap-5', width: '100%', placeholder: '05XX XXX XX XX',
                tags: true, tokenSeparators: [',', ';'], maximumSelectionLength: 5,
                dropdownParent: $('#testSmsModal'),
                language: { noResults: () => 'Numarayı yazıp Enter\'a basın' }
            });

            $('#test_hesap_id').on('change', testKrediGoster);

            $('#test_mesaj').on('input', mesajSayacGuncelle);

            $('#testSmsForm').on('submit', function(e) {
                e.preventDefault();
                testSmsGonder();
            });
        });

        // Türkçe karakter varsa UCS-2 (70/67), yoksa GSM (160/153) bölütlenir
        function mesajSayacGuncelle() {
            const metin = $('#test_mesaj').val();
            const uzunluk = [...metin].length;
            const unicode = /[^\x00-\x7F]/.test(metin);
            const tek = unicode ? 70 : 160, parca = unicode ? 67 : 153;
            const adet = uzunluk === 0 ? 1 : (uzunluk <= tek ? 1 : Math.ceil(uzunluk / parca));
            $('#test_mesaj_sayac').text(`${uzunluk} karakter · ${adet} SMS${unicode ? ' (Türkçe karakter)' : ''}`);
        }

        function testSmsAc(seciliId) {
            $('#test_sonuc').addClass('d-none').empty();
            if (!$('#test_mesaj').val()) {
                $('#test_mesaj').val(testMesajVarsayilan);
            }
            mesajSayacGuncelle();
            testTelefonlariYukle();

            $.post('', { action: 'test_hesap_list' }, function(response) {
                if (!response.success) {
                    showToast(response.message || 'Hesaplar yüklenemedi', 'error');
                    return;
                }
                if (response.data.length === 0) {
                    showToast('Aktif SMS hesabı bulunamadı', 'warning');
                    return;
                }

                const $s = $('#test_hesap_id').empty();
                testHesapKredi = {};
                response.data.forEach(h => {
                    testHesapKredi[h.sms_hesap_id] = { kredi: h.sms_hesap_kredi, tarih: h.sms_hesap_kredi_tarihi };
                    const etiket = `${h.firma_adi} - ${h.sms_operator_adi} - ${h.sms_hesap_kullanici_adi}` +
                        (h.sms_hesap_gonderici ? ` (${h.sms_hesap_gonderici})` : '');
                    $s.append(new Option(etiket, h.sms_hesap_id, false, false));
                });
                if (seciliId) {
                    $s.val(String(seciliId));
                }
                $s.trigger('change.select2');
                testKrediGoster();
                testSmsModal.show();
            }, 'json');
        }

        function testSmsGonder() {
            const $btn = $('#btnTestSmsGonder');
            const formData = $('#testSmsForm').serializeArray();
            formData.push({ name: 'action', value: 'test_sms' });

            if (!($('#test_telefon').val() || []).length) {
                showToast('En az bir telefon numarası girin', 'warning');
                return;
            }
            testTelefonlariKaydet();

            $btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> Gönderiliyor...');

            $.ajax({
                url: '', method: 'POST', dataType: 'json', data: $.param(formData),
                success: function(data) {
                    // Kısmi başarı (en az bir numaraya gitti) sarı gösterilir
                    const kismi = !data.success && (data.sonuclar || []).some(s => s.success);
                    const sinif = data.success ? 'success' : (kismi ? 'warning' : 'danger');
                    const ikon = data.success ? 'bi-check-circle-fill' : (kismi ? 'bi-exclamation-triangle-fill' : 'bi-x-circle-fill');
                    let detay = '';
                    if (data.surec) detay += `<div class="mt-2 fw-semibold"><i class="bi bi-signpost-split"></i> ${escapeHtml(data.surec)}</div>`;
                    if (data.evrak_oner) detay += `<div class="mt-2"><button type="button" class="btn btn-sm btn-warning" onclick="evrakaAl(${Number($('#test_hesap_id').val())}, this)"><i class="bi bi-arrow-return-left"></i> Evrak Adımına Al</button></div>`;
                    if (data.aciklama) detay += `<div class="mt-2 fw-semibold"><i class="bi bi-info-circle"></i> ${escapeHtml(data.aciklama)}</div>`;
                    if (data.kredi !== null && data.kredi !== undefined) {
                        detay += `<br><small>Gönderim öncesi kredi: ${Number(data.kredi).toLocaleString('tr-TR')}</small>`;
                        const hid = $('#test_hesap_id').val();
                        testHesapKredi[hid] = { kredi: data.kredi, tarih: 'şimdi' };
                        testKrediGoster();
                    }
                    if (data.mesaj) detay += `<br><small>Giden metin: ${escapeHtml(data.mesaj)}</small>`;
                    (data.sonuclar || []).forEach(s => {
                        detay += `<hr class="my-2"><i class="bi ${s.success ? 'bi-check-circle text-success' : 'bi-x-circle text-danger'}"></i> ` +
                            `<b>${escapeHtml(s.telefon)}</b> — ${escapeHtml(s.message)}` +
                            (s.http_kod ? ` <small>· HTTP: ${escapeHtml(s.http_kod)}</small>` : '') +
                            (s.log_id ? ` <small>· Log No: ${escapeHtml(s.log_id)}</small>` : '') +
                            (s.cozum ? `<div class="small mt-1"><i class="bi bi-lightbulb"></i> ${escapeHtml(s.cozum)}</div>` : '') +
                            (s.yanit ? `<pre class="small mb-0 mt-1" style="white-space: pre-wrap; overflow-wrap: anywhere; max-height: 100px;">${escapeHtml(s.yanit)}</pre>` : '');
                    });
                    $('#test_sonuc').removeClass('d-none').html(
                        `<div class="alert alert-${sinif} mb-0"><i class="bi ${ikon}"></i> ${escapeHtml(data.message)}${detay}</div>`
                    );
                    showToast(data.message, data.success ? 'success' : (kismi ? 'warning' : 'error'));
                    if (data.surec) {
                        loadHesapList();
                        loadStats();
                    }
                },
                error: function() { showToast('Sunucu hatası oluştu', 'error'); },
                complete: function() {
                    $btn.prop('disabled', false).html('<i class="bi bi-send"></i> Gönder');
                }
            });
        }

        function gondericiGetir(id) {
            showToast('Başlıklar çekiliyor...', 'info');

            $.ajax({
                url: '', method: 'POST', dataType: 'json',
                data: { action: 'gonderici_getir', sms_hesap_id: id },
                success: function(data) {
                    if (data.success && data.data.length > 0) {
                        // Onay bilgisi varsa etikette gösterilir
                        const onay = {};
                        (data.detay || []).forEach(d => { onay[d.ad] = d.onayli; });
                        const onaysizVar = Object.values(onay).some(v => v === false);

                        Swal.fire({
                            title: 'Gönderici Başlığı Seç',
                            html: onaysizVar
                                ? '<small class="text-warning"><i class="bi bi-exclamation-triangle"></i> "Onaysız" başlıklarla gönderim operatörde reddedilir.</small>'
                                : '',
                            input: 'select',
                            inputOptions: data.data.reduce((acc, b) => {
                                acc[b] = b + (onay[b] === false ? ' (Onaysız)' : (onay[b] === true ? ' (Onaylı)' : ''));
                                return acc;
                            }, {}),
                            showCancelButton: true,
                            confirmButtonText: 'Seç',
                            cancelButtonText: 'İptal'
                        }).then(result => {
                            if (result.isConfirmed && result.value) {
                                document.getElementById('sms_hesap_gonderici').value = result.value;
                                showToast('Başlık seçildi', 'success');
                            }
                        });
                    } else {
                        showToast(data.message || 'Başlık bulunamadı', 'warning');
                    }
                },
                error: function() { showToast('Başlıklar alınamadı', 'error'); }
            });
        }

        function toggleStatus(id) {
            $.ajax({
                url: '', method: 'POST', dataType: 'json',
                data: { action: 'toggle_status', sms_hesap_id: id },
                success: function(data) {
                    if (data.success) {
                        showToast(data.message, 'success');
                        loadHesapList();
                        loadStats();
                    } else {
                        showToast(data.message, 'error');
                    }
                },
                error: function() { showToast('İşlem sırasında hata oluştu', 'error'); }
            });
        }

        function deleteHesap(id) {
            confirmAction(
                'Bu SMS hesabını silmek istediğinize emin misiniz?',
                'Bu işlem geri alınamaz!',
                function() {
                    $.ajax({
                        url: '', method: 'POST', dataType: 'json',
                        data: { action: 'delete', sms_hesap_id: id },
                        success: function(data) {
                            if (data.success) {
                                showSuccess('Silindi!', data.message);
                                loadHesapList();
                                loadStats();
                            } else {
                                showError('Hata!', data.message);
                            }
                        },
                        error: function() { showError('Bağlantı Hatası!', 'Sunucuya ulaşılamıyor.'); }
                    });
                }
            );
        }
    </script>
</body>
</html>
