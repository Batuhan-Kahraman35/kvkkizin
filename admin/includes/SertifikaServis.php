<?php
/**
 * KVKK Uyumluluk Sertifikası servis sınıfı
 *
 * Sertifika kayıt tutulmadan, istek anında üretilir (A4 dikey, tek sayfa PDF).
 * Arka plan (logo, sabit metinler, imza, mühür) config/sertifika/arkaplan.jpg'dir;
 * firma adı, adres ve sertifika bilgileri üzerine basılır.
 *
 *  - Tarihler YIL sabitindeki takvim yılını kapsar (01.01 - 31.12); sözleşmeye bakılmaz.
 *  - Numara sertifika yılı + üretim anıdır (YIL + AAGGSSDD), ay-gün-saat-dakika DB saatinden alınır.
 *  - Kod, firma adının sesli harfleri atılmış halidir.
 */

class SertifikaServis {

    /** Sertifika kodunun en fazla karakter sayısı (değer sütununa sığan uzunluk) */
    const KOD_MAX = 20;

    /** Sertifikanın kapsadığı takvim yılı (01.01 - 31.12) */
    const YIL = 2027;

    /** Sertifikada kullanılan firma alanları (Firma Düzenle modalındaki bilgi simgeleri); veri() ile uyumlu tutulmalı */
    const FIRMA_ALANLARI = [
        'firma_ticari_unvan' => 'KVKK sertifikasında firma adı olarak basılır',
        'firma_adi'          => 'KVKK sertifikasında, ticari unvan boşsa firma adı olarak basılır',
        'firma_adres'        => 'KVKK sertifikasında adres olarak basılır (boşsa sertifika üretilmez)',
    ];

    public static function arkaplanYolu() {
        return dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'sertifika' . DIRECTORY_SEPARATOR . 'arkaplan.jpg';
    }

    /**
     * Firmanın sertifika verisini hazırlar.
     *
     * @return array ['firma_id', 'firma_adi', 'adres', 'numara', 'kod', 'yayin_tarihi', 'gecerlilik_tarihi', 'periyot']
     * @throws Exception Firma veya adres yoksa
     */
    public static function veri($db, $firmaId) {
        $firmaId = (int)$firmaId;
        $firma = $db->fetchOne("
            SELECT firma_id, firma_adi, firma_ticari_unvan, firma_adres
            FROM dbo.Firmalar
            WHERE firma_id = ?
        ", [$firmaId]);
        if (!$firma) {
            throw new Exception('Firma bulunamadı.');
        }

        $ad = trim((string)$firma['firma_ticari_unvan']);
        if ($ad === '') {
            $ad = trim((string)$firma['firma_adi']);
        }
        $adres = trim((string)$firma['firma_adres']);
        if ($adres === '') {
            throw new Exception('Firmanın adresi boş. Sertifika için önce firma kartına adres girin.');
        }

        $simdi = $db->fetchOne("
            SELECT REPLACE(REPLACE(REPLACE(SUBSTRING(CONVERT(VARCHAR(16), GETDATE(), 120), 6, 11), '-', ''), ' ', ''), ':', '') AS an
        ");

        $baslangic = new DateTime(self::YIL . '-01-01');
        $bitis = new DateTime(self::YIL . '-12-31');

        return [
            'firma_id'          => (int)$firma['firma_id'],
            'firma_adi'         => self::buyukHarf($ad),
            'adres'             => self::buyukHarf($adres),
            'numara'            => self::YIL . $simdi['an'],
            'kod'               => self::kod($ad),
            'yayin_tarihi'      => $baslangic->format('d.m.Y'),
            'gecerlilik_tarihi' => $bitis->format('d.m.Y'),
            'periyot'           => self::periyot($baslangic, $bitis),
        ];
    }

    /** Türkçe büyük harf (i → İ, ı → I) ve tek boşluk */
    public static function buyukHarf($metin) {
        $metin = preg_replace('/\s+/u', ' ', trim((string)$metin));
        return mb_strtoupper(strtr($metin, ['i' => 'İ', 'ı' => 'I']), 'UTF-8');
    }

    /** Firma adından kod: büyük harf, sesli harfler ve noktalama atılır, kelime sınırında kısaltılır */
    public static function kod($ad) {
        $temiz = preg_replace('/[^\p{L}\p{N} ]+/u', ' ', self::buyukHarf($ad));
        $kod = '';
        foreach (preg_split('/ +/', trim($temiz)) as $kelime) {
            $sessiz = preg_replace('/[AEIİOÖUÜ]/u', '', $kelime);
            if ($sessiz === '') {
                continue;
            }
            $aday = $kod === '' ? $sessiz : $kod . ' ' . $sessiz;
            if (mb_strlen($aday, 'UTF-8') > self::KOD_MAX) {
                break;
            }
            $kod = $aday;
        }
        return $kod !== '' ? $kod : mb_substr(preg_replace('/ +/', '', $temiz), 0, self::KOD_MAX, 'UTF-8');
    }

    /** İki tarih arası süre: tam yıl / ay ise "1 YIL", "6 AY"; değilse gün */
    public static function periyot(DateTime $baslangic, DateTime $bitis) {
        // 01.01 → 31.12 gibi son günü dahil yazılmış sözleşmeler de tam yıl sayılır
        foreach ([clone $bitis, (clone $bitis)->modify('+1 day')] as $son) {
            $fark = $baslangic->diff($son);
            if ($fark->d === 0 && ($fark->y > 0 || $fark->m > 0)) {
                return $fark->m === 0 ? $fark->y . ' YIL' : ($fark->y * 12 + $fark->m) . ' AY';
            }
        }
        return $baslangic->diff($bitis)->days . ' GÜN';
    }

    /** Firma adı uzadıkça küçülen punto (kutuya en çok iki satırda sığması için) */
    private static function adPunto($ad) {
        $n = mb_strlen($ad, 'UTF-8');
        if ($n <= 26) { return 17; }
        if ($n <= 34) { return 14; }
        if ($n <= 60) { return 12; }
        if ($n <= 80) { return 10; }
        return 8.5;
    }

    public static function html(array $v) {
        $e = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
        $arkaplan = str_replace('\\', '/', self::arkaplanYolu());
        $adPunto = self::adPunto($v['firma_adi']);
        $adresPunto = mb_strlen($v['adres'], 'UTF-8') > 110 ? 7.5 : 9;

        $satirlar = [
            'Sertifika Numarası'          => $v['numara'],
            'Sertifika Kodu'              => $v['kod'],
            'Sertifika Yayın Tarihi'      => $v['yayin_tarihi'],
            'Sertifika Geçerlilik Tarihi' => $v['gecerlilik_tarihi'],
            'Sertifika Periyodu'          => $v['periyot'],
        ];
        $satirHtml = '';
        foreach ($satirlar as $etiket => $deger) {
            $satirHtml .= '<tr><td class="etiket">' . $e($etiket) . '</td><td class="ayrac">:</td><td class="deger">' . $e($deger) . '</td></tr>';
        }

        return '<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<title>KVKK Sertifikası - ' . $e($v['firma_adi']) . '</title>
<style>
    @page { size: 210mm 297mm; margin: 0; }
    html, body { margin: 0; padding: 0; }
    body { font-family: "DejaVu Sans", sans-serif; font-weight: bold; color: #000; }
    .arkaplan { position: absolute; left: 0; top: 0; width: 210mm; height: 297mm; }
    .firma { position: absolute; left: 57mm; top: 78mm; width: 137mm; height: 31mm; overflow: hidden; text-align: center; }
    .firma .ad { font-size: ' . $adPunto . 'pt; line-height: 1.15; }
    .firma .adres { font-size: ' . $adresPunto . 'pt; line-height: 1.25; margin-top: 3mm; }
    .bilgi { position: absolute; left: 56.5mm; top: 235mm; width: 96mm; height: 25mm; overflow: hidden; }
    .bilgi table { border-collapse: collapse; width: 96mm; }
    .bilgi td { font-size: 8pt; line-height: 1; padding: 0 0 1.5mm 0; vertical-align: top; white-space: nowrap; }
    .bilgi .etiket { width: 49mm; }
    .bilgi .ayrac { width: 3mm; }
</style>
</head>
<body>
<img class="arkaplan" src="' . $e($arkaplan) . '" alt="">
<div class="firma">
    <div class="ad">' . $e($v['firma_adi']) . '</div>
    <div class="adres">' . $e($v['adres']) . '</div>
</div>
<div class="bilgi"><table>' . $satirHtml . '</table></div>
</body>
</html>';
    }

    /**
     * Sertifika PDF içeriğini döndürür.
     *
     * @throws Exception Arka plan dosyası yoksa
     */
    public static function pdf(array $v) {
        if (!is_file(self::arkaplanYolu())) {
            throw new Exception('Sertifika arka planı bulunamadı (config/sertifika/arkaplan.jpg).');
        }
        require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

        $secenekler = new \Dompdf\Options();
        $secenekler->setChroot([dirname(self::arkaplanYolu())]);
        $secenekler->setIsRemoteEnabled(false);
        $secenekler->setDefaultFont('DejaVu Sans');
        $secenekler->setDpi(182); // arka plan 1501 px / 210 mm

        $dompdf = new \Dompdf\Dompdf($secenekler);
        $dompdf->loadHtml(self::html($v), 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();
        return $dompdf->output();
    }

    public static function dosyaAdi(array $v) {
        return 'KVKK_Sertifika_' . $v['numara'] . '.pdf';
    }
}
