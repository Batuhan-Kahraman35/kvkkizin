<?php
/**
 * Evrak seti servis sınıfı
 *
 * Firma bilgilerinden (Firmalar) ve formdan gelen değerlerle DOCX şablonlarını
 * doldurur; tek evrakta DOCX, birden fazlasında ZIP üretir. Üretilen dosyalar
 * belgeler/evrak-setleri/YYYY/MM altında saklanır, Firma_EvrakSetleri'ne kaydedilir.
 */

require_once __DIR__ . '/BelgeHelper.php';
require_once __DIR__ . '/EvrakSablonHelper.php';

class EvrakSetServis {

    const SABLON_MAX_MB = 10;

    // Doldurulan (docx) ve olduğu gibi eklenen (doc, pdf) şablon türleri
    const SABLON_UZANTILARI = ['docx', 'doc', 'pdf'];

    /** Kurallarda seçilebilen şirket türleri (firmada kayıtlı değil, unvandan bulunur) */
    const UNVAN_TURLERI = ['AS' => 'A.Ş.', 'LTD' => 'LTD. ŞTİ.'];

    /**
     * Evrak sayfasındaki modaldan düzenlenebilen firma alanları.
     * Anahtar: değişkenin kaynak alanı; kolon: Firmalar'daki yazılacak kolon.
     * Hangi alanların gösterileceği tanim_EvrakDegiskenleri'nden gelir; bu liste yalnız
     * yazılabilecek kolonları ve doğrulama kuralını sınırlar.
     */
    const FIRMA_ALANLARI = [
        'firma_ticari_unvan'        => ['kolon' => 'firma_ticari_unvan',        'tip' => 'metin',    'max' => 300],
        'firma_adres'               => ['kolon' => 'firma_adres',               'tip' => 'uzun',     'max' => 500],
        'firma_vkn_tc'              => ['kolon' => 'firma_vkn_tc',              'tip' => 'vkn',      'max' => 11],
        'firma_internet_sitesi'     => ['kolon' => 'firma_internet_sitesi',     'tip' => 'metin',    'max' => 255],
        'firma_telefon'             => ['kolon' => 'firma_telefon',             'tip' => 'metin',    'max' => 20],
        'firma_basvuru_formu_linki' => ['kolon' => 'firma_basvuru_formu_linki', 'tip' => 'metin',    'max' => 500],
        'firma_email'               => ['kolon' => 'firma_email',               'tip' => 'eposta',   'max' => 255],
        'firma_kep_adresi'          => ['kolon' => 'firma_kep_adresi',          'tip' => 'eposta',   'max' => 255],
        'firma_il_adi'              => ['kolon' => 'firma_il_id',               'tip' => 'il',       'max' => null],
    ];

    /* ------------------------------------------------------------------ */
    /* Tanımlar                                                            */
    /* ------------------------------------------------------------------ */

    public static function degiskenler($db) {
        return $db->fetchAll("
            SELECT evrak_degisken_id, evrak_degisken_kod, evrak_degisken_etiket, evrak_degisken_kaynak,
                   evrak_degisken_kaynak_alan, evrak_degisken_yedek_alan, evrak_degisken_bicim,
                   evrak_degisken_zorunlu, evrak_degisken_sira_no
            FROM dbo.tanim_EvrakDegiskenleri
            WHERE Durum = 1
            ORDER BY evrak_degisken_sira_no, evrak_degisken_etiket
        ");
    }

    /**
     * Şablonlar + her şablonda kullanılan değişkenler (dosya taranır).
     * Firmaya özel şablon yalnız o firma kapsamdaysa gelir.
     */
    public static function sablonlar($db, $firmaScopeIds, $yalnizAktif = true) {
        [$scopeSql, $scopeParams] = PageAuth::firmaScopeWhere($firmaScopeIds, 's.evrak_sablon_firma_id');
        $sablonlar = $db->fetchAll("
            SELECT s.evrak_sablon_id, s.evrak_sablon_kod, s.evrak_sablon_adi, s.evrak_sablon_aciklama,
                   s.evrak_sablon_dosya_yolu, s.evrak_sablon_cikti_adi, s.evrak_sablon_klasor, s.evrak_sablon_sira_no, s.Durum,
                   s.evrak_sablon_firma_id, f.firma_adi AS sablon_firma_adi,
                   CONVERT(VARCHAR(19), ISNULL(s.GuncellemeTarihi, s.OlusturmaTarihi), 120) AS son_islem,
                   (SELECT COUNT(*) FROM dbo.Firma_EvrakSetleri e
                     WHERE e.Durum = 1 AND e.evrak_set_sablonlar LIKE '%\"kod\":\"' + s.evrak_sablon_kod + '\"%') AS kullanim
            FROM dbo.tanim_EvrakSablonlari s
            LEFT JOIN dbo.Firmalar f ON f.firma_id = s.evrak_sablon_firma_id
            WHERE (s.evrak_sablon_firma_id IS NULL OR $scopeSql)
            " . ($yalnizAktif ? "AND s.Durum = 1" : "") . "
            ORDER BY s.evrak_sablon_sira_no, s.evrak_sablon_adi
        ", $scopeParams);
        $kurallar = self::sablonKurallari($db);
        foreach ($sablonlar as &$s) {
            $s['kurallar'] = $kurallar[(int)$s['evrak_sablon_id']] ?? [];
            $yol = $s['evrak_sablon_dosya_yolu'] ? BelgeHelper::tamYol($s['evrak_sablon_dosya_yolu']) : null;
            $s['dosya_var'] = $yol !== null ? 1 : 0;
            $s['dosya_boyut'] = $yol !== null ? filesize($yol) : 0;
            $s['uzanti'] = strtolower(pathinfo((string)$s['evrak_sablon_dosya_yolu'], PATHINFO_EXTENSION));
            try {
                $s['degiskenler'] = ($yol !== null && $s['uzanti'] === 'docx') ? EvrakSablonHelper::degiskenler($yol) : [];
            } catch (Exception $e) {
                $s['degiskenler'] = [];
                $s['dosya_var'] = 0;
            }
            unset($s['evrak_sablon_dosya_yolu']);
        }
        unset($s);
        return $sablonlar;
    }

    /* ------------------------------------------------------------------ */
    /* Şablon kuralları (hangi evrak hangi firmaya önerilir)               */
    /* ------------------------------------------------------------------ */

    /**
     * @return array [sablon_id => [['tur_id', 'tur_adi', 'sektor_id', 'sektor_adi', 'unvan'], ...]]
     */
    public static function sablonKurallari($db) {
        $kurallar = [];
        foreach ($db->fetchAll("
            SELECT k.evrak_kural_sablon_id, k.evrak_kural_firma_tur_id, k.evrak_kural_sektor_id, k.evrak_kural_unvan_turu,
                   t.firma_tur_adi, s.kvkk_secenek_adi
            FROM dbo.tanim_EvrakSablonKurallari k
            LEFT JOIN dbo.tanim_FirmaTurleri t ON t.firma_tur_id = k.evrak_kural_firma_tur_id
            LEFT JOIN dbo.tanim_KvkkSecenekler s ON s.kvkk_secenek_id = k.evrak_kural_sektor_id
            WHERE k.Durum = 1
            ORDER BY k.evrak_kural_id
        ") as $k) {
            $kurallar[(int)$k['evrak_kural_sablon_id']][] = [
                'tur_id'     => $k['evrak_kural_firma_tur_id'] !== null ? (int)$k['evrak_kural_firma_tur_id'] : null,
                'tur_adi'    => $k['firma_tur_adi'],
                'sektor_id'  => $k['evrak_kural_sektor_id'] !== null ? (int)$k['evrak_kural_sektor_id'] : null,
                'sektor_adi' => $k['kvkk_secenek_adi'],
                'unvan'      => $k['evrak_kural_unvan_turu'],
            ];
        }
        return $kurallar;
    }

    /**
     * Kural penceresindeki seçenekler; pasif kayıt yalnız bir kuralda kullanılıyorsa gelir
     */
    public static function kuralSecenekleri($db) {
        return [
            'turler' => $db->fetchAll("
                SELECT firma_tur_id AS id, firma_tur_adi AS adi FROM dbo.tanim_FirmaTurleri
                WHERE Durum = 1 OR firma_tur_id IN (SELECT evrak_kural_firma_tur_id FROM dbo.tanim_EvrakSablonKurallari WHERE evrak_kural_firma_tur_id IS NOT NULL)
                ORDER BY firma_tur_sira_no
            "),
            'sektorler' => $db->fetchAll("
                SELECT kvkk_secenek_id AS id, kvkk_secenek_adi AS adi FROM dbo.tanim_KvkkSecenekler
                WHERE kvkk_secenek_tip = 'sektor'
                  AND (Durum = 1 OR kvkk_secenek_id IN (SELECT evrak_kural_sektor_id FROM dbo.tanim_EvrakSablonKurallari WHERE evrak_kural_sektor_id IS NOT NULL))
                ORDER BY kvkk_secenek_sira_no, kvkk_secenek_adi
            "),
            'unvanlar' => array_map(fn($k, $v) => ['id' => $k, 'adi' => $v], array_keys(self::UNVAN_TURLERI), self::UNVAN_TURLERI),
        ];
    }

    /**
     * Unvandan şirket türü: 'AS', 'LTD' veya anlaşılamazsa null
     */
    public static function unvanTuru($unvan) {
        $u = mb_strtoupper(strtr((string)$unvan, ['i' => 'I', 'ı' => 'I', 'İ' => 'I', 'ş' => 'S', 'Ş' => 'S']), 'UTF-8');
        if (preg_match('/\b(LTD|LIMITED)\b/u', $u)) {
            return 'LTD';
        }
        return preg_match('/\bANONIM\b|\bA\s*\.?\s*S\s*\.?\s*$/u', $u) ? 'AS' : null;
    }

    /**
     * Firmaya önerilen şablonlar. Kuralı olmayan şablon herkese önerilir; kuralda boş koşul "fark etmez",
     * birden fazla kuraldan birinin uyması yeter. Firmaya özel şablon kurala bakılmadan yalnız kendi firmasına önerilir.
     *
     * @return array ['sablonlar' => [id, ...], 'uyarilar' => [metin, ...]]
     */
    public static function onerilenSablonlar($db, $firmaId) {
        $f = $db->fetchOne("
            SELECT f.firma_adi, f.firma_ticari_unvan, f.firma_tur_id, f.firma_sektor_id
            FROM dbo.Firmalar f WHERE f.firma_id = ?
        ", [(int)$firmaId]);
        $turId = $f['firma_tur_id'] !== null ? (int)$f['firma_tur_id'] : null;
        $sektorId = $f['firma_sektor_id'] !== null ? (int)$f['firma_sektor_id'] : null;
        $unvan = self::unvanTuru($f['firma_ticari_unvan']) ?? self::unvanTuru($f['firma_adi']);

        $kurallar = self::sablonKurallari($db);
        $onerilen = [];
        $unvandan = [];
        $turGerekli = $sektorGerekli = false;
        foreach ($db->fetchAll("
            SELECT evrak_sablon_id, evrak_sablon_adi, evrak_sablon_firma_id FROM dbo.tanim_EvrakSablonlari
            WHERE Durum = 1 AND (evrak_sablon_firma_id IS NULL OR evrak_sablon_firma_id = ?)
            ORDER BY evrak_sablon_sira_no
        ", [(int)$firmaId]) as $s) {
            $id = (int)$s['evrak_sablon_id'];
            if ($s['evrak_sablon_firma_id'] !== null) {
                $onerilen[] = $id;
                continue;
            }
            $uygun = empty($kurallar[$id]);
            $unvanBekler = false;
            foreach ($kurallar[$id] ?? [] as $k) {
                $turGerekli = $turGerekli || $k['tur_id'] !== null;
                $sektorGerekli = $sektorGerekli || $k['sektor_id'] !== null;
                if (($k['tur_id'] !== null && $k['tur_id'] !== $turId) || ($k['sektor_id'] !== null && $k['sektor_id'] !== $sektorId)) {
                    continue;
                }
                if ($k['unvan'] === null || $k['unvan'] === $unvan) {
                    $uygun = true;
                    break;
                }
                $unvanBekler = $unvanBekler || $unvan === null;
            }
            if ($uygun) {
                $onerilen[] = $id;
            } elseif ($unvanBekler) {
                $unvandan[] = $s['evrak_sablon_adi'];
            }
        }

        $uyarilar = [];
        if ($turId === null && $turGerekli) {
            $uyarilar[] = 'Firma türü seçilmemiş, türe göre verilen evraklar işaretlenmedi. Firma Yönetimi\'nden seçin.';
        }
        if ($sektorId === null && $sektorGerekli) {
            $uyarilar[] = 'Firmanın sektörü seçilmemiş, sektöre özel evraklar işaretlenmedi.';
        }
        if ($unvandan) {
            $uyarilar[] = 'Unvandan A.Ş. mi LTD mi olduğu anlaşılmadı. Şirketse uygun olanı elle seçin: ' . implode(', ', $unvandan) . '.';
        }
        return ['sablonlar' => $onerilen, 'uyarilar' => $uyarilar];
    }

    /**
     * Formdan gelen kuralları doğrular. Aynı kural bir kez alınır.
     *
     * @return array ['hata' => string|null, 'kurallar' => [[tur, sektor, unvan], ...]]
     */
    private static function kurallariCoz($db, $gelen) {
        $secenek = self::kuralSecenekleri($db);
        $turler = array_map('intval', array_column($secenek['turler'], 'id'));
        $sektorler = array_map('intval', array_column($secenek['sektorler'], 'id'));
        $kurallar = [];
        foreach ((array)$gelen as $k) {
            $k = (array)$k;
            $tur = (int)($k['tur'] ?? 0) ?: null;
            $sektor = (int)($k['sektor'] ?? 0) ?: null;
            $unvan = (string)($k['unvan'] ?? '') ?: null;
            if ($tur === null && $sektor === null && $unvan === null) {
                return ['hata' => 'Boş kural var. En az bir koşul seçin veya kuralı kaldırın.', 'kurallar' => []];
            }
            if (($tur !== null && !in_array($tur, $turler, true)) || ($sektor !== null && !in_array($sektor, $sektorler, true))
                || ($unvan !== null && !isset(self::UNVAN_TURLERI[$unvan]))) {
                return ['hata' => 'Kuralda geçersiz seçim var.', 'kurallar' => []];
            }
            $kurallar["$tur|$sektor|$unvan"] = [$tur, $sektor, $unvan];
        }
        return ['hata' => null, 'kurallar' => $kurallar];
    }

    /**
     * Şablonun kurallarını verilen listeyle eşitler (çağıran işlem başlatır)
     */
    private static function kurallariYaz($db, $sablonId, array $kurallar, $userId) {
        foreach ($db->fetchAll("
            SELECT evrak_kural_id, evrak_kural_firma_tur_id, evrak_kural_sektor_id, evrak_kural_unvan_turu
            FROM dbo.tanim_EvrakSablonKurallari WHERE evrak_kural_sablon_id = ?
        ", [(int)$sablonId]) as $m) {
            $anahtar = $m['evrak_kural_firma_tur_id'] . '|' . $m['evrak_kural_sektor_id'] . '|' . $m['evrak_kural_unvan_turu'];
            if (isset($kurallar[$anahtar])) {
                unset($kurallar[$anahtar]);
            } elseif (!$db->execute("DELETE FROM dbo.tanim_EvrakSablonKurallari WHERE evrak_kural_id = ?", [(int)$m['evrak_kural_id']])) {
                throw new Exception('Şablon kuralı kaldırılamadı.');
            }
        }
        foreach ($kurallar as [$tur, $sektor, $unvan]) {
            $db->insert('dbo.tanim_EvrakSablonKurallari', [
                'evrak_kural_sablon_id'    => (int)$sablonId,
                'evrak_kural_firma_tur_id' => $tur,
                'evrak_kural_sektor_id'    => $sektor,
                'evrak_kural_unvan_turu'   => $unvan,
                'OlusturanKullanici'       => (int)$userId,
            ]);
        }
    }

    /* ------------------------------------------------------------------ */
    /* Değer çözümleme                                                     */
    /* ------------------------------------------------------------------ */

    /**
     * Firmanın değişken değerleri ve eksikler
     *
     * @return array ['firma' => [...], 'degerler' => [kod => deger], 'detay' => [...]]
     */
    public static function firmaDegerleri($db, $firmaId, array $formDegerleri = []) {
        $firma = $db->fetchOne("
            SELECT f.*, il.il_adi AS firma_il_adi
            FROM dbo.Firmalar f
            LEFT JOIN dbo.tanim_Iller il ON il.il_id = f.firma_il_id
            WHERE f.firma_id = ?
        ", [(int)$firmaId]);
        if (!$firma) {
            throw new Exception('Firma bulunamadı.');
        }

        $degerler = [];
        $detay = [];
        foreach (self::degiskenler($db) as $d) {
            $kod = $d['evrak_degisken_kod'];
            $deger = '';
            if ($d['evrak_degisken_kaynak'] === 'firma') {
                $alan = $d['evrak_degisken_kaynak_alan'];
                $yedek = $d['evrak_degisken_yedek_alan'];
                if ($alan && array_key_exists($alan, $firma)) {
                    $deger = trim((string)$firma[$alan]);
                }
                if ($deger === '' && $yedek && array_key_exists($yedek, $firma)) {
                    $deger = trim((string)$firma[$yedek]);
                }
            } else {
                $deger = trim((string)($formDegerleri[$kod] ?? ''));
                if ($deger !== '' && $d['evrak_degisken_bicim'] === 'tarih') {
                    $t = DateTime::createFromFormat('Y-m-d', $deger);
                    if (!$t || $t->format('Y-m-d') !== $deger) {
                        throw new Exception($d['evrak_degisken_etiket'] . ' geçerli bir tarih değil.');
                    }
                    $deger = $t->format('d.m.Y');
                }
            }
            $degerler[$kod] = $deger;
            $alan = $d['evrak_degisken_kaynak'] === 'firma' ? $d['evrak_degisken_kaynak_alan'] : null;
            $kural = self::FIRMA_ALANLARI[$alan] ?? null;
            $detay[] = [
                'kod'     => $kod,
                'etiket'  => $d['evrak_degisken_etiket'],
                'kaynak'  => $d['evrak_degisken_kaynak'],
                'alan'    => $kural ? $alan : null,
                'tip'     => $kural['tip'] ?? null,
                'max'     => $kural['max'] ?? null,
                'bicim'   => $d['evrak_degisken_bicim'],
                'zorunlu' => (int)$d['evrak_degisken_zorunlu'],
                'deger'   => $deger,
            ];
        }

        return [
            'firma' => [
                'firma_id'    => (int)$firma['firma_id'],
                'firma_adi'   => $firma['firma_adi'],
                'firma_il_id' => $firma['firma_il_id'] !== null ? (int)$firma['firma_il_id'] : null,
            ],
            'degerler' => $degerler,
            'detay'    => $detay,
        ];
    }

    public static function iller($db) {
        return $db->fetchAll("SELECT il_id, il_adi FROM dbo.tanim_Iller WHERE il_durum = 1 ORDER BY il_adi");
    }

    /**
     * Modaldan gelen firma (veri sorumlusu) bilgilerini kaydeder.
     * Yalnız aktif firma değişkenlerinin kaynak alanları ve FIRMA_ALANLARI'ndaki kolonlar yazılır.
     */
    public static function firmaBilgiKaydet($db, $firmaScopeIds, $userId, $post) {
        $firmaId = (int)($post['firma_id'] ?? 0);
        if ($firmaId <= 0 || !self::kapsamda($firmaScopeIds, $firmaId)) {
            return ['success' => false, 'message' => 'Bu firmaya erişim yetkiniz yok.'];
        }
        if (!$db->fetchOne("SELECT firma_id FROM dbo.Firmalar WHERE firma_id = ?", [$firmaId])) {
            return ['success' => false, 'message' => 'Firma bulunamadı.'];
        }

        $gelen = (array)($post['alan'] ?? []);
        $veri = [];
        foreach (self::degiskenler($db) as $d) {
            $alan = $d['evrak_degisken_kaynak_alan'];
            if ($d['evrak_degisken_kaynak'] !== 'firma' || !isset(self::FIRMA_ALANLARI[$alan]) || !array_key_exists($alan, $gelen)) {
                continue;
            }
            $kural = self::FIRMA_ALANLARI[$alan];
            $deger = trim((string)$gelen[$alan]);
            $etiket = $d['evrak_degisken_etiket'];

            if ($deger !== '') {
                if ($kural['max'] !== null && mb_strlen($deger) > $kural['max']) {
                    return ['success' => false, 'message' => "$etiket en fazla {$kural['max']} karakter olabilir."];
                }
                switch ($kural['tip']) {
                    case 'vkn':
                        if (!preg_match('/^\d{10,11}$/', $deger)) {
                            return ['success' => false, 'message' => 'VKN 10, TC Kimlik No 11 haneli ve sadece rakam olmalıdır.'];
                        }
                        $mevcut = $db->fetchOne("SELECT firma_adi FROM dbo.Firmalar WHERE firma_vkn_tc = ? AND firma_id <> ?", [$deger, $firmaId]);
                        if ($mevcut) {
                            return ['success' => false, 'message' => 'Bu VKN/TC başka bir firmada kayıtlı: ' . $mevcut['firma_adi']];
                        }
                        break;
                    case 'eposta':
                        if (!filter_var($deger, FILTER_VALIDATE_EMAIL)) {
                            return ['success' => false, 'message' => "$etiket geçerli bir e-posta adresi olmalıdır."];
                        }
                        break;
                    case 'il':
                        if (!$db->fetchOne("SELECT il_id FROM dbo.tanim_Iller WHERE il_id = ? AND il_durum = 1", [(int)$deger])) {
                            return ['success' => false, 'message' => "$etiket geçersiz."];
                        }
                        $deger = (int)$deger;
                        break;
                }
            }
            $veri[$kural['kolon']] = $deger === '' ? null : $deger;
        }

        if (!$veri) {
            return ['success' => false, 'message' => 'Kaydedilecek alan yok.'];
        }

        $veri['firma_guncelleyen_kullanici_id'] = (int)$userId;
        $veri['firma_guncelleme_tarihi'] = date('Y-m-d H:i:s');
        $db->update('Firmalar', $veri, ['firma_id' => $firmaId]);

        $degisen = self::aktifSetGuncelligi($db, $firmaId);
        return [
            'success' => true,
            'message' => 'Firma bilgileri güncellendi.',
            'uyari'   => $degisen ? 'Firmanın aktif evrak seti eski bilgilerle hazırlanmış (' . implode(', ', $degisen) . '). "Yeniden hazırla" ile güncelleyin; indirme linki değişmez.' : null,
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Üretim                                                              */
    /* ------------------------------------------------------------------ */

    public static function hazirla($db, $firmaScopeIds, $permissions, $userId, $post) {
        if (empty($permissions['can_add'])) {
            return ['success' => false, 'message' => 'Evrak hazırlama yetkiniz yok.'];
        }

        $firmaId = (int)($post['firma_id'] ?? 0);
        if ($firmaId <= 0 || !self::kapsamda($firmaScopeIds, $firmaId)) {
            return ['success' => false, 'message' => 'Firma seçimi geçersiz.'];
        }

        $sablonIds = array_values(array_unique(array_filter(array_map('intval', (array)($post['sablon_ids'] ?? [])))));
        if (!$sablonIds) {
            return ['success' => false, 'message' => 'En az bir evrak seçin.'];
        }

        $yerTutucu = implode(',', array_fill(0, count($sablonIds), '?'));
        $sablonlar = $db->fetchAll("
            SELECT evrak_sablon_id, evrak_sablon_kod, evrak_sablon_adi, evrak_sablon_dosya_yolu, evrak_sablon_cikti_adi, evrak_sablon_klasor
            FROM dbo.tanim_EvrakSablonlari
            WHERE Durum = 1 AND evrak_sablon_id IN ($yerTutucu)
              AND (evrak_sablon_firma_id IS NULL OR evrak_sablon_firma_id = ?)
            ORDER BY evrak_sablon_sira_no, evrak_sablon_adi
        ", array_merge($sablonIds, [$firmaId]));
        if (count($sablonlar) !== count($sablonIds)) {
            return ['success' => false, 'message' => 'Seçilen evraklardan biri bulunamadı, pasif veya başka firmaya özel.'];
        }

        $cozum = self::firmaDegerleri($db, $firmaId, (array)($post['deger'] ?? []));
        $degerler = $cozum['degerler'];
        $etiketler = array_column($cozum['detay'], 'etiket', 'kod');
        $zorunlular = array_column($cozum['detay'], 'zorunlu', 'kod');
        // Dosya adlarında firma adı değişken olarak tanımlı olmasa da kullanılabilir
        $adDegerleri = $degerler + ['firma_adi' => (string)$cozum['firma']['firma_adi']];

        // Şablon dosyaları ve kullanılan değişkenlerin dolu olması
        $eksikler = [];
        foreach ($sablonlar as &$s) {
            $s['tam_yol'] = $s['evrak_sablon_dosya_yolu'] ? BelgeHelper::tamYol($s['evrak_sablon_dosya_yolu']) : null;
            if ($s['tam_yol'] === null) {
                return ['success' => false, 'message' => $s['evrak_sablon_adi'] . ' şablon dosyası bulunamadı.'];
            }
            $s['uzanti'] = strtolower(pathinfo($s['tam_yol'], PATHINFO_EXTENSION));
            if ($s['uzanti'] !== 'docx') {
                continue; // doc/pdf olduğu gibi eklenir
            }
            foreach (EvrakSablonHelper::degiskenler($s['tam_yol']) as $kod) {
                if (!array_key_exists($kod, $degerler)) {
                    return ['success' => false, 'message' => $s['evrak_sablon_adi'] . " şablonunda tanımsız değişken var: {{" . $kod . "}}"];
                }
                if ($degerler[$kod] === '' && !empty($zorunlular[$kod])) {
                    $eksikler[$kod] = $etiketler[$kod];
                }
            }
        }
        unset($s);
        if ($eksikler) {
            return [
                'success' => false,
                'message' => 'Eksik bilgi: ' . implode(', ', $eksikler) . '. Firma Yönetimi\'nden tamamlayın.',
                'eksikler' => array_keys($eksikler),
            ];
        }

        // Geçici klasörde üret
        $gecici = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'evrak_' . bin2hex(random_bytes(8));
        if (!@mkdir($gecici, 0700, true)) {
            throw new Exception('Geçici klasör oluşturulamadı.');
        }

        try {
            $uretilen = [];
            $kullanilanAdlar = [];
            foreach ($sablonlar as $s) {
                $klasor = self::zipKlasoru($s['evrak_sablon_klasor']);
                $ad = EvrakSablonHelper::dosyaAdi($s['evrak_sablon_cikti_adi'], $adDegerleri);
                $aday = $ad;
                $n = 2;
                while (isset($kullanilanAdlar[mb_strtolower($klasor . $aday)])) {
                    $aday = $ad . ' (' . $n++ . ')';
                }
                $kullanilanAdlar[mb_strtolower($klasor . $aday)] = true;

                $hedef = $gecici . DIRECTORY_SEPARATOR . count($uretilen) . '.' . $s['uzanti'];
                if ($s['uzanti'] === 'docx') {
                    EvrakSablonHelper::doldur($s['tam_yol'], $hedef, $degerler);
                } elseif (!copy($s['tam_yol'], $hedef)) {
                    throw new Exception($s['evrak_sablon_adi'] . ' dosyası kopyalanamadı.');
                }
                $uretilen[] = ['yol' => $hedef, 'ad' => $aday . '.' . $s['uzanti'], 'klasor' => $klasor];
            }

            [$goreliKlasor, $fizikselKlasor] = self::klasorHazirla();

            if (count($uretilen) === 1) {
                $dosyaAdi = $uretilen[0]['ad'];
                $kayitAdi = BelgeHelper::dosyaAdiUret($sablonlar[0]['uzanti']);
                if (!rename($uretilen[0]['yol'], $fizikselKlasor . DIRECTORY_SEPARATOR . $kayitAdi)) {
                    throw new Exception('Evrak kaydedilemedi.');
                }
            } else {
                $dosyaAdi = EvrakSablonHelper::dosyaAdi('{{firma_adi}} - Evrak Seti - ' . date('d.m.Y'), $adDegerleri) . '.zip';
                $kayitAdi = BelgeHelper::dosyaAdiUret('zip');
                $zip = new ZipArchive();
                if ($zip->open($fizikselKlasor . DIRECTORY_SEPARATOR . $kayitAdi, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                    throw new Exception('ZIP dosyası oluşturulamadı.');
                }
                foreach ($uretilen as $u) {
                    $zip->addFile($u['yol'], $u['klasor'] . $u['ad']);
                }
                $zip->close();
            }

            $goreliYol = $goreliKlasor . '/' . $kayitAdi;
            $boyut = (int)filesize($fizikselKlasor . DIRECTORY_SEPARATOR . $kayitAdi);

            // Link firma başına sabit kalır: yeni set, firmanın aktif setinin paylaşım kodunu devralır,
            // önceki set yalnız panelden indirilebilen arşive geçer.
            $onceki = $db->fetchOne("
                SELECT TOP 1 evrak_set_id, evrak_set_paylasim_kodu
                FROM dbo.Firma_EvrakSetleri
                WHERE evrak_set_firma_id = ? AND Durum = 1 AND evrak_set_paylasim_kodu IS NOT NULL
                ORDER BY evrak_set_id DESC
            ", [$firmaId]);
            $paylasimKodu = $onceki ? $onceki['evrak_set_paylasim_kodu'] : bin2hex(random_bytes(32));
            if ($onceki) {
                $db->execute("UPDATE dbo.Firma_EvrakSetleri SET evrak_set_paylasim_kodu = NULL WHERE evrak_set_id = ?", [(int)$onceki['evrak_set_id']]);
            }

            try {
                $id = $db->insert('dbo.Firma_EvrakSetleri', [
                    'evrak_set_firma_id'    => $firmaId,
                    'evrak_set_sablonlar'   => json_encode(array_map(function ($s) {
                        return ['id' => (int)$s['evrak_sablon_id'], 'kod' => $s['evrak_sablon_kod'], 'adi' => $s['evrak_sablon_adi']];
                    }, $sablonlar), JSON_UNESCAPED_UNICODE),
                    'evrak_set_degerler'    => json_encode($degerler, JSON_UNESCAPED_UNICODE),
                    'evrak_set_dosya_yolu'  => $goreliYol,
                    'evrak_set_dosya_adi'   => $dosyaAdi,
                    'evrak_set_dosya_boyut' => $boyut,
                    'evrak_set_paylasim_kodu' => $paylasimKodu,
                    'OlusturanKullanici'    => (int)$userId,
                ]);
                if (!$id) {
                    throw new Exception('Evrak seti kaydedilemedi.');
                }
            } catch (Exception $e) {
                if ($onceki) {
                    $db->execute("UPDATE dbo.Firma_EvrakSetleri SET evrak_set_paylasim_kodu = ? WHERE evrak_set_id = ?", [$paylasimKodu, (int)$onceki['evrak_set_id']]);
                }
                BelgeHelper::dosyaSil($goreliYol);
                throw $e;
            }

            $belgeId = self::firmaBelgesiEkle($db, $firmaId, $userId, $fizikselKlasor . DIRECTORY_SEPARATOR . $kayitAdi, $dosyaAdi, count($uretilen));
            if ($belgeId) {
                $db->execute("UPDATE dbo.Firma_EvrakSetleri SET evrak_set_firma_belge_id = ? WHERE evrak_set_id = ?", [$belgeId, (int)$id]);
            }
        } finally {
            foreach (glob($gecici . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($gecici);
        }

        return [
            'success'      => true,
            'message'      => count($uretilen) . ' evrak hazırlandı' . ($belgeId ? ' ve Firma Belgeleri\'ne eklendi.' : '.'),
            'evrak_set_id' => (int)$id,
            'paylasim_kodu'=> $paylasimKodu,
            'link_devralindi' => (bool)$onceki,
        ];
    }

    /**
     * Seti Firma Belgeleri'ne "KVKK Evrak Seti" tipiyle ekler (dosyanın ayrı kopyası).
     * Tip çoklu yüklemeye kapalı olduğundan firmanın önceki aktif seti pasife alınır, geçmişte kalır.
     * Belge tipi tanımlı değilse sessizce atlanır.
     *
     * @return int|null firma_belge_id
     */
    private static function firmaBelgesiEkle($db, $firmaId, $userId, $kaynakYol, $dosyaAdi, $evrakSayisi) {
        $tip = $db->fetchOne("SELECT belge_tipi_id FROM dbo.tanim_BelgeTipleri WHERE belge_tipi_kod = N'KVKK_EVRAK_SETI' AND belge_tipi_durum = 1");
        $onay = $db->fetchOne("
            SELECT TOP 1 onay_durumu_id FROM dbo.tanim_BelgeOnayDurumlari
            WHERE onay_durumu_varsayilan = 1 AND onay_durumu_durum = 1
            ORDER BY onay_durumu_sira_no
        ");
        if (!$tip || !$onay) {
            return null;
        }

        $uzanti = strtolower(pathinfo($dosyaAdi, PATHINFO_EXTENSION));
        $mimeler = [
            'zip'  => 'application/zip',
            'pdf'  => 'application/pdf',
            'doc'  => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ];
        [$goreliKlasor, $fizikselKlasor] = BelgeHelper::klasorHazirla();
        $yeniAd = BelgeHelper::dosyaAdiUret($uzanti);
        $hedef = $fizikselKlasor . DIRECTORY_SEPARATOR . $yeniAd;
        if (!copy($kaynakYol, $hedef)) {
            return null;
        }

        try {
            $id = $db->insert('dbo.Firma_Belgeleri', [
                'firma_id'                         => (int)$firmaId,
                'belge_tipi_id'                    => (int)$tip['belge_tipi_id'],
                'firma_belge_baslik'               => 'KVKK Evrak Seti - ' . date('d.m.Y'),
                'firma_belge_aciklama'             => $evrakSayisi . ' evrak, Evrak Seti Hazırla sayfasında üretildi.',
                'firma_belge_dosya_adi'            => mb_substr($dosyaAdi, 0, 255),
                'firma_belge_dosya_yolu'           => $goreliKlasor . '/' . $yeniAd,
                'firma_belge_dosya_uzanti'         => $uzanti,
                'firma_belge_dosya_mime'           => $mimeler[$uzanti] ?? 'application/octet-stream',
                'firma_belge_dosya_boyut'          => (int)filesize($hedef),
                'firma_belge_dosya_hash'           => hash_file('sha256', $hedef),
                'firma_belge_gecerlilik_baslangic' => date('Y-m-d'),
                'firma_belge_onay_durumu_id'       => (int)$onay['onay_durumu_id'],
                'firma_belge_durum'                => 1,
                'firma_belge_olusturan_kullanici_id' => (int)$userId,
                'firma_belge_olusturma_tarihi'     => date('Y-m-d H:i:s'),
            ]);
        } catch (Exception $e) {
            // Set üretimi belge kaydına bağlı değildir; hata loglanır, set yine kaydedilir
            error_log('Evrak seti Firma Belgeleri kaydı: ' . $e->getMessage());
            $id = null;
        }
        if (!$id) {
            BelgeHelper::dosyaSil($goreliKlasor . '/' . $yeniAd);
            return null;
        }

        // Önceki aktif set belgesi geçmişe
        $db->execute("
            UPDATE dbo.Firma_Belgeleri
            SET firma_belge_durum = 0, firma_belge_guncelleyen_kullanici_id = ?, firma_belge_guncelleme_tarihi = GETDATE()
            WHERE firma_id = ? AND belge_tipi_id = ? AND firma_belge_durum = 1 AND firma_belge_id <> ?
        ", [(int)$userId, (int)$firmaId, (int)$tip['belge_tipi_id'], (int)$id]);

        return (int)$id;
    }

    /**
     * Aktif setlerin (paylaşım kodu olan) firma bilgileriyle güncelliği.
     * Yalnız setin şablonlarında kullanılan firma değişkenleri karşılaştırılır.
     *
     * @param array $setler [['evrak_set_id','firma_id','evrak_set_degerler','sablon_idler'=>[]], ...]
     * @return array [evrak_set_id => ['Veri Sorumlusunun Adresi', ...]]  (boş dizi = güncel)
     */
    public static function guncellik($db, array $setler) {
        if (!$setler) {
            return [];
        }
        $firmaDegiskenleri = [];
        foreach (self::degiskenler($db) as $d) {
            if ($d['evrak_degisken_kaynak'] === 'firma') {
                $firmaDegiskenleri[$d['evrak_degisken_kod']] = $d['evrak_degisken_etiket'];
            }
        }

        $sablonKullanim = [];
        $tumIdler = array_values(array_unique(array_merge(...array_map(fn($s) => $s['sablon_idler'], $setler))));
        if ($tumIdler) {
            $yt = implode(',', array_fill(0, count($tumIdler), '?'));
            foreach ($db->fetchAll("SELECT evrak_sablon_id, evrak_sablon_dosya_yolu FROM dbo.tanim_EvrakSablonlari WHERE evrak_sablon_id IN ($yt)", $tumIdler) as $s) {
                $yol = $s['evrak_sablon_dosya_yolu'] ? BelgeHelper::tamYol($s['evrak_sablon_dosya_yolu']) : null;
                try {
                    $sablonKullanim[(int)$s['evrak_sablon_id']] = ($yol && strtolower(pathinfo($yol, PATHINFO_EXTENSION)) === 'docx')
                        ? EvrakSablonHelper::degiskenler($yol) : [];
                } catch (Exception $e) {
                    $sablonKullanim[(int)$s['evrak_sablon_id']] = [];
                }
            }
        }

        $guncelDegerler = [];
        $sonuc = [];
        foreach ($setler as $set) {
            $firmaId = (int)$set['firma_id'];
            if (!isset($guncelDegerler[$firmaId])) {
                $guncelDegerler[$firmaId] = self::firmaDegerleri($db, $firmaId)['degerler'];
            }
            $eski = json_decode($set['evrak_set_degerler'] ?? '{}', true) ?: [];
            $kullanilan = [];
            foreach ($set['sablon_idler'] as $sid) {
                $kullanilan = array_merge($kullanilan, $sablonKullanim[(int)$sid] ?? []);
            }
            $farklar = [];
            foreach (array_unique($kullanilan) as $kod) {
                if (isset($firmaDegiskenleri[$kod]) && array_key_exists($kod, $eski)
                    && (string)$eski[$kod] !== (string)($guncelDegerler[$firmaId][$kod] ?? '')) {
                    $farklar[] = $firmaDegiskenleri[$kod];
                }
            }
            $sonuc[(int)$set['evrak_set_id']] = $farklar;
        }
        return $sonuc;
    }

    /**
     * Firmanın aktif (linki olan) setinin güncelliği; set yoksa null
     */
    public static function aktifSetGuncelligi($db, $firmaId) {
        $set = $db->fetchOne("
            SELECT TOP 1 evrak_set_id, evrak_set_firma_id AS firma_id, evrak_set_degerler, evrak_set_sablonlar
            FROM dbo.Firma_EvrakSetleri
            WHERE evrak_set_firma_id = ? AND Durum = 1 AND evrak_set_paylasim_kodu IS NOT NULL
            ORDER BY evrak_set_id DESC
        ", [(int)$firmaId]);
        if (!$set) {
            return null;
        }
        $set['sablon_idler'] = array_column(json_decode($set['evrak_set_sablonlar'] ?? '[]', true) ?: [], 'id');
        return self::guncellik($db, [$set])[(int)$set['evrak_set_id']] ?? [];
    }

    /**
     * ZIP içi klasör yolu: "Aydınlatma/Çalışanlar" → "Aydınlatma/Çalışanlar/" (boşsa kök)
     */
    private static function zipKlasoru($klasor) {
        $parcalar = [];
        foreach (preg_split('#[\\\\/]+#', (string)$klasor) as $p) {
            $p = trim(preg_replace('/[:*?"<>|\x00-\x1F]+/u', ' ', $p), " .");
            if ($p !== '') {
                $parcalar[] = $p;
            }
        }
        return $parcalar ? implode('/', $parcalar) . '/' : '';
    }

    private static function klasorHazirla() {
        $goreli = 'evrak-setleri/' . date('Y') . '/' . date('m');
        $fiziksel = BelgeHelper::kokDizin() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $goreli);
        if (!is_dir($fiziksel) && !@mkdir($fiziksel, 0775, true) && !is_dir($fiziksel)) {
            throw new Exception('Evrak klasörü oluşturulamadı.');
        }
        return [$goreli, $fiziksel];
    }

    /* ------------------------------------------------------------------ */
    /* Geçmiş                                                              */
    /* ------------------------------------------------------------------ */

    private static function filtre($firmaScopeIds, $post) {
        [$sql, $params] = PageAuth::firmaScopeWhere($firmaScopeIds, 'e.evrak_set_firma_id');
        $sql = "e.Durum = 1 AND $sql";

        if (!empty($post['firma_id'])) {
            $sql .= " AND e.evrak_set_firma_id = ?";
            $params[] = (int)$post['firma_id'];
        }
        if (!empty($post['sablon_kod']) && preg_match('/^[A-Z0-9_]{1,50}$/', $post['sablon_kod'])) {
            $sql .= " AND e.evrak_set_sablonlar LIKE ?";
            $params[] = '%"kod":"' . $post['sablon_kod'] . '"%';
        }
        if (!empty($post['olusturan_id'])) {
            $sql .= " AND e.OlusturanKullanici = ?";
            $params[] = (int)$post['olusturan_id'];
        }
        foreach (['tarih_bas' => '>=', 'tarih_bit' => '<'] as $alan => $op) {
            $t = !empty($post[$alan]) ? DateTime::createFromFormat('Y-m-d', $post[$alan]) : false;
            if ($t) {
                if ($alan === 'tarih_bit') {
                    $t->modify('+1 day');
                }
                $sql .= " AND e.OlusturmaTarihi $op ?";
                $params[] = $t->format('Y-m-d');
            }
        }
        $ara = trim((string)($post['search'] ?? ''));
        if ($ara !== '') {
            $sql .= " AND (e.evrak_set_dosya_adi LIKE ? OR EXISTS (SELECT 1 FROM dbo.Firmalar f2 WHERE f2.firma_id = e.evrak_set_firma_id AND (f2.firma_adi LIKE ? OR f2.firma_vkn_tc LIKE ?)))";
            $like = '%' . $ara . '%';
            array_push($params, $like, $like, $like);
        }
        return [$sql, $params];
    }

    public static function listele($db, $firmaScopeIds, $post) {
        $draw   = (int)($post['draw'] ?? 1);
        $start  = max(0, (int)($post['start'] ?? 0));
        $length = (int)($post['length'] ?? 25);
        if ($length <= 0 || $length > 500) {
            $length = 25;
        }

        $kolonlar = [
            0 => 'f.firma_adi',
            2 => 'e.evrak_set_dosya_boyut',
            4 => 'e.OlusturmaTarihi',
        ];
        $kolon = $kolonlar[(int)($post['order'][0]['column'] ?? 4)] ?? 'e.OlusturmaTarihi';
        $yon = strtolower($post['order'][0]['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
        $firmaJoin = $kolon === 'f.firma_adi' ? 'INNER JOIN dbo.Firmalar f ON f.firma_id = e.evrak_set_firma_id' : '';

        [$scopeSql, $scopeParams] = PageAuth::firmaScopeWhere($firmaScopeIds, 'e.evrak_set_firma_id');
        [$filtreSql, $filtreParams] = self::filtre($firmaScopeIds, $post);

        $toplam = (int)($db->fetchOne("SELECT COUNT(*) AS sayi FROM dbo.Firma_EvrakSetleri e WHERE e.Durum = 1 AND $scopeSql", $scopeParams)['sayi'] ?? 0);
        $filtreli = (int)($db->fetchOne("SELECT COUNT(*) AS sayi FROM dbo.Firma_EvrakSetleri e WHERE $filtreSql", $filtreParams)['sayi'] ?? 0);

        $satirlar = $db->fetchAll("
            WITH Sayfa AS (
                SELECT e.evrak_set_id,
                       ROW_NUMBER() OVER (ORDER BY $kolon $yon, e.evrak_set_id DESC) AS sira
                FROM dbo.Firma_EvrakSetleri e
                $firmaJoin
                WHERE $filtreSql
                ORDER BY $kolon $yon, e.evrak_set_id DESC
                OFFSET ? ROWS FETCH NEXT ? ROWS ONLY
            )
            SELECT e.evrak_set_id, e.evrak_set_firma_id AS firma_id, f.firma_adi, f.firma_vkn_tc,
                   e.evrak_set_sablonlar, e.evrak_set_dosya_adi, e.evrak_set_dosya_boyut, e.evrak_set_paylasim_kodu AS paylasim_kodu,
                   e.evrak_set_degerler, e.evrak_set_firma_belge_id AS firma_belge_id,
                   CONVERT(VARCHAR(19), e.OlusturmaTarihi, 120) AS tarih,
                   NULLIF(LTRIM(RTRIM(ISNULL(k.kullanici_ad, '') + ' ' + ISNULL(k.kullanici_soyad, ''))), '') AS olusturan
            FROM Sayfa p
            INNER JOIN dbo.Firma_EvrakSetleri e ON e.evrak_set_id = p.evrak_set_id
            INNER JOIN dbo.Firmalar f ON f.firma_id = e.evrak_set_firma_id
            LEFT JOIN dbo.kullanicilar k ON k.kullanici_id = e.OlusturanKullanici
            ORDER BY p.sira
        ", array_merge($filtreParams, [$start, $length]));

        $aktifler = [];
        foreach ($satirlar as &$s) {
            $s['sablonlar'] = json_decode($s['evrak_set_sablonlar'] ?? '[]', true) ?: [];
            unset($s['evrak_set_sablonlar']);
            if ($s['paylasim_kodu']) {
                $aktifler[] = [
                    'evrak_set_id'       => $s['evrak_set_id'],
                    'firma_id'           => $s['firma_id'],
                    'evrak_set_degerler' => $s['evrak_set_degerler'],
                    'sablon_idler'       => array_column($s['sablonlar'], 'id'),
                ];
            }
        }
        unset($s);

        // Aktif setlerde (linki olan) firma bilgisi değiştiyse değişen alanlar
        $guncellik = self::guncellik($db, $aktifler);
        foreach ($satirlar as &$s) {
            $s['degisen_alanlar'] = $guncellik[(int)$s['evrak_set_id']] ?? [];
            unset($s['evrak_set_degerler']);
        }
        unset($s);

        return ['draw' => $draw, 'recordsTotal' => $toplam, 'recordsFiltered' => $filtreli, 'data' => $satirlar];
    }

    public static function istatistik($db, $firmaScopeIds) {
        [$scopeSql, $scopeParams] = PageAuth::firmaScopeWhere($firmaScopeIds, 'e.evrak_set_firma_id');
        $ozet = $db->fetchOne("
            SELECT COUNT(*) AS toplam,
                   SUM(CASE WHEN e.OlusturmaTarihi >= DATEFROMPARTS(YEAR(GETDATE()), MONTH(GETDATE()), 1) THEN 1 ELSE 0 END) AS bu_ay,
                   COUNT(DISTINCT e.evrak_set_firma_id) AS firma
            FROM dbo.Firma_EvrakSetleri e
            WHERE e.Durum = 1 AND $scopeSql
        ", $scopeParams);
        [$sablonSql, $sablonParams] = PageAuth::firmaScopeWhere($firmaScopeIds, 'evrak_sablon_firma_id');
        $sablon = $db->fetchOne("
            SELECT COUNT(*) AS sayi FROM dbo.tanim_EvrakSablonlari
            WHERE Durum = 1 AND (evrak_sablon_firma_id IS NULL OR $sablonSql)
        ", $sablonParams);
        return [
            'toplam' => (int)($ozet['toplam'] ?? 0),
            'bu_ay'  => (int)($ozet['bu_ay'] ?? 0),
            'firma'  => (int)($ozet['firma'] ?? 0),
            'sablon' => (int)($sablon['sayi'] ?? 0),
        ];
    }

    public static function olusturanlar($db, $firmaScopeIds) {
        [$scopeSql, $scopeParams] = PageAuth::firmaScopeWhere($firmaScopeIds, 'e.evrak_set_firma_id');
        return $db->fetchAll("
            SELECT k.kullanici_id, LTRIM(RTRIM(ISNULL(k.kullanici_ad, '') + ' ' + ISNULL(k.kullanici_soyad, ''))) AS ad
            FROM dbo.kullanicilar k
            WHERE k.kullanici_id IN (SELECT DISTINCT e.OlusturanKullanici FROM dbo.Firma_EvrakSetleri e WHERE e.Durum = 1 AND $scopeSql)
            ORDER BY ad
        ", $scopeParams);
    }

    public static function getir($db, $firmaScopeIds, $id) {
        $kayit = $db->fetchOne("SELECT * FROM dbo.Firma_EvrakSetleri WHERE evrak_set_id = ? AND Durum = 1", [(int)$id]);
        if (!$kayit || !self::kapsamda($firmaScopeIds, $kayit['evrak_set_firma_id'])) {
            return null;
        }
        return $kayit;
    }

    /**
     * Herkese açık link (/evrak/<kod>) için set: yetki kontrolü yok, kod tahmin edilemez (64 hex)
     */
    public static function paylasimGetir($db, $kod) {
        if (!is_string($kod) || !preg_match('/^[a-f0-9]{64}$/', $kod)) {
            return null;
        }
        return $db->fetchOne("
            SELECT e.evrak_set_id, e.evrak_set_dosya_yolu, e.evrak_set_dosya_adi, e.evrak_set_dosya_boyut, e.evrak_set_sablonlar,
                   CONVERT(VARCHAR(10), e.OlusturmaTarihi, 104) AS hazirlanma_tarihi,
                   ISNULL(NULLIF(f.firma_ticari_unvan, N''), f.firma_adi) AS firma_unvan
            FROM dbo.Firma_EvrakSetleri e
            INNER JOIN dbo.Firmalar f ON f.firma_id = e.evrak_set_firma_id
            WHERE e.evrak_set_paylasim_kodu = ? AND e.Durum = 1
        ", [$kod]) ?: null;
    }

    /**
     * Setteki evraklar. ZIP içindeki sıra, evrak_set_sablonlar sırasıyla aynıdır (bkz. hazirla).
     * Anahtar dosya adından üretilir; set yeniden hazırlansa da aynı evrakı gösterir.
     *
     * @return array [['anahtar','adi','dosya_adi','klasor','uzanti','boyut','sira'], ...]  (sira: ZIP dizini, tek dosyada null)
     */
    public static function evraklar($kayit, $tamYol) {
        $dosyalar = [];
        if (strtolower(pathinfo($tamYol, PATHINFO_EXTENSION)) === 'zip') {
            $zip = new ZipArchive();
            if ($zip->open($tamYol, ZipArchive::RDONLY) !== true) {
                throw new Exception('Evrak seti açılamadı.');
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $s = $zip->statIndex($i);
                $dosyalar[] = [$s['name'], (int)$s['size'], $i];
            }
            $zip->close();
        } else {
            $dosyalar[] = [$kayit['evrak_set_dosya_adi'], (int)filesize($tamYol), null];
        }

        $adlar = array_column(json_decode($kayit['evrak_set_sablonlar'] ?? '[]', true) ?: [], 'adi');
        $adlarUygun = count($adlar) === count($dosyalar);

        $evraklar = [];
        foreach ($dosyalar as $n => [$yol, $boyut, $sira]) {
            $bolme = strrpos($yol, '/');
            $dosyaAdi = $bolme === false ? $yol : substr($yol, $bolme + 1);
            $nokta = strrpos($dosyaAdi, '.');
            $evraklar[] = [
                'anahtar'   => substr(sha1($yol), 0, 16),
                'adi'       => $adlarUygun ? $adlar[$n] : ($nokta ? substr($dosyaAdi, 0, $nokta) : $dosyaAdi),
                'dosya_adi' => $dosyaAdi,
                'klasor'    => $bolme === false ? '' : substr($yol, 0, $bolme),
                'uzanti'    => $nokta === false ? '' : strtolower(substr($dosyaAdi, $nokta + 1)),
                'boyut'     => $boyut,
                'sira'      => $sira,
            ];
        }
        return $evraklar;
    }

    public static function sil($db, $firmaScopeIds, $permissions, $userId, $id) {
        if (empty($permissions['can_delete'])) {
            return ['success' => false, 'message' => 'Silme yetkiniz yok.'];
        }
        $kayit = self::getir($db, $firmaScopeIds, $id);
        if (!$kayit) {
            return ['success' => false, 'message' => 'Kayıt bulunamadı.'];
        }
        BelgeHelper::dosyaSil($kayit['evrak_set_dosya_yolu']);
        $db->execute("
            UPDATE dbo.Firma_EvrakSetleri
            SET Durum = 0, GuncelleyenKullanici = ?, GuncellemeTarihi = GETDATE()
            WHERE evrak_set_id = ?
        ", [(int)$userId, (int)$kayit['evrak_set_id']]);
        return ['success' => true, 'message' => 'Evrak seti silindi.'];
    }

    /* ------------------------------------------------------------------ */
    /* Şablon yönetimi                                                     */
    /* ------------------------------------------------------------------ */

    /** Kapsam dışındaki firmaya özel şablon bulunamadı sayılır */
    public static function sablonGetir($db, $firmaScopeIds, $id) {
        $s = $db->fetchOne("
            SELECT s.*, f.firma_adi AS sablon_firma_adi
            FROM dbo.tanim_EvrakSablonlari s
            LEFT JOIN dbo.Firmalar f ON f.firma_id = s.evrak_sablon_firma_id
            WHERE s.evrak_sablon_id = ?
        ", [(int)$id]);
        return $s && ($s['evrak_sablon_firma_id'] === null || self::kapsamda($firmaScopeIds, $s['evrak_sablon_firma_id'])) ? $s : null;
    }

    public static function sablonKaydet($db, $firmaScopeIds, $permissions, $userId, $post, $files) {
        $id = (int)($post['evrak_sablon_id'] ?? 0);
        if (($id > 0 && empty($permissions['can_edit'])) || ($id === 0 && empty($permissions['can_add']))) {
            return ['success' => false, 'message' => 'Bu işlem için yetkiniz yok.'];
        }

        $kod = strtoupper(trim((string)($post['evrak_sablon_kod'] ?? '')));
        $adi = trim((string)($post['evrak_sablon_adi'] ?? ''));
        $aciklama = trim((string)($post['evrak_sablon_aciklama'] ?? ''));
        $ciktiAdi = trim((string)($post['evrak_sablon_cikti_adi'] ?? ''));
        $klasorAdi = trim((string)($post['evrak_sablon_klasor'] ?? ''), " /\\");
        $sira = (int)($post['evrak_sablon_sira_no'] ?? 0);
        $ozelFirmaId = (int)($post['evrak_sablon_firma_id'] ?? 0) ?: null;
        $durum = !empty($post['Durum']) ? 1 : 0;

        if (!preg_match('/^[A-Z0-9_]{2,50}$/', $kod)) {
            return ['success' => false, 'message' => 'Kod 2-50 karakter; büyük harf, rakam ve alt çizgi içermeli.'];
        }
        if ($adi === '' || mb_strlen($adi) > 150) {
            return ['success' => false, 'message' => 'Şablon adı zorunludur (en fazla 150 karakter).'];
        }
        if ($ciktiAdi === '' || mb_strlen($ciktiAdi) > 200) {
            return ['success' => false, 'message' => 'Çıktı dosya adı zorunludur (en fazla 200 karakter).'];
        }
        if (mb_strlen($aciklama) > 500) {
            return ['success' => false, 'message' => 'Açıklama en fazla 500 karakter olabilir.'];
        }
        if (mb_strlen($klasorAdi) > 200) {
            return ['success' => false, 'message' => 'Klasör en fazla 200 karakter olabilir.'];
        }
        if ($ozelFirmaId !== null && (!self::kapsamda($firmaScopeIds, $ozelFirmaId)
            || !$db->fetchOne("SELECT firma_id FROM dbo.Firmalar WHERE firma_id = ?", [$ozelFirmaId]))) {
            return ['success' => false, 'message' => 'Firmaya özel seçimi geçersiz.'];
        }

        $cakisan = $db->fetchOne("SELECT evrak_sablon_id FROM dbo.tanim_EvrakSablonlari WHERE evrak_sablon_kod = ? AND evrak_sablon_id <> ?", [$kod, $id]);
        if ($cakisan) {
            return ['success' => false, 'message' => 'Bu kod başka bir şablonda kullanılıyor.'];
        }

        $mevcut = $id > 0 ? self::sablonGetir($db, $firmaScopeIds, $id) : null;
        if ($id > 0 && !$mevcut) {
            return ['success' => false, 'message' => 'Şablon bulunamadı.'];
        }

        // Kurallar yalnız form gönderdiyse değişir
        $kurallar = null;
        if (!empty($post['kurallar_gonderildi'])) {
            $cozum = self::kurallariCoz($db, $post['kural'] ?? []);
            if ($cozum['hata'] !== null) {
                return ['success' => false, 'message' => $cozum['hata']];
            }
            $kurallar = $cozum['kurallar'];
        }

        // Dosya
        $yeniYol = null;
        $dosya = $files['sablon_dosya'] ?? null;
        $dosyaGeldi = $dosya && ($dosya['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        if (!$dosyaGeldi && !$mevcut) {
            return ['success' => false, 'message' => 'Şablon dosyası (DOCX, DOC veya PDF) seçin.'];
        }
        if ($dosyaGeldi) {
            if ($dosya['error'] !== UPLOAD_ERR_OK) {
                return ['success' => false, 'message' => BelgeHelper::yuklemeHatasi($dosya['error'])];
            }
            $uzanti = strtolower(pathinfo($dosya['name'], PATHINFO_EXTENSION));
            if (!in_array($uzanti, self::SABLON_UZANTILARI, true)) {
                return ['success' => false, 'message' => 'Yalnızca DOCX, DOC veya PDF dosyası yüklenebilir.'];
            }
            if ($dosya['size'] > self::SABLON_MAX_MB * 1024 * 1024) {
                return ['success' => false, 'message' => 'Dosya en fazla ' . self::SABLON_MAX_MB . ' MB olabilir.'];
            }
            // DOC ve PDF doldurulmaz, sete olduğu gibi eklenir
            if ($uzanti === 'docx') {
                $zip = new ZipArchive();
                if ($zip->open($dosya['tmp_name']) !== true || $zip->locateName('word/document.xml') === false) {
                    return ['success' => false, 'message' => 'Dosya geçerli bir Word (DOCX) belgesi değil.'];
                }
                $zip->close();

                // Tanımsız değişken kontrolü
                $tanimli = array_column(self::degiskenler($db), 'evrak_degisken_kod');
                $tanimsiz = array_diff(EvrakSablonHelper::degiskenler($dosya['tmp_name']), $tanimli);
                if ($tanimsiz) {
                    return ['success' => false, 'message' => 'Şablonda tanımsız değişken var: {{' . implode('}}, {{', $tanimsiz) . '}}'];
                }
            }

            $klasor = BelgeHelper::kokDizin() . DIRECTORY_SEPARATOR . 'sablonlar';
            if (!is_dir($klasor) && !@mkdir($klasor, 0775, true) && !is_dir($klasor)) {
                throw new Exception('Şablon klasörü oluşturulamadı.');
            }
            $kayitAdi = strtolower(str_replace('_', '-', $kod)) . '-' . bin2hex(random_bytes(4)) . '.' . $uzanti;
            if (!move_uploaded_file($dosya['tmp_name'], $klasor . DIRECTORY_SEPARATOR . $kayitAdi)) {
                throw new Exception('Şablon dosyası kaydedilemedi.');
            }
            $yeniYol = 'sablonlar/' . $kayitAdi;
        }

        $veri = [
            'evrak_sablon_kod'       => $kod,
            'evrak_sablon_adi'       => $adi,
            'evrak_sablon_aciklama'  => $aciklama !== '' ? $aciklama : null,
            'evrak_sablon_cikti_adi' => $ciktiAdi,
            'evrak_sablon_klasor'    => $klasorAdi !== '' ? $klasorAdi : null,
            'evrak_sablon_sira_no'   => $sira,
            'evrak_sablon_firma_id'  => $ozelFirmaId,
            'Durum'                  => $durum,
        ];
        if ($yeniYol) {
            $veri['evrak_sablon_dosya_yolu'] = $yeniYol;
        }

        // Şablon ve kuralları birlikte yazılır; biri hata verirse ikisi de geri alınır
        $conn = $db->getConnection();
        if (!sqlsrv_begin_transaction($conn)) {
            throw new Exception('İşlem başlatılamadı.');
        }
        try {
            if ($mevcut) {
                $veri['GuncelleyenKullanici'] = (int)$userId;
                $set = implode(', ', array_map(function ($k) { return "$k = ?"; }, array_keys($veri)));
                if (!$db->execute("UPDATE dbo.tanim_EvrakSablonlari SET $set, GuncellemeTarihi = GETDATE() WHERE evrak_sablon_id = ?",
                    array_merge(array_values($veri), [$id]))) {
                    throw new Exception('Şablon güncellenemedi.');
                }
            } else {
                $veri['OlusturanKullanici'] = (int)$userId;
                $id = (int)$db->insert('dbo.tanim_EvrakSablonlari', $veri);
            }
            if ($kurallar !== null) {
                self::kurallariYaz($db, $id, $kurallar, $userId);
            }
            if (!sqlsrv_commit($conn)) {
                throw new Exception('Şablon kaydedilemedi.');
            }
        } catch (Throwable $e) {
            sqlsrv_rollback($conn);
            if ($yeniYol) {
                BelgeHelper::dosyaSil($yeniYol);
            }
            throw $e;
        }

        if ($mevcut && $yeniYol && $mevcut['evrak_sablon_dosya_yolu']) {
            BelgeHelper::dosyaSil($mevcut['evrak_sablon_dosya_yolu']);
        }
        return ['success' => true, 'message' => $mevcut ? 'Şablon güncellendi.' : 'Şablon eklendi.'];
    }

    public static function sablonSil($db, $firmaScopeIds, $permissions, $userId, $id) {
        if (empty($permissions['can_delete'])) {
            return ['success' => false, 'message' => 'Silme yetkiniz yok.'];
        }
        $s = self::sablonGetir($db, $firmaScopeIds, $id);
        if (!$s) {
            return ['success' => false, 'message' => 'Şablon bulunamadı.'];
        }
        // Geçmiş kayıtları şablonu adıyla tuttuğu için kayıt pasife alınır, dosya korunur
        $db->execute("
            UPDATE dbo.tanim_EvrakSablonlari
            SET Durum = 0, GuncelleyenKullanici = ?, GuncellemeTarihi = GETDATE()
            WHERE evrak_sablon_id = ?
        ", [(int)$userId, (int)$id]);
        return ['success' => true, 'message' => 'Şablon pasife alındı.'];
    }

    /* ------------------------------------------------------------------ */

    public static function kapsamda($firmaScopeIds, $firmaId) {
        return $firmaScopeIds === null || in_array((int)$firmaId, $firmaScopeIds, true);
    }

    /**
     * Dosyayı indirme olarak gönderir
     */
    public static function gonder($tamYol, $indirmeAdi, $mime, $goster = false, $zipSira = null) {
        $icerik = null;
        if ($zipSira !== null) {
            $zip = new ZipArchive();
            $icerik = $zip->open($tamYol, ZipArchive::RDONLY) === true ? $zip->getFromIndex($zipSira) : false;
            if ($icerik === false) {
                throw new Exception('Evrak okunamadı.');
            }
            $zip->close();
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . ($icerik === null ? filesize($tamYol) : strlen($icerik)));
        header('Content-Disposition: ' . ($goster ? 'inline' : 'attachment') . '; filename="' . rawurlencode($indirmeAdi) . '"; filename*=UTF-8\'\'' . rawurlencode($indirmeAdi));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=0, no-cache');
        header('Pragma: no-cache');
        if ($icerik === null) {
            readfile($tamYol);
        } else {
            echo $icerik;
        }
        exit;
    }
}
