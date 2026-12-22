<?php
/**
 * Evrak seti herkese açık inceleme ve indirme
 *
 *   /evrak/<kod>                  → evrak listesi (önizleme + indirme)
 *   /evrak/<kod>/indir            → setin tamamı
 *   /evrak/<kod>/<evrak>/indir    → tek evrak
 *   /evrak/<kod>/<evrak>/goster   → tek evrak, önizleme için (docx, pdf)
 *
 * Giriş gerektirmez; erişim tahmin edilemeyen 64 karakterlik paylaşım koduyla sağlanır.
 * Set silindiğinde (Durum = 0) link çalışmaz.
 */

require_once __DIR__ . '/admin/db.php';
require_once __DIR__ . '/admin/includes/EvrakSetServis.php';

header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');

$mimeler = [
    'zip'  => 'application/zip',
    'pdf'  => 'application/pdf',
    'doc'  => 'application/msword',
    'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
];
$onizlenebilir = ['docx', 'pdf'];

$kod = $_GET['k'] ?? '';
$islem = $_GET['islem'] ?? '';
$kayit = EvrakSetServis::paylasimGetir(Database::getInstance(), $kod);
$tam = $kayit ? BelgeHelper::tamYol($kayit['evrak_set_dosya_yolu']) : null;

$evraklar = [];
if ($tam !== null) {
    try {
        $evraklar = EvrakSetServis::evraklar($kayit, $tam);

        if ($islem === 'indir' && !isset($_GET['evrak'])) {
            $ad = $kayit['evrak_set_dosya_adi'];
            EvrakSetServis::gonder($tam, $ad, $mimeler[strtolower(pathinfo($ad, PATHINFO_EXTENSION))] ?? 'application/octet-stream');
        }
        if ($islem !== '') {
            foreach ($evraklar as $evrak) {
                if ($evrak['anahtar'] === $_GET['evrak'] && ($islem === 'indir' || in_array($evrak['uzanti'], $onizlenebilir, true))) {
                    EvrakSetServis::gonder($tam, $evrak['dosya_adi'], $mimeler[$evrak['uzanti']] ?? 'application/octet-stream', $islem === 'goster', $evrak['sira']);
                }
            }
            $evraklar = [];
        }
    } catch (Exception $ex) {
        error_log('Evrak seti paylaşım: ' . $ex->getMessage());
        $evraklar = [];
    }
}

if (!$evraklar) {
    http_response_code(404);
    if ($islem !== '') {
        header('Content-Type: text/plain; charset=UTF-8');
        exit('Evrak bulunamadı veya bağlantı kaldırılmış.');
    }
}
header('Cache-Control: private, no-store');

$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$boyutYaz = fn($b) => $b >= 1048576 ? number_format($b / 1048576, 1, ',', '.') . ' MB' : max(1, (int)round($b / 1024)) . ' KB';
$klasorYaz = function ($klasor) {
    if ($klasor === '') {
        return 'Diğer Evraklar';
    }
    return implode(' / ', array_map(function ($p) {
        $ilk = mb_substr($p, 0, 1);
        return ($ilk === 'i' ? 'İ' : mb_strtoupper($ilk)) . mb_substr($p, 1);
    }, explode('/', $klasor)));
};
$ikonlar = ['pdf' => 'bi-file-earmark-pdf text-danger', 'docx' => 'bi-file-earmark-word text-primary', 'doc' => 'bi-file-earmark-word text-primary'];

$gruplar = [];
foreach ($evraklar as $evrak) {
    $gruplar[$evrak['klasor']][] = $evrak;
}
if (isset($gruplar[''])) { // klasörsüzler sona
    $klasorsuz = $gruplar[''];
    unset($gruplar['']);
    $gruplar[''] = $klasorsuz;
}
$adres = $evraklar ? '/evrak/' . $kod : '';
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>KVKK Evrak Seti<?= $evraklar ? ' - ' . $e($kayit['firma_unvan']) : '' ?></title>
    <link rel="icon" href="/favicon.ico">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.13.1/font/bootstrap-icons.min.css">
    <style>
        body { background: #f1f4f9; }
        .kart { max-width: 900px; margin: 24px auto; }
        .kart .card { border: 0; border-radius: 14px; box-shadow: 0 6px 24px rgba(20, 40, 80, .08); }
        .firma { font-size: .9rem; color: #6c757d; }
        .grup-baslik { font-size: .85rem; font-weight: 600; color: #495057; margin: 1.5rem 0 .5rem; }
        .evrak-ikon { font-size: 1.6rem; line-height: 1; }
        .evrak-adi { overflow-wrap: anywhere; }
        #onizleme .modal-body { background: #e9ecef; padding: 0; overflow: auto; }
        #onizleme iframe { display: block; width: 100%; height: 100%; border: 0; }
        #onizleme .docx-wrapper { background: transparent; padding: 16px; }
    </style>
</head>
<body>
<div class="kart px-3">
    <div class="card">
        <div class="card-body p-4">
<?php if (!$evraklar): ?>
            <div class="text-center py-4">
                <i class="bi bi-exclamation-circle text-warning" style="font-size:3rem"></i>
                <h4 class="mt-3">Evrak bulunamadı</h4>
                <p class="text-muted mb-0">Bu bağlantı geçersiz veya kaldırılmış.</p>
            </div>
<?php else: ?>
            <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
                <div>
                    <div class="firma mb-1"><?= $e($kayit['firma_unvan']) ?></div>
                    <h4 class="mb-1">KVKK Evrak Seti</h4>
                    <div class="text-muted small"><?= count($evraklar) ?> evrak · Hazırlanma tarihi: <?= $e($kayit['hazirlanma_tarihi']) ?></div>
                </div>
                <?php if (count($evraklar) > 1): ?>
                    <a class="btn btn-primary text-nowrap" href="<?= $adres ?>/indir">
                        <i class="bi bi-file-earmark-zip me-1"></i>Tümünü İndir (<?= $boyutYaz($kayit['evrak_set_dosya_boyut']) ?>)
                    </a>
                <?php endif; ?>
            </div>

            <?php foreach ($gruplar as $klasor => $liste): ?>
                <?php if (count($gruplar) > 1 || $klasor !== ''): ?>
                    <h2 class="grup-baslik"><i class="bi bi-folder2-open me-1"></i><?= $e($klasorYaz((string)$klasor)) ?></h2>
                <?php endif; ?>
                <ul class="list-group<?= count($gruplar) > 1 || $klasor !== '' ? '' : ' mt-4' ?>">
                    <?php foreach ($liste as $evrak): $goster = in_array($evrak['uzanti'], $onizlenebilir, true); ?>
                        <li class="list-group-item d-flex flex-wrap flex-sm-nowrap align-items-center gap-3 py-3">
                            <i class="bi <?= $ikonlar[$evrak['uzanti']] ?? 'bi-file-earmark' ?> evrak-ikon"></i>
                            <div class="flex-grow-1" style="flex-basis:60%">
                                <div class="evrak-adi"><?= $e($evrak['adi']) ?></div>
                                <small class="text-muted"><?= $e(mb_strtoupper($evrak['uzanti'])) ?> · <?= $boyutYaz($evrak['boyut']) ?><?= $goster ? '' : ' · Önizleme yok, indirerek açabilirsiniz' ?></small>
                            </div>
                            <div class="d-flex gap-2 text-nowrap">
                                <?php if ($goster): ?>
                                    <button type="button" class="btn btn-sm btn-outline-primary evrak-incele"
                                            data-adres="<?= $adres . '/' . $evrak['anahtar'] ?>" data-uzanti="<?= $e($evrak['uzanti']) ?>" data-adi="<?= $e($evrak['adi']) ?>">
                                        <i class="bi bi-eye me-1"></i>İncele
                                    </button>
                                <?php endif; ?>
                                <a class="btn btn-sm btn-outline-secondary" href="<?= $adres . '/' . $evrak['anahtar'] ?>/indir" aria-label="<?= $e($evrak['adi']) ?> indir">
                                    <i class="bi bi-download me-1"></i>İndir
                                </a>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endforeach; ?>
<?php endif; ?>
        </div>
    </div>
</div>

<?php if ($evraklar): ?>
<div class="modal fade" id="onizleme" tabindex="-1" aria-labelledby="onizlemeBaslik" aria-hidden="true">
    <div class="modal-dialog modal-fullscreen">
        <div class="modal-content">
            <div class="modal-header gap-2 py-2">
                <h5 class="modal-title fs-6 me-auto" id="onizlemeBaslik"></h5>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="oncekiEvrak" aria-label="Önceki evrak"><i class="bi bi-chevron-left"></i><span class="d-none d-md-inline"> Önceki</span></button>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="sonrakiEvrak" aria-label="Sonraki evrak"><span class="d-none d-md-inline">Sonraki </span><i class="bi bi-chevron-right"></i></button>
                <a class="btn btn-sm btn-primary" id="onizlemeIndir" aria-label="Evrakı indir"><i class="bi bi-download"></i><span class="d-none d-md-inline ms-1">İndir</span></a>
                <button type="button" class="btn-close ms-1" data-bs-dismiss="modal" aria-label="Kapat"></button>
            </div>
            <div class="modal-body" id="onizlemeGovde"></div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.min.js" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/jszip@3.10.1/dist/jszip.min.js" integrity="sha384-+mbV2IY1Zk/X1p/nWllGySJSUN8uMs+gUAN10Or95UBH0fpj6GfKgPmgC5EXieXG" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/docx-preview@0.3.7/dist/docx-preview.min.js" integrity="sha384-Fw+ZM2MtvxCe867uRzZY5GtGP+gs0NLvrlJS768RZWuKhOHMN4Fln3i3gMt1NSyQ" crossorigin="anonymous"></script>
<script>
(function () {
    const evraklar = Array.from(document.querySelectorAll('.evrak-incele'));
    const pencere = document.getElementById('onizleme');
    const modal = new bootstrap.Modal(pencere);
    const govde = document.getElementById('onizlemeGovde');
    const onceki = document.getElementById('oncekiEvrak');
    const sonraki = document.getElementById('sonrakiEvrak');
    let aktif = 0;
    let istek = 0; // hızlı geçişte geç gelen eski evrak yenisinin üstüne yazılmasın

    function mesaj(metin, yukleniyor) {
        govde.innerHTML = '<div class="text-center text-muted p-5">' +
            (yukleniyor ? '<div class="spinner-border mb-3" role="status"></div>' : '<i class="bi bi-exclamation-circle fs-1 d-block mb-3"></i>') +
            '<div>' + metin + '</div></div>';
    }

    // Sayfa genişliği sabit (A4); dar ekranda sığacak kadar küçültülür
    function sigdir() {
        const sarmal = govde.querySelector('.docx-wrapper');
        if (!sarmal) return;
        sarmal.style.zoom = 1;
        const genislik = Math.max(0, ...Array.from(sarmal.querySelectorAll('section.docx'), s => s.offsetWidth)) + 32;
        sarmal.style.zoom = Math.min(1, govde.clientWidth / genislik);
    }

    async function goster(sira) {
        aktif = sira;
        const no = ++istek;
        const d = evraklar[sira].dataset;
        document.getElementById('onizlemeBaslik').textContent = d.adi;
        document.getElementById('onizlemeIndir').href = d.adres + '/indir';
        onceki.disabled = sira === 0;
        sonraki.disabled = sira === evraklar.length - 1;
        govde.scrollTop = 0;

        if (d.uzanti === 'pdf') {
            if (navigator.pdfViewerEnabled === false) {
                mesaj('Tarayıcınız PDF önizlemeyi desteklemiyor. İndir düğmesiyle açabilirsiniz.');
                return;
            }
            const cerceve = document.createElement('iframe');
            cerceve.src = d.adres + '/goster';
            cerceve.title = d.adi;
            govde.replaceChildren(cerceve);
            return;
        }

        mesaj('Evrak yükleniyor...', true);
        try {
            const yanit = await fetch(d.adres + '/goster');
            if (!yanit.ok) throw new Error('HTTP ' + yanit.status);
            const kutu = document.createElement('div');
            await docx.renderAsync(await yanit.arrayBuffer(), kutu);
            if (no !== istek) return;
            govde.replaceChildren(kutu);
            sigdir();
        } catch (hata) {
            if (no === istek) mesaj('Önizleme açılamadı. İndir düğmesiyle evrakı indirebilirsiniz.');
        }
    }

    evraklar.forEach((dugme, i) => dugme.addEventListener('click', () => { modal.show(); goster(i); }));
    onceki.addEventListener('click', () => goster(aktif - 1));
    sonraki.addEventListener('click', () => goster(aktif + 1));
    window.addEventListener('resize', sigdir);
    pencere.addEventListener('shown.bs.modal', sigdir);
    pencere.addEventListener('hidden.bs.modal', () => { istek++; govde.replaceChildren(); });
})();
</script>
<?php endif; ?>
</body>
</html>
