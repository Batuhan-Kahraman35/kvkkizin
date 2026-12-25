<?php
/**
 * Firma adresinin parçaları (Firma_Adresleri, firma başına tek kayıt)
 *
 * İl Firmalar.firma_il_id'de, evrak ve sertifikaya basılan adres metni Firmalar.firma_adres'tedir.
 * Alan uzunlukları operatör panelinin sözleşme formuyla aynıdır.
 */

class FirmaAdres {

    /** Kolon => [etiket, en fazla uzunluk] (ilçe ayrıca denetlenir) */
    const ALANLAR = [
        'firma_adres_mahalle'     => ['Mahalle', 50],
        'firma_adres_cadde_sokak' => ['Cadde / Sokak', 50],
        'firma_adres_dis_kapi_no' => ['Dış Kapı No', 10],
        'firma_adres_ic_kapi_no'  => ['İç Kapı No', 10],
        'firma_adres_posta_kodu'  => ['Posta Kodu', 5],
        'firma_adres_adres_kodu'  => ['Adres Kodu', 20],
    ];

    const POSTA_KODU_DESENI = '/^\d{5}$/';
    /** 10 haneli adres kodu veya haritadan seçilen konum ("38.123456  27.123456") */
    const ADRES_KODU_DESENI = '/^(\d{10}|\d{2}\.\d{6}  \d{2}\.\d{6})$/';

    public static function getir($db, $firmaId) {
        return $db->fetchOne("
            SELECT firma_adres_ilce_id, " . implode(', ', array_keys(self::ALANLAR)) . "
            FROM dbo.Firma_Adresleri WHERE firma_id = ?
        ", [(int)$firmaId]) ?: [];
    }

    public static function ilceler($db, $ilId) {
        return $db->fetchAll("
            SELECT ilce_id, ilce_adi FROM dbo.tanim_Ilceler WHERE il_id = ? AND ilce_durum = 1 ORDER BY ilce_adi
        ", [(int)$ilId]);
    }

    /**
     * Formu doğrula: ['hata' => string|null, 'veri' => [kolon => deger|null]]
     */
    public static function dogrula($db, $post, $ilId) {
        $ilceId = (int)($post['firma_adres_ilce_id'] ?? 0) ?: null;
        if ($ilceId !== null && !$db->fetchOne("SELECT ilce_id FROM dbo.tanim_Ilceler WHERE ilce_id = ? AND il_id = ? AND ilce_durum = 1", [$ilceId, (int)$ilId])) {
            return ['hata' => 'Seçilen ilçe bu ile ait değil!', 'veri' => []];
        }
        $veri = ['firma_adres_ilce_id' => $ilceId];
        foreach (self::ALANLAR as $kolon => [$etiket, $uzunluk]) {
            $deger = trim((string)($post[$kolon] ?? ''));
            if (mb_strlen($deger, 'UTF-8') > $uzunluk) {
                return ['hata' => "$etiket en fazla $uzunluk karakter olabilir!", 'veri' => []];
            }
            $veri[$kolon] = $deger !== '' ? $deger : null;
        }
        if ($veri['firma_adres_posta_kodu'] !== null && !preg_match(self::POSTA_KODU_DESENI, $veri['firma_adres_posta_kodu'])) {
            return ['hata' => 'Posta kodu 5 hane olmalı!', 'veri' => []];
        }
        if ($veri['firma_adres_adres_kodu'] !== null && !preg_match(self::ADRES_KODU_DESENI, $veri['firma_adres_adres_kodu'])) {
            return ['hata' => 'Adres kodu 10 hane olmalı veya haritadan seçilmeli!', 'veri' => []];
        }
        return ['hata' => null, 'veri' => $veri];
    }

    public static function kaydet($db, $firmaId, array $veri, $kullaniciId) {
        $simdi = date('Y-m-d H:i:s');
        if ($db->fetchOne("SELECT firma_adres_id FROM dbo.Firma_Adresleri WHERE firma_id = ?", [(int)$firmaId])) {
            $db->update('dbo.Firma_Adresleri', $veri + ['GuncelleyenKullanici' => $kullaniciId, 'GuncellemeTarihi' => $simdi], ['firma_id' => (int)$firmaId]);
        } elseif (array_filter($veri, fn($d) => $d !== null)) {
            $db->insert('dbo.Firma_Adresleri', $veri + ['firma_id' => (int)$firmaId, 'OlusturanKullanici' => $kullaniciId, 'OlusturmaTarihi' => $simdi]);
        }
    }

    /**
     * Parçalardan adres metni; ilçe, mahalle, sokak ve dış kapı no dolu değilse boş döner
     */
    public static function metin($db, array $veri) {
        if (!$veri['firma_adres_ilce_id'] || $veri['firma_adres_mahalle'] === null || $veri['firma_adres_cadde_sokak'] === null || $veri['firma_adres_dis_kapi_no'] === null) {
            return '';
        }
        $yer = $db->fetchOne("
            SELECT c.ilce_adi, i.il_adi FROM dbo.tanim_Ilceler c INNER JOIN dbo.tanim_Iller i ON i.il_id = c.il_id WHERE c.ilce_id = ?
        ", [$veri['firma_adres_ilce_id']]);
        $mahalle = $veri['firma_adres_mahalle'];
        return $mahalle . (preg_match('/\bmah/iu', $mahalle) ? '' : ' MAH.')
            . ' ' . $veri['firma_adres_cadde_sokak'] . ' NO: ' . $veri['firma_adres_dis_kapi_no']
            . ($veri['firma_adres_ic_kapi_no'] !== null ? ' İÇ KAPI NO: ' . $veri['firma_adres_ic_kapi_no'] : '')
            . ' ' . $yer['ilce_adi'] . '/' . $yer['il_adi'];
    }
}
