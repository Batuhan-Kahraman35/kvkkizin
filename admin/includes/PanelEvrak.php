<?php
/**
 * Operatör panelindeki müşteri evraklarını Firma Belgeleri'ne alma
 *
 * Bizde aktif belgesi olan türe dokunulmaz. Belge onaysız (varsayılan onay durumu) eklenir.
 */

require_once __DIR__ . '/BelgeHelper.php';
require_once __DIR__ . '/BelgeServis.php';
require_once __DIR__ . '/SmsPanel.php';
require_once __DIR__ . '/SmsPanelGonderim.php';

class PanelEvrak {

    /** Sunucu 90 sn süren isteği keser ve panel oturumu düşer; bu süreden (sn) sonra yeni dosya indirilmez */
    const INDIRME_SURESI = 25;

    /**
     * Firmaların operatör panelinde aranacağı SMS hesapları (firma başına bir hesap)
     *
     * @param int|null $firmaId null ise tüm aktif firmalar
     */
    public static function hesaplar($db, $firmaId = null) {
        return $db->fetchAll("
            SELECT f.firma_id, f.firma_adi, h.sms_hesap_id, h.sms_hesap_kullanici_adi, h.sms_hesap_operator_id, o.sms_operator_adi
            FROM dbo.Firmalar f
            CROSS APPLY (
                SELECT TOP 1 sms_hesap_id, sms_hesap_kullanici_adi, sms_hesap_operator_id
                FROM dbo.SmsHesaplari
                WHERE sms_hesap_firma_id = f.firma_id AND sms_hesap_kullanici_adi <> ''
                ORDER BY Durum DESC, sms_hesap_varsayilan DESC, sms_hesap_id
            ) h
            INNER JOIN dbo.SmsOperatorleri o ON o.sms_operator_id = h.sms_hesap_operator_id
            WHERE " . ($firmaId === null ? 'f.firma_durum = 1' : 'f.firma_id = ?') . "
            ORDER BY f.firma_adi
        ", $firmaId === null ? [] : [(int)$firmaId]);
    }

    /**
     * Panelde olup firmada bulunmayan evraklar. Kayıt yazmaz, dosya indirmez.
     *
     * @param int $firmaId 0 ise (henüz aktarılmamış firma) paneldeki tüm evraklar döner
     * @return array ['success', 'message', 'evraklar' => [['belge_tipi_id', 'ad', 'uzanti', 'boyut', 'engel'], ...]]
     */
    public static function eksikler($db, $panel, $kullaniciAdi, $firmaId = 0) {
        $sonuc = self::musteride($panel, $kullaniciAdi, fn($uuid) => self::liste($panel, $uuid));
        if (!$sonuc['success']) {
            return $sonuc;
        }

        $evraklar = [];
        foreach (self::eslestir($db, $sonuc['liste'], $firmaId) as $e) {
            $evraklar[] = [
                'belge_tipi_id' => (int)$e['tip']['belge_tipi_id'],
                'ad'            => $e['tip']['belge_tipi_adi'],
                'uzanti'        => $e['uzanti'],
                'boyut'         => $e['boyut'],
                'engel'         => $e['engel'],
            ];
        }
        return ['success' => true, 'message' => '', 'evraklar' => $evraklar];
    }

    /**
     * Seçilen evrakları panelden indirip firmaya ekler. Biri alınamazsa diğerleri yine eklenir.
     * Süreye sığmayan evraklar 'kalan' ile döner, yeniden çağrılarak alınır.
     *
     * @param int[] $belgeTipiIdleri
     * @return array ['success', 'message', 'eklenen' => [ad, ...], 'alinamayan' => ['ad: neden', ...], 'kalan' => [belge_tipi_id, ...]]
     */
    public static function al($db, $panel, $kullaniciAdi, $firmaId, array $belgeTipiIdleri, $userId) {
        $belgeTipiIdleri = array_map('intval', $belgeTipiIdleri);

        // Panel oturumu kısa tutulur: önce dosyalar iner, kayıt oturum bırakıldıktan sonra yazılır
        $sonuc = self::musteride($panel, $kullaniciAdi, function ($uuid) use ($db, $panel, $firmaId, $belgeTipiIdleri) {
            $liste = self::liste($panel, $uuid);
            if (!$liste['success']) {
                return $liste;
            }
            $inen = $kalan = [];
            $indirildi = false;
            foreach (self::eslestir($db, $liste['liste'], $firmaId) as $e) {
                if (!in_array((int)$e['tip']['belge_tipi_id'], $belgeTipiIdleri, true)) {
                    continue;
                }
                $e['icerik'] = '';
                if ($e['engel'] === '') {
                    if ($indirildi && microtime(true) - $_SERVER['REQUEST_TIME_FLOAT'] > self::INDIRME_SURESI) {
                        $kalan[] = $e['tip'];
                        continue;
                    }
                    $e['icerik'] = SmsPanel::sayfa($panel, self::yol($uuid, $e['url']), 45);
                    $indirildi = true;
                }
                $inen[] = $e;
            }
            return ['success' => true, 'message' => '', 'inen' => $inen, 'kalan' => $kalan];
        });
        if (!$sonuc['success']) {
            return $sonuc;
        }

        $eklenen = $alinamayan = [];
        foreach ($sonuc['inen'] as $e) {
            $ad = $e['tip']['belge_tipi_adi'];
            if ($e['engel'] !== '') {
                $alinamayan[] = "$ad: {$e['engel']}";
                continue;
            }
            $aciklama = 'SMS operatör panelinden ' . date('d.m.Y') . ' tarihinde alındı.';
            if ($e['tip']['belge_tipi_kod'] === 'VERGI') {
                $aciklama .= ' ' . self::levhaNotu($e['icerik']);
            }
            try {
                $kayit = BelgeServis::icerikKaydet($db, $firmaId, $e['tip'], $ad, $e['icerik'], $aciklama, $userId);
            } catch (Throwable $hata) {
                error_log('Panel evrakı kaydı: ' . $hata->getMessage());
                $kayit = ['success' => false, 'message' => 'Kaydedilemedi.'];
            }
            if ($kayit['success']) {
                $eklenen[] = $ad;
            } else {
                $alinamayan[] = "$ad: {$kayit['message']}";
            }
        }
        foreach ($sonuc['kalan'] as $tip) {
            $alinamayan[] = "{$tip['belge_tipi_adi']}: Süre yetmedi, yeniden alın.";
        }

        return [
            'success'    => (bool)$eklenen,
            'message'    => $eklenen ? count($eklenen) . ' evrak eklendi: ' . implode(', ', $eklenen) : 'Panelden evrak eklenmedi.',
            'eklenen'    => $eklenen,
            'alinamayan' => $alinamayan,
            'kalan'      => array_map(fn($tip) => (int)$tip['belge_tipi_id'], $sonuc['kalan']),
        ];
    }

    /** İşlemi müşterinin panel oturumunda çalıştırır; $islem uuid alır */
    private static function musteride($panel, $kullaniciAdi, callable $islem) {
        $hesap = SmsPanel::sozlesmeOku($panel, $kullaniciAdi);
        if (!$hesap['success']) {
            return $hesap;
        }
        return SmsPanel::musteriOlarak($panel, $hesap['uuid'], $kullaniciAdi, fn() => $islem($hesap['uuid']));
    }

    private static function liste($panel, $uuid) {
        $l = SmsPanel::servis($panel, 'GET', '/asset/list', ['userUUID' => $uuid]);
        if (!$l['success']) {
            return ['success' => false, 'message' => 'Paneldeki evraklar okunamadı: ' . $l['message']];
        }
        return ['success' => true, 'message' => '', 'liste' => is_array($l['data'] ?? null) ? $l['data'] : []];
    }

    /** Panel evraklarını belge tipleriyle eşleştirir; firmada aktif belgesi olan türler çıkarılır */
    private static function eslestir($db, array $liste, $firmaId) {
        $kodlar = array_flip(SmsPanelGonderim::EVRAK_TIPLERI);
        $tipler = array_column($db->fetchAll("
            SELECT bt.*
            FROM dbo.tanim_BelgeTipleri bt
            WHERE bt.belge_tipi_durum = 1
              AND NOT EXISTS (
                  SELECT 1 FROM dbo.Firma_Belgeleri fb
                  WHERE fb.firma_id = ? AND fb.belge_tipi_id = bt.belge_tipi_id AND fb.firma_belge_durum = 1
              )
            ORDER BY bt.belge_tipi_sira_no
        ", [(int)$firmaId]), null, 'belge_tipi_kod');

        $eslesen = [];
        foreach ($liste as $a) {
            $kod = $kodlar[(int)($a['type'] ?? 0)] ?? null;
            $url = (string)($a['url'] ?? '');
            if ($kod === null || !isset($tipler[$kod]) || $url === '') {
                continue;
            }
            $tip = $tipler[$kod];
            $uzanti = strtolower(ltrim((string)($a['ext'] ?? ''), '.'));
            $boyut = (int)($a['size'] ?? 0);
            $izinli = array_filter(array_map('trim', explode(',', strtolower((string)$tip['belge_tipi_izinli_formatlar']))));

            // Panel resimleri küçülterek verir; resimde boyut sınırına indirilen dosyada bakılır
            $engel = '';
            if (preg_match('#^[a-z]+:|^//|\.\.#i', $url)) {
                $engel = 'Dosya adresi geçersiz.';
            } elseif ($uzanti !== '' && $izinli && !in_array($uzanti, $izinli, true)) {
                $engel = strtoupper($uzanti) . ' dosyası bu belge tipine eklenemiyor.';
            } elseif ($uzanti === 'pdf' && $boyut > (int)$tip['belge_tipi_max_boyut_mb'] * 1024 * 1024) {
                $engel = 'Dosya boyutu ' . $tip['belge_tipi_max_boyut_mb'] . ' MB sınırını aşıyor.';
            }
            // Panel her tipte tek dosya tutar
            $eslesen[$kod] = ['tip' => $tip, 'url' => $url, 'uzanti' => $uzanti, 'boyut' => $boyut, 'engel' => $engel];
        }
        return array_values($eslesen);
    }

    private static function yol($uuid, $url) {
        return $url[0] === '/' ? $url : '/asset/' . $uuid . '/' . $url;
    }

    /** Vergi levhasının güncelliği: levhadaki son takvim yılı, bir sonraki yılın levhası çıkana (31 Mayıs) kadar geçerlidir */
    private static function levhaNotu($icerik) {
        $metin = '';
        if (strncmp($icerik, '%PDF', 4) === 0) {
            try {
                require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
                $metin = (new \Smalot\PdfParser\Parser())->parseContent($icerik)->getText();
            } catch (Throwable $e) {
                $metin = '';
            }
        }
        if (!preg_match_all('/(?<![\d.\/])(20\d{2})\s+(?:\d{1,3}(?:\.\d{3})*,\d{2}|Yeni)/', $metin, $m)) {
            return 'Levhanın yılı otomatik okunamadı, güncelliğini kontrol edin.';
        }
        $yil = max(array_map('intval', $m[1]));
        $beklenen = (int)date('Y') - ((int)date('n') <= 5 ? 2 : 1);
        return $yil >= $beklenen
            ? "Levhadaki son yıl $yil."
            : "Güncel değil (levhadaki son yıl $yil), yenisi istenmeli.";
    }
}
