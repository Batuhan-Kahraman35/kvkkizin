<?php
/**
 * TOTP (RFC 6238) - Google Authenticator ve uyumlu uygulamalar
 *
 * HMAC-SHA1, 6 hane, 30 sn adım. Saat kaymasına karşı ±1 adım tolerans.
 * Aynı kodun tekrar kullanılmaması için son kullanılan adım çağıran tarafça saklanır.
 */

class Totp {

    const HANE      = 6;
    const ADIM_SN   = 30;
    const TOLERANS  = 1;
    const ALFABE    = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /**
     * Yeni Base32 anahtar üretir (160 bit)
     */
    public static function anahtarUret(): string {
        return self::base32Kodla(random_bytes(20));
    }

    /**
     * Authenticator uygulamasının okuyacağı otpauth:// adresi
     */
    public static function otpauthUri(string $anahtar, string $hesap, string $yayinci): string {
        $etiket = rawurlencode($yayinci) . ':' . rawurlencode($hesap);
        return 'otpauth://totp/' . $etiket
            . '?secret=' . $anahtar
            . '&issuer=' . rawurlencode($yayinci)
            . '&algorithm=SHA1&digits=' . self::HANE . '&period=' . self::ADIM_SN;
    }

    /**
     * Kodu doğrular.
     *
     * @param int|null $sonAdim Daha önce kullanılmış son adım (bu ve öncesi reddedilir)
     * @return int|false Eşleşen adım (saklanmalı) veya false
     */
    public static function dogrula(string $anahtar, string $kod, ?int $sonAdim = null) {
        $kod = preg_replace('/\D/', '', $kod);
        if (strlen($kod) !== self::HANE) {
            return false;
        }

        $simdi = (int)floor(time() / self::ADIM_SN);
        for ($i = -self::TOLERANS; $i <= self::TOLERANS; $i++) {
            $adim = $simdi + $i;
            if ($sonAdim !== null && $adim <= $sonAdim) {
                continue;
            }
            if (hash_equals(self::kodUret($anahtar, $adim), $kod)) {
                return $adim;
            }
        }
        return false;
    }

    /**
     * Belirli adım için kod üretir
     */
    public static function kodUret(string $anahtar, int $adim): string {
        $anahtarHam = self::base32Coz($anahtar);
        $sayac = pack('N*', 0) . pack('N*', $adim);
        $hash  = hash_hmac('sha1', $sayac, $anahtarHam, true);

        $ofset = ord($hash[19]) & 0x0F;
        $deger = ((ord($hash[$ofset]) & 0x7F) << 24)
               | ((ord($hash[$ofset + 1]) & 0xFF) << 16)
               | ((ord($hash[$ofset + 2]) & 0xFF) << 8)
               | (ord($hash[$ofset + 3]) & 0xFF);

        return str_pad((string)($deger % (10 ** self::HANE)), self::HANE, '0', STR_PAD_LEFT);
    }

    /**
     * Anahtarı 4'lü gruplar halinde gösterir (elle giriş için)
     */
    public static function anahtarGoster(string $anahtar): string {
        return trim(chunk_split($anahtar, 4, ' '));
    }

    private static function base32Kodla(string $veri): string {
        $bitler = '';
        foreach (str_split($veri) as $karakter) {
            $bitler .= str_pad(decbin(ord($karakter)), 8, '0', STR_PAD_LEFT);
        }
        $sonuc = '';
        foreach (str_split($bitler, 5) as $parca) {
            $sonuc .= self::ALFABE[bindec(str_pad($parca, 5, '0', STR_PAD_RIGHT))];
        }
        return $sonuc;
    }

    private static function base32Coz(string $anahtar): string {
        $anahtar = strtoupper(preg_replace('/[\s=]/', '', $anahtar));
        $bitler = '';
        foreach (str_split($anahtar) as $karakter) {
            $konum = strpos(self::ALFABE, $karakter);
            if ($konum === false) {
                continue;
            }
            $bitler .= str_pad(decbin($konum), 5, '0', STR_PAD_LEFT);
        }
        $sonuc = '';
        foreach (str_split($bitler, 8) as $bayt) {
            if (strlen($bayt) === 8) {
                $sonuc .= chr(bindec($bayt));
            }
        }
        return $sonuc;
    }
}
