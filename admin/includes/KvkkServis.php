<?php
/**
 * KVKK modülleri (Envanter, Yetki Matrisi) ortak tanımları
 *
 * tanim_KvkkSecenekler tablosundaki kvkk_secenek_tip değerlerinin anlamı burada tutulur.
 * Liste içerikleri DB'dedir; burada yalnız tipin davranışı (üst tip, sektör, özel nitelik, sistem) vardır.
 */

class KvkkServis {

    /**
     * ust     : bu tipteki kayıt hangi tipteki kayda bağlıdır (null = bağımsız)
     * sektor  : kayda sektör atanabilir mi (faaliyet sektörü departmandan alır)
     * ozel    : özel nitelikli işareti kullanıcıya açık mı (veri türü kategoriden alır)
     * sistem  : kod tarafından kullanılır; eklenemez, silinemez, yalnız ad/açıklama/sıra değişir
     */
    const TIPLER = [
        'sektor'          => ['adi' => 'Sektör',              'ust' => null,              'sektor' => false, 'ozel' => false, 'sistem' => false],
        'departman'       => ['adi' => 'Departman Önerisi',   'ust' => null,              'sektor' => true,  'ozel' => false, 'sistem' => false],
        'faaliyet'        => ['adi' => 'Faaliyet Önerisi',    'ust' => 'departman',       'sektor' => false, 'ozel' => false, 'sistem' => false],
        'veri_kategorisi' => ['adi' => 'Veri Kategorisi',     'ust' => null,              'sektor' => false, 'ozel' => true,  'sistem' => false],
        'veri_turu'       => ['adi' => 'Veri Türü',           'ust' => 'veri_kategorisi', 'sektor' => false, 'ozel' => false, 'sistem' => false],
        'isleme_amaci'    => ['adi' => 'İşleme Amacı',        'ust' => null,              'sektor' => false, 'ozel' => false, 'sistem' => false],
        'kisi_grubu'      => ['adi' => 'Veri Konusu Kişi Grubu', 'ust' => null,           'sektor' => false, 'ozel' => false, 'sistem' => false],
        'alici_grubu'     => ['adi' => 'Alıcı Grubu',         'ust' => null,              'sektor' => false, 'ozel' => false, 'sistem' => false],
        'toplama_kanali'  => ['adi' => 'Veri Toplama Kanalı', 'ust' => null,              'sektor' => false, 'ozel' => false, 'sistem' => false],
        'saklama_ortami'  => ['adi' => 'Saklama Ortamı',      'ust' => null,              'sektor' => false, 'ozel' => false, 'sistem' => false],
        'imha_yontemi'    => ['adi' => 'İmha Yöntemi',        'ust' => null,              'sektor' => false, 'ozel' => false, 'sistem' => false],
        'teknik_tedbir'   => ['adi' => 'Teknik Tedbir',       'ust' => null,              'sektor' => false, 'ozel' => false, 'sistem' => false],
        'idari_tedbir'    => ['adi' => 'İdari Tedbir',        'ust' => null,              'sektor' => false, 'ozel' => false, 'sistem' => false],
        'kayit_durumu'    => ['adi' => 'Kayıt Durumu',        'ust' => null,              'sektor' => false, 'ozel' => false, 'sistem' => true],
        'tedbir_durumu'   => ['adi' => 'Tedbir Durumu',       'ust' => null,              'sektor' => false, 'ozel' => false, 'sistem' => true],
        'risk_seviyesi'   => ['adi' => 'Risk Seviyesi',       'ust' => null,              'sektor' => false, 'ozel' => false, 'sistem' => true],
        'risk_durumu'     => ['adi' => 'Risk Durumu',         'ust' => null,              'sektor' => false, 'ozel' => false, 'sistem' => true],
        'alici_rolu'      => ['adi' => 'Alıcı Rolü',          'ust' => null,              'sektor' => false, 'ozel' => false, 'sistem' => true],
        'verbis_durumu'   => ['adi' => 'VERBİS Durumu',       'ust' => null,              'sektor' => false, 'ozel' => false, 'sistem' => true],
    ];

    public static function tip($tip) {
        return self::TIPLER[$tip] ?? null;
    }

    /**
     * Seçeneğin kullanıldığı yerler (silme kontrolü). Boş dizi = serbest.
     */
    public static function secenekKullanimi($db, $id) {
        $r = $db->fetchOne("
            SELECT
                (SELECT COUNT(*) FROM dbo.tanim_KvkkSecenekler WHERE kvkk_secenek_ust_id = ? OR kvkk_secenek_sektor_id = ?) AS alt_kayit,
                (SELECT COUNT(*) FROM dbo.Kvkk_Departmanlar WHERE kvkk_departman_secenek_id = ?) AS departman,
                (SELECT COUNT(*) FROM dbo.Kvkk_Faaliyetler WHERE kvkk_faaliyet_secenek_id = ? OR kvkk_faaliyet_durum_id = ?) AS faaliyet,
                (SELECT COUNT(*) FROM dbo.Kvkk_EnvanterKayitlari
                  WHERE kvkk_kayit_veri_turu_id = ? OR kvkk_kayit_durum_id = ?) AS envanter,
                (SELECT COUNT(*) FROM dbo.Kvkk_Iliskiler
                  WHERE kvkk_iliski_secenek_id = ? OR kvkk_iliski_alici_rolu_id = ? OR kvkk_iliski_tedbir_durum_id = ?) AS iliski,
                (SELECT COUNT(*) FROM dbo.Kvkk_Riskler WHERE kvkk_risk_seviye_id = ? OR kvkk_risk_durum_id = ?) AS risk,
                (SELECT COUNT(*) FROM dbo.Kvkk_Versiyonlar WHERE kvkk_versiyon_durum_id = ?) AS versiyon,
                (SELECT COUNT(*) FROM dbo.Firmalar WHERE firma_sektor_id = ?) AS firma_sektor,
                (SELECT COUNT(*) FROM dbo.tanim_EvrakSablonKurallari WHERE evrak_kural_sektor_id = ?) AS evrak_kural,
                (SELECT COUNT(*) FROM dbo.tanim_SektorFaaliyetKodlari WHERE sektor_faaliyet_sektor_id = ?) AS faaliyet_kodu
        ", array_fill(0, 16, $id));

        $etiketler = [
            'alt_kayit' => 'alt tanım',
            'departman' => 'firma departmanı',
            'faaliyet'  => 'firma faaliyeti',
            'envanter'  => 'envanter kaydı',
            'iliski'    => 'envanter ilişkisi',
            'risk'      => 'risk kaydı',
            'versiyon'  => 'versiyon',
            'firma_sektor'  => 'firma sektörü',
            'evrak_kural'   => 'evrak şablonu kuralı',
            'faaliyet_kodu' => 'faaliyet kodu eşlemesi',
        ];

        $kullanim = [];
        foreach ($etiketler as $alan => $etiket) {
            if (!empty($r[$alan])) {
                $kullanim[] = $r[$alan] . ' ' . $etiket;
            }
        }
        return $kullanim;
    }

    /* =========================================================
       ENVANTER
       ========================================================= */

    /** Bu durumlara geçmek için amaç, kişi grubu, hukuki sebep ve saklama süresi dolu olmalı */
    const ONAY_DURUMLARI = ['onay_bekliyor', 'onaylandi'];

    public static function kapsamda($firmaScopeIds, $firmaId) {
        return $firmaScopeIds === null || in_array((int)$firmaId, $firmaScopeIds, true);
    }

    public static function secenekIdByKod($db, $tip, $kod) {
        $r = $db->fetchOne(
            "SELECT kvkk_secenek_id FROM dbo.tanim_KvkkSecenekler WHERE kvkk_secenek_tip = ? AND kvkk_secenek_kod = ?",
            [$tip, $kod]
        );
        return $r ? (int)$r['kvkk_secenek_id'] : null;
    }

    /**
     * Modal ve filtrelerde kullanılan aktif tanımlar
     */
    public static function envanterTanimlari($db) {
        $secenekler = $db->fetchAll("
            SELECT s.kvkk_secenek_id AS id, s.kvkk_secenek_tip AS tip, s.kvkk_secenek_kod AS kod,
                   s.kvkk_secenek_adi AS adi, s.kvkk_secenek_aciklama AS aciklama,
                   s.kvkk_secenek_ust_id AS ust_id, s.kvkk_secenek_ozel_nitelikli AS ozel,
                   s.kvkk_secenek_onaylandi AS onay, sek.kvkk_secenek_adi AS sektor
            FROM dbo.tanim_KvkkSecenekler s
            LEFT JOIN dbo.tanim_KvkkSecenekler u ON u.kvkk_secenek_id = s.kvkk_secenek_ust_id
            LEFT JOIN dbo.tanim_KvkkSecenekler sek ON sek.kvkk_secenek_id = s.kvkk_secenek_sektor_id
            WHERE s.Durum = 1
              AND s.kvkk_secenek_tip IN ('departman','faaliyet','veri_kategorisi','veri_turu','isleme_amaci',
                                         'kisi_grubu','alici_grubu','imha_yontemi','kayit_durumu')
            ORDER BY s.kvkk_secenek_tip, u.kvkk_secenek_sira_no, s.kvkk_secenek_sira_no, s.kvkk_secenek_adi
        ");

        $grup = [];
        foreach ($secenekler as $s) {
            $grup[$s['tip']][] = $s;
        }

        $grup['hukuki_sebep'] = $db->fetchAll("
            SELECT kvkk_hukuki_sebep_id AS id, kvkk_hukuki_sebep_madde AS madde, kvkk_hukuki_sebep_fikra AS fikra,
                   kvkk_hukuki_sebep_bent AS bent, kvkk_hukuki_sebep_adi AS adi, kvkk_hukuki_sebep_aciklama AS aciklama,
                   kvkk_hukuki_sebep_ozel_nitelikli AS ozel, kvkk_hukuki_sebep_acik_riza AS acik_riza,
                   kvkk_hukuki_sebep_onaylandi AS onay
            FROM dbo.tanim_KvkkHukukiSebepler
            WHERE Durum = 1
            ORDER BY kvkk_hukuki_sebep_sira_no
        ");

        return $grup;
    }

    /**
     * Firmanın departman ve faaliyetleri (filtre + modal)
     */
    public static function firmaYapisi($db, $firmaScopeIds, $firmaId) {
        if (!self::kapsamda($firmaScopeIds, $firmaId)) {
            return ['departmanlar' => [], 'faaliyetler' => []];
        }
        return [
            'departmanlar' => $db->fetchAll("
                SELECT kvkk_departman_id AS id, kvkk_departman_adi AS adi, kvkk_departman_secenek_id AS secenek_id
                FROM dbo.Kvkk_Departmanlar
                WHERE kvkk_departman_firma_id = ? AND Durum = 1
                ORDER BY kvkk_departman_sira_no, kvkk_departman_adi
            ", [(int)$firmaId]),
            'faaliyetler' => $db->fetchAll("
                SELECT kvkk_faaliyet_id AS id, kvkk_faaliyet_departman_id AS departman_id, kvkk_faaliyet_adi AS adi,
                       kvkk_faaliyet_surec_adi AS surec, kvkk_faaliyet_secenek_id AS secenek_id
                FROM dbo.Kvkk_Faaliyetler
                WHERE kvkk_faaliyet_firma_id = ? AND Durum = 1
                ORDER BY kvkk_faaliyet_sira_no, kvkk_faaliyet_adi
            ", [(int)$firmaId]),
        ];
    }

    private static function envanterFiltre($firmaScopeIds, $post) {
        [$sql, $params] = PageAuth::firmaScopeWhere($firmaScopeIds, 'fa.kvkk_faaliyet_firma_id');
        $sql = "k.Durum = 1 AND $sql";

        $tekil = [
            'firma_id'     => 'fa.kvkk_faaliyet_firma_id',
            'departman_id' => 'fa.kvkk_faaliyet_departman_id',
            'durum_id'     => 'k.kvkk_kayit_durum_id',
            'veri_turu_id' => 'k.kvkk_kayit_veri_turu_id',
        ];
        foreach ($tekil as $alan => $kolon) {
            if (!empty($post[$alan])) {
                $sql .= " AND $kolon = ?";
                $params[] = (int)$post[$alan];
            }
        }
        if (!empty($post['kategori_id'])) {
            $sql .= " AND k.kvkk_kayit_veri_turu_id IN (SELECT kvkk_secenek_id FROM dbo.tanim_KvkkSecenekler WHERE kvkk_secenek_ust_id = ?)";
            $params[] = (int)$post['kategori_id'];
        }
        if (isset($post['ozel']) && $post['ozel'] !== '') {
            $sql .= " AND k.kvkk_kayit_ozel_nitelikli = ?";
            $params[] = (int)$post['ozel'];
        }
        if (isset($post['yurtdisi']) && $post['yurtdisi'] !== '') {
            $sql .= " AND k.kvkk_kayit_yurtdisi = ?";
            $params[] = (int)$post['yurtdisi'];
        }
        if (!empty($post['kisi_grubu_id'])) {
            $sql .= " AND EXISTS (SELECT 1 FROM dbo.Kvkk_Iliskiler i WHERE i.kvkk_iliski_kayit_id = k.kvkk_kayit_id AND i.kvkk_iliski_tip = 'kisi_grubu' AND i.kvkk_iliski_secenek_id = ?)";
            $params[] = (int)$post['kisi_grubu_id'];
        }
        if (!empty($post['eksik'])) {
            // Onay için gereken bilgilerden biri eksik olanlar
            $sql .= " AND (" . self::eksikSql() . ")";
        }
        $ara = trim((string)($post['search'] ?? ''));
        if ($ara !== '') {
            $like = '%' . $ara . '%';
            $sql .= " AND (fa.kvkk_faaliyet_adi LIKE ? OR fa.kvkk_faaliyet_surec_adi LIKE ? OR k.kvkk_kayit_veri_turu_serbest LIKE ?
                       OR EXISTS (SELECT 1 FROM dbo.tanim_KvkkSecenekler v WHERE v.kvkk_secenek_id = k.kvkk_kayit_veri_turu_id AND v.kvkk_secenek_adi LIKE ?)
                       OR EXISTS (SELECT 1 FROM dbo.Kvkk_Departmanlar d2 WHERE d2.kvkk_departman_id = fa.kvkk_faaliyet_departman_id AND d2.kvkk_departman_adi LIKE ?))";
            array_push($params, $like, $like, $like, $like, $like);
        }
        return [$sql, $params];
    }

    /** k = Kvkk_EnvanterKayitlari: amaç, kişi grubu, hukuki sebep veya saklama süresi eksik */
    private static function eksikSql() {
        return "k.kvkk_kayit_saklama_suresi IS NULL
             OR NOT EXISTS (SELECT 1 FROM dbo.Kvkk_Iliskiler i WHERE i.kvkk_iliski_kayit_id = k.kvkk_kayit_id AND i.kvkk_iliski_tip = 'isleme_amaci')
             OR NOT EXISTS (SELECT 1 FROM dbo.Kvkk_Iliskiler i WHERE i.kvkk_iliski_kayit_id = k.kvkk_kayit_id AND i.kvkk_iliski_tip = 'kisi_grubu')
             OR NOT EXISTS (SELECT 1 FROM dbo.Kvkk_Iliskiler i WHERE i.kvkk_iliski_kayit_id = k.kvkk_kayit_id AND i.kvkk_iliski_tip = 'hukuki_sebep')";
    }

    /**
     * Server-side DataTables listesi (iki aşamalı: CTE sayfa ID'leri, dış sorgu ağır alanlar)
     */
    public static function envanterListele($db, $firmaScopeIds, $post) {
        $draw   = (int)($post['draw'] ?? 1);
        $start  = max(0, (int)($post['start'] ?? 0));
        $length = (int)($post['length'] ?? 25);
        if ($length <= 0 || $length > 500) {
            $length = 25;
        }

        // Kolon index -> sıralama ifadesi (whitelist)
        $kolonlar = [
            0  => 'f.firma_adi',
            1  => 'd.kvkk_departman_adi',
            2  => 'fa.kvkk_faaliyet_adi',
            3  => 'kat.kvkk_secenek_adi',
            4  => 'ISNULL(v.kvkk_secenek_adi, k.kvkk_kayit_veri_turu_serbest)',
            10 => 'du.kvkk_secenek_sira_no',
        ];
        $kolonNo = (int)($post['order'][0]['column'] ?? 0);
        $kolon = $kolonlar[$kolonNo] ?? 'f.firma_adi';
        $yon = strtolower($post['order'][0]['dir'] ?? 'asc') === 'desc' ? 'DESC' : 'ASC';

        // Yalnız sıralamada gereken JOIN'ler CTE'ye girer
        $joinler = 'INNER JOIN dbo.Kvkk_Faaliyetler fa ON fa.kvkk_faaliyet_id = k.kvkk_kayit_faaliyet_id';
        if ($kolonNo === 0) {
            $joinler .= ' INNER JOIN dbo.Firmalar f ON f.firma_id = fa.kvkk_faaliyet_firma_id';
        }
        if ($kolonNo === 1 || $kolonNo === 0) {
            $joinler .= ' INNER JOIN dbo.Kvkk_Departmanlar d ON d.kvkk_departman_id = fa.kvkk_faaliyet_departman_id';
        }
        if ($kolonNo === 3 || $kolonNo === 4) {
            $joinler .= ' LEFT JOIN dbo.tanim_KvkkSecenekler v ON v.kvkk_secenek_id = k.kvkk_kayit_veri_turu_id';
        }
        if ($kolonNo === 3) {
            $joinler .= ' LEFT JOIN dbo.tanim_KvkkSecenekler kat ON kat.kvkk_secenek_id = v.kvkk_secenek_ust_id';
        }
        if ($kolonNo === 10) {
            $joinler .= ' LEFT JOIN dbo.tanim_KvkkSecenekler du ON du.kvkk_secenek_id = k.kvkk_kayit_durum_id';
        }
        // Firma sıralamasında departman ve faaliyet ikincil sıradır (Excel düzeni)
        $ikincil = $kolonNo === 0 ? ", d.kvkk_departman_sira_no, d.kvkk_departman_adi, fa.kvkk_faaliyet_sira_no, fa.kvkk_faaliyet_adi, k.kvkk_kayit_sira_no" : '';

        [$scopeSql, $scopeParams] = PageAuth::firmaScopeWhere($firmaScopeIds, 'fa.kvkk_faaliyet_firma_id');
        [$filtreSql, $filtreParams] = self::envanterFiltre($firmaScopeIds, $post);

        $toplam = (int)($db->fetchOne("
            SELECT COUNT(*) AS sayi FROM dbo.Kvkk_EnvanterKayitlari k
            INNER JOIN dbo.Kvkk_Faaliyetler fa ON fa.kvkk_faaliyet_id = k.kvkk_kayit_faaliyet_id
            WHERE k.Durum = 1 AND $scopeSql
        ", $scopeParams)['sayi'] ?? 0);
        $filtreli = (int)($db->fetchOne("
            SELECT COUNT(*) AS sayi FROM dbo.Kvkk_EnvanterKayitlari k
            INNER JOIN dbo.Kvkk_Faaliyetler fa ON fa.kvkk_faaliyet_id = k.kvkk_kayit_faaliyet_id
            WHERE $filtreSql
        ", $filtreParams)['sayi'] ?? 0);

        $satirlar = $db->fetchAll("
            WITH Sayfa AS (
                SELECT k.kvkk_kayit_id,
                       ROW_NUMBER() OVER (ORDER BY $kolon $yon $ikincil, k.kvkk_kayit_id) AS sira
                FROM dbo.Kvkk_EnvanterKayitlari k
                $joinler
                WHERE $filtreSql
                ORDER BY $kolon $yon $ikincil, k.kvkk_kayit_id
                OFFSET ? ROWS FETCH NEXT ? ROWS ONLY
            )
            SELECT k.kvkk_kayit_id, f.firma_id, f.firma_adi,
                   d.kvkk_departman_adi AS departman, fa.kvkk_faaliyet_adi AS faaliyet, fa.kvkk_faaliyet_surec_adi AS surec,
                   kat.kvkk_secenek_adi AS kategori,
                   ISNULL(v.kvkk_secenek_adi, k.kvkk_kayit_veri_turu_serbest) AS veri_turu,
                   k.kvkk_kayit_ozel_nitelikli AS ozel,
                   k.kvkk_kayit_saklama_suresi AS saklama,
                   k.kvkk_kayit_yurtdisi AS yurtdisi,
                   du.kvkk_secenek_kod AS durum_kod, du.kvkk_secenek_adi AS durum,
                   k.kvkk_kayit_yz_onerisi AS yz_onerisi,
                   (SELECT STRING_AGG(ISNULL(s.kvkk_secenek_adi, i.kvkk_iliski_serbest), ', ')
                      FROM dbo.Kvkk_Iliskiler i LEFT JOIN dbo.tanim_KvkkSecenekler s ON s.kvkk_secenek_id = i.kvkk_iliski_secenek_id
                     WHERE i.kvkk_iliski_kayit_id = k.kvkk_kayit_id AND i.kvkk_iliski_tip = 'isleme_amaci') AS amac,
                   (SELECT STRING_AGG(ISNULL(s.kvkk_secenek_adi, i.kvkk_iliski_serbest), ', ')
                      FROM dbo.Kvkk_Iliskiler i LEFT JOIN dbo.tanim_KvkkSecenekler s ON s.kvkk_secenek_id = i.kvkk_iliski_secenek_id
                     WHERE i.kvkk_iliski_kayit_id = k.kvkk_kayit_id AND i.kvkk_iliski_tip = 'kisi_grubu') AS kisi_gruplari,
                   (SELECT STRING_AGG(h.kvkk_hukuki_sebep_adi, ', ')
                      FROM dbo.Kvkk_Iliskiler i INNER JOIN dbo.tanim_KvkkHukukiSebepler h ON h.kvkk_hukuki_sebep_id = i.kvkk_iliski_hukuki_sebep_id
                     WHERE i.kvkk_iliski_kayit_id = k.kvkk_kayit_id AND i.kvkk_iliski_tip = 'hukuki_sebep') AS hukuki_sebepler,
                   (SELECT STRING_AGG(ISNULL(s.kvkk_secenek_adi, i.kvkk_iliski_serbest), ', ')
                      FROM dbo.Kvkk_Iliskiler i LEFT JOIN dbo.tanim_KvkkSecenekler s ON s.kvkk_secenek_id = i.kvkk_iliski_secenek_id
                     WHERE i.kvkk_iliski_kayit_id = k.kvkk_kayit_id AND i.kvkk_iliski_tip = 'alici_grubu') AS alicilar,
                   (SELECT STRING_AGG(ISNULL(s.kvkk_secenek_adi, i.kvkk_iliski_serbest) + ISNULL(' (' + i.kvkk_iliski_ulke + ')', ''), ', ')
                      FROM dbo.Kvkk_Iliskiler i LEFT JOIN dbo.tanim_KvkkSecenekler s ON s.kvkk_secenek_id = i.kvkk_iliski_secenek_id
                     WHERE i.kvkk_iliski_kayit_id = k.kvkk_kayit_id AND i.kvkk_iliski_tip = 'yurtdisi_alici') AS yurtdisi_alicilar
            FROM Sayfa p
            INNER JOIN dbo.Kvkk_EnvanterKayitlari k ON k.kvkk_kayit_id = p.kvkk_kayit_id
            INNER JOIN dbo.Kvkk_Faaliyetler fa ON fa.kvkk_faaliyet_id = k.kvkk_kayit_faaliyet_id
            INNER JOIN dbo.Kvkk_Departmanlar d ON d.kvkk_departman_id = fa.kvkk_faaliyet_departman_id
            INNER JOIN dbo.Firmalar f ON f.firma_id = fa.kvkk_faaliyet_firma_id
            LEFT JOIN dbo.tanim_KvkkSecenekler v ON v.kvkk_secenek_id = k.kvkk_kayit_veri_turu_id
            LEFT JOIN dbo.tanim_KvkkSecenekler kat ON kat.kvkk_secenek_id = v.kvkk_secenek_ust_id
            LEFT JOIN dbo.tanim_KvkkSecenekler du ON du.kvkk_secenek_id = k.kvkk_kayit_durum_id
            ORDER BY p.sira
        ", array_merge($filtreParams, [$start, $length]));

        return ['draw' => $draw, 'recordsTotal' => $toplam, 'recordsFiltered' => $filtreli, 'data' => $satirlar];
    }

    /**
     * Excel dışa aktarma: filtreye uyan tüm satırlar ve çoklu ilişkileri dizi olarak.
     * Satırların açılması (her değer ayrı satır) istemcide yapılır.
     */
    public static function envanterDisaAktar($db, $firmaScopeIds, $post) {
        [$filtreSql, $filtreParams] = self::envanterFiltre($firmaScopeIds, $post);

        $sayi = (int)($db->fetchOne("
            SELECT COUNT(*) AS sayi FROM dbo.Kvkk_EnvanterKayitlari k
            INNER JOIN dbo.Kvkk_Faaliyetler fa ON fa.kvkk_faaliyet_id = k.kvkk_kayit_faaliyet_id
            WHERE $filtreSql
        ", $filtreParams)['sayi'] ?? 0);
        if ($sayi > 10000) {
            return ['success' => false, 'message' => "Filtreye uyan $sayi satır var; en fazla 10.000 satır dışa aktarılabilir. Filtreyi daraltın."];
        }

        $satirlar = $db->fetchAll("
            SELECT k.kvkk_kayit_id AS id, f.firma_adi AS firma, d.kvkk_departman_adi AS departman,
                   fa.kvkk_faaliyet_surec_adi AS surec, fa.kvkk_faaliyet_adi AS faaliyet,
                   kat.kvkk_secenek_adi AS kategori,
                   ISNULL(v.kvkk_secenek_adi, k.kvkk_kayit_veri_turu_serbest) AS veri_turu,
                   k.kvkk_kayit_ozel_nitelikli AS ozel,
                   k.kvkk_kayit_saklama_suresi AS saklama, k.kvkk_kayit_saklama_dayanak AS saklama_dayanak,
                   k.kvkk_kayit_imha_sorumlu AS imha_sorumlu,
                   k.kvkk_kayit_yurtdisi AS yurtdisi,
                   du.kvkk_secenek_adi AS durum
            FROM dbo.Kvkk_EnvanterKayitlari k
            INNER JOIN dbo.Kvkk_Faaliyetler fa ON fa.kvkk_faaliyet_id = k.kvkk_kayit_faaliyet_id
            INNER JOIN dbo.Kvkk_Departmanlar d ON d.kvkk_departman_id = fa.kvkk_faaliyet_departman_id
            INNER JOIN dbo.Firmalar f ON f.firma_id = fa.kvkk_faaliyet_firma_id
            LEFT JOIN dbo.tanim_KvkkSecenekler v ON v.kvkk_secenek_id = k.kvkk_kayit_veri_turu_id
            LEFT JOIN dbo.tanim_KvkkSecenekler kat ON kat.kvkk_secenek_id = v.kvkk_secenek_ust_id
            LEFT JOIN dbo.tanim_KvkkSecenekler du ON du.kvkk_secenek_id = k.kvkk_kayit_durum_id
            WHERE $filtreSql
            ORDER BY f.firma_adi, d.kvkk_departman_sira_no, d.kvkk_departman_adi, fa.kvkk_faaliyet_sira_no, fa.kvkk_faaliyet_adi,
                     k.kvkk_kayit_sira_no, k.kvkk_kayit_id
        ", $filtreParams);

        $iliskiler = $db->fetchAll("
            SELECT i.kvkk_iliski_kayit_id AS id, i.kvkk_iliski_tip AS tip, i.kvkk_iliski_aciklama AS aciklama,
                   COALESCE(s.kvkk_secenek_adi, h.kvkk_hukuki_sebep_adi, i.kvkk_iliski_serbest)
                     + ISNULL(' (' + i.kvkk_iliski_ulke + ')', '') AS ad
            FROM dbo.Kvkk_Iliskiler i
            LEFT JOIN dbo.tanim_KvkkSecenekler s ON s.kvkk_secenek_id = i.kvkk_iliski_secenek_id
            LEFT JOIN dbo.tanim_KvkkHukukiSebepler h ON h.kvkk_hukuki_sebep_id = i.kvkk_iliski_hukuki_sebep_id
            WHERE i.Durum = 1 AND i.kvkk_iliski_kayit_id IN (
                SELECT k.kvkk_kayit_id FROM dbo.Kvkk_EnvanterKayitlari k
                INNER JOIN dbo.Kvkk_Faaliyetler fa ON fa.kvkk_faaliyet_id = k.kvkk_kayit_faaliyet_id
                WHERE $filtreSql
            )
            ORDER BY i.kvkk_iliski_id
        ", $filtreParams);

        $bos = ['isleme_amaci' => [], 'kisi_grubu' => [], 'hukuki_sebep' => [], 'imha_yontemi' => [], 'alici_grubu' => [], 'yurtdisi_alici' => []];
        $harita = [];
        foreach ($satirlar as $i => $s) {
            $satirlar[$i]['iliskiler'] = $bos;
            $satirlar[$i]['hukuki_gerekce'] = null;
            $harita[$s['id']] = $i;
        }
        foreach ($iliskiler as $il) {
            $i = $harita[$il['id']] ?? null;
            if ($i === null || !isset($bos[$il['tip']]) || $il['ad'] === null) {
                continue;
            }
            $satirlar[$i]['iliskiler'][$il['tip']][] = $il['ad'];
            if ($il['tip'] === 'hukuki_sebep' && $satirlar[$i]['hukuki_gerekce'] === null) {
                $satirlar[$i]['hukuki_gerekce'] = $il['aciklama'];
            }
        }

        return ['success' => true, 'data' => $satirlar];
    }

    public static function envanterIstatistik($db, $firmaScopeIds, $post) {
        [$filtreSql, $filtreParams] = self::envanterFiltre($firmaScopeIds, ['firma_id' => $post['firma_id'] ?? null]);
        // MSSQL aggregate içinde alt sorguya izin vermez; bayraklar türetilmiş tabloda hesaplanır
        $r = $db->fetchOne("
            SELECT COUNT(*) AS toplam, SUM(x.ozel) AS ozel, SUM(x.eksik) AS eksik, SUM(x.onayli) AS onayli
            FROM (
                SELECT CAST(k.kvkk_kayit_ozel_nitelikli AS INT) AS ozel,
                       CASE WHEN " . self::eksikSql() . " THEN 1 ELSE 0 END AS eksik,
                       CASE WHEN du.kvkk_secenek_kod = 'onaylandi' THEN 1 ELSE 0 END AS onayli
                FROM dbo.Kvkk_EnvanterKayitlari k
                INNER JOIN dbo.Kvkk_Faaliyetler fa ON fa.kvkk_faaliyet_id = k.kvkk_kayit_faaliyet_id
                LEFT JOIN dbo.tanim_KvkkSecenekler du ON du.kvkk_secenek_id = k.kvkk_kayit_durum_id
                WHERE $filtreSql
            ) x
        ", $filtreParams);
        return [
            'toplam' => (int)($r['toplam'] ?? 0),
            'ozel'   => (int)($r['ozel'] ?? 0),
            'eksik'  => (int)($r['eksik'] ?? 0),
            'onayli' => (int)($r['onayli'] ?? 0),
        ];
    }

    public static function envanterKayitGetir($db, $firmaScopeIds, $id) {
        $k = $db->fetchOne("
            SELECT k.*, fa.kvkk_faaliyet_firma_id AS firma_id, fa.kvkk_faaliyet_departman_id AS departman_id,
                   fa.kvkk_faaliyet_surec_adi AS surec_adi
            FROM dbo.Kvkk_EnvanterKayitlari k
            INNER JOIN dbo.Kvkk_Faaliyetler fa ON fa.kvkk_faaliyet_id = k.kvkk_kayit_faaliyet_id
            WHERE k.kvkk_kayit_id = ? AND k.Durum = 1
        ", [(int)$id]);
        if (!$k || !self::kapsamda($firmaScopeIds, $k['firma_id'])) {
            return null;
        }

        $iliskiler = $db->fetchAll("
            SELECT kvkk_iliski_tip AS tip, kvkk_iliski_secenek_id AS secenek_id, kvkk_iliski_hukuki_sebep_id AS hukuki_sebep_id,
                   kvkk_iliski_aciklama AS aciklama, kvkk_iliski_ulke AS ulke
            FROM dbo.Kvkk_Iliskiler
            WHERE kvkk_iliski_kayit_id = ? AND Durum = 1
        ", [(int)$id]);

        $k['iliskiler'] = ['isleme_amaci' => [], 'imha_yontemi' => [], 'kisi_grubu' => [], 'alici_grubu' => [], 'yurtdisi_alici' => [], 'hukuki_sebep' => []];
        $k['hukuki_gerekce'] = null;
        $k['yurtdisi_ulke'] = null;
        foreach ($iliskiler as $i) {
            if ($i['tip'] === 'hukuki_sebep') {
                $k['iliskiler']['hukuki_sebep'][] = (int)$i['hukuki_sebep_id'];
                $k['hukuki_gerekce'] = $k['hukuki_gerekce'] ?? $i['aciklama'];
            } elseif (isset($k['iliskiler'][$i['tip']])) {
                $k['iliskiler'][$i['tip']][] = (int)$i['secenek_id'];
                if ($i['tip'] === 'yurtdisi_alici' && $i['ulke']) {
                    $k['yurtdisi_ulke'] = $i['ulke'];
                }
            }
        }
        return $k;
    }

    /**
     * Departmanı çözer: d:ID (firmanın), s:ID (tanım önerisi), y:Ad (yeni)
     */
    private static function departmanCoz($db, $firmaId, $deger, $userId) {
        [$tur, $icerik] = array_pad(explode(':', (string)$deger, 2), 2, '');

        if ($tur === 'd') {
            $d = $db->fetchOne("SELECT kvkk_departman_id FROM dbo.Kvkk_Departmanlar WHERE kvkk_departman_id = ? AND kvkk_departman_firma_id = ?", [(int)$icerik, $firmaId]);
            return $d ? (int)$d['kvkk_departman_id'] : null;
        }

        $secenekId = null;
        if ($tur === 's') {
            $s = $db->fetchOne("SELECT kvkk_secenek_id, kvkk_secenek_adi FROM dbo.tanim_KvkkSecenekler WHERE kvkk_secenek_id = ? AND kvkk_secenek_tip = 'departman'", [(int)$icerik]);
            if (!$s) {
                return null;
            }
            $secenekId = (int)$s['kvkk_secenek_id'];
            $adi = $s['kvkk_secenek_adi'];
        } elseif ($tur === 'y') {
            $adi = trim($icerik);
            if ($adi === '' || mb_strlen($adi) > 200) {
                return null;
            }
        } else {
            return null;
        }

        $var = $db->fetchOne("
            SELECT kvkk_departman_id FROM dbo.Kvkk_Departmanlar
            WHERE kvkk_departman_firma_id = ? AND (kvkk_departman_adi = ? OR (? IS NOT NULL AND kvkk_departman_secenek_id = ?))
        ", [$firmaId, $adi, $secenekId, $secenekId]);
        if ($var) {
            return (int)$var['kvkk_departman_id'];
        }

        return (int)$db->insert('dbo.Kvkk_Departmanlar', [
            'kvkk_departman_firma_id'   => $firmaId,
            'kvkk_departman_secenek_id' => $secenekId,
            'kvkk_departman_adi'        => $adi,
            'OlusturanKullanici'        => $userId,
            'OlusturmaTarihi'           => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Faaliyeti çözer: f:ID (firmanın), s:ID (tanım önerisi), y:Ad (yeni)
     */
    private static function faaliyetCoz($db, $firmaId, $departmanId, $deger, $surec, $userId) {
        [$tur, $icerik] = array_pad(explode(':', (string)$deger, 2), 2, '');
        $simdi = date('Y-m-d H:i:s');

        if ($tur === 'f') {
            $f = $db->fetchOne("
                SELECT kvkk_faaliyet_id FROM dbo.Kvkk_Faaliyetler
                WHERE kvkk_faaliyet_id = ? AND kvkk_faaliyet_firma_id = ? AND kvkk_faaliyet_departman_id = ?
            ", [(int)$icerik, $firmaId, $departmanId]);
            if (!$f) {
                return null;
            }
            $db->update('dbo.Kvkk_Faaliyetler', [
                'kvkk_faaliyet_surec_adi' => $surec,
                'GuncelleyenKullanici'    => $userId,
                'GuncellemeTarihi'        => $simdi,
            ], ['kvkk_faaliyet_id' => (int)$f['kvkk_faaliyet_id']]);
            return (int)$f['kvkk_faaliyet_id'];
        }

        $secenekId = null;
        if ($tur === 's') {
            $s = $db->fetchOne("SELECT kvkk_secenek_id, kvkk_secenek_adi FROM dbo.tanim_KvkkSecenekler WHERE kvkk_secenek_id = ? AND kvkk_secenek_tip = 'faaliyet'", [(int)$icerik]);
            if (!$s) {
                return null;
            }
            $secenekId = (int)$s['kvkk_secenek_id'];
            $adi = $s['kvkk_secenek_adi'];
        } elseif ($tur === 'y') {
            $adi = trim($icerik);
            if ($adi === '' || mb_strlen($adi) > 300) {
                return null;
            }
        } else {
            return null;
        }

        $var = $db->fetchOne("
            SELECT kvkk_faaliyet_id FROM dbo.Kvkk_Faaliyetler
            WHERE kvkk_faaliyet_firma_id = ? AND kvkk_faaliyet_departman_id = ? AND kvkk_faaliyet_adi = ?
        ", [$firmaId, $departmanId, $adi]);
        if ($var) {
            return (int)$var['kvkk_faaliyet_id'];
        }

        return (int)$db->insert('dbo.Kvkk_Faaliyetler', [
            'kvkk_faaliyet_firma_id'     => $firmaId,
            'kvkk_faaliyet_departman_id' => $departmanId,
            'kvkk_faaliyet_secenek_id'   => $secenekId,
            'kvkk_faaliyet_surec_adi'    => $surec,
            'kvkk_faaliyet_adi'          => $adi,
            'kvkk_faaliyet_durum_id'     => self::secenekIdByKod($db, 'kayit_durumu', 'taslak'),
            'OlusturanKullanici'         => $userId,
            'OlusturmaTarihi'            => $simdi,
        ]);
    }

    /** POST'tan gelen ID listesini temizler */
    private static function idler($deger) {
        if (!is_array($deger)) {
            $deger = $deger === null || $deger === '' ? [] : explode(',', (string)$deger);
        }
        return array_values(array_unique(array_filter(array_map('intval', $deger), fn($i) => $i > 0)));
    }

    /** Verilen ID'lerin hepsi belirtilen tipte aktif seçenek mi */
    private static function secenekleriDogrula($db, $idler, $tip) {
        if (empty($idler)) {
            return true;
        }
        $yer = implode(',', array_fill(0, count($idler), '?'));
        $adet = $db->fetchOne(
            "SELECT COUNT(*) AS adet FROM dbo.tanim_KvkkSecenekler WHERE kvkk_secenek_tip = ? AND kvkk_secenek_id IN ($yer)",
            array_merge([$tip], $idler)
        )['adet'] ?? 0;
        return (int)$adet === count($idler);
    }

    /**
     * Envanter kaydı ekle / güncelle (departman ve faaliyet gerekirse oluşturulur)
     */
    public static function envanterKayitKaydet($db, $firmaScopeIds, $permissions, $userId, $post) {
        $id = (int)($post['kvkk_kayit_id'] ?? 0);
        if ($id > 0 && empty($permissions['can_edit'])) {
            return ['success' => false, 'message' => 'Düzenleme yetkiniz yok!'];
        }
        if ($id === 0 && empty($permissions['can_add'])) {
            return ['success' => false, 'message' => 'Ekleme yetkiniz yok!'];
        }

        $mevcut = null;
        if ($id > 0) {
            $mevcut = self::envanterKayitGetir($db, $firmaScopeIds, $id);
            if (!$mevcut) {
                return ['success' => false, 'message' => 'Kayıt bulunamadı!'];
            }
            $firmaId = (int)$mevcut['firma_id']; // firma sonradan değiştirilemez
        } else {
            $firmaId = (int)($post['firma_id'] ?? 0);
        }
        if ($firmaId <= 0 || !self::kapsamda($firmaScopeIds, $firmaId)
            || !$db->fetchOne("SELECT 1 AS var FROM dbo.Firmalar WHERE firma_id = ?", [$firmaId])) {
            return ['success' => false, 'message' => 'Firma seçilmelidir!'];
        }

        // Veri türleri (zorunlu, çoklu). Her faaliyet x veri türü ayrı envanter satırıdır.
        $veriTuruIdler = self::idler($post['veri_turu'] ?? []);
        if (!$veriTuruIdler) {
            return ['success' => false, 'message' => 'Kişisel veri türü seçilmelidir!'];
        }
        $yer = implode(',', array_fill(0, count($veriTuruIdler), '?'));
        $veriTurleri = $db->fetchAll(
            "SELECT kvkk_secenek_id, kvkk_secenek_ozel_nitelikli FROM dbo.tanim_KvkkSecenekler WHERE kvkk_secenek_tip = 'veri_turu' AND kvkk_secenek_id IN ($yer)",
            $veriTuruIdler
        );
        if (count($veriTurleri) !== count($veriTuruIdler)) {
            return ['success' => false, 'message' => 'Geçersiz kişisel veri türü!'];
        }
        $ozeller = array_unique(array_map(fn($v) => (int)$v['kvkk_secenek_ozel_nitelikli'], $veriTurleri));
        if (count($ozeller) > 1) {
            // Hukuki sebep özel nitelikli veride m.6, genelde m.5'tir; aynı kayıtta ikisi birden olamaz
            return ['success' => false, 'message' => 'Özel nitelikli ve genel nitelikli veri türleri ayrı ayrı kaydedilmelidir!'];
        }
        $ozel = $ozeller[0];

        $faaliyetDegerler = array_values(array_unique(array_filter(array_map(
            fn($v) => trim((string)$v),
            is_array($post['faaliyet'] ?? null) ? $post['faaliyet'] : [$post['faaliyet'] ?? '']
        ), fn($v) => $v !== '')));
        if (!$faaliyetDegerler) {
            return ['success' => false, 'message' => 'Faaliyet seçilmelidir!'];
        }

        $coklu = [];
        foreach (['isleme_amaci' => 'isleme_amaci', 'imha_yontemi' => 'imha_yontemi', 'kisi_grubu' => 'kisi_grubu', 'alici_grubu' => 'alici_grubu', 'yurtdisi_alici' => 'alici_grubu'] as $alan => $tip) {
            $coklu[$alan] = self::idler($post[$alan] ?? []);
            if (!self::secenekleriDogrula($db, $coklu[$alan], $tip)) {
                return ['success' => false, 'message' => 'Geçersiz seçim: ' . self::TIPLER[$tip]['adi']];
            }
        }

        // Hukuki sebepler: özel nitelikli veride m.6, genelde m.5
        $sebepler = self::idler($post['hukuki_sebep'] ?? []);
        if ($sebepler) {
            $yer = implode(',', array_fill(0, count($sebepler), '?'));
            $uygun = $db->fetchOne("
                SELECT COUNT(*) AS adet FROM dbo.tanim_KvkkHukukiSebepler
                WHERE kvkk_hukuki_sebep_id IN ($yer) AND kvkk_hukuki_sebep_madde = ?
            ", array_merge($sebepler, [$ozel ? '6' : '5']))['adet'] ?? 0;
            if ((int)$uygun !== count($sebepler)) {
                return ['success' => false, 'message' => $ozel
                    ? 'Özel nitelikli veride yalnız KVKK m.6 işleme şartları seçilebilir!'
                    : 'Genel nitelikli veride yalnız KVKK m.5 işleme şartları seçilebilir!'];
            }
        }

        $yurtdisi = !empty($post['kvkk_kayit_yurtdisi']) ? 1 : 0;
        if (!$yurtdisi) {
            $coklu['yurtdisi_alici'] = [];
        }

        $metin = function ($alan, $max) use ($post) {
            $v = trim((string)($post[$alan] ?? ''));
            return $v === '' ? null : mb_substr($v, 0, $max);
        };
        $saklama = $metin('kvkk_kayit_saklama_suresi', 300);
        $saklamaAy = ($post['kvkk_kayit_saklama_suresi_ay'] ?? '') === '' ? null : max(0, (int)$post['kvkk_kayit_saklama_suresi_ay']);

        // Durum
        $durumId = (int)($post['kvkk_kayit_durum_id'] ?? 0);
        $durum = $db->fetchOne(
            "SELECT kvkk_secenek_kod FROM dbo.tanim_KvkkSecenekler WHERE kvkk_secenek_id = ? AND kvkk_secenek_tip = 'kayit_durumu'",
            [$durumId]
        );
        if (!$durum) {
            $durumId = self::secenekIdByKod($db, 'kayit_durumu', 'taslak');
            $durumKod = 'taslak';
        } else {
            $durumKod = $durum['kvkk_secenek_kod'];
        }

        if (in_array($durumKod, self::ONAY_DURUMLARI, true)) {
            $eksik = [];
            if (!$coklu['isleme_amaci']) $eksik[] = 'işleme amacı';
            if (!$coklu['kisi_grubu']) $eksik[] = 'kişi grubu';
            if (!$sebepler) $eksik[] = 'hukuki sebep';
            if ($saklama === null) $eksik[] = 'saklama süresi';
            if ($eksik) {
                return ['success' => false, 'message' => 'Eksik bilgi varken onaya gönderilemez: ' . implode(', ', $eksik)];
            }
            if ($durumKod === 'onaylandi' && empty($permissions['can_edit'])) {
                return ['success' => false, 'message' => 'Onay yetkiniz yok!'];
            }
        }

        $surec = $metin('kvkk_faaliyet_surec_adi', 300);
        $gerekce = $metin('hukuki_gerekce', 2000);
        $ulke = $metin('yurtdisi_ulke', 100);
        $simdi = date('Y-m-d H:i:s');

        $conn = $db->getConnection();
        sqlsrv_begin_transaction($conn);
        try {
            $departmanId = self::departmanCoz($db, $firmaId, $post['departman'] ?? '', $userId);
            if (!$departmanId) {
                throw new RuntimeException('Departman seçilmelidir!');
            }
            $faaliyetIdler = [];
            foreach ($faaliyetDegerler as $deger) {
                $faaliyetId = self::faaliyetCoz($db, $firmaId, $departmanId, $deger, $surec, $userId);
                if (!$faaliyetId) {
                    throw new RuntimeException('Faaliyet seçilmelidir!');
                }
                $faaliyetIdler[] = $faaliyetId;
            }
            $faaliyetIdler = array_values(array_unique($faaliyetIdler));

            // Faaliyet x veri türü kombinasyonları; düzenlenen satır kendi kombinasyonunu korur (seçili kaldıysa)
            $kombinasyonlar = [];
            foreach ($faaliyetIdler as $fId) {
                foreach ($veriTuruIdler as $vId) {
                    $kombinasyonlar[] = [$fId, $vId];
                }
            }
            if ($mevcut) {
                $kendi = [(int)$mevcut['kvkk_kayit_faaliyet_id'], (int)$mevcut['kvkk_kayit_veri_turu_id']];
                $sira = array_search($kendi, $kombinasyonlar, true);
                if ($sira !== false && $sira > 0) {
                    array_unshift($kombinasyonlar, array_splice($kombinasyonlar, $sira, 1)[0]);
                }
            }

            $ortak = [
                'kvkk_kayit_veri_turu_serbest' => null,
                'kvkk_kayit_ozel_nitelikli'    => $ozel,
                'kvkk_kayit_saklama_suresi_ay' => $saklamaAy,
                'kvkk_kayit_saklama_suresi'    => $saklama,
                'kvkk_kayit_saklama_baslangic' => $metin('kvkk_kayit_saklama_baslangic', 300),
                'kvkk_kayit_saklama_dayanak'   => $metin('kvkk_kayit_saklama_dayanak', 1000),
                'kvkk_kayit_imha_sorumlu'      => $metin('kvkk_kayit_imha_sorumlu', 200),
                'kvkk_kayit_yurtdisi'          => $yurtdisi,
                'kvkk_kayit_durum_id'          => $durumId,
                'kvkk_kayit_yz_onerisi'        => 0, // elle kaydedilen kayıt kullanıcı tarafından doğrulanmıştır
            ];

            $eklenen = 0;
            $atlanan = 0;
            foreach ($kombinasyonlar as $no => [$fId, $vId]) {
                $guncelle = $mevcut && $no === 0;

                // Aynı faaliyette aynı veri türü zaten varsa ikinci satır açılmaz
                $tekrar = $db->fetchOne("
                    SELECT TOP 1 kvkk_kayit_id FROM dbo.Kvkk_EnvanterKayitlari
                    WHERE kvkk_kayit_faaliyet_id = ? AND kvkk_kayit_veri_turu_id = ? AND Durum = 1 AND kvkk_kayit_id <> ?
                ", [$fId, $vId, $guncelle ? $id : 0]);
                if ($tekrar) {
                    if ($guncelle) {
                        throw new RuntimeException('Bu faaliyette aynı veri türü için zaten bir satır var!');
                    }
                    $atlanan++;
                    continue;
                }

                $data = $ortak + [
                    'kvkk_kayit_faaliyet_id'  => $fId,
                    'kvkk_kayit_veri_turu_id' => $vId,
                ];

                // Onaylayan bilgisi yalnız onaylandı durumuna geçişte yazılır
                $oncekiDurum = $guncelle ? (int)$mevcut['kvkk_kayit_durum_id'] : 0;
                if ($durumKod === 'onaylandi' && $oncekiDurum !== (int)$durumId) {
                    $data['kvkk_kayit_onaylayan_id'] = $userId;
                    $data['kvkk_kayit_onay_tarihi'] = $simdi;
                } elseif ($durumKod !== 'onaylandi') {
                    $data['kvkk_kayit_onaylayan_id'] = null;
                    $data['kvkk_kayit_onay_tarihi'] = null;
                }

                if ($guncelle) {
                    $data['GuncelleyenKullanici'] = $userId;
                    $data['GuncellemeTarihi'] = $simdi;
                    $db->update('dbo.Kvkk_EnvanterKayitlari', $data, ['kvkk_kayit_id' => $id]);
                    $db->execute("DELETE FROM dbo.Kvkk_Iliskiler WHERE kvkk_iliski_kayit_id = ?", [$id]);
                    $kayitId = $id;
                } else {
                    $data['OlusturanKullanici'] = $userId;
                    $data['OlusturmaTarihi'] = $simdi;
                    $kayitId = (int)$db->insert('dbo.Kvkk_EnvanterKayitlari', $data);
                    $eklenen++;
                }

                $ekle = function ($ek) use ($db, $kayitId, $userId, $simdi) {
                    $db->insert('dbo.Kvkk_Iliskiler', array_merge([
                        'kvkk_iliski_kayit_id' => $kayitId,
                        'OlusturanKullanici'   => $userId,
                        'OlusturmaTarihi'      => $simdi,
                    ], $ek));
                };
                foreach ($coklu as $tip => $liste) {
                    foreach ($liste as $secenekId) {
                        $ekle([
                            'kvkk_iliski_tip'        => $tip,
                            'kvkk_iliski_secenek_id' => $secenekId,
                            'kvkk_iliski_ulke'       => $tip === 'yurtdisi_alici' ? $ulke : null,
                        ]);
                    }
                }
                foreach ($sebepler as $sebepId) {
                    $ekle([
                        'kvkk_iliski_tip'             => 'hukuki_sebep',
                        'kvkk_iliski_hukuki_sebep_id' => $sebepId,
                        'kvkk_iliski_aciklama'        => $gerekce,
                    ]);
                }
            }

            if (!$mevcut && $eklenen === 0) {
                throw new RuntimeException('Seçilen faaliyet ve veri türleri için satırlar zaten mevcut!');
            }

            sqlsrv_commit($conn);
        } catch (Throwable $e) {
            sqlsrv_rollback($conn);
            return ['success' => false, 'message' => $e instanceof RuntimeException ? $e->getMessage() : 'Kayıt hatası: ' . $e->getMessage()];
        }

        $mesaj = $mevcut ? 'Envanter kaydı güncellendi' : 'Envanter kaydı eklendi';
        if ($mevcut && $eklenen) {
            $mesaj .= ", $eklenen yeni satır eklendi";
        } elseif (!$mevcut && $eklenen > 1) {
            $mesaj = "$eklenen envanter satırı eklendi";
        }
        if ($atlanan) {
            $mesaj .= " ($atlanan satır zaten vardı, atlandı)";
        }
        return ['success' => true, 'message' => $mesaj, 'id' => $id];
    }

    public static function envanterKayitSil($db, $firmaScopeIds, $permissions, $userId, $id) {
        if (empty($permissions['can_delete'])) {
            return ['success' => false, 'message' => 'Silme yetkiniz yok!'];
        }
        $k = self::envanterKayitGetir($db, $firmaScopeIds, $id);
        if (!$k) {
            return ['success' => false, 'message' => 'Kayıt bulunamadı!'];
        }
        $risk = $db->fetchOne("SELECT COUNT(*) AS adet FROM dbo.Kvkk_Riskler WHERE kvkk_risk_kayit_id = ? AND Durum = 1", [(int)$id])['adet'] ?? 0;
        if ($risk > 0) {
            return ['success' => false, 'message' => "Bu kayda bağlı $risk risk kaydı var, önce risk kayıtları kapatılmalı."];
        }

        // Geçmiş için kayıt pasife alınır; ilişkiler de pasif olur
        $simdi = date('Y-m-d H:i:s');
        $db->execute("UPDATE dbo.Kvkk_Iliskiler SET Durum = 0, GuncelleyenKullanici = ?, GuncellemeTarihi = ? WHERE kvkk_iliski_kayit_id = ?", [$userId, $simdi, (int)$id]);
        $db->update('dbo.Kvkk_EnvanterKayitlari', [
            'Durum' => 0,
            'GuncelleyenKullanici' => $userId,
            'GuncellemeTarihi' => $simdi,
        ], ['kvkk_kayit_id' => (int)$id]);

        return ['success' => true, 'message' => 'Envanter kaydı silindi'];
    }
}
