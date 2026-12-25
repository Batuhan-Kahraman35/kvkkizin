<?php
/**
 * SMS aktivasyonunda sözleşme bilgilerini ve evrakları operatör paneline gönderme
 *
 * Boş alanlar firma kartından ve firmanın imza yetkilisinden (FirmaYetkili) önerilir; pencerede yazılanlar yalnız panele gider.
 * Zorunlu alanlar ve uzunluklar panelin kendi sözleşme formundan alınmıştır.
 */

require_once __DIR__ . '/SmsPanel.php';
require_once __DIR__ . '/BelgeHelper.php';
require_once __DIR__ . '/FirmaYetkili.php';

class SmsPanelGonderim {

    /** Panelin sözleşme durum kodları */
    const SOZLESME_DURUMLARI = [0 => 'Bekliyor', 1 => 'Dolduruldu', 2 => 'Onaya gönderildi', 3 => 'Onaylandı'];
    const SOZLESME_DOLDURULDU = 1;
    const SOZLESME_ONAYDA = 2;

    /** Panelin müşteri tipi kodları */
    const MUSTERI_TIPLERI = [
        'T-SIRKET' => 'Tüzel kişi - Şirket',
        'G-SIRKET' => 'Gerçek kişi - Şahıs işletmesi',
        'T-KAMU'   => 'Tüzel kişi - Oda / Kamu kurumu',
    ];

    /** kvkkizin belge tipi kodu => panelin evrak tipi */
    const EVRAK_TIPLERI = [
        'SOZLESME' => 2, 'KİMLİK' => 3, 'VERGI' => 4, 'YERLESIM' => 5,
        'IMZA' => 6, 'KARAR_DEFTERI' => 7, 'SMS_KARARI' => 8,
    ];
    const EVRAK_MAX_BAYT = 20971520;

    /** Panel alanı => [etiket, bölüm, en fazla uzunluk, kolon genişliği] */
    const ALANLAR = [
        'customerType'              => ['Müşteri Tipi', 'Firma', 10, 4],
        'businessTitle'             => ['Unvan', 'Firma', 100, 8],
        'taxOffice'                 => ['Vergi Dairesi', 'Firma', 50, 4],
        'taxNr'                     => ['Vergi No', 'Firma', 20, 4],
        'phone1'                    => ['Telefon', 'Firma', 15, 4],
        'email'                     => ['E-posta', 'Firma', 250, 12],
        'businessCity'              => ['İl', 'Adres', 50, 4],
        'businessTown'              => ['İlçe', 'Adres', 50, 4],
        'businessNeighborhood'      => ['Mahalle', 'Adres', 50, 4],
        'businessStreet'            => ['Cadde / Sokak', 'Adres', 50, 6],
        'businessOutdoorNr'         => ['Dış Kapı No', 'Adres', 10, 3],
        'businessIndoorNr'          => ['İç Kapı No', 'Adres', 10, 3],
        'businessZipcode'           => ['Posta Kodu', 'Adres', 5, 4],
        'businessAddressCode'       => ['Adres Kodu (10 hane veya konum)', 'Adres', 20, 8],
        'authorizedPersonFirstName' => ['Ad', 'Yetkili', 50, 6],
        'authorizedPersonLastName'  => ['Soyad', 'Yetkili', 50, 6],
        'authorizedPersonIdentityNr' => ['TC Kimlik No', 'Yetkili', 11, 4],
        'identitySerialNr'          => ['Kimlik Seri No', 'Yetkili', 10, 4],
        'birthDate'                 => ['Doğum Tarihi', 'Yetkili', 10, 4],
        'fatherName'                => ['Baba Adı', 'Yetkili', 50, 6],
        'motherName'                => ['Ana Adı', 'Yetkili', 50, 6],
    ];

    /**
     * Pencerede gösterilecek veriler: panelde dolu olan panelden, boş olan kvkkizin'den. Yalnız okuma yapar.
     *
     * @param array $firma Firmalar satırı + il_adi, ilce_adi, firma_tur_kod ve Firma_Adresleri alanları
     */
    public static function hazirla($db, $panel, $kullaniciAdi, $firma) {
        $okunan = SmsPanel::sozlesmeOku($panel, $kullaniciAdi);
        if (!$okunan['success']) {
            return $okunan;
        }
        $ilceler = SmsPanel::ilceler($panel);
        if (!$ilceler) {
            return ['success' => false, 'message' => 'Panelin il ve ilçe listesi okunamadı, biraz sonra tekrar deneyin.'];
        }

        $evraklar = self::evraklar($db, $firma['firma_id']);
        $s = $okunan['sozlesme'];
        $yetkililer = FirmaYetkili::liste($db, $firma['firma_id']);
        $imza = FirmaYetkili::imza($yetkililer, $firma['firma_yetkili_kullanici_id']);
        $oneri = self::oneriler($firma, $ilceler, $imza);
        $degerler = [];
        $panelden = [];
        // Panelde başka il veya ilçe kayıtlıysa karttaki adres önerilmez, iki adres karışmasın
        foreach (['businessCity', 'businessTown'] as $alan) {
            $deger = trim((string)($s[$alan] ?? ''));
            if ($deger !== '' && $deger !== $oneri[$alan]) {
                $oneri = array_diff_key($oneri, array_filter(self::ALANLAR, fn($t) => $t[1] === 'Adres'));
                break;
            }
        }
        // Panelde başka biri kayıtlıysa imza yetkilisinin bilgileri önerilmez, iki kişi karışmasın
        $yetkiliUyari = '';
        if (!$imza) {
            $yetkiliUyari = array_filter($yetkililer, fn($y) => (int)$y['durum'] === 1)
                ? 'Birden fazla aktif yetkili var, Firma Düzenle\'den imza yetkilisini seçin.'
                : 'Firmada aktif yetkili personel yok, Firma Düzenle\'den ekleyin.';
        } elseif (!self::ayniKisi($s, $imza)) {
            $oneri = array_diff_key($oneri, array_filter(self::ALANLAR, fn($t) => $t[1] === 'Yetkili'));
            $yetkiliUyari = "Paneldeki yetkili, imza yetkilisinden ({$imza['ad']} {$imza['soyad']}) farklı; yetkili bilgileri bizden doldurulmadı.";
        }
        foreach (self::ALANLAR as $alan => $tanim) {
            $deger = is_scalar($s[$alan] ?? null) ? trim((string)$s[$alan]) : '';
            if ($alan === 'birthDate') {
                $deger = substr($deger, 0, 10);
            }
            $panelden[$alan] = $deger;
            $degerler[$alan] = $deger !== '' ? $deger : ($oneri[$alan] ?? '');
        }

        return ['success' => true, 'message' => '', 'data' => [
            'kullanici_adi' => $kullaniciAdi,
            'durum'         => (int)($s['status'] ?? 0),
            'durum_adi'     => self::SOZLESME_DURUMLARI[(int)($s['status'] ?? 0)] ?? 'Bilinmiyor',
            'kilitli'       => (int)($s['status'] ?? 0) >= self::SOZLESME_ONAYDA,
            'degerler'      => $degerler,
            'panelden'      => $panelden,
            'ilceler'       => $ilceler,
            'evraklar'      => $evraklar,
            'yetkili_uyari' => $yetkiliUyari,
            'sozlesme_var'  => self::sozlesmeVar($evraklar),
        ]];
    }

    /** Paneldeki yetkili ile imza yetkilisi aynı kişi mi; TC iki tarafta da varsa o belirler, panelde boş olan ad sorun sayılmaz */
    private static function ayniKisi($s, $imza) {
        $tc = trim((string)($s['authorizedPersonIdentityNr'] ?? ''));
        if ($tc !== '' && (string)$imza['tc'] !== '') {
            return $tc === $imza['tc'];
        }
        foreach (['authorizedPersonFirstName' => 'ad', 'authorizedPersonLastName' => 'soyad'] as $alan => $bizde) {
            $deger = SmsPanel::adNormal($s[$alan] ?? '');
            if ($deger !== '' && $deger !== SmsPanel::adNormal($imza[$bizde])) {
                return false;
            }
        }
        return true;
    }

    /**
     * Panelde boş olan alanlar için kvkkizin'deki karşılıklar
     *
     * @param array|null $imza İmza yetkilisi (FirmaYetkili::liste satırı)
     */
    private static function oneriler($firma, $ilceler, $imza) {
        $vkn = preg_replace('/\D/', '', (string)$firma['firma_vkn_tc']);

        $il = '';
        $firmaIl = SmsPanel::adNormal($firma['il_adi'] ?? '');
        foreach ($firmaIl !== '' ? array_keys($ilceler) : [] as $i) {
            // kvkkizin'de kısa yazılan iller de eşleşir (AFYON / AFYONKARAHİSAR)
            if ($i === $firmaIl || (mb_strlen($firmaIl) >= 5 && mb_strpos($i, $firmaIl) === 0)) {
                $il = $i;
                break;
            }
        }
        $ilce = '';
        foreach ($ilceler[$il] ?? [] as $i) {
            if (SmsPanel::adNormal($i) === SmsPanel::adNormal($firma['ilce_adi'] ?? '')) {
                $ilce = $i;
                break;
            }
        }

        return [
            'customerType'               => $firma['firma_tur_kod'] === 'ODA' ? 'T-KAMU' : (strlen($vkn) === 11 ? 'G-SIRKET' : ($vkn !== '' ? 'T-SIRKET' : '')),
            'businessTitle'              => mb_substr(trim((string)($firma['firma_ticari_unvan'] ?: $firma['firma_adi'])), 0, 100),
            'taxNr'                      => $vkn,
            'phone1'                     => substr(preg_replace('/\D/', '', (string)$firma['firma_telefon']), -10),
            'email'                      => (string)$firma['firma_email'],
            'businessCity'               => $il,
            'businessTown'               => $ilce,
            'businessNeighborhood'       => (string)$firma['firma_adres_mahalle'],
            'businessStreet'             => (string)$firma['firma_adres_cadde_sokak'],
            'businessOutdoorNr'          => (string)$firma['firma_adres_dis_kapi_no'],
            'businessIndoorNr'           => (string)$firma['firma_adres_ic_kapi_no'],
            'businessZipcode'            => (string)$firma['firma_adres_posta_kodu'],
            'businessAddressCode'        => (string)$firma['firma_adres_adres_kodu'],
            'authorizedPersonFirstName'  => mb_substr((string)($imza['ad'] ?? ''), 0, 50),
            'authorizedPersonLastName'   => mb_substr((string)($imza['soyad'] ?? ''), 0, 50),
            'authorizedPersonIdentityNr' => (string)($imza['tc'] ?? '') ?: (strlen($vkn) === 11 ? $vkn : ''),
            'identitySerialNr'           => (string)($imza['seri'] ?? ''),
            'birthDate'                  => (string)($imza['dogum'] ?? ''),
            'fatherName'                 => (string)($imza['baba'] ?? ''),
            'motherName'                 => (string)($imza['ana'] ?? ''),
        ];
    }

    /**
     * Formu doğrula: ['hata' => string|null, 'alanlar' => [...]]
     */
    public static function dogrula($post, $ilceler) {
        $alanlar = [];
        foreach (self::ALANLAR as $alan => [$etiket, , $uzunluk]) {
            $deger = trim((string)(is_scalar($post[$alan] ?? null) ? $post[$alan] : ''));
            if (mb_strlen($deger, 'UTF-8') > $uzunluk) {
                return ['hata' => "$etiket en fazla $uzunluk karakter olabilir!", 'alanlar' => []];
            }
            $alanlar[$alan] = $deger;
        }

        $kamu = $alanlar['customerType'] === 'T-KAMU';
        foreach ($alanlar as $alan => $deger) {
            if ($deger === '' && !($kamu && in_array($alan, ['taxOffice', 'taxNr'], true))) {
                return ['hata' => self::ALANLAR[$alan][0] . ' boş olamaz!', 'alanlar' => []];
            }
        }

        $dogum = DateTime::createFromFormat('!Y-m-d', $alanlar['birthDate']);
        $hata = null;
        if (!isset(self::MUSTERI_TIPLERI[$alanlar['customerType']])) {
            $hata = 'Müşteri tipi geçersiz!';
        } elseif (mb_strlen($alanlar['businessTitle'], 'UTF-8') < 3) {
            $hata = 'Unvan en az 3 karakter olmalı!';
        } elseif ($alanlar['taxNr'] !== '' && !preg_match('/^\d{10,11}$/', $alanlar['taxNr'])) {
            $hata = 'Vergi no 10 veya 11 hane olmalı!';
        } elseif (!preg_match('/^\d{10,15}$/', $alanlar['phone1'])) {
            $hata = 'Telefon yalnız rakamlardan oluşmalı (10-15 hane)!';
        } elseif (!filter_var($alanlar['email'], FILTER_VALIDATE_EMAIL)) {
            $hata = 'E-posta geçersiz!';
        } elseif (!in_array($alanlar['businessTown'], $ilceler[$alanlar['businessCity']] ?? [], true)) {
            $hata = 'İl ve ilçeyi listeden seçin!';
        } elseif (!preg_match('/^\d{5}$/', $alanlar['businessZipcode'])) {
            $hata = 'Posta kodu 5 hane olmalı!';
        } elseif (!preg_match('/^(\d{10}|\d{2}.\d{6}  \d{2}.\d{6})$/', $alanlar['businessAddressCode'])) {
            $hata = 'Adres kodu 10 hane olmalı veya haritadan seçilmeli!';
        } elseif (!self::tcGecerli($alanlar['authorizedPersonIdentityNr'])) {
            $hata = 'TC kimlik no geçersiz!';
        } elseif (!$dogum || $dogum->format('Y-m-d') !== $alanlar['birthDate'] || $dogum > new DateTime()) {
            $hata = 'Doğum tarihi geçersiz!';
        }
        return ['hata' => $hata, 'alanlar' => $hata === null ? $alanlar : []];
    }

    private static function tcGecerli($tc) {
        if (!preg_match('/^[1-9]\d{10}$/', $tc)) {
            return false;
        }
        $d = array_map('intval', str_split($tc));
        $onuncu = ((($d[0] + $d[2] + $d[4] + $d[6] + $d[8]) * 7 - ($d[1] + $d[3] + $d[5] + $d[7])) % 10 + 10) % 10;
        return $onuncu === $d[9] && array_sum(array_slice($d, 0, 10)) % 10 === $d[10];
    }

    /**
     * Panelin beklediği sözleşme kaydı: mevcut kaydın üzerine formdaki alanlar ve panelin kendi hesapladıkları yazılır
     */
    public static function sozlesmeKaydi($mevcut, $a) {
        $simdi = date('Y-m-d H:i');
        return array_merge($mevcut, $a, [
            'identityNr'            => $a['authorizedPersonIdentityNr'],
            'identityType'          => 'TCKK',
            'identityOwnership'     => 1,   // yetkilinin kimliği
            'nationality'           => ($mevcut['nationality'] ?? null) ?: 'TUR',
            'authorizedPersonPhone' => $a['phone1'],
            'address'               => "{$a['businessNeighborhood']}, {$a['businessStreet']}, {$a['businessOutdoorNr']}/ {$a['businessIndoorNr']}, {$a['businessTown']}, {$a['businessCity']}",
            'statusCode'            => ($mevcut['statusCode'] ?? null) ?: 1,         // aktif
            'statusChangeCode'      => ($mevcut['statusChangeCode'] ?? null) ?: 1,   // yeni kayıt
            'statusChangeTime'      => $simdi,
            'startDate'             => ($mevcut['startDate'] ?? null) ?: $simdi,
        ]);
    }

    /**
     * Firmanın panele yüklenebilecek belgeleri
     */
    public static function evraklar($db, $firmaId) {
        $kodlar = array_keys(self::EVRAK_TIPLERI);
        return $db->fetchAll("
            SELECT fb.firma_belge_id, fb.firma_belge_dosya_adi, fb.firma_belge_dosya_uzanti,
                   fb.firma_belge_dosya_yolu, bt.belge_tipi_kod, bt.belge_tipi_adi
            FROM dbo.Firma_Belgeleri fb
            INNER JOIN dbo.tanim_BelgeTipleri bt ON bt.belge_tipi_id = fb.belge_tipi_id
            WHERE fb.firma_id = ? AND fb.firma_belge_durum = 1
              AND bt.belge_tipi_durum = 1
              AND fb.firma_belge_dosya_uzanti IN ('pdf', 'jpg', 'jpeg', 'png')
              AND bt.belge_tipi_kod IN (" . implode(',', array_fill(0, count($kodlar), '?')) . ")
            ORDER BY bt.belge_tipi_sira_no, fb.firma_belge_id
        ", array_merge([(int)$firmaId], $kodlar));
    }

    /** Belgeler arasında imzalı sözleşme var mı */
    public static function sozlesmeVar($evraklar) {
        return in_array('SOZLESME', array_column($evraklar, 'belge_tipi_kod'), true);
    }

    /**
     * Seçilen belgeleri tipine göre tek dosyada hazırla. Panel her tipte tek dosya tutar;
     * aynı tipteki resimler (kimliğin ön ve arka yüzü) tek PDF'te birleşir.
     *
     * @return array [['tip', 'ad', 'dosya_adi', 'mime', 'icerik'], ...]
     * @throws Exception
     */
    public static function evrakDosyalari($belgeler) {
        $gruplar = [];
        foreach ($belgeler as $b) {
            $gruplar[$b['belge_tipi_kod']][] = $b;
        }

        $dosyalar = [];
        foreach ($gruplar as $kod => $grup) {
            $ad = $grup[0]['belge_tipi_adi'];
            $yollar = [];
            foreach ($grup as $b) {
                $yol = BelgeHelper::tamYol($b['firma_belge_dosya_yolu']);
                if ($yol === null) {
                    throw new Exception("$ad dosyası sunucuda bulunamadı!");
                }
                $yollar[] = $yol;
            }

            if (count($grup) === 1) {
                $uzanti = strtolower($grup[0]['firma_belge_dosya_uzanti']);
                $mime = ['pdf' => 'application/pdf', 'png' => 'image/png'][$uzanti] ?? 'image/jpeg';
                $icerik = (string)file_get_contents($yollar[0]);
            } else {
                if (in_array('pdf', array_map('strtolower', array_column($grup, 'firma_belge_dosya_uzanti')), true)) {
                    throw new Exception("$ad için birden fazla dosya seçili ve içinde PDF var; tek dosya seçin!");
                }
                $uzanti = 'pdf';
                $mime = 'application/pdf';
                $icerik = self::resimlerdenPdf($yollar, $ad);
            }
            if ($icerik === '' || strlen($icerik) > self::EVRAK_MAX_BAYT) {
                throw new Exception("$ad dosyası okunamadı veya 20 MB'tan büyük!");
            }

            $dosyalar[] = [
                'tip'       => self::EVRAK_TIPLERI[$kod],
                'ad'        => $ad,
                'dosya_adi' => 'evrak-' . self::EVRAK_TIPLERI[$kod] . '.' . $uzanti,
                'mime'      => $mime,
                'icerik'    => $icerik,
            ];
        }
        return $dosyalar;
    }

    private static function resimlerdenPdf($yollar, $ad) {
        require_once __DIR__ . '/../../vendor/autoload.php';

        $sayfalar = [];
        foreach ($yollar as $yol) {
            $resim = @imagecreatefromstring((string)file_get_contents($yol));
            if (!$resim) {
                throw new Exception("$ad resmi okunamadı!");
            }
            if (max(imagesx($resim), imagesy($resim)) > 2000) {
                $oran = 2000 / max(imagesx($resim), imagesy($resim));
                $resim = imagescale($resim, (int)(imagesx($resim) * $oran), (int)(imagesy($resim) * $oran));
            }
            // A4 sayfanın 170 x 250 mm'lik alanına sığdırılır
            $olcek = min(170 / imagesx($resim), 250 / imagesy($resim));
            $boyut = sprintf('width:%.1Fmm;height:%.1Fmm', imagesx($resim) * $olcek, imagesy($resim) * $olcek);
            ob_start();
            imagejpeg($resim, null, 88);
            $sayfalar[] = '<img style="' . $boyut . '" src="data:image/jpeg;base64,' . base64_encode(ob_get_clean()) . '">';
        }

        $pdf = new \Dompdf\Dompdf();
        $pdf->setPaper('A4');
        $pdf->loadHtml('<style>@page{margin:20mm}</style>' . implode('<div style="page-break-after:always"></div>', $sayfalar));
        $pdf->render();
        return (string)$pdf->output();
    }
}
