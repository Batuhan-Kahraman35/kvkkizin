<?php
/**
 * Panelin SMS sözleşmesini PDF olarak üretir
 *
 * Panel sözleşmeyi PDF vermez; yazdırma sayfası tarayıcıda doldurulan bir şablondur. Metin bu şablondan
 * olduğu gibi alınır, yalnız değişkenler doldurulur. Tanınmayan değişken olursa sözleşme üretilmez.
 */

require_once __DIR__ . '/SmsPanel.php';
require_once __DIR__ . '/../../vendor/autoload.php';

class SmsPanelSozlesme {

    const ONAYLANDI = 3;
    const SAHIS = 'G-SAHIS';

    /** Boşken sözleşme üretilmeyen alanlar */
    const ZORUNLU = [
        'startDate' => 'Sözleşme tarihi', 'businessTitle' => 'Unvan', 'phone1' => 'Telefon', 'email' => 'E-posta',
        'businessNeighborhood' => 'Mahalle', 'businessStreet' => 'Cadde / Sokak', 'businessOutdoorNr' => 'Dış kapı no',
        'businessTown' => 'İlçe', 'businessCity' => 'İl',
        'authorizedPersonFirstName' => 'Yetkili adı', 'authorizedPersonLastName' => 'Yetkili soyadı',
    ];

    const STIL = '
        @page { margin: 14mm 13mm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 10px; line-height: 1.3; color: #000; }
        h1 { font-size: 15px; } h2, h3 { font-size: 12px; }
        h1, h2, h3 { margin: 8px 0 5px; page-break-after: avoid; }
        p { margin: 3px 0 5px; } ol { list-style: none; margin: 0; padding: 0; } li { margin: 3px 0; }
        table { border-collapse: collapse; } td, th { vertical-align: middle; padding: 0; text-align: left; }
        hr { border: 0; border-top: 1px solid #ccc; }
        .duzen { width: 100%; } .duzen > tbody > tr > td, .duzen > tr > td { padding: 2px 3px; }
        table.w-100, .table { width: 100%; } .border { border: 1px solid #0070c0; } .p-2 { padding: 3px 5px; } .p-3 { padding: 6px; } .p-5 { padding: 24px 6px 40px; }
        .pb-5 { padding-bottom: 26px; } .px-3 { padding-left: 4px; padding-right: 4px; }
        .text-center { text-align: center; } .text-white { color: #fff; } .text-black { color: #000; } .bg-white { background: #fff; }
        .contract-blue { background: #0070c0; } .font-weight-bold { font-weight: bold; } .font-weight-normal { font-weight: normal; }
        .ml-2, .mx-2 { margin-left: 4px; } .mx-2 { margin-right: 4px; } .table td { padding: 2px 3px; }
        span.contract-blue { border-color: #fff; width: 9px; padding: 3px; }
        .underlined { text-decoration: underline; }
    ';

    /**
     * @return array ['success', 'message', 'icerik' => PDF, 'dosya_adi']
     */
    public static function pdf($panel, $kullaniciAdi) {
        $okunan = SmsPanel::sozlesmeOku($panel, $kullaniciAdi);
        if (!$okunan['success']) {
            return $okunan;
        }
        $eksik = array_filter(self::ZORUNLU, fn($alan) => trim((string)($okunan['sozlesme'][$alan] ?? '')) === '', ARRAY_FILTER_USE_KEY);
        if ($eksik) {
            return ['success' => false, 'message' => 'Panelde boş alan var, önce Panele Gönder ile doldurun: ' . implode(', ', $eksik)];
        }

        // Gönderici başlıkları yalnız müşteri oturumunda doğru gelir; bayi oturumunda bayinin başlıkları döner
        $veri = SmsPanel::musteriOlarak($panel, $okunan['uuid'], $kullaniciAdi, function () use ($panel, $okunan) {
            $uuid = $okunan['uuid'];
            return [
                'success'    => true,
                'sayfa'      => SmsPanel::sayfa($panel, '/user/print-contract?' . http_build_query(['uuid' => $uuid])),
                'sozlesme'   => SmsPanel::servis($panel, 'GET', '/user/get-contract', ['uuid' => $uuid]),
                'basliklar'  => SmsPanel::servis($panel, 'GET', '/sms/list-sender', ['userUUID' => $uuid, 'pageSize' => 100]),
            ];
        });
        if (!$veri['success']) {
            return $veri;
        }
        if (!$veri['sozlesme']['success'] || empty($veri['sozlesme']['data']['contractInfo']) || !$veri['basliklar']['success']) {
            return ['success' => false, 'message' => 'Sözleşme panelden okunamadı, biraz sonra tekrar deneyin.'];
        }

        try {
            $html = self::doldur($veri['sayfa'], $veri['sozlesme']['data']['contractInfo'], $veri['basliklar']['data']['list'] ?? [], $kullaniciAdi);
        } catch (RuntimeException $e) {
            return ['success' => false, 'message' => 'Sözleşme hazırlanamadı: ' . $e->getMessage()];
        }

        $pdf = new \Dompdf\Dompdf();
        $pdf->setPaper('A4');
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->render();
        return [
            'success' => true, 'message' => '', 'icerik' => (string)$pdf->output(),
            'dosya_adi' => 'SMS-Sozlesmesi-' . preg_replace('/[^A-Za-z0-9_-]+/', '-', $kullaniciAdi) . '.pdf',
        ];
    }

    /**
     * Şablonu doldurup yazdırılabilir HTML döner
     *
     * @throws RuntimeException
     */
    public static function doldur($sayfa, array $s, array $basliklar, $kullaniciAdi) {
        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8"?>' . $sayfa);
        $x = new DOMXPath($dom);
        $kok = $x->query('//*[@id="contract-preview"]')->item(0);
        $sirketAttr = $x->query('//@ng-data-company-contract-info')->item(0);
        $sirket = $sirketAttr ? json_decode($sirketAttr->value, true) : null;
        if (!$kok || empty($sirket['longName']) || empty($sirket['shortName'])) {
            throw new RuntimeException('panelin sözleşme sayfası beklenen biçimde değil');
        }
        if (($s['identifier']['username'] ?? null) !== $kullaniciAdi) {
            throw new RuntimeException('panel başka bir hesabın sözleşmesini döndürdü');
        }

        // Panel adresi yazdırırken kendisi birleştirir
        $s['address'] = sprintf('%s, %s, %s/ %s, %s, %s', $s['businessNeighborhood'] ?? '', $s['businessStreet'] ?? '',
            $s['businessOutdoorNr'] ?? '', $s['businessIndoorNr'] ?? '', $s['businessTown'] ?? '', $s['businessCity'] ?? '');
        $tarih = DateTime::createFromFormat('!Y-m-d', substr((string)($s['startDate'] ?? ''), 0, 10));
        $basliklar = array_values(array_filter($basliklar, fn($b) => ($b['userInfo']['username'] ?? null) === $kullaniciAdi));

        $kapsam = [
            'companyContractInfo' => $sirket, 'data' => ['contractInfo' => $s],
            'contractStartDateDisplay' => $tarih ? $tarih->format('d/m/Y') : '',
            'senderList' => $basliklar,
        ];
        $kok->removeAttribute('style');   // panelin yazı tipi PDF'te Türkçe harf içermez
        self::isle($kok, $kapsam);
        self::maddeNumaralari($x, $kok);
        self::satirlariTabloyaCevir($x, $kok);

        $html = $dom->saveHTML($kok);
        if (strpos($html, '{{') !== false || strpos($html, 'ng-') !== false) {
            throw new RuntimeException('şablonda doldurulmamış alan kaldı');
        }
        return '<html><head><meta charset="utf-8"><style>' . self::STIL . '</style></head><body>' . $html . '</body></html>';
    }

    /** Koşulları, tekrarları ve değişkenleri işler */
    private static function isle(DOMElement $el, array $kapsam) {
        foreach (['ng-if', 'ng-show'] as $ad) {
            if ($el->hasAttribute($ad)) {
                $kosul = $el->getAttribute($ad);
                $el->removeAttribute($ad);
                if (!self::kosul($kosul, $kapsam)) {
                    $el->parentNode->removeChild($el);
                    return;
                }
            }
        }
        // Panelde simge yazı tipiyle çizilen işaret
        if (strpos($el->getAttribute('class'), 'fa-times') !== false) {
            $el->parentNode->replaceChild($el->ownerDocument->createTextNode('X'), $el);
            return;
        }

        foreach (iterator_to_array($el->childNodes) as $dugum) {
            if ($dugum instanceof DOMText) {
                $dugum->data = preg_replace_callback('/\{\{(.*?)\}\}/s', fn($m) => self::deger(trim($m[1]), $kapsam),
                    str_replace('&nbsp', "\u{A0}", $dugum->data));
            } elseif ($dugum instanceof DOMElement && $dugum->hasAttribute('ng-repeat')) {
                [$degisken, $liste] = self::tekrar($dugum->getAttribute('ng-repeat'), $kapsam);
                $dugum->removeAttribute('ng-repeat');
                foreach ($liste as $i => $oge) {
                    $kopya = $dugum->cloneNode(true);
                    $el->insertBefore($kopya, $dugum);
                    self::isle($kopya, [$degisken => $oge, '$index' => $i] + $kapsam);
                }
                $el->removeChild($dugum);
            } elseif ($dugum instanceof DOMElement) {
                self::isle($dugum, $kapsam);
            }
        }
    }

    private static function kosul($ifade, $kapsam) {
        if (!preg_match('/^data\.contractInfo\.customerType (==|!=) USER_CONTRACT_CUSTOMER_TYPE_PERSONAL$/', trim($ifade), $m)) {
            throw new RuntimeException("tanınmayan koşul ($ifade)");
        }
        return (($kapsam['data']['contractInfo']['customerType'] ?? '') === self::SAHIS) === ($m[1] === '==');
    }

    private static function tekrar($ifade, $kapsam) {
        switch (trim(preg_replace('/\s+track by \$index$/', '', $ifade))) {
            case '_s in senderList.slice(0, 3)':
                return ['_s', array_slice($kapsam['senderList'], 0, 3)];
            case '_p in data.contractInfo.identifier.pricingPlanInfo.options':
                return ['_p', $kapsam['data']['contractInfo']['identifier']['pricingPlanInfo']['options'] ?? []];
            case "char in contractStartDateDisplay.split('')":
                return ['char', str_split($kapsam['contractStartDateDisplay'])];
        }
        throw new RuntimeException("tanınmayan liste ($ifade)");
    }

    private static function deger($ifade, $kapsam) {
        $s = $kapsam['data']['contractInfo'];

        if (preg_match('/^[\w.]+$/', $ifade)) {
            return self::yol($ifade, $kapsam);
        }
        if (preg_match('/^([\w.]+)\.toLocaleUpperCase\(\'tr\'\)$/', $ifade, $m)) {
            return mb_strtoupper(str_replace(['i', 'ı'], ['İ', 'I'], self::yol($m[1], $kapsam)), 'UTF-8');
        }
        if (preg_match('/^([\w.]+) \|\| ([\w.]+)$/', $ifade, $m)) {
            return self::yol($m[1], $kapsam) ?: self::yol($m[2], $kapsam);
        }
        switch (preg_replace('/\s+/u', '', $ifade)) {
            case "data.contractInfo.customerType==USER_CONTRACT_CUSTOMER_TYPE_PERSONAL?data.contractInfo.authorizedPersonFirstName+''+data.contractInfo.authorizedPersonLastName:data.contractInfo.businessTitle":
                return ($s['customerType'] ?? '') === self::SAHIS
                    ? $s['authorizedPersonFirstName'] . ' ' . $s['authorizedPersonLastName'] : (string)$s['businessTitle'];
            case 'senderList.length>1?$index+1:""':
                return count($kapsam['senderList']) > 1 ? (string)($kapsam['$index'] + 1) : '';
            case "data.contractInfo.status==CONTRACT_STATUS_APPROVED?char:''":
                return (int)($s['status'] ?? 0) === self::ONAYLANDI ? $kapsam['char'] : "\u{A0}";
            case "data.contractInfo.professionCode?i18n.t(\"USER_CONTRACT_PROFESSIONS.\"+data.contractInfo.professionCode):''":
                if (empty($s['professionCode'])) {
                    return '';
                }
                throw new RuntimeException('yetkilinin görevi panelde kodla kayıtlı, sözleşmeyi panelden indirin');
        }
        throw new RuntimeException("tanınmayan alan ($ifade)");
    }

    /** Nokta ile ayrılmış yolun değeri; panelde olduğu gibi tanımsız alan boş yazılır */
    private static function yol($yol, $kapsam) {
        $parcalar = explode('.', $yol);
        if (!array_key_exists($parcalar[0], $kapsam)) {
            throw new RuntimeException("tanınmayan alan ($yol)");
        }
        foreach ($parcalar as $p) {
            $kapsam = is_array($kapsam) ? ($kapsam[$p] ?? null) : null;
        }
        return is_scalar($kapsam) ? (string)$kapsam : '';
    }

    /** Panelde stille yazılan madde numaraları (4.1. gibi) metne eklenir */
    private static function maddeNumaralari(DOMXPath $x, DOMElement $kok) {
        foreach ($x->query('.//ol[contains(@class, "prefixed")]', $kok) as $ol) {
            $no = 0;
            foreach ($x->query('./li', $ol) as $li) {
                $li->insertBefore($li->ownerDocument->createTextNode($li->getAttribute('data-prefix') . '.' . (++$no) . '. '), $li->firstChild);
            }
        }
    }

    /** PDF kitaplığı esnek kutu desteklemediği için yan yana dizilen kutular tabloya çevrilir */
    private static function satirlariTabloyaCevir(DOMXPath $x, DOMElement $kok) {
        $sinif = fn($ad) => 'contains(concat(" ", @class, " "), " ' . $ad . ' ")';
        foreach (iterator_to_array($x->query('.//*[' . $sinif('d-flex') . ' or ' . $sinif('row') . ']', $kok)) as $kutu) {
            $dom = $kutu->ownerDocument;
            $tablo = $dom->createElement('table');
            $tablo->setAttribute('class', 'duzen');
            $satir = $tablo->appendChild($dom->createElement('tr'));
            foreach (iterator_to_array($kutu->childNodes) as $c) {
                if (!$c instanceof DOMElement) {
                    $kutu->removeChild($c);
                    continue;
                }
                $siniflar = ' ' . $c->getAttribute('class') . ' ';
                if (strpos($siniflar, ' offset-1 ') !== false) {
                    $satir->appendChild($dom->createElement('td'))->setAttribute('style', 'width:8%');
                }
                $td = $satir->appendChild($dom->createElement('td'));
                if (preg_match('/ col-(\d+) /', $siniflar, $m)) {
                    $td->setAttribute('style', 'vertical-align:top;width:' . round($m[1] / 12 * 100) . '%');
                } elseif (strpos($siniflar, ' w-25 ') !== false) {
                    $td->setAttribute('style', 'width:25%');
                } elseif (strpos($siniflar, ' flex-fill ') === false && strpos($siniflar, ' flex-grow-1 ') === false) {
                    $td->setAttribute('style', 'width:1%;white-space:nowrap');
                }
                $td->appendChild($c);
            }
            if ($satir->hasChildNodes()) {
                $kutu->appendChild($tablo);
            }
        }
        // Ekrana göre verilmiş ölçüler kâğıtta küçültülür
        foreach ($x->query('.//@style', $kok) as $stil) {
            $stil->value = str_replace(['line-height: 40px', 'height: 40px', 'width: 122px', 'width: 110px', 'width: 100px', 'min-width: 120px', 'font-size:14px', 'font-size:16px', 'font-size: 18px', 'font-size:12px'],
                ['line-height: 12px', 'height: 19px', 'width: 78px', 'width: 70px', 'width: 60px', 'min-width: 60px', 'font-size:9px', 'font-size:9.5px', 'font-size: 11px', 'font-size:8.5px'], $stil->value);
        }
    }
}
