<?php
/**
 * SMS Hesabı Aktivasyon Süreci
 *
 * Yeni ve askıdaki hesaplar aynı aşamalardan geçer (tanim_SmsHesapAsamalari).
 * Aşama SmsHesaplari.sms_hesap_asama_id kolonunda tutulur; NULL veya TAMAMLANDI = hesap süreçte değil.
 * Pasife alınma tarihi girilmiş firma (iptal) süreçte sayılmaz; aşama silinmez, tarih kaldırılırsa kaldığı yerden sürer.
 */

class SmsAktivasyon {

    const HESAP_ACILACAK  = 'HESAP_ACILACAK';
    const EVRAK_BEKLENIYOR = 'EVRAK_BEKLENIYOR';
    const OPERATOR_KONTROL = 'OPERATOR_KONTROL';
    const TEST_EDILECEK   = 'TEST_EDILECEK';
    const TAMAMLANDI      = 'TAMAMLANDI';

    /** Mesaj şablonunda kullanılabilen alanlar; pencerede doldurulur (sms-aktivasyon-modal.php, asamaMesaji) */
    const MESAJ_ALANLARI = [
        '{firma_adi}'     => 'Firma adı',
        '{kullanici_adi}' => 'SMS hesabının kullanıcı adı',
        '{neden}'         => 'Yeni hesapta "SMS hesabının açılması için", askıdan dönüşte "SMS hesabı askıya alınmış, tekrar açılması için"',
        '{eksikler}'      => 'Eksik evrak ve iletişim bilgilerinin listesi; eksik yoksa mesaj hiç çıkmaz',
    ];

    /** Firma iptal değil: pasife alınma tarihi girilmemiş (h = SmsHesaplari) */
    const IPTAL_DEGIL_SQL = "NOT EXISTS (SELECT 1 FROM dbo.Firmalar p WHERE p.firma_id = h.sms_hesap_firma_id AND p.firma_pasif_tarihi IS NOT NULL)";

    /** Hesap süreçte mi (h = SmsHesaplari) */
    const SURECTE_SQL = "h.sms_hesap_asama_id IN (SELECT sms_hesap_asama_id FROM dbo.tanim_SmsHesapAsamalari WHERE sms_hesap_asama_kod <> 'TAMAMLANDI') AND " . self::IPTAL_DEGIL_SQL;

    /** Liste kolonları: h = SmsHesaplari, a = tanim_SmsHesapAsamalari */
    const KOLON_SQL = "
        a.sms_hesap_asama_kod,
        a.sms_hesap_asama_adi,
        a.sms_hesap_asama_beklenen,
        a.sms_hesap_asama_renk,
        a.sms_hesap_asama_sira_no,
        DATEDIFF(DAY, h.sms_hesap_asama_tarihi, GETDATE()) as asama_gun,
        CONVERT(VARCHAR(10), h.sms_hesap_asama_tarihi, 104) as asama_tarihi,
        CONVERT(VARCHAR(10), h.sms_hesap_hatirlatma_tarihi, 104) as hatirlatma,
        CASE WHEN h.sms_hesap_hatirlatma_tarihi <= CAST(GETDATE() AS DATE) THEN 1 ELSE 0 END as hatirlatma_geldi,
        (SELECT CONVERT(VARCHAR(10), p.firma_pasif_tarihi, 104) FROM dbo.Firmalar p WHERE p.firma_id = h.sms_hesap_firma_id) as iptal_tarihi";

    /**
     * Aktivasyon filtresi (h = SmsHesaplari): surecte | hatirlatma | aşama ID
     *
     * @return array [sql, parametreler]
     */
    public static function filtreSql($asama) {
        if ($asama === 'surecte') {
            return [self::SURECTE_SQL, []];
        }
        if ($asama === 'hatirlatma') {
            return [self::SURECTE_SQL . " AND h.sms_hesap_hatirlatma_tarihi <= CAST(GETDATE() AS DATE)", []];
        }
        return ["h.sms_hesap_asama_id = ? AND " . self::IPTAL_DEGIL_SQL, [(int)$asama]];
    }

    /**
     * Firma iptal mi: pasife alınma tarihi girilmişse aktivasyon süreci işletilmez
     */
    public static function iptalMi($db, $firmaId) {
        return (bool)$db->fetchOne("SELECT firma_id FROM dbo.Firmalar WHERE firma_id = ? AND firma_pasif_tarihi IS NOT NULL", [(int)$firmaId]);
    }

    /**
     * Aktif aşamalar (sıralı)
     */
    public static function asamalar($db) {
        return $db->fetchAll("
            SELECT sms_hesap_asama_id, sms_hesap_asama_kod, sms_hesap_asama_adi,
                   sms_hesap_asama_beklenen, sms_hesap_asama_renk, sms_hesap_asama_sira_no,
                   sms_hesap_asama_mesaj, sms_hesap_asama_operator_mesaj
            FROM dbo.tanim_SmsHesapAsamalari
            WHERE Durum = 1
            ORDER BY sms_hesap_asama_sira_no
        ");
    }

    /**
     * Aşama kodunun ID'si
     */
    public static function asamaId($db, $kod) {
        $asama = $db->fetchOne("SELECT sms_hesap_asama_id FROM dbo.tanim_SmsHesapAsamalari WHERE sms_hesap_asama_kod = ?", [$kod]);
        if (!$asama) {
            throw new Exception("SMS hesap aşaması tanımlı değil: $kod");
        }
        return (int)$asama['sms_hesap_asama_id'];
    }

    /**
     * Firma penceresinden girilen SMS bilgilerini doğrula; sorun yoksa null döner
     */
    public static function yeniHesapHatasi($db, $operatorId, $kullaniciAdi, $gonderici) {
        if ($kullaniciAdi === '') {
            return 'SMS kullanıcı adı boş olamaz!';
        }
        if (mb_strlen($kullaniciAdi, 'UTF-8') > 150 || mb_strlen($gonderici, 'UTF-8') > 20) {
            return 'SMS kullanıcı adı en fazla 150, gönderici başlığı en fazla 20 karakter olabilir!';
        }
        if (!$db->fetchOne("SELECT sms_operator_id FROM SmsOperatorleri WHERE sms_operator_id = ? AND Durum = 1", [$operatorId])) {
            return 'SMS operatörü seçmelisiniz!';
        }
        $mevcut = $db->fetchOne("
            SELECT TOP 1 f.firma_adi
            FROM SmsHesaplari h
            INNER JOIN Firmalar f ON f.firma_id = h.sms_hesap_firma_id
            WHERE h.sms_hesap_operator_id = ? AND h.sms_hesap_kullanici_adi = ?
        ", [$operatorId, $kullaniciAdi]);
        return $mevcut ? 'Bu SMS kullanıcı adı başka bir firmada kayıtlı!' : null;
    }

    /**
     * Süreci başlatan pasif hesap; şifre hesap açılınca SMS Hesapları'ndan girilir
     */
    public static function hesapAc($db, $firmaId, $operatorId, $kullaniciAdi, $gonderici, $userId) {
        $simdi = date('Y-m-d H:i:s');
        return $db->insert('SmsHesaplari', [
            'sms_hesap_firma_id'      => (int)$firmaId,
            'sms_hesap_operator_id'   => (int)$operatorId,
            'sms_hesap_kullanici_adi' => $kullaniciAdi,
            'sms_hesap_sifre'         => '',
            'sms_hesap_gonderici'     => $gonderici ?: null,
            'sms_hesap_varsayilan'    => 1,
            'sms_hesap_asama_id'      => self::asamaId($db, self::HESAP_ACILACAK),
            'sms_hesap_asama_tarihi'  => $simdi,
            'Durum'                   => 0,
            'OlusturmaTarihi'         => $simdi,
            'OlusturanKullanici'      => $userId,
        ]);
    }

    /**
     * Aşamayı yaz; $asamaId null ise hesap süreçten çıkar.
     * Aşama tarihi yalnız aşama değiştiğinde yenilenir (kaç gündür beklediği buradan hesaplanır).
     */
    public static function asamaYaz($db, $hesap, $asamaId, $hatirlatma, $userId) {
        $data = [
            'sms_hesap_asama_id'          => $asamaId,
            'sms_hesap_hatirlatma_tarihi' => $asamaId === null ? null : $hatirlatma,
            'GuncellemeTarihi'            => date('Y-m-d H:i:s'),
            'GuncelleyenKullanici'        => $userId,
        ];
        if ((int)($hesap['sms_hesap_asama_id'] ?? 0) !== (int)$asamaId) {
            $data['sms_hesap_asama_tarihi'] = $asamaId === null ? null : date('Y-m-d H:i:s');
        }
        if (!$db->update('SmsHesaplari', $data, ['sms_hesap_id' => (int)$hesap['sms_hesap_id']])) {
            throw new Exception('Aşama kaydedilemedi');
        }
    }

    /**
     * Sözleşme operatör onayına gönderildi: daha önceki aşamadaki hesap operatör kontrolüne geçer.
     * Süreçte olmayan, daha ileri aşamadaki veya firması iptal hesaba dokunulmaz.
     *
     * @return string|null Geçilen aşamanın adı, aşama değişmediyse null
     */
    public static function operatorKontroluneGecir($db, $hesapId, $userId) {
        $hesap = $db->fetchOne("
            SELECT h.sms_hesap_id, h.sms_hesap_asama_id, y.sms_hesap_asama_id as yeni_asama_id, y.sms_hesap_asama_adi as yeni_asama_adi
            FROM SmsHesaplari h
            INNER JOIN dbo.tanim_SmsHesapAsamalari a ON a.sms_hesap_asama_id = h.sms_hesap_asama_id
            INNER JOIN dbo.tanim_SmsHesapAsamalari y ON y.sms_hesap_asama_kod = ? AND y.sms_hesap_asama_sira_no > a.sms_hesap_asama_sira_no
            WHERE h.sms_hesap_id = ? AND " . self::IPTAL_DEGIL_SQL, [self::OPERATOR_KONTROL, (int)$hesapId]);
        if (!$hesap) {
            return null;
        }
        self::asamaYaz($db, $hesap, (int)$hesap['yeni_asama_id'], null, $userId);
        return $hesap['yeni_asama_adi'];
    }

    /**
     * Test SMS'i gitti: hesap aktif ve Tamamlandı olur, firmanın bekleyen belgeleri onaylanır.
     *
     * @return int Onaylanan belge sayısı
     */
    public static function bitir($db, $hesap, $userId) {
        $firmaId = (int)$hesap['sms_hesap_firma_id'];
        $hesapId = (int)$hesap['sms_hesap_id'];
        $simdi   = date('Y-m-d H:i:s');

        $durumlar = array_column($db->fetchAll("
            SELECT onay_durumu_kod, onay_durumu_id FROM dbo.tanim_BelgeOnayDurumlari
            WHERE onay_durumu_kod IN ('BEKLEMEDE', 'ONAYLANDI')
        "), 'onay_durumu_id', 'onay_durumu_kod');
        if (count($durumlar) !== 2) {
            throw new Exception('Belge onay durumları tanımlı değil');
        }

        $data = [
            'Durum'                       => 1,
            'sms_hesap_asama_id'          => self::asamaId($db, self::TAMAMLANDI),
            'sms_hesap_asama_tarihi'      => $simdi,
            'sms_hesap_hatirlatma_tarihi' => null,
            'GuncellemeTarihi'            => $simdi,
            'GuncelleyenKullanici'        => $userId,
        ];
        // Firmada başka aktif varsayılan hesap varsa o korunur (UX_SmsHesaplari_FirmaVarsayilan)
        if ($hesap['sms_hesap_varsayilan'] && $db->fetchOne("
            SELECT TOP 1 sms_hesap_id FROM SmsHesaplari
            WHERE sms_hesap_firma_id = ? AND sms_hesap_id <> ? AND sms_hesap_varsayilan = 1 AND Durum = 1
        ", [$firmaId, $hesapId])) {
            $data['sms_hesap_varsayilan'] = 0;
        }

        $conn = $db->getConnection();
        if (!sqlsrv_begin_transaction($conn)) {
            throw new Exception('İşlem başlatılamadı');
        }
        try {
            if (!$db->update('SmsHesaplari', $data, ['sms_hesap_id' => $hesapId])) {
                throw new Exception('Hesap aktif edilemedi');
            }

            $kosul = "firma_id = ? AND firma_belge_durum = 1 AND firma_belge_onay_durumu_id = ?";
            $kosulParams = [$firmaId, (int)$durumlar['BEKLEMEDE']];
            $adet = (int)$db->fetchOne("SELECT count(*) as count FROM dbo.Firma_Belgeleri WHERE $kosul", $kosulParams)['count'];

            if ($adet > 0 && !$db->execute("
                UPDATE dbo.Firma_Belgeleri SET
                    firma_belge_onay_durumu_id           = ?,
                    firma_belge_onay_aciklama            = ?,
                    firma_belge_onaylayan_kullanici_id   = ?,
                    firma_belge_onay_tarihi              = ?,
                    firma_belge_guncelleme_tarihi        = ?,
                    firma_belge_guncelleyen_kullanici_id = ?
                WHERE $kosul
            ", array_merge([(int)$durumlar['ONAYLANDI'], 'SMS aktivasyonu tamamlandı', $userId, $simdi, $simdi, $userId], $kosulParams))) {
                throw new Exception('Belgeler onaylanamadı');
            }

            if (!sqlsrv_commit($conn)) {
                throw new Exception('İşlem tamamlanamadı');
            }
        } catch (Throwable $e) {
            sqlsrv_rollback($conn);
            throw $e;
        }

        return $adet;
    }
}
