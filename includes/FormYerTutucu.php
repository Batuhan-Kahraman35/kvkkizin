<?php
/**
 * Form onay metinlerinde firma bilgisi ↔ {{kod}} yer tutucusu
 *
 * - analiz():    metinlerden firma bilgisi adaylarını (unvan, adres, KEP, başvuru formu linki,
 *                e-posta, telefon, internet sitesi) metindeki yazımları ve geçiş sayılarıyla çıkarır.
 * - donustur():  onaylanan yazımları yer tutucuya çevirir; boş bırakılmış çizgiler (____) bağlamına
 *                göre yer tutucuya çevrilir. Çeviri sonrası kontrol edilir (kalan / bitişik).
 *
 * Yer tutucuların değeri FormBasvuru::onayMetinleri() içinde firma kartından doldurulur;
 * kartta boş olan alan BOS_DEGER olarak gösterilir.
 * Veritabanına yazmaz; eski sistem aktarımı ve mevcut formların toplu çevrimi bu sınıfı kullanır.
 */

class FormYerTutucu
{
    /** Kartta boş olan alanın metinde görünen hali */
    const BOS_DEGER = '__________';

    const UNVAN = 'firma_ticari_unvan';
    const ADRES = 'firma_adres';

    /** Boş çizgi (en az 3 alt çizgi), isteğe bağlı http:// ve / ile */
    const BOSLUK = '(?:https?:\/\/)?_{3,}\/?';

    /** Unvan adayı sayılmayan genel kelimeler (anahtar biçiminde) */
    const GENEL_KELIMELER = ['ŞİRKET', 'ŞİRKETİMİZ', 'FİRMA', 'FİRMAMIZ', 'KLİNİK', 'KLİNİĞİMİZ', 'KURUM', 'KURUMUMUZ', 'VERİSORUMLUSU'];

    /** Unvan adayı en fazla bu kadar karakter (daha uzunu cümle parçasıdır) */
    const UNVAN_MAX = 120;

    /** Varsayılan seçim: yazımın öneriye benzerliği (anahtar, similar_text yüzdesi) */
    const BENZERLIK = 85;

    /**
     * Bağlamla bulunan alanlar: kod => [desen, ...]
     * Desendeki (?<d>…) grubu yer tutucuya çevrilecek değerdir (gerçek değer veya boş çizgi).
     */
    const BAGLAMLAR = [
        'firma_basvuru_formu_linki' => [
            '/(?<d>(?:https?:\/\/|www\.)\S+?|(?:https?:\/\/)?_{3,}\/?)(?=\s+adresindeki\s+Başvuru\s+Formu)/u',
        ],
        'firma_kep_adresi' => [
            '/(?<=ilgili formu|ilgili müracaatı)\s*:?\s*\K(?<d>[\w.\-]+@[\w.\-]+\.[a-z]{2,}|_{3,})(?=\s+(?:KEP\s+)?adresine)/iu',
            '/KEP\s+Adresi\s*:\s*\K(?<d>[\w.\-]+@[\w.\-]+\.[a-z]{2,})/iu',
        ],
        'firma_email' => [
            '/(?:E-?Posta|e-posta adresi)\s*:\s*\K(?<d>[\w.\-]+@(?![\w.\-]*kep\.tr)[\w\-]+\.[\w.\-]*[a-z])/iu',
        ],
        'firma_telefon' => [
            '/Telefon(?:u)?\s*:\s*\K(?<d>(?:\+90|0)\s?\(?\d{3}\)?[\s.\-]?\d{3}[\s.\-]?\d{2}[\s.\-]?\d{2})/iu',
        ],
        'firma_internet_sitesi' => [
            '/(?:İnternet\s+Sitesi|Web\s+Sitesi|Web)\s*:\s*\K(?<d>(?:https?:\/\/|www\.)\S+?)(?=[\s,;]|$)/iu',
        ],
    ];

    /* ------------------------------------------------------------------ */
    /* Analiz                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * @param string[] $metinler  Firmanın tüm onay metinleri
     * @param array    $kart      Karttaki değerler: [kod => değer] (eski sistemde co_title vb.)
     * @param array    $iller     İl adları (adresten il önerisi için)
     * @return array [kod => ['oneri' => string, 'yazimlar' => [yazım => adet], 'bos' => int, 'il' => ?string]]
     *               bos: boş çizgi geçişi (yalnız bağlamlı alanlar)
     */
    public static function analiz(array $metinler, array $kart = [], array $iller = [])
    {
        $sonuc = [];
        $metinler = array_values(array_filter(array_map('strval', $metinler), fn($m) => trim($m) !== ''));
        $hepsi = self::bosluk(implode("\n", $metinler));

        // Adres
        $adres = [];
        foreach ($metinler as $ham) {
            $t = self::bosluk($ham);
            if (preg_match_all('/veri sorumlusu olarak (.{5,260}?)\s*adres(?:i|in)?ne\b/u', $t, $m)) {
                foreach ($m[1] as $x) {
                    self::say($adres, self::adresTemizle($x));
                }
            }
            if (preg_match_all('/nüshasını ‘(.{5,260}?)(?:’|\'| adresine)/u', $t, $m)) {
                foreach ($m[1] as $x) {
                    if (preg_match('/(?:adres:|ADRESİ)\s*(.+)$/u', $x, $mm)) {
                        self::say($adres, self::adresTemizle($mm[1]));
                    }
                }
            }
        }

        // Unvan
        $unvan = [];
        foreach ($metinler as $ham) {
            foreach (preg_split('/\R/u', $ham) as $satir) {
                if (preg_match('/^\s*[“"]?\s*(.{3,160}?)\s*[”"]?\s*tarafından,?\s*(?:6698|Kişisel|Aydınlatma)/u', $satir, $m)) {
                    self::say($unvan, trim($m[1], ' “”"'));
                }
            }
            $t = self::bosluk($ham);
            foreach (['/“\s*([^”“]{3,160}?)\s*”\s*(?:kişisel verilerinizin|tarafından|\()/u',
                      '/veri sorumlusu olarak (.{3,150}?)\s+adres:/u',
                      '/nüshasını ‘(.{3,150}?)\s+(?:adres:|ADRESİ)/u'] as $desen) {
                if (preg_match_all($desen, $t, $m)) {
                    foreach ($m[1] as $x) {
                        self::say($unvan, $x);
                    }
                }
            }
        }
        // Ek / kesme işaretinden sonrası atılır ("ODASI’NA yöneltilmiş …" → "ODASI"), genel kelime ve cümle parçası elenir
        $temiz = [];
        foreach ($unvan as $y => $n) {
            $y = trim(preg_split('/\s*[’\']/u', $y)[0]);
            if ($y === '' || mb_strlen($y) > self::UNVAN_MAX || in_array(self::anahtar($y), self::GENEL_KELIMELER, true)) {
                continue;
            }
            $temiz[$y] = ($temiz[$y] ?? 0) + $n;
        }
        $sonuc[self::UNVAN] = self::oneriSec($temiz, $kart[self::UNVAN] ?? '', $hepsi);

        // Unvan adresle bitişik yazılmışsa ("… ESNAF ODASI GÜNEY MAHALLESİ …") adres adayının başından atılır
        $unvanlar = array_keys($sonuc[self::UNVAN]['yazimlar']);
        usort($unvanlar, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        $ayrik = [];
        foreach ($adres as $y => $n) {
            foreach ($unvanlar as $u) {
                if (mb_strlen($y) > mb_strlen($u) && mb_strpos(self::anahtarliBosluk($y), self::anahtarliBosluk($u)) === 0) {
                    $y = trim(mb_substr($y, mb_strlen($u)), " \t,;:-–");
                    break;
                }
            }
            if ($y !== '') {
                $ayrik[$y] = ($ayrik[$y] ?? 0) + $n;
            }
        }
        $sonuc[self::ADRES] = self::oneriSec($ayrik, $kart[self::ADRES] ?? '', $hepsi);
        $sonuc[self::ADRES]['il'] = self::ilBul($sonuc[self::ADRES]['oneri'], $iller);

        // Bağlamlı alanlar
        foreach (self::BAGLAMLAR as $kod => $desenler) {
            $degerler = [];
            $bos = 0;
            foreach ($metinler as $ham) {
                foreach ($desenler as $desen) {
                    if (preg_match_all($desen, $ham, $m)) {
                        foreach ($m['d'] as $d) {
                            if (preg_match('/^' . self::BOSLUK . '$/u', $d)) {
                                $bos++;
                            } else {
                                self::say($degerler, $d);
                            }
                        }
                    }
                }
            }
            $sonuc[$kod] = self::oneriSec($degerler, $kart[$kod] ?? '', $hepsi) + ['bos' => $bos];
        }
        $sonuc[self::ADRES]['bos'] = 0;
        $sonuc[self::UNVAN]['bos'] = 0;
        return $sonuc;
    }

    /* ------------------------------------------------------------------ */
    /* Dönüştürme                                                          */
    /* ------------------------------------------------------------------ */

    /**
     * Onaylanan yazımları ve boş çizgileri yer tutucuya çevirir.
     *
     * @param array $yazimlar [kod => [yazım, ...]]  Bu yazımlar metnin her yerinde çevrilir
     *                        (bağlamlı alanlarda yalnız bağlamında). Bağlamlı alanların boş çizgileri
     *                        yazım verilmese de çevrilir; boş kartta yine çizgi görünür.
     * @return array ['metin' => string, 'sayac' => [kod => adet], 'kalan' => [kod => adet]]
     *               kalan: onaylanan yazım metinde başka biçimde (noktalama farkı, yazım hatası) kaldı;
     *               o geçiş çevrilmez, uyarı olarak raporlanır.
     */
    public static function donustur($metin, array $yazimlar)
    {
        $metin = (string)$metin;
        $sayac = [];
        if (trim($metin) === '') {
            return ['metin' => $metin, 'sayac' => [], 'kalan' => []];
        }

        // Bağlamlı alanlar: boş çizgi veya onaylanan değer
        foreach (self::BAGLAMLAR as $kod => $desenler) {
            $izinli = array_map([self::class, 'anahtar'], (array)($yazimlar[$kod] ?? []));
            foreach ($desenler as $desen) {
                $metin = preg_replace_callback($desen, function ($m) use ($kod, $izinli, &$sayac) {
                    $d = $m['d'];
                    if (!preg_match('/^' . self::BOSLUK . '$/u', $d) && !in_array(self::anahtar($d), $izinli, true)) {
                        return $m[0];
                    }
                    $sayac[$kod] = ($sayac[$kod] ?? 0) + 1;
                    return substr($m[0], 0, -strlen($d)) . '{{' . $kod . '}}';
                }, $metin);
            }
        }

        // Adres önce (unvan adresin içinde geçebilir), uzun yazım önce
        foreach ([self::ADRES, self::UNVAN] as $kod) {
            $liste = array_values(array_unique(array_filter(array_map('trim', (array)($yazimlar[$kod] ?? [])))));
            usort($liste, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
            foreach ($liste as $yazim) {
                $desen = '/' . preg_replace('/\\\\?\s+/u', '\s+', preg_quote($yazim, '/')) . '/u';
                $metin = preg_replace_callback($desen, function () use ($kod, &$sayac) {
                    $sayac[$kod] = ($sayac[$kod] ?? 0) + 1;
                    return "\x01" . $kod . "\x02";
                }, $metin);
            }
        }
        // Bitişik yazım: yer tutucunun iki yanındaki harfle arasına boşluk
        $metin = preg_replace('/(?<=[\p{L}\p{N}.])(?=\x01)/u', ' ', $metin);
        $metin = preg_replace('/(?<=\x02)(?=[\p{L}\p{N}])/u', ' ', $metin);
        $metin = preg_replace('/\x01([a-z0-9_]+)\x02/', '{{$1}}', $metin);

        // Kontrol: onaylanan yazım başka biçimde kaldıysa uyarı
        $kalan = [];
        $duz = self::anahtar($metin);
        foreach ([self::ADRES, self::UNVAN] as $kod) {
            foreach ((array)($yazimlar[$kod] ?? []) as $yazim) {
                $a = self::anahtar($yazim);
                if ($a !== '' && str_contains($duz, $a)) {
                    $kalan[$kod] = ($kalan[$kod] ?? 0) + 1;
                }
            }
        }
        return ['metin' => $metin, 'sayac' => $sayac, 'kalan' => $kalan];
    }

    /* ------------------------------------------------------------------ */
    /* Yardımcılar                                                         */
    /* ------------------------------------------------------------------ */

    /** Türkçe büyük harf, yalnız harf/rakam: yazım karşılaştırma anahtarı */
    public static function anahtar($s)
    {
        $s = mb_strtoupper(str_replace(['i', 'ı'], ['İ', 'I'], (string)$s), 'UTF-8');
        return preg_replace('/[^\p{L}\p{N}]+/u', '', $s);
    }

    private static function bosluk($s)
    {
        return trim(preg_replace('/\s+/u', ' ', (string)$s));
    }

    private static function say(array &$liste, $deger)
    {
        $deger = self::bosluk(trim((string)$deger, " \t‘’'\"“”*,"));
        if ($deger !== '') {
            $liste[$deger] = ($liste[$deger] ?? 0) + 1;
        }
    }

    /** "Şirketimizin", "KLİNİĞİMİZ’İN", "… adres:" gibi önekleri atar */
    private static function adresTemizle($s)
    {
        $s = trim(self::bosluk($s), " \t‘’'\"“”*,");
        $s = preg_replace('/^(?:[\p{L}]+\s)?[\p{L}]*(?:m[iıuü]z|M[İIUÜ]Z)(?:\s?[’\']\s?)?(?:[iıuü]n|[İIUÜ]N)?\s+/u', '', $s);
        if (preg_match('/(?:adres:|ADRESİ)\s*(.+)$/u', $s, $m)) {
            $s = $m[1];
        }
        return trim($s, " \t‘’'\"“”*,");
    }

    /**
     * Öneri: kart değeri metinde geçiyorsa o; değilse en sık yazım.
     * @return array ['oneri', 'yazimlar' => [yazım => adet], 'kart_metinde' => int]
     */
    private static function oneriSec(array $adaylar, $kart, $hepsi)
    {
        $kart = self::bosluk($kart);
        $kartSay = 0;
        if ($kart !== '') {
            $kartSay = substr_count(self::anahtarliBosluk($hepsi), self::anahtarliBosluk($kart));
            if ($kartSay > 0) {
                // Kart yazımı metindeki biçimiyle (büyük/küçük harf) eklenir. Türkçe büyük harf
                // dönüşümü karakter sayısını değiştirmediği için konumlar özgün metinde aynıdır.
                $buyukMetin = self::anahtarliBosluk($hepsi);
                $buyukKart = self::anahtarliBosluk($kart);
                $uzunluk = mb_strlen($buyukKart);
                $p = 0;
                while (($p = mb_strpos($buyukMetin, $buyukKart, $p)) !== false) {
                    $x = mb_substr($hepsi, $p, $uzunluk);
                    $adaylar[$x] = max($adaylar[$x] ?? 0, 1);
                    $p += $uzunluk;
                }
            }
        }
        arsort($adaylar);
        $oneri = $kartSay > 0 ? $kart : (string)(array_key_first($adaylar) ?? '');
        // Öneriyi aynen içeren uzun yazım ("ÖRNEK MAVİ İŞİTME MERKEZİ") bütün olarak çevrilmez;
        // içindeki öneri çevrilir, fazlası metinde kalır (kayıpsız)
        $buyukOneri = self::anahtarliBosluk($oneri);
        $kapsayan = fn($y) => $buyukOneri !== '' && mb_strlen($y) > mb_strlen($oneri)
                              && str_contains(self::anahtarliBosluk($y), $buyukOneri);
        return [
            'oneri'        => $oneri,
            'yazimlar'     => $adaylar,
            'secili'       => array_values(array_filter(array_keys($adaylar), fn($y) => self::benzer($y, $oneri) && !$kapsayan($y))),
            'kart_metinde' => $kartSay,
        ];
    }

    /**
     * Yazım öneriyle aynı bilgi mi: anahtarlardan biri diğerini içeriyor ya da benzerlik eşiği aşılıyor
     * ("DR. AYŞE ÖRNEK" ↔ "AYŞE ÖRNEK" evet; başka firmanın adı hayır)
     */
    public static function benzer($yazim, $oneri)
    {
        $a = self::anahtar($yazim);
        $b = self::anahtar($oneri);
        if ($a === '' || $b === '') {
            return false;
        }
        // İçerme: kısa olan uzunun en az yarısı olmalı ("İZMİR" tek başına adresin yerine geçmez)
        $kisa = min(mb_strlen($a), mb_strlen($b));
        $uzun = max(mb_strlen($a), mb_strlen($b));
        if ((str_contains($a, $b) || str_contains($b, $a)) && $kisa * 2 >= $uzun) {
            return true;
        }
        similar_text($a, $b, $yuzde);
        return $yuzde >= self::BENZERLIK;
    }

    private static function anahtarliBosluk($s)
    {
        return mb_strtoupper(str_replace(['i', 'ı'], ['İ', 'I'], self::bosluk($s)), 'UTF-8');
    }

    private static function ilBul($adres, array $iller)
    {
        $buyuk = self::anahtarliBosluk($adres);
        $bulunan = null;
        $enSon = -1;
        foreach ($iller as $il) {
            $p = mb_strrpos($buyuk, self::anahtarliBosluk($il));
            if ($p !== false && $p > $enSon) {
                $enSon = $p;
                $bulunan = $il;
            }
        }
        return $bulunan;
    }
}
