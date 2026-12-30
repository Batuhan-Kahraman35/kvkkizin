<?php
/**
 * Firmaların VERBİS kontrolleri (Firma_VerbisKontrolleri, her kontrol ayrı satır)
 *
 * VERBİS her aramada resim doğrulaması istediği için sorguyu personel yapar, sonucu buraya işler.
 * Firmalar.firma_verbis_id: detay adresindeki kalıcı kayıt ID'si; sonraki kontrollerde aynı kayda bakıldığını doğrular.
 */

require_once __DIR__ . '/../../includes/Ayarlar.php';

class VerbisServis {

    const SORGU_ADRESI = 'https://verbis.kvkk.gov.tr/sicil-sorgula';
    const ACIKLAMA_UZUNLUK = 500;

    /** Firma listesine eklenen kolonlar (sonKontrolSql ile birlikte) */
    const KOLON_SQL = "vk.verbis_durum_kod, vk.verbis_durum_adi, vk.verbis_kontrol_tarihi, vk.verbis_kontrol_zamani";

    /** Kontrolün kaç ayda bir yenileneceği */
    public static function kontrolAy() {
        return max(1, (int)Ayarlar::al('verbis_kontrol_ay'));
    }

    /** Firmanın son kontrolü (f = Firmalar) */
    public static function sonKontrolSql() {
        return "OUTER APPLY (
            SELECT TOP 1 v.firma_verbis_kontrol_durum_id AS verbis_durum_id,
                   vs.kvkk_secenek_kod AS verbis_durum_kod, vs.kvkk_secenek_adi AS verbis_durum_adi,
                   CONVERT(VARCHAR(10), v.firma_verbis_kontrol_tarihi, 23) AS verbis_kontrol_tarihi,
                   CASE WHEN DATEADD(MONTH, " . self::kontrolAy() . ", v.firma_verbis_kontrol_tarihi) <= GETDATE() THEN 1 ELSE 0 END AS verbis_kontrol_zamani
            FROM dbo.Firma_VerbisKontrolleri v
            INNER JOIN dbo.tanim_KvkkSecenekler vs ON vs.kvkk_secenek_id = v.firma_verbis_kontrol_durum_id
            WHERE v.firma_id = f.firma_id AND v.Durum = 1
            ORDER BY v.firma_verbis_kontrol_tarihi DESC, v.firma_verbis_kontrol_id DESC
        ) vk";
    }

    /** Liste filtresi: [sql, parametreler] ('yok' = kontrol edilmedi, 'zamani' = süresi geçen, sayı = durum) */
    public static function filtreSql($deger) {
        if ($deger === 'yok') {
            return ['vk.verbis_durum_id IS NULL', []];
        }
        if ($deger === 'zamani') {
            return ['vk.verbis_kontrol_zamani = 1', []];
        }
        return ['vk.verbis_durum_id = ?', [(int)$deger]];
    }

    public static function durumlar($db) {
        return $db->fetchAll("
            SELECT kvkk_secenek_id AS id, kvkk_secenek_kod AS kod, kvkk_secenek_adi AS adi
            FROM dbo.tanim_KvkkSecenekler
            WHERE kvkk_secenek_tip = 'verbis_durumu' AND Durum = 1
            ORDER BY kvkk_secenek_sira_no, kvkk_secenek_adi
        ") ?: [];
    }

    /** Detay adresinden veya tek başına yazılan ID'den 32 haneli kayıt ID'si; tanınmazsa null */
    public static function idAyikla($metin) {
        return preg_match('~^(?:https?://verbis\.kvkk\.gov\.tr/sicil-sorgula/detay-)?([0-9a-f]{32})/?$~Di', trim((string)$metin), $e)
            ? strtolower($e[1]) : null;
    }

    public static function getir($db, $firmaId) {
        $firma = $db->fetchOne("SELECT firma_adi, firma_ticari_unvan, firma_verbis_id FROM dbo.Firmalar WHERE firma_id = ?", [(int)$firmaId]);
        if (!$firma) {
            return ['success' => false, 'message' => 'Firma bulunamadı!'];
        }
        $gecmis = $db->fetchAll("
            SELECT CONVERT(VARCHAR(16), v.firma_verbis_kontrol_tarihi, 120) AS tarih,
                   s.kvkk_secenek_kod AS kod, s.kvkk_secenek_adi AS durum,
                   v.firma_verbis_kontrol_aciklama AS aciklama,
                   k.kullanici_ad + ' ' + k.kullanici_soyad AS kullanici
            FROM dbo.Firma_VerbisKontrolleri v
            INNER JOIN dbo.tanim_KvkkSecenekler s ON s.kvkk_secenek_id = v.firma_verbis_kontrol_durum_id
            LEFT JOIN dbo.Kullanicilar k ON k.kullanici_id = v.OlusturanKullanici
            WHERE v.firma_id = ? AND v.Durum = 1
            ORDER BY v.firma_verbis_kontrol_tarihi DESC, v.firma_verbis_kontrol_id DESC
        ", [(int)$firmaId]) ?: [];
        return ['success' => true, 'data' => $firma + ['gecmis' => $gecmis]];
    }

    /**
     * Kontrol sonucunu kaydet. ID kayıtlıdan farklıysa veya başka firmada varsa onay istenir (onay_gerekli).
     */
    public static function kaydet($db, $firmaId, array $post, $kullaniciId) {
        $firmaId = (int)$firmaId;
        $durum = $db->fetchOne("
            SELECT kvkk_secenek_id, kvkk_secenek_kod FROM dbo.tanim_KvkkSecenekler
            WHERE kvkk_secenek_id = ? AND kvkk_secenek_tip = 'verbis_durumu' AND Durum = 1
        ", [(int)($post['verbis_durum_id'] ?? 0)]);
        if (!$durum) {
            return ['success' => false, 'message' => 'Kontrol sonucunu seçin!'];
        }

        $aciklama = trim((string)($post['verbis_aciklama'] ?? ''));
        if (mb_strlen($aciklama, 'UTF-8') > self::ACIKLAMA_UZUNLUK) {
            return ['success' => false, 'message' => 'Açıklama en fazla ' . self::ACIKLAMA_UZUNLUK . ' karakter olabilir!'];
        }

        $yeniId = null;
        if ($durum['kvkk_secenek_kod'] === 'kayitli') {
            $yeniId = self::idAyikla($post['verbis_adres'] ?? '');
            if ($yeniId === null) {
                return ['success' => false, 'message' => 'VERBİS detay sayfasının adresini yapıştırın!'];
            }
        }

        $firma = $db->fetchOne("SELECT firma_verbis_id FROM dbo.Firmalar WHERE firma_id = ?", [$firmaId]);
        if (!$firma) {
            return ['success' => false, 'message' => 'Firma bulunamadı!'];
        }
        $eskiId = $firma['firma_verbis_id'];
        $degisti = $yeniId !== null && $eskiId !== null && $eskiId !== $yeniId;

        if ($yeniId !== null && $yeniId !== $eskiId && empty($post['id_onay'])) {
            $uyari = $degisti ? ['Bu ID, firmada kayıtlı olandan farklı. Başka bir kayda bakıyor olabilirsiniz.'] : [];
            $diger = $db->fetchOne("SELECT TOP 1 firma_adi FROM dbo.Firmalar WHERE firma_verbis_id = ? AND firma_id <> ?", [$yeniId, $firmaId]);
            if ($diger) {
                $uyari[] = 'Aynı ID "' . $diger['firma_adi'] . '" firmasında kayıtlı.';
            }
            if ($uyari) {
                return ['success' => false, 'onay_gerekli' => true, 'message' => implode(' ', $uyari)];
            }
        }

        if ($degisti) {
            // Eski ID geçmişte kalsın
            $not = "Önceki VERBİS ID: $eskiId";
            $aciklama = $aciklama === '' ? $not : mb_substr($aciklama, 0, self::ACIKLAMA_UZUNLUK - strlen($not) - 5, 'UTF-8') . " | $not";
        }

        $conn = $db->getConnection();
        if (!sqlsrv_begin_transaction($conn)) {
            throw new Exception('İşlem başlatılamadı');
        }
        try {
            $db->insert('dbo.Firma_VerbisKontrolleri', [
                'firma_id'                      => $firmaId,
                'firma_verbis_kontrol_durum_id' => (int)$durum['kvkk_secenek_id'],
                'firma_verbis_kontrol_aciklama' => $aciklama !== '' ? $aciklama : null,
                'OlusturanKullanici'            => (int)$kullaniciId,
            ]);
            if ($yeniId !== null && $yeniId !== $eskiId) {
                $db->update('dbo.Firmalar', [
                    'firma_verbis_id'                => $yeniId,
                    'firma_guncelleyen_kullanici_id' => (int)$kullaniciId,
                    'firma_guncelleme_tarihi'        => date('Y-m-d H:i:s'),
                ], ['firma_id' => $firmaId]);
            }
            if (!sqlsrv_commit($conn)) {
                throw new Exception('İşlem tamamlanamadı');
            }
        } catch (Throwable $e) {
            sqlsrv_rollback($conn);
            throw $e;
        }
        return ['success' => true, 'message' => 'VERBİS kontrolü kaydedildi'];
    }
}
