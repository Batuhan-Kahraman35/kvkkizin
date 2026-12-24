<?php
/**
 * KVKK WhatsApp Botu (cron görevi: kvkk_whatsapp_bot)
 *
 * "ÖRNEKFİRMA KVKK" grubunu Evolution API'den dakikada bir okur. Yalnız tetik kişinin (yetkili)
 * mesajlarından talep açar, Claude ile türünü ve firmasını belirler, önizlemeyi ve
 * Onayla/İptal anketini onay grubuna (Test Grubu) gönderir; oradaki anket oylarını ve
 * "onay N" / "iptal N" cevaplarını işler.
 *
 * Taslak modu: sonuçlar (ör. sertifika PDF'i) yalnız onay grubuna gönderilir, KVKK grubuna gitmez.
 * Otomatik türler: SERTIFIKA. Diğer türler onaylanınca işlem yapılmadan kapanır.
 *
 * Ayarlar: CronZamanlamalar_SabitParametreler (JSON)
 *   grup_jid, onay_grup_jid, tetik_jidler[], kullanici_id, birlestirme_dk, okuma_adet
 * Bağlantı: Entegrasyonlar 'whatsapp' (BaseURL, GlobalApiKey|ApiKey, Instance)
 *           Entegrasyonlar 'claude'   (ApiKey, isteğe bağlı Model) — yoksa talepler "Belirsiz" kalır
 */

require_once __DIR__ . '/MailHelper.php';
require_once __DIR__ . '/SertifikaServis.php';

class WhatsappBot
{
    /** İşlenmeyen mesaj tipleri (tepki, sistem, şifreleme anahtarı vb.) */
    const ATLANAN_TIPLER = ['reactionMessage', 'protocolMessage', 'senderKeyDistributionMessage',
                            'messageContextInfo', 'pinInChatMessage', 'associatedChildMessage', 'secretEncryptedMessage'];

    /** Açık sayılan talep durumları (yeni mesaj bu taleplere eklenebilir) */
    const ACIK_DURUMLAR = ['YENI', 'ISLENIYOR', 'BILGI', 'ONAY'];

    /** Son işlenen mesajdan bu kadar dakika eski, ilk kez görülen kayıtlar talep açmaz */
    const ESKI_TOLERANS_DK = 10;

    /** Claude: varsayılan model, talep başına gönderilecek en fazla görsel */
    const CLAUDE_MODEL = 'claude-opus-5-5';
    const CLAUDE_MAX_GORSEL = 4;
    const CLAUDE_GORSEL_TIPLERI = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    private $db;
    private $p;
    private $wa;
    private $waIds = ['entegrasyon' => null, 'kanal' => null];
    private $claude;
    private $claudeIds = ['entegrasyon' => null, 'kanal' => null];
    private $secenek = [];
    private $secenekAd = [];
    private $kullanici;
    private $cikti = [];

    public function __construct($db, array $params)
    {
        $this->db = $db;
        $this->p = $params + ['birlestirme_dk' => 3, 'okuma_adet' => 50, 'tetik_jidler' => []];

        foreach (['grup_jid', 'onay_grup_jid', 'kullanici_id'] as $zorunlu) {
            if (empty($this->p[$zorunlu])) {
                throw new Exception("Parametre eksik: $zorunlu");
            }
        }
        $this->kullanici = (int)$this->p['kullanici_id'];

        $this->wa = entegrasyonConfigGetir($db, 'whatsapp');
        if (!$this->wa || empty($this->wa['BaseURL']) || empty($this->wa['Instance'])) {
            throw new Exception('WhatsApp entegrasyonu (whatsapp) aktif değil veya eksik.');
        }
        $this->waIds = $this->entegrasyonIdleri('whatsapp');

        $this->claude = entegrasyonConfigGetir($db, 'claude');
        if ($this->claude) {
            $this->claudeIds = $this->entegrasyonIdleri('claude');
        }

        foreach ($db->fetchAll("SELECT tanim_WhatsappBotSecenekleri_Id AS id, tanim_WhatsappBotSecenekleri_Tip AS tip,
                                       tanim_WhatsappBotSecenekleri_Kod AS kod, tanim_WhatsappBotSecenekleri_Adi AS adi
                                FROM tanim_WhatsappBotSecenekleri WHERE Durum = 1
                                ORDER BY tanim_WhatsappBotSecenekleri_SiraNo") as $s) {
            $this->secenek[$s['tip']][$s['kod']] = (int)$s['id'];
            $this->secenekAd[$s['tip']][$s['kod']] = $s['adi'];
        }
        if (empty($this->secenek['durum']) || empty($this->secenek['tur'])) {
            throw new Exception('tanim_WhatsappBotSecenekleri boş.');
        }
    }

    /** Cron giriş noktası */
    public function calistir(): array
    {
        $grup = $this->grupIsle();
        $onay = $this->onayGrubuIsle();
        return ['sonuc' => "Grup: $grup · Onay grubu: $onay", 'cikti' => implode("\n", $this->cikti)];
    }

    /* =====================================================================
     * KVKK grubu
     * ===================================================================== */

    private function grupIsle(): string
    {
        $jid = $this->p['grup_jid'];
        $mesajlar = $this->yeniMesajlar($jid);
        if ($mesajlar === null) {
            return 'ilk çalıştırma, mevcut mesajlar okundu sayıldı';
        }

        $yeniTalepler = [];
        $ekler = [];
        $yeni = 0;
        foreach ($mesajlar as $m) {
            $yeni++;
            if ($m['fromMe']) {
                // Bot gönderdiyse zaten kayıtlıdır; buraya düşen fromMe Batuhan'ın elle yazdığıdır
                $talep = $this->sonAcikTalep($jid);
                $this->mesajKaydet($m, $jid, $talep['id'] ?? null, true);
                if ($talep) {
                    $this->talepGuncelle($talep['id'], ['DurumId' => $this->durum('DEVIR'),
                        'Sonuc' => 'Batuhan grupta elle yanıt verdi, bot geri çekildi.']);
                    $this->cikti[] = "#{$talep['id']} → Batuhan devraldı";
                }
                continue;
            }

            if (!$this->tetikKisiMi($m)) {
                $this->mesajKaydet($m, $jid, null, true);
                continue;
            }

            $talep = $this->birlesecekTalep($jid, $m['tarih']);
            if ($talep) {
                $this->mesajKaydet($m, $jid, $talep['id'], true);
                if (!isset($yeniTalepler[$talep['id']])) {
                    $ekler[$talep['id']][] = $m;
                } else {
                    $yeniTalepler[$talep['id']][] = $m;
                }
            } else {
                $talepId = $this->talepAc($jid);
                $this->mesajKaydet($m, $jid, $talepId, true);
                $yeniTalepler[$talepId] = [$m];
                $this->cikti[] = "#$talepId açıldı";
            }
        }

        foreach ($yeniTalepler as $talepId => $liste) {
            $this->onizlemeGonder($talepId, $liste, false);
        }
        foreach ($ekler as $talepId => $liste) {
            $this->onizlemeGonder($talepId, $liste, true);
        }

        return "$yeni yeni mesaj, " . count($yeniTalepler) . ' yeni talep, ' . count($ekler) . ' talebe ek';
    }

    /**
     * Talebi (ek mesajlarla birlikte baştan) sınıflandırır, önizlemeyi ve Onayla/İptal anketini
     * onay grubuna gönderir. Sınıflandırma hatası talebi durdurmaz; tür "Belirsiz" kalır.
     */
    private function onizlemeGonder(int $talepId, array $mesajlar, bool $ek): void
    {
        $satirlar = [$ek ? "#$talepId talebine ek mesaj:" : "#$talepId yeni talep (ÖRNEKFİRMA KVKK)"];
        foreach ($mesajlar as $m) {
            $satirlar[] = date('d.m H:i', strtotime($m['tarih'])) . ' ' . $m['gonderen'] . ': ' . $this->gorunenMetin($m);
        }
        $satirlar[] = '';

        $tur = 'BELIRSIZ';
        $firma = null;
        try {
            $s = $this->claudeSiniflandir($talepId);
            $tur = $s['tur'];
            $firma = $s['firma_id'] ? $this->db->fetchOne("SELECT firma_id, firma_adi, firma_adres FROM Firmalar WHERE firma_id = ?",
                                                          [$s['firma_id']]) : null;
            $this->talepGuncelle($talepId, [
                'TurId'   => $this->secenek['tur'][$tur],
                'FirmaId' => $firma ? (int)$firma['firma_id'] : null,
                'Veri'    => json_encode(['siniflandirma' => $s], JSON_UNESCAPED_UNICODE),
            ]);
            $satirlar = array_merge($satirlar, $this->siniflandirmaSatirlari($s, $firma));
        } catch (Throwable $e) {
            $satirlar[] = 'Sınıflandırma yapılamadı: ' . $e->getMessage();
            $this->cikti[] = "#$talepId sınıflandırma hatası: " . $e->getMessage();
        }

        $satirlar[] = '';
        $satirlar[] = $this->onayAciklamasi($tur, $firma);
        $satirlar[] = "Ankete oy ver ya da yaz: onay $talepId / iptal $talepId";

        $jid = $this->p['onay_grup_jid'];
        $this->gonder($jid, implode("\n", $satirlar), $talepId);

        $baslik = "#$talepId " . $this->secenekAd['tur'][$tur] . ($firma ? ' - ' . $firma['firma_adi'] : '');
        $anketId = $this->anketGonder($jid, mb_substr($baslik, 0, 200), ["Onayla #$talepId", "İptal #$talepId"], $talepId);
        if ($anketId) {
            $this->talepGuncelle($talepId, ['OnayMesajId' => $anketId]);
        }
    }

    private function siniflandirmaSatirlari(array $s, ?array $firma): array
    {
        $guven = ['yuksek' => 'yüksek', 'orta' => 'orta', 'dusuk' => 'düşük'][$s['guven']] ?? $s['guven'];
        $satirlar = [
            'Tür: ' . $this->secenekAd['tur'][$s['tur']],
            'Firma: ' . ($firma ? "{$firma['firma_adi']} (#{$firma['firma_id']})" : 'bulunamadı'
                . ($s['firma_adi_mesajda'] ? " (mesajda: {$s['firma_adi_mesajda']})" : '')) . " · güven: $guven",
            'Özet: ' . $s['ozet'],
        ];
        $kase = array_filter(['Unvan' => $s['unvan'], 'VKN/TCKN' => $s['vkn'], 'Adres' => $s['adres']]);
        foreach ($kase as $etiket => $deger) {
            $satirlar[] = "Kaşe $etiket: $deger";
        }
        if ($firma) {
            $satirlar[] = 'Kayıtlı adres: ' . (trim((string)$firma['firma_adres']) !== '' ? 'var' : 'YOK');
        }
        return $satirlar;
    }

    /** Onay verilirse ne olacağını anlatan satır */
    private function onayAciklamasi(string $tur, ?array $firma): string
    {
        if ($tur !== 'SERTIFIKA') {
            return 'Onaylarsan: bu tür henüz otomatik değil, talep işlem yapılmadan kapanır.';
        }
        if (!$firma) {
            return 'Onaylarsan: firma belirlenemediği için sertifika üretilemez, talep sana devredilir.';
        }
        if (trim((string)$firma['firma_adres']) === '') {
            return 'Onaylarsan: firmanın adresi boş olduğu için sertifika üretilemez, talep sana devredilir.';
        }
        return 'Onaylarsan: sertifika PDF\'i bu gruba gelir (taslak, KVKK grubuna gitmez).';
    }

    /* =====================================================================
     * Onay grubu (Test Grubu)
     * ===================================================================== */

    private function onayGrubuIsle(): string
    {
        $jid = $this->p['onay_grup_jid'];
        $mesajlar = $this->yeniMesajlar($jid);
        if ($mesajlar === null) {
            return 'ilk çalıştırma, mevcut mesajlar okundu sayıldı';
        }

        $islenen = 0;
        foreach ($mesajlar as $m) {
            $this->mesajKaydet($m, $jid, null, true);
            // Onay grubunda yalnız Batuhan'ın (fromMe) komutları geçerli; bot mesajları zaten kayıtlıdır.
            // Komut: anket oyu ("Onayla #N" / "İptal #N") ya da yazı ("onay N" / "iptal N", önizlemeye yanıt)
            if (!$m['fromMe']) {
                continue;
            }
            if ($m['tur'] === 'pollUpdateMessage') {
                // Oy geri çekilirse seçim boş gelir
                if (!$m['oy'] || !preg_match('/^\s*(onayla|[iİ]ptal)\s*#\s*(\d+)/iu', $m['oy'], $e)) {
                    continue;
                }
                $kaynakMesaj = $m['anket'];
            } elseif (preg_match('/^\s*(onay|[iİ]ptal)\s*#?\s*(\d+)?\s*$/iu', $m['metin'], $e)) {
                $kaynakMesaj = $m['alinti'];
            } else {
                continue;
            }

            $komut = preg_match('/^onay/iu', $e[1]) ? 'onay' : 'iptal';
            $talepId = !empty($e[2]) ? (int)$e[2] : $this->talepMesajdan($kaynakMesaj);
            if (!$talepId) {
                $this->gonder($jid, 'Hangi talep? "onay 12" gibi numarayla yaz ya da önizlemeyi yanıtla.');
                continue;
            }

            $talep = $this->db->fetchOne("
                SELECT t.WhatsappBot_Talepler_Id AS id, s.tanim_WhatsappBotSecenekleri_Kod AS durum
                FROM WhatsappBot_Talepler t
                INNER JOIN tanim_WhatsappBotSecenekleri s ON s.tanim_WhatsappBotSecenekleri_Id = t.WhatsappBot_Talepler_DurumId
                WHERE t.WhatsappBot_Talepler_Id = ? AND t.Durum = 1
            ", [$talepId]);
            if (!$talep) {
                $this->gonder($jid, "#$talepId bulunamadı.");
                continue;
            }
            if ($talep['durum'] !== 'ONAY') {
                $this->gonder($jid, "#$talepId onay beklemiyor (durum: {$talep['durum']}).");
                continue;
            }

            if ($komut === 'onay') {
                $this->onayUygula($talepId);
            } else {
                $this->talepGuncelle($talepId, ['DurumId' => $this->durum('IPTAL'), 'Sonuc' => 'Batuhan iptal etti.']);
                $this->gonder($jid, "#$talepId iptal edildi.");
            }
            $this->cikti[] = "#$talepId → $komut";
            $islenen++;
        }

        return count($mesajlar) . " yeni mesaj, $islenen komut";
    }

    /** Botun gönderdiği önizleme/anket mesajının ait olduğu talep (yanıtlanan ya da oylanan mesaj) */
    private function talepMesajdan(?string $mesajId): ?int
    {
        if (!$mesajId) {
            return null;
        }
        $r = $this->db->fetchOne("SELECT TOP 1 WhatsappBot_Mesajlar_TalepId AS id FROM WhatsappBot_Mesajlar
                                  WHERE WhatsappBot_Mesajlar_MesajId = ? AND WhatsappBot_Mesajlar_TalepId IS NOT NULL", [$mesajId]);
        return $r ? (int)$r['id'] : null;
    }

    /** Onaylanan talebi türüne göre işler; işlem yapılamazsa talep Batuhan'a devredilir */
    private function onayUygula(int $talepId): void
    {
        $jid = $this->p['onay_grup_jid'];
        $talep = $this->db->fetchOne("
            SELECT s.tanim_WhatsappBotSecenekleri_Kod AS tur, t.WhatsappBot_Talepler_FirmaId AS firma_id
            FROM WhatsappBot_Talepler t
            INNER JOIN tanim_WhatsappBotSecenekleri s ON s.tanim_WhatsappBotSecenekleri_Id = t.WhatsappBot_Talepler_TurId
            WHERE t.WhatsappBot_Talepler_Id = ?
        ", [$talepId]);

        if ($talep['tur'] !== 'SERTIFIKA') {
            $this->talepGuncelle($talepId, ['DurumId' => $this->durum('TAMAM'),
                'Sonuc' => 'Onaylandı; bu tür henüz otomatik değil, işlem yapılmadı.']);
            $this->gonder($jid, "#$talepId onaylandı, bu tür henüz otomatik değil, işlem yapılmadı.", $talepId);
            return;
        }

        try {
            if (empty($talep['firma_id'])) {
                throw new Exception('firma belirlenemedi');
            }
            $v = SertifikaServis::veri($this->db, (int)$talep['firma_id']);
            $pdf = SertifikaServis::pdf($v);
            $this->belgeGonder($jid, $pdf, SertifikaServis::dosyaAdi($v),
                "#$talepId sertifika hazır: {$v['firma_adi']} (taslak, KVKK grubuna gönderilmedi)", $talepId);
            $this->talepGuncelle($talepId, ['DurumId' => $this->durum('TAMAM'),
                'Sonuc' => "Sertifika üretildi: {$v['numara']} (onay grubuna gönderildi)"]);
        } catch (Throwable $e) {
            $this->talepGuncelle($talepId, ['DurumId' => $this->durum('DEVIR'),
                'Sonuc' => mb_substr('Sertifika üretilemedi: ' . $e->getMessage(), 0, 500)]);
            $this->gonder($jid, "#$talepId sertifika üretilemedi: " . $e->getMessage() . '. Sana devrettim.', $talepId);
        }
    }

    /* =====================================================================
     * Talep yardımcıları
     * ===================================================================== */

    private function talepAc(string $jid): int
    {
        $simdi = date('Y-m-d H:i:s');
        return (int)$this->db->insert('WhatsappBot_Talepler', [
            'WhatsappBot_Talepler_GrupJid' => $jid,
            'WhatsappBot_Talepler_TurId'   => $this->secenek['tur']['BELIRSIZ'],
            'WhatsappBot_Talepler_DurumId' => $this->durum('ONAY'),
            'WhatsappBot_Talepler_Adim'    => 'onay_bekleniyor',
            'OlusturanKullanici'           => $this->kullanici,
            'OlusturmaTarihi'              => $simdi,
            'GuncelleyenKullanici'         => $this->kullanici,
            'GuncellemeTarihi'             => $simdi,
            'Durum'                        => 1,
        ]);
    }

    private function talepGuncelle(int $id, array $alanlar): void
    {
        $veri = [];
        foreach ($alanlar as $k => $v) {
            $veri['WhatsappBot_Talepler_' . $k] = $v;
        }
        $veri['GuncelleyenKullanici'] = $this->kullanici;
        $veri['GuncellemeTarihi'] = date('Y-m-d H:i:s');
        $this->db->update('WhatsappBot_Talepler', $veri, ['WhatsappBot_Talepler_Id' => $id]);
    }

    /** Son açık talep: tetik kişinin son mesajı birleştirme süresi içindeyse yeni mesaj ona eklenir */
    private function birlesecekTalep(string $jid, string $tarih): ?array
    {
        $talep = $this->sonAcikTalep($jid);
        if (!$talep) {
            return null;
        }
        $son = $this->db->fetchOne("
            SELECT MAX(WhatsappBot_Mesajlar_MesajTarihi) AS son
            FROM WhatsappBot_Mesajlar
            WHERE WhatsappBot_Mesajlar_TalepId = ? AND WhatsappBot_Mesajlar_Gelen = 1
        ", [$talep['id']]);
        if (!$son || !$son['son']) {
            return null;
        }
        $fark = (strtotime($tarih) - strtotime($son['son'])) / 60;
        return $fark <= (int)$this->p['birlestirme_dk'] ? $talep : null;
    }

    private function sonAcikTalep(string $jid): ?array
    {
        $durumIdleri = array_map(fn($k) => $this->durum($k), self::ACIK_DURUMLAR);
        $in = implode(',', array_fill(0, count($durumIdleri), '?'));
        $r = $this->db->fetchOne("
            SELECT TOP 1 WhatsappBot_Talepler_Id AS id
            FROM WhatsappBot_Talepler
            WHERE WhatsappBot_Talepler_GrupJid = ? AND Durum = 1 AND WhatsappBot_Talepler_DurumId IN ($in)
            ORDER BY WhatsappBot_Talepler_Id DESC
        ", array_merge([$jid], $durumIdleri));
        return $r ? ['id' => (int)$r['id']] : null;
    }

    private function durum(string $kod): int
    {
        if (!isset($this->secenek['durum'][$kod])) {
            throw new Exception("Tanımsız talep durumu: $kod");
        }
        return $this->secenek['durum'][$kod];
    }

    private function tetikKisiMi(array $m): bool
    {
        foreach ([$m['katilimci'], $m['katilimciAlt']] as $j) {
            if ($j && in_array($j, (array)$this->p['tetik_jidler'], true)) {
                return true;
            }
        }
        return false;
    }

    /* =====================================================================
     * Mesaj okuma / kayıt
     * ===================================================================== */

    /**
     * Grubun son mesajlarından henüz kaydedilmemiş olanları eskiden yeniye döner.
     * Grup için hiç kayıt yoksa (ilk çalıştırma) okunanları metinsiz "okundu" yazar ve null döner.
     */
    private function yeniMesajlar(string $jid): ?array
    {
        $kayitlar = $this->mesajlariGetir($jid);

        $ilk = !$this->db->fetchOne("SELECT TOP 1 1 AS v FROM WhatsappBot_Mesajlar WHERE WhatsappBot_Mesajlar_GrupJid = ?", [$jid]);

        $idler = array_column($kayitlar, 'id');
        $mevcut = [];
        foreach (array_chunk($idler, 100) as $parca) {
            $in = implode(',', array_fill(0, count($parca), '?'));
            foreach ($this->db->fetchAll("SELECT WhatsappBot_Mesajlar_MesajId AS id FROM WhatsappBot_Mesajlar
                                          WHERE WhatsappBot_Mesajlar_MesajId IN ($in)", $parca) as $r) {
                $mevcut[$r['id']] = true;
            }
        }

        // Evolution kayıtları zaman sırasıyla dönmeyebilir: son işlenen mesajdan ESKI_TOLERANS_DK'dan
        // daha eski olup ilk kez görülen kayıtlar (ör. albüm içi eski fotoğraflar) talep açmaz.
        $son = $ilk ? null : $this->db->fetchOne("
            SELECT CONVERT(VARCHAR(19), MAX(WhatsappBot_Mesajlar_MesajTarihi), 120) AS son
            FROM WhatsappBot_Mesajlar WHERE WhatsappBot_Mesajlar_GrupJid = ?", [$jid]);
        $esik = !empty($son['son']) ? date('Y-m-d H:i:s', strtotime($son['son']) - self::ESKI_TOLERANS_DK * 60) : null;

        $yeni = [];
        foreach ($kayitlar as $m) {
            if (isset($mevcut[$m['id']])) {
                continue;
            }
            $mevcut[$m['id']] = true;   // aynı yanıtta tekrar eden kayıtlar
            if ($esik !== null && $m['tarih'] < $esik) {
                $this->mesajKaydet($m, $jid, null, !$m['fromMe'], false);
                continue;
            }
            $yeni[] = $m;
        }
        usort($yeni, fn($a, $b) => strcmp($a['tarih'], $b['tarih']));

        if ($ilk) {
            foreach ($yeni as $m) {
                $this->mesajKaydet($m, $jid, null, !$m['fromMe'], false);
            }
            $this->cikti[] = "$jid: ilk çalıştırma, " . count($yeni) . ' mesaj okundu sayıldı';
            return null;
        }
        return $yeni;
    }

    /** $metinSakla=false: ilk çalıştırmada eski mesajların içeriği (kişisel veri) saklanmaz */
    private function mesajKaydet(array $m, string $jid, ?int $talepId, bool $gelen, bool $metinSakla = true): void
    {
        $simdi = date('Y-m-d H:i:s');
        $this->db->insert('WhatsappBot_Mesajlar', [
            'WhatsappBot_Mesajlar_MesajId'     => $m['id'],
            'WhatsappBot_Mesajlar_GrupJid'     => $jid,
            'WhatsappBot_Mesajlar_TalepId'     => $talepId,
            'WhatsappBot_Mesajlar_Gelen'       => $gelen ? 1 : 0,
            'WhatsappBot_Mesajlar_Tur'         => mb_substr($m['tur'], 0, 30),
            'WhatsappBot_Mesajlar_Metin'       => $metinSakla ? ($m['metin'] !== '' ? $m['metin'] : null) : null,
            'WhatsappBot_Mesajlar_MesajTarihi' => $m['tarih'],
            'OlusturanKullanici'               => $this->kullanici,
            'OlusturmaTarihi'                  => $simdi,
            'GuncelleyenKullanici'             => $this->kullanici,
            'GuncellemeTarihi'                 => $simdi,
            'Durum'                            => 1,
        ]);
    }

    private function gorunenMetin(array $m): string
    {
        $etiket = [
            'imageMessage'    => '[fotoğraf]',
            'documentMessage' => '[belge' . ($m['dosya'] ? ': ' . $m['dosya'] : '') . ']',
            'documentWithCaptionMessage' => '[belge' . ($m['dosya'] ? ': ' . $m['dosya'] : '') . ']',
            'contactMessage'  => '[kişi kartı]',
            'audioMessage'    => '[ses]',
            'videoMessage'    => '[video]',
        ][$m['tur']] ?? '';
        return trim($etiket . ' ' . $m['metin']) ?: '[' . $m['tur'] . ']';
    }

    /* =====================================================================
     * Evolution API
     * ===================================================================== */

    /** Son N mesajı okur ve sade biçime çevirir */
    private function mesajlariGetir(string $jid): array
    {
        $yanit = $this->istek('/chat/findMessages/', [
            'where'  => ['key' => ['remoteJid' => $jid]],
            'page'   => 1,
            'offset' => (int)$this->p['okuma_adet'],
        ], 'mesaj_oku', false);

        $kayitlar = $yanit['messages']['records'] ?? ($yanit['records'] ?? (is_array($yanit) && array_is_list($yanit) ? $yanit : []));
        $sonuc = [];
        foreach ($kayitlar as $r) {
            $tur = $r['messageType'] ?? '';
            $id = $r['key']['id'] ?? '';
            if ($id === '' || in_array($tur, self::ATLANAN_TIPLER, true)) {
                continue;
            }
            $msg = $r['message'] ?? [];
            $doc = $msg['documentMessage'] ?? ($msg['documentWithCaptionMessage']['message']['documentMessage'] ?? null);
            $metin = $msg['conversation']
                ?? $msg['extendedTextMessage']['text']
                ?? $msg['imageMessage']['caption']
                ?? $msg['videoMessage']['caption']
                ?? $doc['caption']
                ?? ($msg['contactMessage']['displayName'] ?? '');
            $baglam = $msg['extendedTextMessage']['contextInfo'] ?? ($r['contextInfo'] ?? []);
            // Anket oyu: Evolution oyu çözülmüş verir (selectedOptions); boşsa oy geri çekilmiştir
            $anket = $msg['pollUpdateMessage'] ?? null;
            $oy = $anket ? ($anket['vote']['selectedOptions'][0] ?? null) : null;
            if ($anket) {
                $metin = (string)$oy;
            }

            $sonuc[] = [
                'id'           => $id,
                'fromMe'       => !empty($r['key']['fromMe']),
                'katilimci'    => $r['key']['participant'] ?? null,
                'katilimciAlt' => $r['key']['participantAlt'] ?? ($r['key']['participantPn'] ?? null),
                'gonderen'     => $r['pushName'] ?? '',
                'tur'          => $tur,
                'metin'        => trim((string)$metin),
                'dosya'        => $doc['fileName'] ?? null,
                'alinti'       => $baglam['stanzaId'] ?? null,
                'oy'           => $oy,
                'anket'        => $anket['pollCreationMessageKey']['id'] ?? null,
                'tarih'        => date('Y-m-d H:i:s', (int)($r['messageTimestamp'] ?? time())),
            ];
        }
        return $sonuc;
    }

    /**
     * Panelden KVKK grubuna mesaj (isteğe bağlı PDF ekiyle).
     * Gönderilen mesaj bot kaydına yazılır; yazılmazsa bot bunu elle yanıt sanıp açık talebi devreder.
     */
    public static function grubaGonder($db, int $kullaniciId, string $metin, ?string $pdf = null, string $dosyaAdi = ''): void
    {
        $z = $db->fetchOne("
            SELECT TOP 1 z.CronZamanlamalar_SabitParametreler AS parametreler
            FROM CronZamanlamalar z
            INNER JOIN CronGorevler g ON g.CronGorevler_Id = z.CronZamanlamalar_GorevId
            WHERE g.CronGorevler_GorevKodu = 'kvkk_whatsapp_bot'
            ORDER BY z.Durum DESC, z.CronZamanlamalar_Id
        ");
        $bot = new self($db, ['kullanici_id' => $kullaniciId] + (json_decode($z['parametreler'] ?? '', true) ?: []));
        if ($pdf !== null) {
            $bot->belgeGonder($bot->p['grup_jid'], $pdf, $dosyaAdi, $metin, null);
        } else {
            $bot->gonder($bot->p['grup_jid'], $metin);
        }
    }

    /** Metin gönderir, gönderilen mesajı Gelen=0 olarak kaydeder, mesaj kimliğini döner */
    private function gonder(string $jid, string $metin, ?int $talepId = null): ?string
    {
        $yanit = $this->istek('/message/sendText/', ['number' => $jid, 'text' => $metin], 'mesaj_gonder', true);
        return $this->gidenKaydet($yanit, $jid, 'conversation', $metin, $talepId);
    }

    /** Tek seçimli anket gönderir; oylar onay grubunda pollUpdateMessage olarak okunur */
    private function anketGonder(string $jid, string $baslik, array $secenekler, int $talepId): ?string
    {
        $yanit = $this->istek('/message/sendPoll/', ['number' => $jid, 'name' => $baslik, 'selectableCount' => 1,
                                                      'values' => $secenekler], 'anket_gonder', true);
        return $this->gidenKaydet($yanit, $jid, 'pollCreationMessageV3', $baslik, $talepId);
    }

    /** PDF belge gönderir; log'a dosyanın içeriği yazılmaz */
    private function belgeGonder(string $jid, string $icerik, string $dosyaAdi, string $aciklama, ?int $talepId): ?string
    {
        $govde = ['number' => $jid, 'mediatype' => 'document', 'mimetype' => 'application/pdf',
                  'fileName' => $dosyaAdi, 'caption' => $aciklama];
        $yanit = $this->istek('/message/sendMedia/', $govde + ['media' => base64_encode($icerik)], 'belge_gonder', true,
                              $govde + ['media' => '[' . strlen($icerik) . ' bayt PDF]']);
        return $this->gidenKaydet($yanit, $jid, 'documentMessage', "[belge: $dosyaAdi] $aciklama", $talepId);
    }

    private function gidenKaydet(array $yanit, string $jid, string $tur, string $metin, ?int $talepId): ?string
    {
        $id = $yanit['key']['id'] ?? null;
        if ($id) {
            $this->mesajKaydet(['id' => $id, 'tur' => $tur, 'metin' => $metin, 'tarih' => date('Y-m-d H:i:s')],
                               $jid, $talepId, false);
        }
        return $id;
    }

    /**
     * Evolution isteği. Okumalar yalnız hata olursa, gönderimler her zaman EntegrasyonLoglari'na yazılır.
     * $logGovde: log'a yazılacak gövde (base64 içerik gibi büyük/kişisel alanlar çıkarılmış hali)
     */
    private function istek(string $yol, array $govde, string $islem, bool $herZamanLogla, ?array $logGovde = null): array
    {
        $url = rtrim($this->wa['BaseURL'], '/') . $yol . rawurlencode($this->wa['Instance']);
        $bas = microtime(true);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json',
                                       'apikey: ' . ($this->wa['GlobalApiKey'] ?? $this->wa['ApiKey'] ?? '')],
            CURLOPT_POSTFIELDS     => json_encode($govde, JSON_UNESCAPED_UNICODE),
            CURLOPT_TIMEOUT        => 30,
        ]);
        $ham = curl_exec($ch);
        $kod = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $hata = curl_error($ch);
        curl_close($ch);

        $basarili = $kod >= 200 && $kod < 300;
        if ($herZamanLogla || !$basarili) {
            $this->logYaz($this->waIds, $islem, $logGovde ?? $govde, $hata ?: (string)$ham, $kod, $bas, $basarili);
        }
        if (!$basarili) {
            throw new Exception("Evolution $islem HTTP $kod: " . ($hata ?: mb_substr((string)$ham, 0, 300)));
        }
        return json_decode((string)$ham, true) ?: [];
    }

    private function logYaz(array $ids, string $islem, array $govde, string $yanit, int $kod, float $bas, bool $basarili): void
    {
        $this->db->insert('EntegrasyonLoglari', [
            'log_entegrasyon_id'         => $ids['entegrasyon'],
            'log_kanal_id'               => $ids['kanal'],
            'log_islem'                  => 'kvkk_bot_' . $islem,
            'log_istek'                  => json_encode($govde, JSON_UNESCAPED_UNICODE),
            'log_yanit'                  => mb_substr($yanit, 0, 4000),
            'log_http_kod'               => $kod,
            'log_sure_ms'                => (int)((microtime(true) - $bas) * 1000),
            'log_basarili'               => $basarili ? 1 : 0,
            'log_olusturan_kullanici_id' => $this->kullanici,
            'log_tarih'                  => date('Y-m-d H:i:s'),
        ]);
    }

    private function entegrasyonIdleri(string $kod): array
    {
        $ids = $this->db->fetchOne("
            SELECT TOP 1 e.entegrasyon_id, k.kanal_id
            FROM Entegrasyonlar e
            INNER JOIN EntegrasyonKanallari k ON k.kanal_entegrasyon_id = e.entegrasyon_id
            WHERE e.entegrasyon_kod = ? AND e.entegrasyon_durum = 1 AND k.kanal_durum = 1
            ORDER BY k.kanal_varsayilan DESC, k.kanal_id
        ", [$kod]);
        return ['entegrasyon' => (int)$ids['entegrasyon_id'], 'kanal' => (int)$ids['kanal_id']];
    }

    /* =====================================================================
     * Claude (talep sınıflandırma, kaşe okuma)
     * ===================================================================== */

    /**
     * Talebin tüm gelen mesajlarını (kaşe fotoğrafları dahil) Claude'a gönderir.
     * Firma listesinden yalnız id, ad ve ticari unvan gider (VKN/adres gönderilmez).
     *
     * @return array ['tur', 'firma_id', 'firma_adi_mesajda', 'unvan', 'vkn', 'adres', 'guven', 'ozet']
     */
    private function claudeSiniflandir(int $talepId): array
    {
        if (empty($this->claude['ApiKey'])) {
            throw new Exception('Claude entegrasyonu (claude) tanımlı değil');
        }

        $mesajlar = $this->db->fetchAll("
            SELECT WhatsappBot_Mesajlar_MesajId AS id, WhatsappBot_Mesajlar_Tur AS tur, WhatsappBot_Mesajlar_Metin AS metin,
                   CONVERT(VARCHAR(16), WhatsappBot_Mesajlar_MesajTarihi, 120) AS tarih
            FROM WhatsappBot_Mesajlar
            WHERE WhatsappBot_Mesajlar_TalepId = ? AND WhatsappBot_Mesajlar_Gelen = 1
            ORDER BY WhatsappBot_Mesajlar_MesajTarihi, WhatsappBot_Mesajlar_Id
        ", [$talepId]);

        $icerik = [];
        $satirlar = [];
        foreach ($mesajlar as $m) {
            $satirlar[] = "{$m['tarih']} [{$m['tur']}] " . ($m['metin'] ?? '');
            if ($m['tur'] !== 'imageMessage' || count($icerik) >= self::CLAUDE_MAX_GORSEL) {
                continue;
            }
            $medya = $this->istek('/chat/getBase64FromMediaMessage/',
                                  ['message' => ['key' => ['id' => $m['id']]], 'convertToMp4' => false], 'medya_oku', false);
            $tip = strtolower(trim(explode(';', $medya['mimetype'] ?? 'image/jpeg')[0]));
            if (!empty($medya['base64']) && in_array($tip, self::CLAUDE_GORSEL_TIPLERI, true)) {
                $icerik[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $tip, 'data' => $medya['base64']]];
            }
        }
        $gorselSayisi = count($icerik);
        $icerik[] = ['type' => 'text', 'text' => "Talep mesajları (tarih, mesaj tipi, metin):\n" . implode("\n", $satirlar)];

        $firmalar = $this->db->fetchAll("SELECT firma_id, firma_adi, firma_ticari_unvan FROM Firmalar WHERE firma_durum = 1 ORDER BY firma_id");
        $firmaSatirlari = array_map(fn($f) => "{$f['firma_id']} | {$f['firma_adi']} | " . ($f['firma_ticari_unvan'] ?? ''), $firmalar);
        $turler = [];
        foreach ($this->secenekAd['tur'] as $kod => $adi) {
            $turler[] = "- $kod: $adi";
        }

        $sistem = "Sen ÖRNEKFİRMA KVKK destek grubundaki talepleri sınıflandırıyorsun. Satış temsilcisi gruba müşteri firmalarla "
            . "ilgili talepler yazıyor; bazen firmanın kaşe fotoğrafını ya da belgelerini gönderiyor. Görevin talebin türünü "
            . "belirlemek, hangi firmayla ilgili olduğunu firma listesinden bulmak ve kaşe görseli varsa üzerindeki ticari unvanı, "
            . "VKN/TCKN'yi ve adresi okumak.\n\n"
            . "Talep türleri:\n" . implode("\n", $turler) . "\n"
            . "Türü hiçbirine uymayan ya da yalnız sohbet/teşekkür olan mesajlar BELIRSIZ olur.\n\n"
            . "Kurallar:\n"
            . "- firma_id yalnız listedeki bir firmayla eşleştiğinden eminsen dolu olsun; birden çok aday varsa ya da emin değilsen null ver.\n"
            . "- firma_adi_mesajda: mesajda veya kaşede geçen firma adı, yoksa null.\n"
            . "- unvan, vkn, adres yalnız kaşe görselinden ya da mesajdan aynen okunur; olmayan bilgiyi uydurma, null bırak.\n"
            . "- guven: tür ve firma eşleşmesine ne kadar güvendiğin.\n"
            . "- ozet: talebin tek cümlelik Türkçe özeti.\n\n"
            . "Firma listesi (firma_id | firma adı | ticari unvan):\n" . implode("\n", $firmaSatirlari);

        $metinVeyaNull = ['type' => ['string', 'null']];
        $govde = [
            'model'         => $this->claude['Model'] ?? self::CLAUDE_MODEL,
            'max_tokens'    => 4000,
            'system'        => $sistem,
            'messages'      => [['role' => 'user', 'content' => $icerik]],
            'fallbacks'     => 'default',
            'output_config' => [
                'effort' => 'low',
                'format' => ['type' => 'json_schema', 'schema' => [
                    'type'                 => 'object',
                    'additionalProperties' => false,
                    'required'             => ['tur', 'firma_id', 'firma_adi_mesajda', 'unvan', 'vkn', 'adres', 'guven', 'ozet'],
                    'properties'           => [
                        'tur'               => ['type' => 'string', 'enum' => array_keys($this->secenek['tur'])],
                        'firma_id'          => ['type' => ['integer', 'null']],
                        'firma_adi_mesajda' => $metinVeyaNull,
                        'unvan'             => $metinVeyaNull,
                        'vkn'               => $metinVeyaNull,
                        'adres'             => $metinVeyaNull,
                        'guven'             => ['type' => 'string', 'enum' => ['yuksek', 'orta', 'dusuk']],
                        'ozet'              => ['type' => 'string'],
                    ],
                ]],
            ],
        ];

        $bas = microtime(true);
        $ch = curl_init('https://api.anthropic.com/v1/messages');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'x-api-key: ' . $this->claude['ApiKey'],
                                       'anthropic-version: 2023-06-01', 'anthropic-beta: server-side-fallback-2026-07-01'],
            CURLOPT_POSTFIELDS     => json_encode($govde, JSON_UNESCAPED_UNICODE),
            CURLOPT_TIMEOUT        => 120,
        ]);
        $ham = curl_exec($ch);
        $kod = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $hata = curl_error($ch);
        curl_close($ch);

        $yanit = json_decode((string)$ham, true) ?: [];
        $basarili = $kod >= 200 && $kod < 300;
        // Log'a görseller ve firma listesi yazılmaz; yalnız mesaj satırları ve görsel sayısı
        $this->logYaz($this->claudeIds, 'claude_siniflandir',
            ['talep_id' => $talepId, 'model' => $govde['model'], 'gorsel' => $gorselSayisi, 'mesajlar' => $satirlar],
            $hata ?: (string)$ham, $kod, $bas, $basarili);
        if (!$basarili) {
            throw new Exception("Claude HTTP $kod: " . ($hata ?: ($yanit['error']['message'] ?? mb_substr((string)$ham, 0, 300))));
        }
        if (($yanit['stop_reason'] ?? '') === 'refusal') {
            throw new Exception('Claude talebi reddetti');
        }

        $sonuc = null;
        foreach ($yanit['content'] ?? [] as $blok) {
            if (($blok['type'] ?? '') === 'text') {
                $sonuc = json_decode($blok['text'], true);
                break;
            }
        }
        if (!is_array($sonuc) || !isset($this->secenek['tur'][$sonuc['tur'] ?? ''])) {
            throw new Exception('Claude yanıtı okunamadı (stop_reason: ' . ($yanit['stop_reason'] ?? '?') . ')');
        }

        // Listede olmayan firma_id kabul edilmez
        $gecerliIdler = array_map('intval', array_column($firmalar, 'firma_id'));
        $sonuc['firma_id'] = in_array((int)$sonuc['firma_id'], $gecerliIdler, true) ? (int)$sonuc['firma_id'] : null;
        return $sonuc;
    }
}
