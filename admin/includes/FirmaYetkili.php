<?php
/**
 * Firmanın yetkilileri: departman kodu "yetkili" olan personel hesapları
 *
 * İmza yetkilisi (operatör paneline gönderilen kişi) tek aktif yetkilidir. Birden fazla aktif yetkili varsa
 * Firmalar.firma_yetkili_kullanici_id ile seçilir; seçim yoksa veya seçilen kişi artık uygun değilse tahmin edilmez.
 * Yetki devrinde eski yetkilinin hesabı pasife alınır, yeni yetkiliye ayrı hesap açılır.
 */

require_once __DIR__ . '/TelefonHelper.php';
require_once __DIR__ . '/../../includes/Sifreleme.php';

class FirmaYetkili {

    const DEPARTMAN_KODU = 'yetkili';

    /** Form alanı => [kolon, etiket, en fazla uzunluk, kolon genişliği, girdi tipi] */
    const ALANLAR = [
        'ad'      => ['kullanici_ad', 'Ad', 100, 6, 'text'],
        'soyad'   => ['kullanici_soyad', 'Soyad', 100, 6, 'text'],
        'telefon' => ['kullanici_telefon', 'Telefon', 20, 6, 'text'],
        'email'   => ['kullanici_email', 'E-posta', 150, 6, 'text'],
        'tc'      => ['kullanici_tc_kimlik_no', 'TC Kimlik No', 11, 4, 'text'],
        'seri'    => ['kullanici_kimlik_seri_no', 'Kimlik Seri No', 10, 4, 'text'],
        'dogum'   => ['kullanici_dogum_tarihi', 'Doğum Tarihi', 10, 4, 'date'],
        'baba'    => ['kullanici_baba_adi', 'Baba Adı', 50, 6, 'text'],
        'ana'     => ['kullanici_ana_adi', 'Ana Adı', 50, 6, 'text'],
    ];

    /** Veritabanında şifreli tutulan alanlar; yalnız bu sınıf üzerinden okunup yazılır */
    const SIFRELI = ['seri', 'baba', 'ana'];

    public static function departmanId($db) {
        $d = $db->fetchOne("SELECT departman_id FROM dbo.Kullanici_Departmanlar WHERE departman_kod = ? AND departman_durum = 1", [self::DEPARTMAN_KODU]);
        return $d ? (int)$d['departman_id'] : null;
    }

    /** Aktifler önce gelir */
    public static function liste($db, $firmaId) {
        $liste = $db->fetchAll("
            SELECT k.kullanici_id AS id, k.kullanici_ad AS ad, k.kullanici_soyad AS soyad, k.kullanici_telefon AS telefon,
                   k.kullanici_email AS email, k.kullanici_tc_kimlik_no AS tc, k.kullanici_kimlik_seri_no AS seri,
                   CONVERT(VARCHAR(10), k.kullanici_dogum_tarihi, 23) AS dogum, k.kullanici_baba_adi AS baba,
                   k.kullanici_ana_adi AS ana, CAST(ISNULL(k.kullanici_durum, 0) AS INT) AS durum
            FROM dbo.Kullanicilar k
            INNER JOIN dbo.Kullanici_Departmanlar d ON d.departman_id = k.kullanici_departman_id
            WHERE k.kullanici_firma_id = ? AND d.departman_kod = ?
            ORDER BY k.kullanici_durum DESC, k.kullanici_id
        ", [(int)$firmaId, self::DEPARTMAN_KODU]);
        foreach ($liste as &$y) {
            foreach (self::SIFRELI as $alan) {
                if ((string)$y[$alan] !== '') {
                    $y[$alan] = Sifreleme::coz($y[$alan], self::baglam(self::ALANLAR[$alan][0]));
                }
            }
        }
        unset($y);
        return $liste;
    }

    private static function baglam($kolon) {
        return 'yetkili:' . $kolon;
    }

    private static function sifrele(array $veri) {
        foreach (self::SIFRELI as $alan) {
            $kolon = self::ALANLAR[$alan][0];
            if (isset($veri[$kolon])) {
                $veri[$kolon] = Sifreleme::sifrele($veri[$kolon], self::baglam($kolon));
            }
        }
        return $veri;
    }

    /** Listeden imza yetkilisi: geçerli seçim, yoksa tek aktif yetkili, belirsizse null */
    public static function imza(array $liste, $seciliId) {
        $aktif = array_values(array_filter($liste, fn($y) => (int)$y['durum'] === 1));
        foreach ($aktif as $y) {
            if ((int)$y['id'] === (int)$seciliId) {
                return $y;
            }
        }
        return count($aktif) === 1 ? $aktif[0] : null;
    }

    /**
     * Formdaki satırları doğrula. Yalnız yeni ve değişen satırlar denetlenir; boş yeni satır atlanır.
     *
     * @param array $satirlar [anahtar => ['id', 'durum' ve ALANLAR anahtarları]]
     * @param array $yetki    ['ekle' => bool, 'duzenle' => bool]
     * @param int   $limit    Firmanın kullanıcı limiti (0 = sınırsız)
     * @return array ['hata' => string|null, 'isler' => [['id' => int, 'anahtar' => string, 'veri' => [...]], ...]]
     */
    public static function dogrula($db, $firmaId, array $satirlar, array $yetki, $limit, $kullaniciId) {
        $hata = fn($m) => ['hata' => 'Yetkili: ' . $m, 'isler' => []];
        $mevcutlar = $firmaId > 0 ? array_column(self::liste($db, $firmaId), null, 'id') : [];
        $isler = [];
        $formda = [];
        $yeniSayisi = 0;

        foreach ($satirlar as $anahtar => $s) {
            if (!is_array($s)) {
                continue;
            }
            $id = (int)($s['id'] ?? 0);
            $eski = $id > 0 ? ($mevcutlar[$id] ?? null) : null;
            if ($id > 0 && !$eski) {
                return $hata('Kayıt bu firmanın yetkilileri arasında bulunamadı, sayfayı yenileyin!');
            }

            $veri = [];
            foreach (self::ALANLAR as $alan => [$kolon, $etiket, $uzunluk]) {
                if (!isset($s[$alan])) {
                    continue; // salt okunur satır
                }
                $deger = trim((string)$s[$alan]);
                if ($alan === 'seri') {
                    $deger = mb_strtoupper($deger, 'UTF-8');
                }
                if ($deger === trim((string)($eski[$alan] ?? ''))) {
                    continue;
                }
                if (mb_strlen($deger, 'UTF-8') > $uzunluk) {
                    return $hata("$etiket en fazla $uzunluk karakter olabilir!");
                }
                if ($alan === 'telefon' && $deger !== '') {
                    $deger = telefonNormalizeEtGuvenli($deger, $telHata);
                    if ($telHata !== null) {
                        return $hata($telHata);
                    }
                    if ($eski && $deger === $eski['telefon']) {
                        continue;
                    }
                }
                $veri[$kolon] = $deger !== '' ? $deger : null;
            }
            if ($eski && isset($s['durum']) && (int)$s['durum'] !== (int)$eski['durum']) {
                if ($id === (int)$kullaniciId) {
                    return $hata('Kendi hesabınızı pasife alamazsınız!');
                }
                $veri['kullanici_durum'] = (int)$s['durum'] === 1 ? 1 : 0;
            }
            if (!$veri) {
                continue;
            }
            if (!$yetki[$eski ? 'duzenle' : 'ekle']) {
                return $hata('Personel ' . ($eski ? 'düzenleme' : 'ekleme') . ' yetkiniz yok!');
            }

            foreach (['kullanici_ad' => 'Ad', 'kullanici_soyad' => 'Soyad', 'kullanici_email' => 'E-posta'] as $kolon => $etiket) {
                if (array_key_exists($kolon, $veri) ? $veri[$kolon] === null : !$eski) {
                    return $hata("$etiket zorunludur!");
                }
            }
            if (isset($veri['kullanici_email']) && !filter_var($veri['kullanici_email'], FILTER_VALIDATE_EMAIL)) {
                return $hata('E-posta geçersiz!');
            }
            if (isset($veri['kullanici_tc_kimlik_no']) && !preg_match('/^[1-9]\d{10}$/', $veri['kullanici_tc_kimlik_no'])) {
                return $hata('TC Kimlik No 11 haneli olmalı ve 0 ile başlamamalı!');
            }
            if (isset($veri['kullanici_dogum_tarihi']) && !self::dogumGecerli($veri['kullanici_dogum_tarihi'])) {
                return $hata('Doğum tarihi geçersiz!');
            }

            // Personel sayfasındaki tekillik kuralları; pasif hesaplar da sayılır
            foreach (['kullanici_email' => 'e-posta', 'kullanici_telefon' => 'telefon'] as $kolon => $etiket) {
                if (!isset($veri[$kolon])) {
                    continue;
                }
                $deger = mb_strtolower($veri[$kolon], 'UTF-8');
                $ayni = $db->fetchOne("SELECT kullanici_ad, kullanici_soyad, kullanici_durum FROM dbo.Kullanicilar WHERE $kolon = ? AND kullanici_id <> ?", [$veri[$kolon], $id]);
                if ($ayni || isset($formda[$kolon][$deger])) {
                    return $hata("Bu $etiket başka bir hesapta kayıtlı" . ($ayni ? ': ' . trim($ayni['kullanici_ad'] . ' ' . $ayni['kullanici_soyad']) . ((int)$ayni['kullanici_durum'] === 1 ? '' : ' (pasif)') : '') . '!');
                }
                $formda[$kolon][$deger] = true;
            }
            if (isset($veri['kullanici_ad']) || isset($veri['kullanici_soyad'])) {
                $ad = $veri['kullanici_ad'] ?? $eski['ad'];
                $soyad = $veri['kullanici_soyad'] ?? $eski['soyad'];
                if ($db->fetchOne("SELECT kullanici_id FROM dbo.Kullanicilar WHERE kullanici_ad = ? AND kullanici_soyad = ? AND kullanici_id <> ?", [$ad, $soyad, $id])) {
                    return $hata("$ad $soyad adıyla başka bir personel kayıtlı!");
                }
            }

            $yeniSayisi += $eski ? 0 : 1;
            $isler[] = ['id' => $id, 'anahtar' => (string)$anahtar, 'veri' => $veri];
        }

        if ($yeniSayisi && $limit > 0) {
            $sayi = $firmaId > 0 ? (int)$db->fetchOne("SELECT COUNT(*) AS sayi FROM dbo.Kullanicilar WHERE kullanici_firma_id = ?", [(int)$firmaId])['sayi'] : 0;
            if ($sayi + $yeniSayisi > $limit) {
                return $hata("Firmanın kullanıcı limiti dolu ($sayi/$limit)!");
            }
        }
        if ($yeniSayisi && self::departmanId($db) === null) {
            return $hata('"' . self::DEPARTMAN_KODU . '" kodlu departman bulunamadı!');
        }
        return ['hata' => null, 'isler' => $isler];
    }

    /** Y-m-d biçiminde, gelecekte olmayan tarih */
    public static function dogumGecerli($tarih) {
        $d = DateTime::createFromFormat('!Y-m-d', $tarih);
        return $d && $d->format('Y-m-d') === $tarih && $d <= new DateTime();
    }

    /**
     * Doğrulanan satırları ve imza yetkilisi seçimini yaz; işlem (transaction) çağıranındır.
     * Yeni hesabın şifresi rastgeledir ve kimseye gösterilmez, giriş bilgisi Personel sayfasından gönderilir.
     *
     * @param string $imza Seçilen satırın anahtarı
     * @return bool Birden fazla aktif yetkili varken imza yetkilisi belirsiz kaldıysa true
     */
    public static function kaydet($db, $firmaId, array $isler, $imza, array $satirlar, $kullaniciId) {
        $simdi = date('Y-m-d H:i:s');
        // Seçim formda gelmediyse (alan kullanıcıya kapalı) kayıtlı seçim korunur
        $imzaId = (int)($satirlar[$imza]['id'] ?? 0)
            ?: (int)($db->fetchOne("SELECT firma_yetkili_kullanici_id FROM dbo.Firmalar WHERE firma_id = ?", [(int)$firmaId])['firma_yetkili_kullanici_id'] ?? 0);
        foreach ($isler as $is) {
            if ($is['id'] > 0) {
                $db->update('dbo.Kullanicilar', self::sifrele($is['veri']) + ['kullanici_guncelleme_tarihi' => $simdi, 'kullanici_guncelleyen_id' => $kullaniciId], ['kullanici_id' => $is['id']]);
                continue;
            }
            $yeniId = (int)$db->insert('dbo.Kullanicilar', self::sifrele($is['veri']) + [
                'kullanici_sifre_hash'         => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
                'kullanici_sifre_degistirmeli' => 1,
                'kullanici_departman_id'       => self::departmanId($db),
                'kullanici_firma_id'           => (int)$firmaId,
                'kullanici_durum'              => 1,
                'kullanici_olusturma_tarihi'   => $simdi,
                'kullanici_olusturan_id'       => $kullaniciId,
            ]);
            if ($is['anahtar'] === (string)$imza) {
                $imzaId = $yeniId;
            }
        }

        // Tek aktif yetkilide seçim saklanmaz, o kişi kendiliğinden kullanılır
        $liste = self::liste($db, $firmaId);
        $aktifSayisi = count(array_filter($liste, fn($y) => (int)$y['durum'] === 1));
        $secilen = $aktifSayisi > 1 ? self::imza($liste, $imzaId) : null;
        $db->update('dbo.Firmalar', ['firma_yetkili_kullanici_id' => $secilen['id'] ?? null], ['firma_id' => (int)$firmaId]);
        return $aktifSayisi > 1 && !$secilen;
    }
}
