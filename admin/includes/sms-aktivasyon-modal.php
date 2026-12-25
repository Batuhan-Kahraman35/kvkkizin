<?php
/**
 * SMS aktivasyon aşaması penceresi ve kolonu (SMS Hesapları ve Firma Yönetimi sayfaları)
 *
 * Kütüphane script'lerinden sonra include edilir. Beklenen değişkenler:
 *   $asamalar, $asamaDuzenlenebilir, $grubaGonderebilir, $paneleGonderebilir
 * Sayfa asamaYenile() fonksiyonunu tanımlar; işlemler SMS Hesapları sayfasında, onun yetkileriyle çalışır.
 */
?>
    <?php if ($asamaDuzenlenebilir): ?>
    <!-- Aktivasyon Aşaması Modal -->
    <div class="modal fade" id="asamaModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-signpost-split"></i> Aktivasyon Aşaması</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Kapat"></button>
                </div>
                <form id="asamaForm">
                    <div class="modal-body">
                        <input type="hidden" id="asama_hesap_id" name="sms_hesap_id">
                        <div class="alert alert-secondary py-2" id="asamaBilgi"></div>
                        <div class="row g-3">
                            <div class="col-md-7">
                                <label for="asama_id" class="form-label">Aşama</label>
                                <select class="form-select" id="asama_id" name="sms_hesap_asama_id" style="width: 100%;">
                                    <option value="">Süreçte değil</option>
                                    <?php foreach ($asamalar as $i => $a): ?>
                                    <option value="<?= (int)$a['sms_hesap_asama_id'] ?>"><?= ($i + 1) . '. ' . htmlspecialchars($a['sms_hesap_asama_adi']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <small class="text-muted" id="asamaBeklenen"></small>
                            </div>
                            <div class="col-md-5">
                                <label for="asama_hatirlatma" class="form-label">Hatırlatma Tarihi</label>
                                <input type="date" class="form-control" id="asama_hatirlatma" name="hatirlatma">
                            </div>
                            <div class="col-md-12">
                                <label class="form-label">Zorunlu Evraklar</label>
                                <div id="asamaBelgeler"></div>
                            </div>
                            <div class="col-md-12 d-none" id="asamaMesajAlani">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <label for="asama_mesaj" class="form-label mb-0">Gruba Atılacak Mesaj</label>
                                    <div>
                                        <button type="button" class="btn btn-sm btn-outline-secondary" id="btnMesajKopyala"><i class="bi bi-clipboard"></i> Kopyala</button>
                                        <?php if ($grubaGonderebilir): ?>
                                        <button type="button" class="btn btn-sm btn-success" id="btnGrubaGonder"><i class="bi bi-whatsapp"></i> Gruba Gönder</button>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <textarea class="form-control" id="asama_mesaj" rows="7" maxlength="1000"></textarea>
                                <?php if ($grubaGonderebilir): ?>
                                <div class="mt-2 d-none" id="asamaEkAlani">
                                    <label for="asama_ek" class="form-label">Sözleşme (PDF)</label>
                                    <div class="input-group">
                                        <input type="file" class="form-control" id="asama_ek" accept=".pdf">
                                        <button type="button" class="btn btn-outline-secondary" id="btnSozlesmeIndir"><i class="bi bi-download"></i> Panelden İndir</button>
                                    </div>
                                    <small class="text-muted">Dosya seçilmezse Gruba Gönder sözleşmeyi panelden kendisi alır.</small>
                                </div>
                                <?php endif; ?>
                            </div>
                            <div class="col-md-12 d-none" id="asamaOperatorAlani">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <label for="asama_operator_mesaj" class="form-label mb-0">Operatöre İletilecek Mesaj</label>
                                    <div>
                                        <button type="button" class="btn btn-sm btn-outline-secondary" id="btnOperatorKopyala"><i class="bi bi-clipboard"></i> Kopyala</button>
                                        <button type="button" class="btn btn-sm btn-outline-primary" id="btnOperatorMail"><i class="bi bi-envelope"></i> Mail Taslağı</button>
                                    </div>
                                </div>
                                <textarea class="form-control" id="asama_operator_mesaj" rows="5" maxlength="1000"></textarea>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><i class="bi bi-x-circle"></i> İptal</button>
                        <?php if ($paneleGonderebilir): ?>
                        <button type="button" class="btn btn-outline-primary" id="btnPaneleGonder"><i class="bi bi-cloud-upload"></i> Panele Gönder</button>
                        <?php endif; ?>
                        <button type="submit" class="btn btn-primary"><i class="bi bi-save"></i> Kaydet</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <?php if ($paneleGonderebilir): ?>
    <!-- Panele Gönder Modal -->
    <div class="modal fade" id="panelModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-cloud-upload"></i> Panele Gönder</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Kapat"></button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-secondary py-2" id="panelBilgi"></div>
                    <form id="panelForm" autocomplete="off" novalidate>
                        <?php $panelBolum = null; foreach (SmsPanelGonderim::ALANLAR as $alan => [$etiket, $bolum, $uzunluk, $genislik]): ?>
                        <?php if ($bolum !== $panelBolum): ?>
                        <?= $panelBolum !== null ? '</div>' : '' ?>
                        <h6 class="border-bottom pb-1 mb-2"><?= htmlspecialchars($bolum) ?></h6>
                        <div class="row g-2 mb-3">
                        <?php $panelBolum = $bolum; endif; ?>
                            <div class="col-md-<?= $genislik ?>">
                                <label for="panel_<?= $alan ?>" class="form-label mb-1"><?= htmlspecialchars($etiket) ?> <span class="text-danger">*</span></label>
                                <?php if (in_array($alan, ['customerType', 'businessCity', 'businessTown'], true)): ?>
                                <select class="form-select panel-alan" id="panel_<?= $alan ?>" name="<?= $alan ?>" style="width: 100%;">
                                    <option value="">Seçiniz</option>
                                    <?php foreach ($alan === 'customerType' ? SmsPanelGonderim::MUSTERI_TIPLERI : [] as $kod => $ad): ?>
                                    <option value="<?= $kod ?>"><?= htmlspecialchars($ad) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <?php elseif ($alan === 'businessAddressCode'): ?>
                                <div class="input-group">
                                    <input type="text" class="form-control panel-alan" id="panel_<?= $alan ?>" name="<?= $alan ?>" maxlength="<?= $uzunluk ?>">
                                    <button type="button" class="btn btn-outline-primary panel-islem" id="btnKonumSec"><i class="bi bi-geo-alt"></i> Konum Seç</button>
                                </div>
                                <?php else: ?>
                                <input type="<?= $alan === 'birthDate' ? 'date' : 'text' ?>" class="form-control panel-alan" id="panel_<?= $alan ?>" name="<?= $alan ?>" maxlength="<?= $uzunluk ?>">
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                        </div>
                    </form>
                    <h6 class="border-bottom pb-1 mb-2">Evraklar</h6>
                    <div id="panelEvraklar"></div>
                    <div class="text-danger d-none" id="panelSozlesmeYok">Firmanın evrakları arasında imzalı sözleşme yok. Sözleşme yüklenmeden Onaya Gönder açılmaz.</div>
                    <small class="text-muted">Panel her evrak tipinde tek dosya tutar. Aynı tipten seçilen resimler tek PDF'te birleştirilir.</small>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><i class="bi bi-x-circle"></i> Kapat</button>
                    <button type="button" class="btn btn-primary panel-islem" id="btnPanelSozlesme"><i class="bi bi-file-text"></i> Bilgileri Gönder</button>
                    <button type="button" class="btn btn-primary panel-islem" id="btnPanelEvrak"><i class="bi bi-upload"></i> Evrakları Yükle</button>
                    <button type="button" class="btn btn-warning panel-islem" id="btnPanelOnay"><i class="bi bi-lock"></i> Onaya Gönder</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Konum Seç Modal -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="anonymous">
    <div class="modal fade" id="konumModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-geo-alt"></i> Konum Seç</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Kapat"></button>
                </div>
                <div class="modal-body">
                    <form id="konumForm" class="input-group mb-2" autocomplete="off">
                        <input type="text" class="form-control" id="konumAdres" maxlength="200" aria-label="Adres">
                        <button type="submit" class="btn btn-primary" id="btnKonumAra"><i class="bi bi-search"></i> Ara</button>
                    </form>
                    <div class="list-group mb-2" id="konumSonuclar"></div>
                    <div id="konumHarita" style="height: 380px;"></div>
                    <small class="text-muted">Ara'ya basınca kutudaki adres OpenStreetMap'e gönderilir. Kapı numarası çoğu zaman bulunmaz, işaretçiyi sürükleyip binanın üzerine getirin.</small>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><i class="bi bi-x-circle"></i> Kapat</button>
                    <button type="button" class="btn btn-primary" id="btnKonumKaydet" disabled><i class="bi bi-check-circle"></i> Kaydet</button>
                </div>
            </div>
        </div>
    </div>
    <script src="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin="anonymous"></script>
    <?php endif; ?>

    <?php endif; ?>

    <script>
        const ASAMA_ADRES = '/admin/sms-hesaplari';
        const ASAMA_DUZENLE = <?= $asamaDuzenlenebilir ? 'true' : 'false' ?>;
        const asamalar = <?= json_encode($asamalar, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
        let asamaModal, asamaHesap = null;

        $(function() {
            if (!document.getElementById('asamaModal')) return;
            asamaModal = new bootstrap.Modal(document.getElementById('asamaModal'));
            $('#asama_id').select2({ theme: 'bootstrap-5', width: '100%', dropdownParent: $('#asamaModal') })
                .on('change', asamaBeklenenGoster);
            $('#btnMesajKopyala').on('click', () => asamaMesajKopyala('#asama_mesaj'));
            $('#btnOperatorKopyala').on('click', () => asamaMesajKopyala('#asama_operator_mesaj'));
            $('#btnOperatorMail').on('click', () => window.open(operatorMailAdresi(), '_blank', 'noopener'));
            $('#btnGrubaGonder').on('click', grubaGonder);
            $('#btnSozlesmeIndir').on('click', () => sozlesmeGetir(ek => {
                const a = document.createElement('a');
                a.href = URL.createObjectURL(ek);
                a.download = ek.name;
                a.click();
            }));

            $('#asamaForm').on('submit', function(e) {
                e.preventDefault();
                asamaKaydet($(this).serialize() + '&action=asama_kaydet', () => asamaModal.hide());
            });
        });

        function asamaBeklenenGoster() {
            const a = asamalar.find(x => String(x.sms_hesap_asama_id) === $('#asama_id').val());
            $('#asamaBeklenen').text(a && a.sms_hesap_asama_beklenen ? 'Beklenen: ' + a.sms_hesap_asama_beklenen : '');
            $('#asama_hatirlatma').prop('disabled', !a);

            const mesaj = asamaMesaji(a ? a.sms_hesap_asama_mesaj : '');
            $('#asama_mesaj').val(mesaj);
            $('#asamaMesajAlani').toggleClass('d-none', !mesaj);
            const operatorMesaj = asamaMesaji(a ? a.sms_hesap_asama_operator_mesaj : '');
            $('#asama_operator_mesaj').val(operatorMesaj);
            $('#asamaOperatorAlani').toggleClass('d-none', !operatorMesaj);
            $('#btnOperatorMail').toggleClass('d-none', !asamaHesap?.sms_operator_eposta);
            $('#asama_ek').val('');
            $('#asamaEkAlani').toggleClass('d-none', !a || a.sms_hesap_asama_kod !== 'IMZA_BEKLENIYOR');
        }

        // Aşamanın mesaj şablonunu hesabın bilgileriyle doldurur; şablon yoksa veya istenecek eksik kalmadıysa boş döner
        function asamaMesaji(sablon) {
            const h = asamaHesap;
            if (!h || !sablon) return '';
            const eksikler = asamaEksikleri(h);
            if (sablon.includes('{eksikler}') && !eksikler) return '';
            const alanlar = {
                '{firma_adi}': h.firma_adi,
                '{kullanici_adi}': h.sms_hesap_kullanici_adi,
                // Şifresi olan hesap daha önce açılmıştır: askıdan dönüş; yoksa yeni hesap
                '{neden}': Number(h.sifre_var) ? 'SMS hesabı askıya alınmış, tekrar açılması için' : 'SMS hesabının açılması için',
                '{eksikler}': eksikler
            };
            return sablon.replace(/\{[a-z_]+\}/g, alan => alanlar[alan] ?? alan);
        }

        // Eksik evrak ve iletişim bilgilerini isteyen metin; eksik yoksa boş döner
        function asamaEksikleri(h) {
            // Sözleşme imza aşamasında istenir
            const eksik = h.belgeler.filter(b => Number(b.belge_sayisi) === 0 && b.belge_tipi_kod !== 'SOZLESME');
            // Firma kartında boş olan iletişim bilgileri de istenir; web sitesi tek başına mesaj sebebi olmaz
            const bilgi = [];
            if (!h.firma_email) bilgi.push('- E-posta adresi');
            if (!h.firma_kep_adresi) bilgi.push('- KEP adresi');
            if (!eksik.length && !bilgi.length) return '';
            if (!h.firma_internet_sitesi) bilgi.push('- Web sitesi (varsa)');
            if (!eksik.length) return 'şu bilgileri iletir misin?\n\n' + bilgi.join('\n');
            return 'eksik evrakları gönderir misin?\n\n' + eksik.map(b => '- ' + b.belge_tipi_adi).join('\n') +
                (bilgi.length ? '\n\nŞu bilgileri de iletir misin?\n\n' + bilgi.join('\n') : '');
        }

        // Sözleşmeyi panelden PDF olarak alıp dosya alanına koyar
        function sozlesmeGetir(bitince) {
            const hesap = asamaHesap;
            const $btn = $('#btnSozlesmeIndir, #btnGrubaGonder').prop('disabled', true);
            showToast('Sözleşme panelden hazırlanıyor', 'info');
            $.post(ASAMA_ADRES, { action: 'panel_sozlesme_pdf', sms_hesap_id: hesap.sms_hesap_id }, function(response) {
                // Beklerken pencere kapanmış veya başka hesap açılmış olabilir
                if (asamaHesap !== hesap || !$('#asamaModal').hasClass('show')) return;
                if (response.oturum_kapali) {
                    panelOturumAc(hesap.sms_hesap_id, () => { if (asamaHesap === hesap) sozlesmeGetir(bitince); });
                    return;
                }
                if (!response.success) {
                    Swal.fire({ icon: 'error', text: response.message || 'Sözleşme alınamadı', confirmButtonText: 'Tamam' });
                    return;
                }
                const ek = new File([Uint8Array.from(atob(response.icerik), c => c.charCodeAt(0))], response.dosya_adi, { type: 'application/pdf' });
                const dosya = new DataTransfer();
                dosya.items.add(ek);
                document.getElementById('asama_ek').files = dosya.files;
                bitince(ek);
            }, 'json').fail(() => showToast('Sözleşme alınamadı, tekrar deneyin', 'error'))
              .always(() => $btn.prop('disabled', false));
        }

        // Alıcı, ek ve metnin tamamı gösterilir, onaylanırsa gönderilir
        function grubaGonder() {
            const a = asamalar.find(x => String(x.sms_hesap_asama_id) === $('#asama_id').val());
            const metin = $('#asama_mesaj').val().trim();
            if (!a || !metin) return;
            const imza = a.sms_hesap_asama_kod === 'IMZA_BEKLENIYOR';
            const ek = imza ? document.getElementById('asama_ek').files[0] : null;
            if (imza && !ek) {
                sozlesmeGetir(grubaGonder);
                return;
            }
            Swal.fire({
                title: 'Gruba gönderilsin mi?',
                html: `<div class="text-start"><div class="mb-2"><b>Alıcı:</b> ÖRNEKFİRMA KVKK grubu (WhatsApp)</div>` +
                    `<div class="border rounded p-2" style="white-space: pre-wrap;">${escapeHtml(metin)}</div>` +
                    (ek ? `<div class="mt-2"><i class="bi bi-paperclip"></i> <a href="${URL.createObjectURL(ek)}" target="_blank">${escapeHtml(ek.name)}</a> <small class="text-muted">(açıp kontrol edin)</small></div>` : '') + '</div>',
                icon: 'question', showCancelButton: true, confirmButtonText: 'Gönder', cancelButtonText: 'İptal'
            }).then(sonuc => {
                if (!sonuc.isConfirmed) return;
                const veri = new FormData();
                veri.append('action', 'gruba_gonder');
                veri.append('mesaj', metin);
                if (ek) veri.append('ek', ek);
                const $btn = $('#btnGrubaGonder').prop('disabled', true);
                $.ajax({
                    url: ASAMA_ADRES, method: 'POST', data: veri, processData: false, contentType: false, dataType: 'json',
                    success: data => showToast(data.message, data.success ? 'success' : 'error'),
                    error: () => showToast('Yanıt alınamadı, tekrar göndermeden önce gruba bakın', 'error'),
                    complete: () => $btn.prop('disabled', false)
                });
            });
        }

        // Gmail yeni ileti penceresi: alıcı, konu ve metin dolu açılır, göndermek kullanıcıya kalır
        function operatorMailAdresi() {
            const h = asamaHesap;
            return 'https://mail.google.com/mail/?view=cm&fs=1' +
                '&to=' + encodeURIComponent(h.sms_operator_eposta) +
                '&su=' + encodeURIComponent(`SMS hesabı onayı - ${h.firma_adi} (${h.sms_hesap_kullanici_adi})`) +
                '&body=' + encodeURIComponent($('#asama_operator_mesaj').val().trim());
        }

        function asamaMesajKopyala(alan) {
            navigator.clipboard.writeText($(alan).val())
                .then(() => showToast('Mesaj kopyalandı', 'success'))
                .catch(() => { $(alan).trigger('focus').trigger('select'); showToast('Kopyalanamadı, seçili metni Ctrl+C ile kopyalayın', 'warning'); });
        }

        function asamaAc(id) {
            $.post(ASAMA_ADRES, { action: 'asama_detay', sms_hesap_id: id }, function(response) {
                if (!response.success) {
                    showToast(response.message || 'Hesap yüklenemedi', 'error');
                    return;
                }
                const h = asamaHesap = response.data;
                $('#asama_hesap_id').val(h.sms_hesap_id);
                $('#asamaBilgi').html(`<b>${escapeHtml(h.firma_adi)}</b> · <code>${escapeHtml(h.sms_hesap_kullanici_adi)}</code>` +
                    `<br><small>${h.firma_tur_adi ? escapeHtml(h.firma_tur_adi) : 'Firma türü seçilmemiş, evrak listesi eksik olabilir'}</small>`);
                $('#asama_id').val(h.sms_hesap_asama_id ? String(h.sms_hesap_asama_id) : '').trigger('change');
                $('#asama_hatirlatma').val(h.hatirlatma || '');
                $('#asamaBelgeler').html(h.belgeler.map(b => Number(b.belge_sayisi) > 0
                    ? `<div><i class="bi bi-check-circle-fill text-success"></i> ${escapeHtml(b.belge_tipi_adi)}</div>`
                    : `<div><i class="bi bi-x-circle-fill text-danger"></i> ${escapeHtml(b.belge_tipi_adi)} <small class="text-danger">eksik</small></div>`
                ).join(''));
                asamaModal.show();
            }, 'json').fail(() => showToast('Sunucu hatası oluştu', 'error'));
        }

        function asamaKaydet(veri, bitince) {
            $.post(ASAMA_ADRES, veri, function(response) {
                showToast(response.message, response.success ? 'success' : 'error');
                if (response.success) {
                    bitince();
                    asamaYenile();
                }
            }, 'json').fail(() => showToast('Aşama kaydedilemedi', 'error'));
        }

        <?php if ($asamaDuzenlenebilir && $paneleGonderebilir): ?>
        // ---- Panel oturumu kapalıysa sayfadan ayrılmadan bağlanma (kredi ve firma pencereleri de kullanır) ----
        let panelOturumMesgul = false, panelOturumSon = 0;

        function panelOturumIstek(action, hesapId, alanlar = {}) {
            return new Promise(bitti => $.post(ASAMA_ADRES, { action, sms_hesap_id: hesapId, ...alanlar }, bitti, 'json')
                .fail(() => bitti({ success: false, message: 'Sunucu hatası oluştu' })));
        }

        // Tek giriş denenir; bağlanınca ve pencere hâlâ açıksa devam() çalışır
        async function panelOturumAc(hesapId, devam) {
            if (panelOturumMesgul) return;
            // Yeni açılan oturum hemen kapandıysa tekrar kod istenmez
            if (Date.now() - panelOturumSon < 30000) {
                showToast('Panel oturumu açıldı ama panel kabul etmedi, biraz sonra tekrar deneyin', 'error');
                return;
            }
            panelOturumMesgul = true;
            try {
                const pencere = document.querySelector('.modal.show');
                // Bootstrap penceresi dışındaki kutuya yazı yazılamaz, kod kutusu pencerenin içinde açılır
                const kutu = secenek => Swal.fire({
                    target: pencere && pencere.classList.contains('show') ? pencere : document.body,
                    title: 'Panele Bağlan', showCancelButton: true, cancelButtonText: 'İptal', allowOutsideClick: false,
                    showLoaderOnConfirm: true, ...secenek
                });
                const dene = async (action, alanlar) => {
                    const yanit = await panelOturumIstek(action, hesapId, alanlar);
                    if (yanit.success) return yanit;
                    Swal.showValidationMessage(escapeHtml(yanit.message || 'İşlem yapılamadı'));
                    return false;
                };

                showToast('Panel oturumu kapalı, bağlanılıyor', 'info');
                let yanit = await panelOturumIstek('panel_oturum_baglan', hesapId);
                if (!yanit.success) {
                    kutu({ icon: 'error', text: yanit.message, showCancelButton: false, confirmButtonText: 'Tamam' });
                    return;
                }
                if (yanit.asama === 'numara') {
                    const secim = await kutu({
                        html: `<label for="panelOturumNumara" class="form-label">${escapeHtml(yanit.message)}</label><select id="panelOturumNumara" class="form-select">` +
                            yanit.numaralar.map(n => `<option value="${escapeHtml(n.id)}">${escapeHtml(n.gsm)}</option>`).join('') + '</select>',
                        confirmButtonText: 'Kod Gönder',
                        didOpen: () => $('#panelOturumNumara').select2({ theme: 'bootstrap-5', width: '100%', dropdownParent: $(Swal.getPopup()) }),
                        preConfirm: () => dene('panel_oturum_kod_iste', { numara_id: $('#panelOturumNumara').val() })
                    });
                    if (!secim.isConfirmed) return;
                    yanit = secim.value;
                }
                if (yanit.asama === 'kod') {
                    const giris = await kutu({
                        text: yanit.message, input: 'text', inputPlaceholder: 'SMS kodu', confirmButtonText: 'Doğrula',
                        inputAttributes: { maxlength: 6, inputmode: 'numeric', autocomplete: 'one-time-code' },
                        preConfirm: kod => dene('panel_oturum_kod_dogrula', { kod: kod.trim() })
                    });
                    if (!giris.isConfirmed) return;
                }
                panelOturumSon = Date.now();
                if (!pencere || pencere.classList.contains('show')) devam();
            } finally {
                panelOturumMesgul = false;
            }
        }

        // ---- Panele Gönder: sözleşme bilgileri, evraklar ve onaya gönderme ----
        let panelModal, panelVeri = null;

        $(function() {
            panelModal = new bootstrap.Modal(document.getElementById('panelModal'));
            $('#panelForm select').select2({ theme: 'bootstrap-5', width: '100%', dropdownParent: $('#panelModal') });
            $('#panel_businessCity').on('change', () => panelSecenek('businessTown', panelVeri.ilceler[$('#panel_businessCity').val()] || [], ''));
            $('.panel-alan').on('input change', panelEksikGoster);
            $('#panelForm').on('submit', e => e.preventDefault());
            $('#btnPaneleGonder').on('click', panelAc);
            $('#btnPanelSozlesme').on('click', panelSozlesmeGonder);
            $('#btnPanelEvrak').on('click', panelEvrakGonder);
            $('#btnPanelOnay').on('click', panelOnayaGonder);
        });

        function panelSecenek(alan, liste, secili) {
            $('#panel_' + alan).html('<option value="">Seçiniz</option>' + liste.map(x => `<option value="${escapeHtml(x)}">${escapeHtml(x)}</option>`).join(''))
                .val(secili).trigger('change');
        }

        // Oda ve kamu kurumunda vergi bilgisi zorunlu değildir
        function panelEksikGoster() {
            const kamu = $('#panel_customerType').val() === 'T-KAMU';
            $('.panel-alan').each(function() {
                const serbest = kamu && ['taxOffice', 'taxNr'].includes(this.name);
                $(this).toggleClass('is-invalid', !serbest && !String($(this).val() || '').trim());
                $(this).closest('[class^="col-"]').find('.form-label .text-danger').toggleClass('d-none', serbest);
            });
        }

        function panelAc() {
            const id = asamaHesap.sms_hesap_id;
            const $btn = $('#btnPaneleGonder').prop('disabled', true);
            $.post(ASAMA_ADRES, { action: 'panel_form', sms_hesap_id: id }, function(response) {
                if (response.oturum_kapali) {
                    panelOturumAc(id, () => { if (asamaHesap.sms_hesap_id === id) panelAc(); });
                    return;
                }
                if (!response.success) {
                    showToast(escapeHtml(response.message || 'Panel bilgileri okunamadı'), 'error');
                    return;
                }
                const v = panelVeri = response.data;
                v.hesapId = id;
                $('#panelBilgi').html(`<b>${escapeHtml(asamaHesap.firma_adi)}</b> · <code>${escapeHtml(v.kullanici_adi)}</code><br>` +
                    `<small>Paneldeki sözleşme: <b>${escapeHtml(v.durum_adi)}</b>. ` +
                    (v.kilitli ? 'Panelde kilitli, değiştirilemez.' : 'Kırmızı alanlar boş, evraklara bakıp doldurun. Burada yazdıklarınız yalnız panele gider, firma kartına işlenmez.') + '</small>' +
                    (!v.kilitli && v.yetkili_uyari ? `<div class="small text-warning-emphasis"><i class="bi bi-exclamation-triangle"></i> ${escapeHtml(v.yetkili_uyari)}</div>` : ''));
                $('.panel-alan').not('#panel_businessCity, #panel_businessTown').each(function() {
                    $(this).val(v.degerler[this.name]).trigger('change');
                });
                panelSecenek('businessCity', Object.keys(v.ilceler), v.degerler.businessCity);
                panelSecenek('businessTown', v.ilceler[v.degerler.businessCity] || [], v.degerler.businessTown);
                panelEksikGoster();
                $('#panelEvraklar').html(v.evraklar.length ? v.evraklar.map(e =>
                    `<div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="panel_belge_${e.firma_belge_id}" value="${e.firma_belge_id}" checked>` +
                    `<label class="form-check-label" for="panel_belge_${e.firma_belge_id}">${escapeHtml(e.belge_tipi_adi)} <small class="text-muted">${escapeHtml(e.firma_belge_dosya_adi)}</small></label></div>`
                ).join('') : '<div class="text-muted">Firmada yüklenebilecek evrak yok</div>');
                $('.panel-alan, .panel-islem, #panelEvraklar input').prop('disabled', v.kilitli);
                panelDugmeleri();
                $('#panelSozlesmeYok').toggleClass('d-none', v.kilitli || v.sozlesme_var);
                // İki pencere üst üste açılmaz
                $('#asamaModal').one('hidden.bs.modal', () => panelModal.show());
                asamaModal.hide();
            }, 'json').fail(() => showToast('Sunucu hatası oluştu', 'error'))
              .always(() => $btn.prop('disabled', false));
        }

        // İmzalı sözleşme olmadan onaya gönderilemez
        function panelDugmeleri() {
            $('#btnPanelEvrak').prop('disabled', panelVeri.kilitli || !panelVeri.evraklar.length);
            $('#btnPanelOnay').prop('disabled', panelVeri.kilitli || !panelVeri.sozlesme_var);
        }

        // ---- Konum Seç: panel, Adres Kodu alanında 10 haneli kod yerine koordinat da kabul eder ----
        // konumHedef: haritayı açan pencere ve doldurulacak alanlar (Panele Gönder veya Firma Düzenle)
        let konumModal, konumHedef = null, konumHarita = null, konumIsaret = null, konumPosta = '';

        $(function() {
            konumModal = new bootstrap.Modal(document.getElementById('konumModal'));
            $('#btnKonumSec').on('click', () => konumSecAc({
                pencere: '#panelModal', modal: panelModal, kod: '#panel_businessAddressCode', posta: '#panel_businessZipcode',
                adres: () => {
                    const al = alan => String($('#panel_' + alan).val() || '').trim();
                    return [(al('businessStreet') + ' ' + al('businessOutdoorNr')).trim(), al('businessNeighborhood'), al('businessTown'), al('businessCity')];
                }
            }));
            $('#konumModal').on('shown.bs.modal', konumAc).on('hidden.bs.modal', () => konumHedef.modal.show());
            $('#konumForm').on('submit', e => { e.preventDefault(); konumAra(); });
            $('#btnKonumKaydet').on('click', konumKaydet);
        });

        function konumSecAc(hedef) {
            konumHedef = hedef;
            // İki pencere üst üste açılmaz
            $(hedef.pencere).one('hidden.bs.modal', () => konumModal.show());
            hedef.modal.hide();
        }

        function konumAc() {
            if (!konumHarita) {
                konumHarita = L.map('konumHarita');
                L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                    maxZoom: 19, referrerPolicy: 'strict-origin-when-cross-origin',
                    attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>'
                }).addTo(konumHarita);
                konumHarita.on('click', e => konumIsaretle(e.latlng, false));
            }
            konumHarita.invalidateSize();
            if (konumIsaret) konumIsaret.remove();
            konumIsaret = null;
            konumPosta = '';
            $('#btnKonumKaydet').prop('disabled', true);
            $('#konumSonuclar').empty();
            $('#konumAdres').val(konumHedef.adres().filter(Boolean).join(', '));

            const kayitli = $(konumHedef.kod).val().trim().match(/^(\d{2}\.\d{6})  (\d{2}\.\d{6})$/);
            if (kayitli) {
                konumIsaretle([kayitli[1], kayitli[2]], true);
            } else {
                konumHarita.setView([39, 35], 5);
            }
        }

        function konumIsaretle(yer, ortala) {
            if (konumIsaret) {
                konumIsaret.setLatLng(yer);
            } else {
                konumIsaret = L.marker(yer, { draggable: true }).addTo(konumHarita);
            }
            if (ortala) konumHarita.setView(yer, 17);
            $('#btnKonumKaydet').prop('disabled', false);
        }

        function konumAra() {
            const adres = $('#konumAdres').val().trim();
            if (!adres) {
                showToast('Adres yazın', 'warning');
                return;
            }
            const $btn = $('#btnKonumAra').prop('disabled', true);
            $('#konumSonuclar').empty();
            $.getJSON('https://nominatim.openstreetmap.org/search', { format: 'jsonv2', addressdetails: 1, limit: 5, countrycodes: 'tr', 'accept-language': 'tr', q: adres }, sonuclar => {
                if (!sonuclar.length) {
                    showToast('Adres bulunamadı, kapı no veya mahalleyi silip tekrar arayın', 'warning');
                    return;
                }
                const sec = s => {
                    // Posta kodu yalnız sokak düzeyindeki sonuçtan alınır
                    konumPosta = s.place_rank >= 26 && /^\d{5}$/.test(s.address.postcode || '') ? s.address.postcode : '';
                    konumIsaretle([s.lat, s.lon], true);
                };
                $('#konumSonuclar').append(sonuclar.map(s => $('<button type="button" class="list-group-item list-group-item-action py-1 small">').text(s.display_name).on('click', () => sec(s))));
                sec(sonuclar[0]);
            }).fail(() => showToast('Harita servisine ulaşılamadı', 'error'))
              .always(() => $btn.prop('disabled', false));
        }

        function konumKaydet() {
            const yer = konumIsaret.getLatLng();
            const kod = yer.lat.toFixed(6) + '  ' + yer.lng.toFixed(6);
            if (!/^\d{2}\.\d{6}  \d{2}\.\d{6}$/.test(kod)) {
                showToast('Türkiye içinde bir konum seçin', 'warning');
                return;
            }
            $(konumHedef.kod).val(kod).trigger('change');
            if (konumPosta && !$(konumHedef.posta).val().trim()) {
                $(konumHedef.posta).val(konumPosta).trigger('change');
                showToast('Posta kodu haritadan önerildi, kontrol edin', 'info');
            }
            konumModal.hide();
        }
        // Ne gönderileceği gösterilir, onaylanırsa tek istek atılır
        function panelGonder(baslik, icerik, veri, bitince) {
            Swal.fire({
                title: baslik,
                html: `<div class="text-start"><div class="mb-2"><b>Hesap:</b> ${escapeHtml(panelVeri.kullanici_adi)}</div>${icerik}</div>`,
                icon: 'question', showCancelButton: true, confirmButtonText: 'Gönder', cancelButtonText: 'İptal'
            }).then(sonuc => {
                if (!sonuc.isConfirmed) return;
                const $btn = $('.panel-islem').prop('disabled', true);
                $.ajax({
                    url: ASAMA_ADRES, method: 'POST', dataType: 'json', data: veri,
                    success: data => {
                        if (data.oturum_kapali) {
                            // Panele bir şey yazılmadı; yazma işlemi kendiliğinden tekrarlanmaz
                            panelOturumAc(panelVeri.hesapId, () => showToast('Panele bağlanıldı, göndermek için düğmeye yeniden basın', 'success'));
                            return;
                        }
                        Swal.fire({ icon: data.success ? 'success' : 'error', text: data.message, confirmButtonText: 'Tamam' });
                        if (data.success && bitince) bitince();
                    },
                    error: () => Swal.fire({ icon: 'error', text: 'Yanıt alınamadı, tekrar göndermeden önce panele bakın', confirmButtonText: 'Tamam' }),
                    complete: () => {
                        $btn.prop('disabled', false);
                        panelDugmeleri();
                    }
                });
            });
        }

        function panelSozlesmeGonder() {
            panelEksikGoster();
            if ($('.panel-alan.is-invalid').length) {
                showToast('Kırmızı alanları doldurun', 'warning');
                return;
            }
            const degisen = $('.panel-alan').toArray().filter(x => $(x).val().trim() !== panelVeri.panelden[x.name]).map(x =>
                `<li>${escapeHtml($(x).closest('[class^="col-"]').find('.form-label').contents().first().text().trim())}: ` +
                `<s class="text-muted">${escapeHtml(panelVeri.panelden[x.name] || 'boş')}</s> → <b>${escapeHtml($(x).val().trim())}</b></li>`);
            panelGonder('Bilgiler panele yazılsın mı?',
                degisen.length ? `Panelde değişecek alanlar:<ul class="mb-0">${degisen.join('')}</ul>` : 'Değişen alan yok, kayıt aynı bilgilerle yenilenecek.',
                $('#panelForm').serialize() + '&action=panel_sozlesme&sms_hesap_id=' + panelVeri.hesapId,
                () => $('.panel-alan').each(function() { panelVeri.panelden[this.name] = $(this).val().trim(); }));
        }

        function panelEvrakGonder() {
            const secilen = $('#panelEvraklar input:checked').toArray();
            if (!secilen.length) {
                showToast('Yüklenecek evrak seçin', 'warning');
                return;
            }
            panelGonder('Evraklar panele yüklensin mi?',
                `<ul class="mb-2">${secilen.map(x => `<li>${$(x).next('label').html()}</li>`).join('')}</ul>Panelde aynı tipte evrak varsa yerine geçebilir.`,
                { action: 'panel_evrak', sms_hesap_id: panelVeri.hesapId, belge: secilen.map(x => x.value) });
        }

        function panelOnayaGonder() {
            panelGonder('Sözleşme onaya gönderilsin mi?',
                '<div class="text-danger">Gönderdikten sonra bilgiler ve evraklar panelde kilitlenir, geri alınamaz.</div>' +
                '<div class="mt-2">İmzalı sözleşme dahil tüm evrakların yüklendiğinden emin olun.</div>',
                { action: 'panel_onay', sms_hesap_id: panelVeri.hesapId },
                () => { panelModal.hide(); asamaYenile(); });
        }
        <?php endif; ?>

        // Liste hücresi: aşama, kimden beklendiği, kaç gündür beklediği ve hatırlatma
        function asamaHucre(h) {
            // Pasife alınma tarihi girilmiş firmada süreç takip edilmez
            if (h.iptal_tarihi) {
                return `<span class="d-none">999</span><span class="badge text-bg-secondary">İptal</span><br><small class="text-muted">${escapeHtml(h.iptal_tarihi)}</small>`;
            }
            // Gizli sıra no: kolon aşama sırasına göre dizilir, süreçte olmayanlar sonda
            let asama = '<span class="d-none">999</span><span class="text-muted">-</span>';
            if (h.sms_hesap_asama_adi) {
                const gun = Number(h.asama_gun || 0);
                asama = `<span class="d-none">${String(h.sms_hesap_asama_sira_no).padStart(3, '0')}</span>` +
                    `<span class="badge text-bg-${escapeHtml(h.sms_hesap_asama_renk)}">${escapeHtml(h.sms_hesap_asama_adi)}</span>` +
                    `<br><small class="text-muted">${h.sms_hesap_asama_kod === 'TAMAMLANDI' ? escapeHtml(h.asama_tarihi || '')
                        : escapeHtml(h.sms_hesap_asama_beklenen || '') + ' · ' + (gun > 0 ? gun + ' gündür' : 'bugün')}</small>` +
                    (h.hatirlatma ? `<br><small class="${Number(h.hatirlatma_geldi) ? 'text-danger fw-semibold' : 'text-muted'}"><i class="bi bi-bell"></i> ${escapeHtml(h.hatirlatma)}</small>` : '');
            }
            if (ASAMA_DUZENLE && !h.sms_hesap_asama_adi) {
                asama = `<span class="d-none">999</span><button type="button" class="btn btn-sm btn-outline-primary text-nowrap" onclick="asamaAc(${h.sms_hesap_id})"><i class="bi bi-signpost-split"></i> Süreci Başlat</button>`;
            } else if (ASAMA_DUZENLE) {
                asama = `<a href="#" class="text-decoration-none" onclick="asamaAc(${h.sms_hesap_id}); return false;" title="Aktivasyon aşamasını değiştir">${asama}</a>`;
            }
            return asama;
        }
    </script>
