<?php
/**
 * SMS Operatör Paneli (bayi) bağlantısı
 *
 * SMS API'si bayi işlemlerini sunmadığı için panelin kendi web servisleri kullanılır.
 * Bilgiler SmsOperatorPanelleri tablosundadır; şifre ve oturum Sifreleme ile şifreli saklanır.
 * Giriş iki aşamalıdır: girisBaslat() kodu SMS ile ister, kodDogrula() oturumu açar.
 */

require_once __DIR__ . '/../../includes/Sifreleme.php';
require_once __DIR__ . '/TelefonHelper.php';
require_once __DIR__ . '/EvrakSetServis.php';
require_once __DIR__ . '/FirmaAdres.php';
require_once __DIR__ . '/FirmaYetkili.php';

class SmsPanel {

    /** Panelin hesap durum kodları */
    const HESAP_DURUMLARI = [0 => 'Pasif', 1 => 'Test', 2 => 'Onaylı', 3 => 'Borçlu', 4 => 'Duraklatılmış'];
    const HESAP_ONAYLI = 2;

    /** musteriOlarak() süresince kullanılan geçici oturum */
    private static $musteriOturumu = null;

    private static $kilit = null;

    /**
     * Operatörün panel kaydı (yoksa null)
     */
    public static function getir($operatorId) {
        return Database::getInstance()->fetchOne("
            SELECT p.*, CONVERT(VARCHAR(19), p.sms_operator_panel_oturum_tarihi, 120) as oturum_tarihi_metin,
                   o.sms_operator_zaman_asimi
            FROM SmsOperatorPanelleri p
            INNER JOIN SmsOperatorleri o ON o.sms_operator_id = p.sms_operator_panel_operator_id
            WHERE p.sms_operator_panel_operator_id = ? AND p.Durum = 1
        ", [(int)$operatorId]) ?: null;
    }

    /**
     * Panel bilgilerini kaydet. Şifre boşsa mevcut şifre korunur.
     */
    public static function kaydet($operatorId, $adres, $kullaniciAdi, $sifre, $dogrulamaTel, $kullaniciId) {
        $db = Database::getInstance();
        $panel = self::getir($operatorId);
        $simdi = date('Y-m-d H:i:s');

        $data = [
            'sms_operator_panel_adres'         => $adres,
            'sms_operator_panel_kullanici_adi' => $kullaniciAdi,
            'sms_operator_panel_dogrulama_tel' => $dogrulamaTel,
        ];
        if ($sifre !== '') {
            $data['sms_operator_panel_sifre'] = Sifreleme::sifrele($sifre, self::baglam($operatorId, 'sifre'));
        }

        if (!$panel) {
            return (bool)$db->insert('SmsOperatorPanelleri', $data + [
                'sms_operator_panel_operator_id' => (int)$operatorId,
                'OlusturanKullanici'             => $kullaniciId,
                'OlusturmaTarihi'                => $simdi,
            ]);
        }

        // Adres veya kullanıcı değiştiyse eski oturum başka hesaba aittir
        if ($panel['sms_operator_panel_adres'] !== $adres || $panel['sms_operator_panel_kullanici_adi'] !== $kullaniciAdi) {
            $data['sms_operator_panel_oturum'] = null;
            $data['sms_operator_panel_oturum_tarihi'] = null;
        }

        $data['GuncelleyenKullanici'] = $kullaniciId;
        $data['GuncellemeTarihi'] = $simdi;
        return (bool)$db->update('SmsOperatorPanelleri', $data, ['sms_operator_panel_id' => (int)$panel['sms_operator_panel_id']]);
    }

    /**
     * Giriş yap ve doğrulama kodunu kayıtlı numaraya iste.
     * Otomatik tekrar deneme yapılmaz (hesap kilitlenmesin).
     *
     * @return array ['success', 'message', 'asama' => 'bagli'|'kod'|'numara', 'numaralar', 'sure']
     */
    public static function girisBaslat($panel) {
        if (empty($panel['sms_operator_panel_kullanici_adi']) || empty($panel['sms_operator_panel_sifre'])) {
            return self::hata('Önce panel kullanıcı adı ve şifresini kaydedin.');
        }

        $sifre = Sifreleme::coz($panel['sms_operator_panel_sifre'], self::baglam($panel['sms_operator_panel_operator_id'], 'sifre'));
        $oturum = ['cerezler' => [], 'xrt' => null, 'asama' => 'giris', 'numaralar' => []];

        $sayfa = self::istek($panel, $oturum, 'GET', '/login');
        if (!$sayfa['success']) {
            return self::hata('Panele ulaşılamadı: ' . $sayfa['message']);
        }

        $giris = self::istek($panel, $oturum, 'POST', '/user/login', [
            'username'     => $panel['sms_operator_panel_kullanici_adi'],
            'password'     => $sifre,
            'captcha'      => null,
            'rememberMe'   => null,
            'selectNumber' => null,
        ]);
        if (!$giris['success']) {
            return self::hata('Panel girişi reddetti: ' . $giris['message']);
        }

        $tfa = $giris['data']['tfa'] ?? [];
        if (!empty($tfa['state'])) {
            return self::oturumuTamamla($panel, $oturum);
        }

        $oturum['asama'] = 'numara';
        foreach ($tfa['list'] ?? [] as $n) {
            if (!empty($n['id'])) {
                $oturum['numaralar'][] = ['id' => (string)$n['id'], 'gsm' => (string)($n['gsm'] ?? '')];
            }
        }
        if (!$oturum['numaralar']) {
            return self::hata('Panelde doğrulama kodu gönderilecek numara bulunamadı.');
        }

        // Panel numaranın yalnız son hanelerini gösterir; tek eşleşme yoksa seçim kullanıcıya bırakılır
        $tel = (string)$panel['sms_operator_panel_dogrulama_tel'];
        $eslesen = array_values(array_filter($oturum['numaralar'], function ($n) use ($tel) {
            return preg_match('/(\d+)\s*$/', $n['gsm'], $m)
                && substr($tel, -min(strlen($tel), strlen($m[1]))) === substr($m[1], -min(strlen($tel), strlen($m[1])))
                && $tel !== '';
        }));

        self::oturumYaz($panel, $oturum);

        if (count($eslesen) === 1) {
            return self::kodIste($panel, $eslesen[0]['id'], $oturum);
        }

        return [
            'success'   => true,
            'asama'     => 'numara',
            'numaralar' => $oturum['numaralar'],
            'message'   => 'Kayıtlı numara panelde tek olarak eşleşmedi, kodun gideceği numarayı seçin.',
        ];
    }

    /**
     * Doğrulama kodunu seçilen numaraya gönder
     */
    public static function kodIste($panel, $numaraId, $oturum = null) {
        $oturum = $oturum ?: self::oturumOku($panel);
        if (!$oturum || !in_array($numaraId, array_column($oturum['numaralar'] ?? [], 'id'), true)) {
            return self::hata('Giriş adımı bulunamadı, yeniden bağlanın.');
        }

        $sonuc = self::istek($panel, $oturum, 'GET', '/user/get-tfa-code?' . http_build_query(['id' => $numaraId]));
        if (!$sonuc['success'] || empty($sonuc['data']['status'])) {
            return self::hata('Doğrulama kodu istenemedi: ' . $sonuc['message']);
        }

        $oturum['asama'] = 'kod';
        $oturum['numara_id'] = $numaraId;
        self::oturumYaz($panel, $oturum);

        $gsm = array_column($oturum['numaralar'], 'gsm', 'id')[$numaraId];
        return [
            'success' => true,
            'asama'   => 'kod',
            'sure'    => (int)($sonuc['data']['duration'] ?? 0),
            'message' => 'Doğrulama kodu gönderildi: ' . $gsm,
        ];
    }

    /**
     * SMS ile gelen kodu doğrula ve oturumu aç
     */
    public static function kodDogrula($panel, $kod) {
        $oturum = self::oturumOku($panel);
        if (!$oturum || ($oturum['asama'] ?? '') !== 'kod') {
            return self::hata('Bekleyen doğrulama yok, yeniden bağlanın.');
        }

        $sonuc = self::istek($panel, $oturum, 'POST', '/user/validate-tfa-code', [
            'id'   => $oturum['numara_id'],
            'code' => $kod,
        ]);
        if (!$sonuc['success']) {
            return self::hata('Kod doğrulanamadı: ' . $sonuc['message']);
        }

        return self::oturumuTamamla($panel, $oturum);
    }

    /**
     * Kayıtlı oturum panelde hâlâ geçerli mi
     *
     * @return array ['bagli' => bool, 'message' => string]
     */
    public static function durum($panel) {
        if (!self::kilitle(LOCK_SH)) {
            return ['bagli' => false, 'message' => 'Panelde başka bir işlem sürüyor, biraz sonra yenileyin'];
        }
        $oturum = self::oturumOku($panel);
        if (!$oturum || ($oturum['asama'] ?? '') !== 'bagli') {
            return ['bagli' => false, 'message' => 'Bağlı değil'];
        }

        $sonuc = self::istek($panel, $oturum, 'GET', '/');
        if ($sonuc['http_kod'] === 0) {
            return ['bagli' => false, 'message' => 'Panele ulaşılamadı: ' . $sonuc['message']];
        }

        $xrt = self::xrtBul($sonuc['ham']);
        if ($xrt === null) {
            return ['bagli' => false, 'message' => 'Oturum sona ermiş, yeniden bağlanın'];
        }

        $oturum['xrt'] = $xrt;
        self::oturumYaz($panel, $oturum);
        return ['bagli' => true, 'message' => 'Bağlı'];
    }

    /**
     * Açık oturumla panel servisini çağır
     */
    public static function servis($panel, $metot, $yol, $veri = null) {
        if ($metot === 'GET' && $veri) {
            $yol .= '?' . http_build_query($veri);
            $veri = null;
        }
        if (self::$musteriOturumu !== null) {
            $sonuc = self::istek($panel, self::$musteriOturumu, $metot, $yol, $veri);
            unset($sonuc['ham']);
            return $sonuc;
        }

        if (!self::kilitle(LOCK_SH)) {
            return self::hata('Panelde başka bir işlem sürüyor, biraz sonra tekrar deneyin.') + ['http_kod' => 429, 'data' => null];
        }
        $oturum = self::oturumOku($panel);
        if (!$oturum || ($oturum['asama'] ?? '') !== 'bagli') {
            self::kilitle(LOCK_UN);
            return self::hata('Panel oturumu açık değil.') + ['http_kod' => 0, 'data' => null, 'oturum_kapali' => true];
        }
        $sonuc = self::istek($panel, $oturum, $metot, $yol, $veri);
        self::kilitle(LOCK_UN);
        unset($sonuc['ham']);
        return $sonuc;
    }

    /**
     * Müşteri hesabına geçip işlemi onun oturumunda çalıştır, bitince bayi hesabına dön.
     *
     * Panel sözleşme bilgisini yalnız müşteri oturumunda kaydediyor, evrak ve gönderici başlığını da yalnız
     * orada doğru listeliyor. Oturum tek olduğu için bu sürede başka panel işlemi bekletilir.
     *
     * @param callable $islem servis() çağrıları müşteri oturumuyla gider; ['success' => bool, ...] döner
     */
    public static function musteriOlarak($panel, $uuid, $kullaniciAdi, callable $islem) {
        ignore_user_abort(true);
        set_time_limit(600);

        if (!self::kilitle(LOCK_EX)) {
            return self::hata('Panelde başka bir işlem sürüyor, biraz sonra tekrar deneyin.') + ['http_kod' => 429];
        }
        $oturum = self::oturumOku($panel);
        if (!$oturum || ($oturum['asama'] ?? '') !== 'bagli') {
            self::kilitle(LOCK_UN);
            return self::hata('Panel oturumu açık değil.') + ['http_kod' => 401, 'oturum_kapali' => true];
        }
        // İşlem yarıda kesilirse kayıtlı oturum müşteri hesabında kalmış olabilir; dönülene dek geçersiz yazılır
        self::oturumYaz($panel, ['asama' => 'musteri'] + $oturum);

        try {
            $gecis = self::istek($panel, $oturum, 'POST', '/user/connect', ['username' => $kullaniciAdi]);
            if (!$gecis['success']) {
                return self::hata('Panelde müşteri hesabına geçilemedi: ' . $gecis['message']) + ['http_kod' => 400];
            }
            if (self::oturumSahibi($panel, $oturum, $uuid) !== $kullaniciAdi) {
                return self::hata('Panelde açılan hesap doğrulanamadı, işlem yapılmadı.') + ['http_kod' => 400];
            }

            self::$musteriOturumu = $oturum;
            return $islem();
        } finally {
            $oturum = self::$musteriOturumu ?? $oturum;
            self::$musteriOturumu = null;
            self::istek($panel, $oturum, 'GET', '/user/disconnect');
            // Bayi hesabına dönüldüğü görülmeden oturum kullanılmaz; yeniden bağlanmak gerekir
            $bayi = self::oturumSahibi($panel, $oturum, $uuid) === $panel['sms_operator_panel_kullanici_adi'];
            $oturum['asama'] = $bayi ? 'bagli' : 'giris';
            self::oturumYaz($panel, $oturum, $oturum['asama'] === 'bagli' ? ($panel['oturum_tarihi_metin'] ?? null) : null);
            self::kilitle(LOCK_UN);
        }
    }

    /** Oturumun o anki hesabının kullanıcı adı (okunamazsa null); istek anahtarını da yeniler */
    private static function oturumSahibi($panel, array &$oturum, $uuid) {
        $html = self::istek($panel, $oturum, 'GET', '/user/print-contract?' . http_build_query(['uuid' => $uuid]))['ham'];
        $xrt = self::xrtBul($html);
        if ($xrt === null || !preg_match('/ng-data-sensitive-info="([^"]*)"/', $html, $m)) {
            return null;
        }
        $oturum['xrt'] = $xrt;
        return json_decode(html_entity_decode($m[1], ENT_QUOTES), true)['username'] ?? null;
    }

    /** musteriOlarak() içinde panel sayfasının ham içeriği; büyük dosyada $zamanAsimi (sn) verilir */
    public static function sayfa($panel, $yol, $zamanAsimi = 0) {
        $panel['sms_operator_zaman_asimi'] = max((int)$panel['sms_operator_zaman_asimi'], $zamanAsimi);
        $sonuc = self::$musteriOturumu !== null ? self::istek($panel, self::$musteriOturumu, 'GET', $yol) : null;
        return $sonuc && $sonuc['http_kod'] === 200 ? $sonuc['ham'] : '';
    }

    /** Oturum kullanan istekler, müşteri hesabına geçildiği sürece bekler (en fazla 60 sn) */
    private static function kilitle($tur) {
        self::$kilit = self::$kilit ?: fopen(sys_get_temp_dir() . '/kvkkizin-sms-panel.lock', 'c');
        if ($tur === LOCK_UN) {
            return flock(self::$kilit, LOCK_UN);
        }
        for ($i = 0; $i < 240; $i++) {
            if (flock(self::$kilit, $tur | LOCK_NB)) {
                return true;
            }
            usleep(250000);
        }
        return false;
    }

    /**
     * Müşteri hesabını kullanıcı adıyla (birebir) bul
     */
    private static function hesapBul($panel, $kullaniciAdi) {
        // Panel uzun arama metnini reddediyor (ERR_INVALID_PARAM); kısa metinle aranıp birebir karşılaştırılır
        $liste = self::servis($panel, 'GET', '/user/list', [
            'keyword' => mb_substr($kullaniciAdi, 0, 20, 'UTF-8'), 'status' => '', 'pageIndex' => 0, 'pageSize' => 50,
        ]);
        if (!$liste['success']) {
            // oturum_kapali: çağıran sayfa kod penceresini açıp yeniden bağlanabilir
            if ($liste['http_kod'] === 401 || !empty($liste['oturum_kapali'])) {
                return self::hata('Panel oturumu sona ermiş. SMS Operatör Yönetimi sayfasından yeniden bağlanın.') + ['oturum_kapali' => true];
            }
            return self::hata('Panelde arama yapılamadı: ' . $liste['message']);
        }

        $kayit = null;
        foreach ($liste['data']['list'] ?? [] as $k) {
            if (($k['username'] ?? '') === $kullaniciAdi) {
                $kayit = $k;
                break;
            }
        }
        if (!$kayit) {
            return self::hata("'$kullaniciAdi' panelde listelenmiyor. Hesap askıya alınmış olabilir, operatöre mail atıp durumunu sorun.");
        }

        return ['success' => true, 'message' => '', 'kayit' => $kayit];
    }

    /**
     * Müşterinin paneldeki sözleşme bilgileri (firma ve yetkili). Yalnız okuma yapar.
     */
    public static function firmaBilgi($panel, $kullaniciAdi) {
        $bulunan = self::hesapBul($panel, $kullaniciAdi);
        if (!$bulunan['success']) {
            return $bulunan;
        }
        $detay = self::servis($panel, 'GET', '/user/get', ['uuid' => $bulunan['kayit']['uuid']]);
        if (!$detay['success'] || !is_array($detay['data'] ?? null)) {
            return self::hata('Müşteri bilgileri okunamadı: ' . $detay['message']);
        }

        $h = $detay['data'];
        $s = $h['contractInfo'] ?? [];
        $al = function (...$degerler) {
            foreach ($degerler as $d) {
                if (is_scalar($d) && trim((string)$d) !== '') {
                    return trim((string)$d);
                }
            }
            return '';
        };

        return ['success' => true, 'message' => '', 'firma' => [
            'unvan'           => $al($s['businessTitle'] ?? null, $h['title'] ?? null),
            'adres'           => $al($s['address'] ?? null),
            'il'              => $al($s['businessCity'] ?? null, $s['addressCity'] ?? null),
            'ilce'            => $al($s['businessTown'] ?? null),
            'adres_parcalari' => [
                'firma_adres_mahalle'     => $al($s['businessNeighborhood'] ?? null),
                'firma_adres_cadde_sokak' => $al($s['businessStreet'] ?? null),
                'firma_adres_dis_kapi_no' => $al($s['businessOutdoorNr'] ?? null),
                'firma_adres_ic_kapi_no'  => $al($s['businessIndoorNr'] ?? null),
                'firma_adres_posta_kodu'  => $al($s['businessZipcode'] ?? null),
                'firma_adres_adres_kodu'  => $al($s['businessAddressCode'] ?? null),
            ],
            'telefon'         => $al($s['phone1'] ?? null, $h['gsm'] ?? null),
            'email'           => $al($s['email'] ?? null, $h['email'] ?? null),
            'vergi_no'        => $al($s['taxNr'] ?? null),
            'yetkili_ad'      => trim($al($s['authorizedPersonFirstName'] ?? null) . ' ' . $al($s['authorizedPersonLastName'] ?? null)),
            'yetkili_tc'      => $al($s['authorizedPersonIdentityNr'] ?? null),
            'yetkili_telefon' => $al($s['authorizedPersonPhone'] ?? null),
            'yetkili'         => [
                'ad'    => $al($s['authorizedPersonFirstName'] ?? null),
                'soyad' => $al($s['authorizedPersonLastName'] ?? null),
                'seri'  => $al($s['identitySerialNr'] ?? null),
                'dogum' => substr($al($s['birthDate'] ?? null), 0, 10),
                'baba'  => $al($s['fatherName'] ?? null),
                'ana'   => $al($s['motherName'] ?? null),
            ],
        ]];
    }

    /**
     * Paneldeki sözleşme bilgilerinin firma kartına yazılabilir hali: ['success', 'message', 'kart' => [...]]
     * Geçersiz değer boş döner. vkn_firma: VKN/TC başka firmada kayıtlıysa o firmanın adı.
     */
    public static function firmaKarti($panel, $kullaniciAdi, $haricFirmaId = 0) {
        $sonuc = self::firmaBilgi($panel, $kullaniciAdi);
        if (!$sonuc['success']) {
            return $sonuc;
        }
        $p = $sonuc['firma'];
        $db = Database::getInstance();

        $ilId = $ilAdi = null;
        $il = self::adNormal($p['il']);
        foreach ($il !== '' ? EvrakSetServis::iller($db) : [] as $i) {
            $ad = self::adNormal($i['il_adi']);
            // Tanımda kısa yazılan iller de eşleşir (AFYON / AFYONKARAHİSAR)
            if ($ad === $il || (mb_strlen($ad) >= 5 && mb_strpos($il, $ad) === 0)) {
                $ilId = (int)$i['il_id'];
                $ilAdi = $i['il_adi'];
                break;
            }
        }
        $ilce = null;
        foreach ($ilId && $p['ilce'] !== '' ? FirmaAdres::ilceler($db, $ilId) : [] as $i) {
            if (self::adNormal($i['ilce_adi']) === self::adNormal($p['ilce'])) {
                $ilce = $i;
                break;
            }
        }
        $parcalar = ['firma_adres_ilce_id' => $ilce ? (int)$ilce['ilce_id'] : null];
        foreach (FirmaAdres::ALANLAR as $kolon => [, $uzunluk]) {
            $parcalar[$kolon] = mb_substr($p['adres_parcalari'][$kolon], 0, $uzunluk);
        }
        if (!preg_match(FirmaAdres::POSTA_KODU_DESENI, $parcalar['firma_adres_posta_kodu'])) {
            $parcalar['firma_adres_posta_kodu'] = '';
        }
        if (!preg_match(FirmaAdres::ADRES_KODU_DESENI, $parcalar['firma_adres_adres_kodu'])) {
            $parcalar['firma_adres_adres_kodu'] = '';
        }

        $tc = preg_match('/^[1-9]\d{10}$/', $p['yetkili_tc']) ? $p['yetkili_tc'] : '';
        $vkn = preg_match('/^\d{10,11}$/', $p['vergi_no']) ? $p['vergi_no'] : $tc;
        $vknFirma = $vkn !== ''
            ? $db->fetchOne("SELECT TOP 1 firma_adi FROM dbo.Firmalar WHERE firma_vkn_tc = ? AND firma_id <> ?", [$vkn, (int)$haricFirmaId])
            : null;

        // Firma telefonu sabit hat da olabilir; başında 0 ile 11 hane yazılır
        $telefon = substr(preg_replace('/\D/', '', $p['telefon']), -10);

        // Panele gönderirken yetkili telefonuna firma telefonu yazılır; aynıysa kişinin numarası sayılmaz
        $yetkiliTelefon = telefonNormalizeEtGuvenli($p['yetkili_telefon']) ?: '';
        $yetkili = ['tc' => $tc, 'telefon' => substr($yetkiliTelefon, -10) !== $telefon ? $yetkiliTelefon : ''];
        foreach ($p['yetkili'] as $alan => $deger) {
            $yetkili[$alan] = mb_substr($deger, 0, FirmaYetkili::ALANLAR[$alan][2]);
        }
        if (!FirmaYetkili::dogumGecerli($yetkili['dogum'])) {
            $yetkili['dogum'] = '';
        }

        return ['success' => true, 'message' => '', 'kart' => [
            'unvan'           => $p['unvan'],
            'adres'           => $p['adres'],
            'il_id'           => $ilId,
            'il_adi'          => $ilAdi,
            'ilce_adi'        => $ilce['ilce_adi'] ?? null,
            'adres_parcalari' => $parcalar,
            'telefon'         => preg_match('/^[2-5]\d{9}$/', $telefon) ? '0' . $telefon : '',
            'email'           => filter_var($p['email'], FILTER_VALIDATE_EMAIL) ? mb_strtolower($p['email']) : '',
            'vkn'             => $vkn,
            'vkn_firma'       => $vknFirma ? trim($vknFirma['firma_adi']) : null,
            'yetkili_ad'      => $p['yetkili_ad'],
            'yetkili_tc'      => $tc,
            'yetkili_telefon' => $yetkiliTelefon,
            'yetkili'         => $yetkili,
        ]];
    }

    /** Ad karşılaştırması için: Türkçe büyük harf, yalnız harf/rakam, tek boşluk */
    public static function adNormal($ad) {
        $ad = mb_strtoupper(str_replace(['i', 'ı'], ['İ', 'I'], trim((string)$ad)), 'UTF-8');
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $ad));
    }

    /**
     * Müşteri hesabını kullanıcı adıyla (birebir) bul; bakiye, borç ve bayi kredisini oku
     *
     * @return array ['success', 'message', 'hesap' => [...]]
     */
    public static function hesapBilgi($panel, $kullaniciAdi) {
        $bulunan = self::hesapBul($panel, $kullaniciAdi);
        if (!$bulunan['success']) {
            return $bulunan;
        }
        $kayit = $bulunan['kayit'];

        // Kredi bayi hesabından düşer; bayi, müşterinin üst hesapları arasından bulunur
        $bayiKredi = null;
        foreach ($kayit['hierarchy'] ?? [] as $ust) {
            if (($ust['username'] ?? '') === $panel['sms_operator_panel_kullanici_adi']) {
                $bayi = self::servis($panel, 'GET', '/user/get', ['uuid' => $ust['uuid']]);
                $bayiKredi = $bayi['data']['credit'] ?? null;
                break;
            }
        }

        $detay = self::servis($panel, 'GET', '/user/get', ['uuid' => $kayit['uuid']]);
        $borc = self::servis($panel, 'GET', '/user/get-debit', ['uuid' => $kayit['uuid']]);
        if (!$detay['success'] || !isset($detay['data']['credit'])) {
            return self::hata('Müşteri bakiyesi okunamadı: ' . $detay['message']);
        }

        return ['success' => true, 'message' => '', 'hesap' => [
            'uuid'          => $kayit['uuid'],
            'kullanici_adi' => $kayit['username'],
            'unvan'         => $kayit['title'] ?: trim(($kayit['firstName'] ?? '') . ' ' . ($kayit['lastName'] ?? '')),
            'durum'         => (int)$kayit['status'],
            'durum_adi'     => self::HESAP_DURUMLARI[(int)$kayit['status']] ?? 'Bilinmiyor',
            'kredi'         => $detay['data']['credit'],
            'borc'          => $borc['success'] ? (float)($borc['data']['total'] ?? 0) : null,
            'bayi_kredi'    => $bayiKredi,
        ]];
    }

    /**
     * Yüklenecek miktarın panelde hesaplanan ücreti (TL)
     */
    public static function krediFiyat($panel, $uuid, $miktar) {
        $sonuc = self::servis($panel, 'GET', '/user/get-credit-price', ['uuid' => $uuid, 'amount' => (int)$miktar]);
        return $sonuc['success'] && isset($sonuc['data']['price']) ? (float)$sonuc['data']['price'] : null;
    }

    /**
     * Müşteriye kredi yükle. Tek istek atılır, hata veya zaman aşımında tekrar denenmez.
     */
    public static function krediYukle($panel, $uuid, $miktar, $tahsilEdildi, $aciklama) {
        return self::servis($panel, 'POST', '/credit-trxn/create', [
            'uuid'        => null,
            'type'        => 1,                       // kredi artırma
            'userUUID'    => $uuid,
            'description' => $aciklama,
            'status'      => $tahsilEdildi ? 1 : 0,   // 0: müşteriye borç yazılır
            'amount'      => (int)$miktar,
            'code'        => null,
            'details'     => ['proxy' => true],       // panelin kredi artırmadaki varsayılanı
        ]);
    }

    /**
     * Müşterinin paneldeki sözleşme kaydı (tüm alanlar). Yalnız okuma yapar.
     * Müşteri oturumunda hesap araması yapılamaz, uuid verilir.
     *
     * @return array ['success', 'message', 'uuid', 'sozlesme' => [...]]
     */
    public static function sozlesmeOku($panel, $kullaniciAdi, $uuid = null) {
        if ($uuid === null) {
            $bulunan = self::hesapBul($panel, $kullaniciAdi);
            if (!$bulunan['success']) {
                return $bulunan;
            }
            $uuid = $bulunan['kayit']['uuid'];
        }
        $detay = self::servis($panel, 'GET', '/user/get', ['uuid' => $uuid]);
        if (!$detay['success'] || !is_array($detay['data'] ?? null)) {
            return self::hata('Sözleşme bilgileri okunamadı: ' . $detay['message']);
        }
        return ['success' => true, 'message' => '', 'uuid' => $uuid, 'sozlesme' => $detay['data']['contractInfo'] ?? []];
    }

    /**
     * Panelin kabul ettiği il => ilçeler listesi (panelin arayüz dosyasından); okunamazsa boş döner
     */
    public static function ilceler($panel) {
        $oturum = self::oturumOku($panel) ?: ['cerezler' => []];
        $js = self::istek($panel, $oturum, 'GET', '/js/ng-app/app.js')['ham'];
        if (!preg_match('/TURKEY_TOWNS\s*=\s*(\{.*?\n\s*\})/s', $js, $m)) {
            return [];
        }
        return json_decode(preg_replace('/,(\s*[\]}])/', '$1', $m[1]), true) ?: [];
    }

    /**
     * Sözleşme bilgilerini panele yaz. Tek istek atılır, hatada tekrar denenmez.
     * Bayi oturumunda panel başarılı deyip kaydetmez, musteriOlarak() içinde çağrılır.
     */
    public static function sozlesmeYaz($panel, $uuid, array $sozlesme) {
        return self::servis($panel, 'POST', '/user/update-contract', ['uuid' => $uuid] + $sozlesme);
    }

    /**
     * Müşteriye evrak yükle (panel her evrak tipinde tek dosya tutar)
     */
    public static function evrakYukle($panel, $uuid, $tip, $icerik, $mime, $dosyaAdi) {
        return self::servis($panel, 'POST', '/asset/save', [
            'doc'      => new CURLStringFile($icerik, $dosyaAdi, $mime),
            'type'     => (string)(int)$tip,
            'userUUID' => $uuid,
        ]);
    }

    /**
     * Müşterinin panelde yüklü evraklarının tipleri. Bayi oturumunda hep boş döner, musteriOlarak() içinde çağrılır.
     */
    public static function evrakTipleri($panel, $uuid) {
        $liste = self::servis($panel, 'GET', '/asset/list', ['userUUID' => $uuid]);
        return array_map('intval', array_column($liste['data'] ?? [], 'type'));
    }

    /**
     * Sözleşmeyi operatör onayına gönder; panelde bilgiler ve evraklar kilitlenir
     */
    public static function onayaGonder($panel, $uuid) {
        return self::servis($panel, 'POST', '/user/update-contract-status', ['status' => 2, 'uuid' => $uuid]);
    }

    /**
     * Girişten sonra ana sayfadan istek anahtarını al ve oturumu kaydet
     */
    private static function oturumuTamamla($panel, $oturum) {
        $sonuc = self::istek($panel, $oturum, 'GET', '/');
        $xrt = self::xrtBul($sonuc['ham']);
        if ($xrt === null) {
            return self::hata('Giriş yapıldı ancak panel oturumu açılamadı.');
        }

        self::oturumYaz($panel, ['cerezler' => $oturum['cerezler'], 'xrt' => $xrt, 'asama' => 'bagli'], date('Y-m-d H:i:s'));
        return ['success' => true, 'asama' => 'bagli', 'message' => 'Panele bağlanıldı'];
    }

    private static function xrtBul($html) {
        return preg_match('/window\.SESSION_XRT\s*=\s*"([^"]+)"/', (string)$html, $m) ? $m[1] : null;
    }

    private static function baglam($operatorId, $alan) {
        return 'sms_panel_' . $alan . ':' . (int)$operatorId;
    }

    private static function oturumOku($panel) {
        // Kilit beklenirken oturum değişmiş olabilir, güncel hali okunur
        $kayit = Database::getInstance()->fetchOne("
            SELECT sms_operator_panel_oturum FROM SmsOperatorPanelleri WHERE sms_operator_panel_id = ?
        ", [(int)$panel['sms_operator_panel_id']]);
        if (empty($kayit['sms_operator_panel_oturum'])) {
            return null;
        }
        $json = Sifreleme::coz($kayit['sms_operator_panel_oturum'], self::baglam($panel['sms_operator_panel_operator_id'], 'oturum'));
        return json_decode($json, true) ?: null;
    }

    /**
     * $acilis verilirse oturumun açıldığı an da yazılır; giriş aşamasında tarih boşaltılır
     */
    private static function oturumYaz($panel, array $oturum, $acilis = null) {
        $data = [
            'sms_operator_panel_oturum' => Sifreleme::sifrele(
                json_encode($oturum, JSON_UNESCAPED_UNICODE),
                self::baglam($panel['sms_operator_panel_operator_id'], 'oturum')
            ),
        ];
        if ($acilis !== null) {
            $data['sms_operator_panel_oturum_tarihi'] = $acilis;
        } elseif ($oturum['asama'] !== 'bagli') {
            $data['sms_operator_panel_oturum_tarihi'] = null;
        }
        Database::getInstance()->update('SmsOperatorPanelleri', $data, ['sms_operator_panel_id' => (int)$panel['sms_operator_panel_id']]);
    }

    private static function hata($mesaj) {
        return ['success' => false, 'message' => $mesaj];
    }

    /**
     * Panele istek at; dönen çerezler $oturum içinde güncellenir
     */
    private static function istek($panel, array &$oturum, $metot, $yol, $govde = null) {
        $cerezler = [];
        foreach ($oturum['cerezler'] as $ad => $deger) {
            $cerezler[] = $ad . '=' . $deger;
        }

        $basliklar = ['Accept: application/json, text/html'];
        if (!empty($oturum['xrt'])) {
            $basliklar[] = 'session-xrt: ' . $oturum['xrt'];
        }

        $ch = curl_init(rtrim($panel['sms_operator_panel_adres'], '/') . $yol);
        $ayarlar = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $metot,
            CURLOPT_TIMEOUT        => (int)($panel['sms_operator_zaman_asimi'] ?: 30),
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_OPTIONS    => CURLSSLOPT_NATIVE_CA,
            CURLOPT_USERAGENT      => 'OrnekYazilim-SmsPanel/1.0',
            CURLOPT_HEADERFUNCTION => function ($ch, $satir) use (&$oturum) {
                if (preg_match('/^set-cookie:\s*([^=;\s]+)=([^;\r\n]*)/i', $satir, $m)) {
                    $oturum['cerezler'][$m[1]] = $m[2];
                }
                return strlen($satir);
            },
        ];
        if ($cerezler) {
            $ayarlar[CURLOPT_COOKIE] = implode('; ', $cerezler);
        }
        if ($govde !== null) {
            // Dosya içeren istek multipart gider, başlığını cURL yazar
            if (array_filter($govde, 'is_object')) {
                $ayarlar[CURLOPT_POSTFIELDS] = $govde;
            } else {
                $basliklar[] = 'Content-Type: application/json';
                $ayarlar[CURLOPT_POSTFIELDS] = json_encode($govde, JSON_UNESCAPED_UNICODE);
            }
        }
        $ayarlar[CURLOPT_HTTPHEADER] = $basliklar;
        curl_setopt_array($ch, $ayarlar);

        $ham = curl_exec($ch);
        $httpKod = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $baglantiHatasi = curl_error($ch);
        curl_close($ch);

        if ($ham === false) {
            return ['success' => false, 'http_kod' => 0, 'data' => null, 'ham' => '', 'message' => $baglantiHatasi];
        }

        $json = json_decode($ham, true);
        $err = is_array($json) ? ($json['err'] ?? null) : null;
        $basarili = $httpKod >= 200 && $httpKod < 300 && !$err;

        return [
            'success'  => $basarili,
            'http_kod' => $httpKod,
            'data'     => is_array($json) ? ($json['data'] ?? null) : null,
            'ham'      => $ham,
            'message'  => $basarili ? 'İstek başarılı' : self::hataMetni($panel, $err, $httpKod),
        ];
    }

    /**
     * Hata kodunun Türkçe açıklaması SmsOperatorHatalari tablosundan; tanımsızsa kodun kendisi
     */
    private static function hataMetni($panel, $err, $httpKod) {
        $kod = is_array($err) ? (string)($err['code'] ?? $err['message'] ?? '') : (string)$err;
        if ($kod === '') {
            return 'HTTP ' . $httpKod . ' yanıtı alındı';
        }

        $tanim = Database::getInstance()->fetchOne("
            SELECT TOP 1 sms_operator_hata_aciklama
            FROM SmsOperatorHatalari
            WHERE Durum = 1 AND sms_operator_hata_kod = ?
              AND (sms_operator_hata_operator_id = ? OR sms_operator_hata_operator_id IS NULL)
            ORDER BY CASE WHEN sms_operator_hata_operator_id IS NULL THEN 1 ELSE 0 END
        ", [mb_substr($kod, 0, 100, 'UTF-8'), (int)$panel['sms_operator_panel_operator_id']]);

        return $tanim ? $kod . ' - ' . $tanim['sms_operator_hata_aciklama'] : mb_substr($kod, 0, 200, 'UTF-8');
    }
}
