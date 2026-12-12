<?php
/**
 * Admin Panel - Kişisel Veri İşleme Envanteri
 *
 * Firma > Departman > Faaliyet > Kişisel veri satırları. Her satır; amaç, kişi grubu, hukuki sebep,
 * saklama süresi, alıcı ve yurt dışı aktarım bilgisini taşır (Excel A-L kolonları).
 */

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../includes/PageAuth.php';
require_once __DIR__ . '/../includes/KvkkServis.php';
requireAuth();

$user = Auth::user();
$db = Database::getInstance();

// Mevcut sayfanın bilgilerini al
$currentPagefile = basename($_SERVER['PHP_SELF']);
$pageinfo = $db->fetchOne("
    SELECT
        s.sayfalar_sayfa_adi,
        s.sayfalar_aciklama,
        m.menuler_menu_adi as menu_adi
    FROM Menu_Sayfalar s
    LEFT JOIN Menuler m ON s.sayfalar_menu_id = m.menuler_id
    WHERE s.sayfalar_sayfa_url LIKE ? AND s.sayfalar_durum = 1
", ['%' . $currentPagefile]);

$pageTitle = $pageinfo['sayfalar_sayfa_adi'] ?? 'Kişisel Veri Envanteri';
$pageDescription = $pageinfo['sayfalar_aciklama'] ?? '';
$menuAdi = $pageinfo['menu_adi'] ?? null;

// Sayfa yetkilerini kontrol et (onay işlemi düzenleme yetkisine bağlıdır)
$permissions = PageAuth::checkPagePermissions($user['kullanici_id'], $user['departman_id'], $currentPagefile);

if (!$permissions['has_access']) {
    PageAuth::accessDenied($permissions['error'] ?? 'Bu sayfaya erişim yetkiniz yok!');
}

$firmaScopeIds = PageAuth::firmaScopeIds($permissions, $user['firma_id'] ?? null);

$siteAyarlari = $db->fetchOne("SELECT TOP 1 site_ayarlari_site_title FROM dbo.tanim_site_ayarlari ORDER BY site_ayarlari_id DESC");
$siteTitle = $siteAyarlari['site_ayarlari_site_title'] ?? 'Örnek Yazılım Portal';

// AJAX işlemleri
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');

    $action = $_POST['action'] ?? '';

    try {
        switch ($action) {
            case 'list':
                echo json_encode(KvkkServis::envanterListele($db, $firmaScopeIds, $_POST));
                break;

            case 'excel':
                echo json_encode(KvkkServis::envanterDisaAktar($db, $firmaScopeIds, $_POST));
                break;

            case 'stats':
                echo json_encode(['success' => true, 'data' => KvkkServis::envanterIstatistik($db, $firmaScopeIds, $_POST)]);
                break;

            case 'tanimlar':
                [$scopeSql, $scopeParams] = PageAuth::firmaScopeWhere($firmaScopeIds, 'firma_id');
                $firmalar = $db->fetchAll("
                    SELECT firma_id, firma_adi FROM dbo.Firmalar
                    WHERE firma_durum = 1 AND $scopeSql
                    ORDER BY firma_adi
                ", $scopeParams);
                echo json_encode(['success' => true, 'data' => [
                    'firmalar'  => $firmalar,
                    'tanimlar'  => KvkkServis::envanterTanimlari($db),
                ]]);
                break;

            case 'firma_yapisi':
                echo json_encode(['success' => true, 'data' => KvkkServis::firmaYapisi($db, $firmaScopeIds, (int)($_POST['firma_id'] ?? 0))]);
                break;

            case 'get':
                $kayit = KvkkServis::envanterKayitGetir($db, $firmaScopeIds, (int)($_POST['id'] ?? 0));
                echo json_encode($kayit
                    ? ['success' => true, 'data' => $kayit]
                    : ['success' => false, 'message' => 'Kayıt bulunamadı!']);
                break;

            case 'save':
                echo json_encode(KvkkServis::envanterKayitKaydet($db, $firmaScopeIds, $permissions, $user['kullanici_id'], $_POST));
                break;

            case 'delete':
                echo json_encode(KvkkServis::envanterKayitSil($db, $firmaScopeIds, $permissions, $user['kullanici_id'], (int)($_POST['id'] ?? 0)));
                break;

            default:
                echo json_encode(['success' => false, 'message' => 'Geçersiz işlem!']);
        }
    } catch (Throwable $e) {
        error_log('kvkk-envanter: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Hata: ' . $e->getMessage()]);
    }
    exit;
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle) ?> - <?= htmlspecialchars($siteTitle) ?></title>

    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fontsource/source-sans-3@5.0.12/index.css" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.13.1/font/bootstrap-icons.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="/Admin/assets/css/adminlte.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    <link rel="stylesheet" href="/Admin/assets/css/custom.css">

    <style>
        #envanterTable td { vertical-align: top; font-size: 0.875rem; }
        #envanterTable .metin { min-width: 160px; max-width: 260px; white-space: normal; }
        .eksik { color: #adb5bd; font-style: italic; }
        .modal-bolum { font-size: 0.8rem; text-transform: uppercase; letter-spacing: .04em; color: #6c757d; border-bottom: 1px solid #dee2e6; padding-bottom: .25rem; margin: 1rem 0 .75rem; }
    </style>
</head>
<body class="layout-fixed sidebar-expand-lg sidebar-open bg-body-tertiary">
    <div class="app-wrapper">
        <?php include __DIR__ . '/../includes/header.php'; ?>
        <?php include __DIR__ . '/../includes/sidebar.php'; ?>

        <main class="app-main">
            <div class="app-content-header">
                <div class="container-fluid">
                    <div class="row">
                        <div class="col-sm-6">
                            <h3 class="mb-0"><?= htmlspecialchars($pageTitle) ?></h3>
                        </div>
                        <div class="col-sm-6">
                            <ol class="breadcrumb float-sm-end">
                                <?php if ($menuAdi): ?>
                                <li class="breadcrumb-item"><?= htmlspecialchars($menuAdi) ?></li>
                                <?php endif; ?>
                                <li class="breadcrumb-item active"><?= htmlspecialchars($pageTitle) ?></li>
                            </ol>
                        </div>
                    </div>
                </div>
            </div>

            <div class="app-content">
                <div class="container-fluid">
                    <!-- Info Boxes -->
                    <div class="row mb-3">
                        <div class="col-md-3">
                            <div class="info-box text-bg-primary">
                                <span class="info-box-icon"><i class="bi bi-table"></i></span>
                                <div class="info-box-content">
                                    <span class="info-box-text">Envanter Satırı</span>
                                    <span class="info-box-number" id="stat-toplam">0</span>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="info-box text-bg-danger">
                                <span class="info-box-icon"><i class="bi bi-heart-pulse"></i></span>
                                <div class="info-box-content">
                                    <span class="info-box-text">Özel Nitelikli Veri</span>
                                    <span class="info-box-number" id="stat-ozel">0</span>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="info-box text-bg-warning">
                                <span class="info-box-icon"><i class="bi bi-exclamation-diamond"></i></span>
                                <div class="info-box-content">
                                    <span class="info-box-text">Eksik Bilgili</span>
                                    <span class="info-box-number" id="stat-eksik">0</span>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="info-box text-bg-success">
                                <span class="info-box-icon"><i class="bi bi-patch-check"></i></span>
                                <div class="info-box-content">
                                    <span class="info-box-text">Onaylanan</span>
                                    <span class="info-box-number" id="stat-onayli">0</span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Filtre -->
                    <div class="card card-secondary card-outline mb-3">
                        <div class="card-header">
                            <h3 class="card-title"><i class="bi bi-funnel"></i> Filtrele</h3>
                            <div class="card-tools">
                                <button type="button" class="btn btn-tool" data-bs-toggle="collapse" data-bs-target="#filtrePanel" aria-expanded="true">
                                    <i class="bi bi-chevron-down"></i>
                                </button>
                            </div>
                        </div>
                        <div class="card-body collapse show" id="filtrePanel">
                            <form id="filtreForm">
                                <div class="row g-3">
                                    <div class="col-md-3">
                                        <label class="form-label">Firma</label>
                                        <select class="form-select select2-filter" id="f_firma" style="width: 100%;"><option value=""></option></select>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label">Departman</label>
                                        <select class="form-select select2-filter" id="f_departman" style="width: 100%;"><option value=""></option></select>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label">Veri Kategorisi</label>
                                        <select class="form-select select2-filter" id="f_kategori" style="width: 100%;"><option value=""></option></select>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label">Kişi Grubu</label>
                                        <select class="form-select select2-filter" id="f_kisi_grubu" style="width: 100%;"><option value=""></option></select>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label">Ara</label>
                                        <input type="text" class="form-control" id="f_search" placeholder="Departman, faaliyet, veri...">
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label">Kayıt Durumu</label>
                                        <select class="form-select select2-filter" id="f_durum" style="width: 100%;"><option value=""></option></select>
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label">Nitelik</label>
                                        <select class="form-select select2-filter" id="f_ozel" style="width: 100%;">
                                            <option value=""></option>
                                            <option value="0">Genel</option>
                                            <option value="1">Özel nitelikli</option>
                                        </select>
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label">Yurt Dışı Aktarım</label>
                                        <select class="form-select select2-filter" id="f_yurtdisi" style="width: 100%;">
                                            <option value=""></option>
                                            <option value="1">Var</option>
                                            <option value="0">Yok</option>
                                        </select>
                                    </div>
                                    <div class="col-md-3 d-flex align-items-end">
                                        <div class="form-check form-switch mb-2">
                                            <input class="form-check-input" type="checkbox" role="switch" id="f_eksik" value="1">
                                            <label class="form-check-label" for="f_eksik">Yalnız eksik bilgili satırlar</label>
                                        </div>
                                    </div>
                                </div>
                                <div class="mt-3 d-flex gap-2">
                                    <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-search"></i> Filtrele</button>
                                    <button type="button" class="btn btn-outline-secondary btn-sm" id="f_temizle"><i class="bi bi-x-circle"></i> Temizle</button>
                                </div>
                            </form>
                        </div>
                    </div>

                    <div class="card">
                        <div class="card-header">
                            <h3 class="card-title"><i class="bi bi-database-lock"></i> Envanter</h3>
                            <div class="card-tools">
                                <button type="button" class="btn btn-success btn-sm me-1" id="excelBtn" onclick="excelAktar()">
                                    <i class="bi bi-file-earmark-excel"></i> Excel
                                </button>
                                <?php if ($permissions['can_add']): ?>
                                <button type="button" class="btn btn-primary btn-sm" onclick="yeniKayit()">
                                    <i class="bi bi-plus-circle"></i> Yeni Satır
                                </button>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="card-body">
                            <table id="envanterTable" class="table table-bordered table-striped table-hover w-100">
                                <thead>
                                    <tr>
                                        <th>Firma</th>
                                        <th>Departman</th>
                                        <th>Faaliyet</th>
                                        <th>Kategori</th>
                                        <th>Kişisel Veri</th>
                                        <th>Amaç</th>
                                        <th>Kişi Grubu</th>
                                        <th>Hukuki Sebep</th>
                                        <th>Saklama</th>
                                        <th>Alıcı / Yurt Dışı</th>
                                        <th>Durum</th>
                                        <th>İşlemler</th>
                                    </tr>
                                </thead>
                                <tbody></tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </main>

        <?php include __DIR__ . '/../includes/footer.php'; ?>
    </div>

    <!-- Kayıt Modal -->
    <div class="modal fade" id="kayitModal" tabindex="-1" aria-labelledby="kayitModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-xl">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="kayitModalLabel">Yeni Envanter Satırı</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form id="kayitForm">
                    <div class="modal-body">
                        <input type="hidden" id="kvkk_kayit_id" name="kvkk_kayit_id" value="">

                        <div class="modal-bolum mt-0">Faaliyet</div>
                        <div class="row g-3">
                            <div class="col-md-4">
                                <label for="m_firma" class="form-label">Firma <span class="text-danger">*</span></label>
                                <select class="form-select" id="m_firma" style="width: 100%;" required><option value=""></option></select>
                            </div>
                            <div class="col-md-4">
                                <label for="m_departman" class="form-label">Departman <span class="text-danger">*</span></label>
                                <select class="form-select" id="m_departman" name="departman" style="width: 100%;" required><option value=""></option></select>
                                <small class="text-muted">Listede yoksa yazıp Enter ile ekleyin.</small>
                            </div>
                            <div class="col-md-4">
                                <label for="m_faaliyet" class="form-label">Faaliyet <span class="text-danger">*</span></label>
                                <select class="form-select" id="m_faaliyet" name="faaliyet[]" multiple style="width: 100%;" required></select>
                                <small class="text-muted">Birden fazla seçilebilir. Listede yoksa yazıp Enter ile ekleyin.</small>
                            </div>
                            <div class="col-md-12">
                                <label for="kvkk_faaliyet_surec_adi" class="form-label">Süreç / Kullanılan Sistem</label>
                                <input type="text" class="form-control" id="kvkk_faaliyet_surec_adi" name="kvkk_faaliyet_surec_adi" maxlength="300" placeholder="Örn. İşe alım süreci, ERP, kamera kayıt cihazı">
                            </div>
                        </div>

                        <div class="modal-bolum">Kişisel Veri</div>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label for="m_veri_turu" class="form-label">Kişisel Veri Türü <span class="text-danger">*</span></label>
                                <select class="form-select" id="m_veri_turu" name="veri_turu[]" multiple style="width: 100%;" required></select>
                                <small class="text-muted">Her faaliyet ve veri türü için ayrı envanter satırı oluşturulur.</small>
                                <div id="ozel_uyari" class="small text-danger mt-1" style="display:none;">
                                    <i class="bi bi-exclamation-triangle"></i> <span id="ozel_uyari_metin"></span>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <label for="m_amac" class="form-label">İşleme Amacı</label>
                                <select class="form-select" id="m_amac" name="isleme_amaci[]" multiple style="width: 100%;"></select>
                            </div>
                            <div class="col-md-6">
                                <label for="m_kisi_grubu" class="form-label">İlgili Kişi Grupları</label>
                                <select class="form-select" id="m_kisi_grubu" name="kisi_grubu[]" multiple style="width: 100%;"></select>
                            </div>
                            <div class="col-md-6">
                                <label for="m_hukuki_sebep" class="form-label">Hukuki Sebep (İşleme Şartı)</label>
                                <select class="form-select" id="m_hukuki_sebep" name="hukuki_sebep[]" multiple style="width: 100%;"></select>
                            </div>
                            <div class="col-md-12">
                                <label for="hukuki_gerekce" class="form-label">Hukuki Sebep Gerekçesi</label>
                                <textarea class="form-control" id="hukuki_gerekce" name="hukuki_gerekce" rows="2" maxlength="2000" placeholder="Hangi kanun maddesi veya sözleşme hükmü? (Örn. 4857 sayılı İş Kanunu m.75)"></textarea>
                            </div>
                        </div>

                        <div class="modal-bolum">Saklama ve İmha</div>
                        <div class="row g-3">
                            <div class="col-md-5">
                                <label for="kvkk_kayit_saklama_suresi" class="form-label">Saklama Süresi</label>
                                <input type="text" class="form-control" id="kvkk_kayit_saklama_suresi" name="kvkk_kayit_saklama_suresi" maxlength="300" placeholder="Örn. İş ilişkisinin sona ermesinden itibaren 10 yıl">
                            </div>
                            <div class="col-md-2">
                                <label for="kvkk_kayit_saklama_suresi_ay" class="form-label">Süre (ay)</label>
                                <input type="number" class="form-control" id="kvkk_kayit_saklama_suresi_ay" name="kvkk_kayit_saklama_suresi_ay" min="0" max="1200">
                            </div>
                            <div class="col-md-5">
                                <label for="kvkk_kayit_saklama_baslangic" class="form-label">Sürenin Başlangıcı</label>
                                <input type="text" class="form-control" id="kvkk_kayit_saklama_baslangic" name="kvkk_kayit_saklama_baslangic" maxlength="300" placeholder="Örn. İş akdinin sona ermesi">
                            </div>
                            <div class="col-md-12">
                                <label for="kvkk_kayit_saklama_dayanak" class="form-label">Saklama Süresinin Dayanağı</label>
                                <input type="text" class="form-control" id="kvkk_kayit_saklama_dayanak" name="kvkk_kayit_saklama_dayanak" maxlength="1000" placeholder="Örn. 6098 sayılı TBK m.146 genel zamanaşımı">
                            </div>
                            <div class="col-md-6">
                                <label for="m_imha" class="form-label">İmha Yöntemi</label>
                                <select class="form-select" id="m_imha" name="imha_yontemi[]" multiple style="width: 100%;"></select>
                            </div>
                            <div class="col-md-6">
                                <label for="kvkk_kayit_imha_sorumlu" class="form-label">İmha Sorumlusu</label>
                                <input type="text" class="form-control" id="kvkk_kayit_imha_sorumlu" name="kvkk_kayit_imha_sorumlu" maxlength="200">
                            </div>
                        </div>

                        <div class="modal-bolum">Aktarım</div>
                        <div class="row g-3">
                            <div class="col-md-12">
                                <label for="m_alici" class="form-label">Yurt İçi Alıcı Grupları</label>
                                <select class="form-select" id="m_alici" name="alici_grubu[]" multiple style="width: 100%;"></select>
                            </div>
                            <div class="col-md-12">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" role="switch" id="kvkk_kayit_yurtdisi" name="kvkk_kayit_yurtdisi" value="1">
                                    <label class="form-check-label" for="kvkk_kayit_yurtdisi">Yurt dışına aktarım var</label>
                                </div>
                            </div>
                            <div class="col-md-8 yurtdisi-alan" style="display:none;">
                                <label for="m_yurtdisi_alici" class="form-label">Yurt Dışı Alıcılar</label>
                                <select class="form-select" id="m_yurtdisi_alici" name="yurtdisi_alici[]" multiple style="width: 100%;"></select>
                            </div>
                            <div class="col-md-4 yurtdisi-alan" style="display:none;">
                                <label for="yurtdisi_ulke" class="form-label">Ülke</label>
                                <input type="text" class="form-control" id="yurtdisi_ulke" name="yurtdisi_ulke" maxlength="100" placeholder="Örn. ABD, İrlanda">
                            </div>
                        </div>

                        <div class="modal-bolum">Durum</div>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label for="m_durum" class="form-label">Kayıt Durumu</label>
                                <select class="form-select" id="m_durum" name="kvkk_kayit_durum_id" style="width: 100%;"></select>
                                <small class="text-muted">Onaya göndermek için amaç, kişi grubu, hukuki sebep ve saklama süresi dolu olmalıdır.</small>
                            </div>
                            <div class="col-md-6" id="onay_bilgi" style="display:none;">
                                <label class="form-label">Onay</label>
                                <div class="form-control-plaintext" id="onay_metni"></div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><i class="bi bi-x-circle"></i> İptal</button>
                        <button type="submit" class="btn btn-primary"><i class="bi bi-save"></i> Kaydet</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/@popperjs/core@2.11.8/dist/umd/popper.min.js" crossorigin="anonymous"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.7/dist/js/bootstrap.min.js" crossorigin="anonymous"></script>
    <script src="/Admin/assets/js/adminlte.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.all.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.18.5/xlsx.full.min.js"></script>
    <script src="/Admin/assets/js/custom.js"></script>

    <script>
        const permissions = {
            canAdd: <?= $permissions['can_add'] ? 'true' : 'false' ?>,
            canEdit: <?= $permissions['can_edit'] ? 'true' : 'false' ?>,
            canDelete: <?= $permissions['can_delete'] ? 'true' : 'false' ?>
        };

        let tablo, kayitModal;
        let T = {};            // envanter tanımları (tip => liste)
        let firmalar = [];
        let yapi = { departmanlar: [], faaliyetler: [] };   // modaldaki firmanın yapısı
        let filtre = {};
        let yukleniyor = false; // düzenleme formu doldurulurken change olaylarını sustur

        const DURUM_RENK = {
            taslak: 'secondary', bilgi_bekleniyor: 'info', hukuki_inceleme: 'primary',
            onay_bekliyor: 'warning', onaylandi: 'success', guncelleme_gerekli: 'danger', arsiv: 'dark'
        };

        function escapeHtml(text) {
            if (text === null || text === undefined) return '';
            return String(text)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');
        }

        function hucre(deger) {
            return deger ? escapeHtml(deger) : '<span class="eksik">Eksik</span>';
        }

        function sebepEtiketi(h) {
            return 'm.' + h.madde + '/' + h.fikra + (h.bent ? '-' + h.bent : '') + ' ' + h.adi;
        }

        // Tip listesinden <option> doldurur; ust_id'ye göre gruplama isteğe bağlı
        function doldur($sel, liste, gruplu, bosSecenek) {
            $sel.empty();
            if (bosSecenek) $sel.append(new Option('', ''));
            if (!gruplu) {
                liste.forEach(s => $sel.append(new Option(s.adi, s.id)));
                return;
            }
            const kategoriler = T.veri_kategorisi || [];
            kategoriler.forEach(k => {
                const altlar = liste.filter(s => s.ust_id == k.id);
                if (!altlar.length) return;
                const $g = $('<optgroup>').attr('label', k.adi + (k.ozel == 1 ? ' (özel nitelikli)' : ''));
                altlar.forEach(s => $g.append(new Option(s.adi, s.id)));
                $sel.append($g);
            });
        }

        $(document).ready(function() {
            kayitModal = new bootstrap.Modal(document.getElementById('kayitModal'));

            tablo = $('#envanterTable').DataTable({
                language: { url: '//cdn.datatables.net/plug-ins/1.13.6/i18n/tr.json' },
                serverSide: true,
                processing: true,
                scrollX: true,
                dom: 'lrtip',
                pageLength: 25,
                lengthMenu: [[10, 25, 50, 100], [10, 25, 50, 100]],
                order: [[0, 'asc']],
                ajax: {
                    url: '',
                    type: 'POST',
                    data: function(d) { return $.extend({}, d, { action: 'list' }, filtre); },
                    error: function() { showToast('Liste yüklenemedi', 'error'); }
                },
                columns: [
                    { data: 'firma_adi', render: d => escapeHtml(d) },
                    { data: 'departman', render: d => escapeHtml(d) },
                    { data: 'faaliyet', className: 'metin', render: (d, t, r) =>
                        escapeHtml(d) + (r.surec ? '<br><small class="text-muted">' + escapeHtml(r.surec) + '</small>' : '') },
                    { data: 'kategori', render: d => escapeHtml(d) },
                    { data: 'veri_turu', render: (d, t, r) =>
                        escapeHtml(d) + (r.ozel == 1 ? ' <span class="badge text-bg-danger">Özel</span>' : '') },
                    { data: 'amac', orderable: false, className: 'metin', render: d => hucre(d) },
                    { data: 'kisi_gruplari', orderable: false, className: 'metin', render: d => hucre(d) },
                    { data: 'hukuki_sebepler', orderable: false, className: 'metin', render: d => hucre(d) },
                    { data: 'saklama', orderable: false, className: 'metin', render: d => hucre(d) },
                    { data: 'alicilar', orderable: false, className: 'metin', render: (d, t, r) => {
                        let h = d ? escapeHtml(d) : '<span class="text-muted">-</span>';
                        if (r.yurtdisi == 1) {
                            h += '<br><span class="badge text-bg-warning"><i class="bi bi-globe"></i> Yurt dışı</span> '
                               + '<small>' + escapeHtml(r.yurtdisi_alicilar || '') + '</small>';
                        }
                        return h;
                    } },
                    { data: 'durum', render: (d, t, r) =>
                        d ? '<span class="badge text-bg-' + (DURUM_RENK[r.durum_kod] || 'secondary') + '">' + escapeHtml(d) + '</span>' : '' },
                    { data: 'kvkk_kayit_id', orderable: false, className: 'text-nowrap', render: id => {
                        let h = '';
                        if (permissions.canEdit) {
                            h += `<button class="btn btn-sm btn-warning me-1" onclick="duzenle(${id})" title="Düzenle"><i class="bi bi-pencil"></i></button>`;
                        }
                        if (permissions.canAdd) {
                            h += `<button class="btn btn-sm btn-info me-1" onclick="kopyala(${id})" title="Aynı faaliyete yeni veri"><i class="bi bi-copy"></i></button>`;
                        }
                        if (permissions.canDelete) {
                            h += `<button class="btn btn-sm btn-danger" onclick="sil(${id})" title="Sil"><i class="bi bi-trash"></i></button>`;
                        }
                        return h;
                    } }
                ]
            });

            $('.select2-filter').select2({ theme: 'bootstrap-5', width: '100%', placeholder: 'Tümü', allowClear: true });

            const modalS2 = { theme: 'bootstrap-5', width: '100%', placeholder: 'Seçiniz...', allowClear: true, dropdownParent: $('#kayitModal') };
            $('#m_firma, #m_durum').select2(modalS2);
            $('#m_veri_turu, #m_amac, #m_imha, #m_kisi_grubu, #m_hukuki_sebep, #m_alici, #m_yurtdisi_alici').select2($.extend({}, modalS2, { closeOnSelect: false }));
            // Departman ve faaliyet: listede olmayan değer yazılarak eklenebilir (y: öneki)
            const etiketli = $.extend({}, modalS2, {
                tags: true,
                createTag: p => {
                    const t = $.trim(p.term);
                    return t ? { id: 'y:' + t, text: t + ' (yeni)', newTag: true } : null;
                }
            });
            $('#m_departman').select2(etiketli);
            $('#m_faaliyet').select2($.extend({}, etiketli, { closeOnSelect: false }));

            // Filtre olayları
            $('#f_firma').on('change', function() { filtreDepartmanlari($(this).val()); });

            $('#filtreForm').on('submit', function(e) {
                e.preventDefault();
                filtre = {
                    firma_id: $('#f_firma').val(),
                    departman_id: $('#f_departman').val(),
                    kategori_id: $('#f_kategori').val(),
                    kisi_grubu_id: $('#f_kisi_grubu').val(),
                    durum_id: $('#f_durum').val(),
                    ozel: $('#f_ozel').val(),
                    yurtdisi: $('#f_yurtdisi').val(),
                    eksik: $('#f_eksik').is(':checked') ? 1 : '',
                    search: $('#f_search').val()
                };
                Object.keys(filtre).forEach(k => { if (filtre[k] === '' || filtre[k] === null) delete filtre[k]; });
                tablo.ajax.reload();
                loadStats();
                showToast('Filtre uygulandı', 'info');
            });
            $('#f_temizle').on('click', function() {
                $('#filtreForm')[0].reset();
                $('#filtreForm select').val('').trigger('change.select2');
                $('#f_departman').empty().append(new Option('', ''));
                filtre = {};
                tablo.ajax.reload();
                loadStats();
                showToast('Filtreler temizlendi', 'info');
            });

            // Modal olayları
            $('#m_firma').on('change', function() {
                if (yukleniyor) return;
                firmaYapisiYukle($(this).val(), function() { departmanlariDoldur(); faaliyetleriDoldur(); });
            });
            $('#m_departman').on('change', function() {
                if (!yukleniyor) faaliyetleriDoldur();
            });
            $('#m_faaliyet').on('change', function() {
                if (yukleniyor) return;
                // Süreç alanı boşsa seçilen ilk mevcut faaliyetin sürecinden doldurulur
                if ($('#kvkk_faaliyet_surec_adi').val()) return;
                const f = yapi.faaliyetler.find(x => ($(this).val() || []).includes('f:' + x.id));
                if (f) $('#kvkk_faaliyet_surec_adi').val(f.surec || '');
            });
            $('#m_veri_turu').on('change', function() { hukukiSebepleriDoldur(); });
            $('#kvkk_kayit_yurtdisi').on('change', function() { $('.yurtdisi-alan').toggle(this.checked); });

            $('#kayitForm').on('submit', function(e) { e.preventDefault(); kaydet(); });

            tanimlariYukle();
        });

        // Çoklu alanlar: her değer ayrı satır (kartezyen çarpım), diğer bilgiler tekrar eder
        const EXCEL_COKLU = ['isleme_amaci', 'kisi_grubu', 'hukuki_sebep', 'imha_yontemi', 'alici_grubu', 'yurtdisi_alici'];
        const EXCEL_MAX_SATIR = 200000;

        function excelAktar() {
            const btn = $('#excelBtn').prop('disabled', true);
            $.post('', $.extend({ action: 'excel' }, filtre), function(r) {
                if (!r.success) { showToast(r.message || 'Excel hazırlanamadı', 'error'); return; }
                if (!r.data.length) { showToast('Filtreye uyan satır yok', 'warning'); return; }

                const baslik = ['Firma', 'Departman', 'Süreç', 'Faaliyet', 'Veri Kategorisi', 'Kişisel Veri', 'Özel Nitelikli',
                    'İşleme Amacı', 'Kişi Grubu', 'Hukuki Sebep', 'Hukuki Gerekçe', 'Saklama Süresi', 'Saklama Dayanağı',
                    'İmha Yöntemi', 'İmha Sorumlusu', 'Alıcı Grubu', 'Yurt Dışı Aktarım', 'Yurt Dışı Alıcı', 'Durum'];
                const satirlar = [baslik];
                for (const k of r.data) {
                    // Boş liste tek boş değer sayılır, satır kaybolmasın
                    let kombinasyonlar = [{}];
                    for (const tip of EXCEL_COKLU) {
                        const degerler = k.iliskiler[tip].length ? k.iliskiler[tip] : [''];
                        const yeni = [];
                        for (const kom of kombinasyonlar) {
                            for (const d of degerler) yeni.push($.extend({}, kom, { [tip]: d }));
                        }
                        kombinasyonlar = yeni;
                    }
                    for (const c of kombinasyonlar) {
                        satirlar.push([k.firma, k.departman, k.surec || '', k.faaliyet, k.kategori || '', k.veri_turu || '',
                            k.ozel == 1 ? 'Evet' : 'Hayır', c.isleme_amaci, c.kisi_grubu, c.hukuki_sebep, k.hukuki_gerekce || '',
                            k.saklama || '', k.saklama_dayanak || '', c.imha_yontemi, k.imha_sorumlu || '', c.alici_grubu,
                            k.yurtdisi == 1 ? 'Evet' : 'Hayır', c.yurtdisi_alici, k.durum || '']);
                    }
                    if (satirlar.length > EXCEL_MAX_SATIR) {
                        showToast('Excel ' + EXCEL_MAX_SATIR.toLocaleString('tr-TR') + ' satırı aşıyor, filtreyi daraltın', 'error');
                        return;
                    }
                }

                const sayfa = XLSX.utils.aoa_to_sheet(satirlar);
                sayfa['!autofilter'] = { ref: XLSX.utils.encode_range({ s: { r: 0, c: 0 }, e: { r: satirlar.length - 1, c: baslik.length - 1 } }) };
                sayfa['!cols'] = baslik.map(b => ({ wch: Math.max(14, b.length + 2) }));
                const kitap = XLSX.utils.book_new();
                XLSX.utils.book_append_sheet(kitap, sayfa, 'Envanter');
                const t = new Date();
                const tarih = [String(t.getDate()).padStart(2, '0'), String(t.getMonth() + 1).padStart(2, '0'), t.getFullYear()].join('.');
                XLSX.writeFile(kitap, 'kvkk-envanter-' + tarih + '.xlsx');
                showToast((satirlar.length - 1).toLocaleString('tr-TR') + ' satır dışa aktarıldı', 'success');
            }, 'json')
                .fail(() => showToast('Excel hazırlanamadı', 'error'))
                .always(() => btn.prop('disabled', false));
        }

        function loadStats() {
            $.post('', { action: 'stats', firma_id: filtre.firma_id || '' }, function(r) {
                if (r.success) {
                    $('#stat-toplam').text(r.data.toplam);
                    $('#stat-ozel').text(r.data.ozel);
                    $('#stat-eksik').text(r.data.eksik);
                    $('#stat-onayli').text(r.data.onayli);
                }
            }, 'json');
        }

        function tanimlariYukle() {
            $.post('', { action: 'tanimlar' }, function(r) {
                if (!r.success) { showToast(r.message || 'Tanımlar yüklenemedi', 'error'); return; }
                T = r.data.tanimlar;
                firmalar = r.data.firmalar;

                firmalar.forEach(f => {
                    $('#f_firma').append(new Option(f.firma_adi, f.firma_id));
                    $('#m_firma').append(new Option(f.firma_adi, f.firma_id));
                });
                (T.veri_kategorisi || []).forEach(k => $('#f_kategori').append(new Option(k.adi + (k.ozel == 1 ? ' (özel)' : ''), k.id)));
                (T.kisi_grubu || []).forEach(k => $('#f_kisi_grubu').append(new Option(k.adi, k.id)));
                (T.kayit_durumu || []).forEach(k => $('#f_durum').append(new Option(k.adi, k.id)));

                doldur($('#m_veri_turu'), T.veri_turu || [], true, false);
                doldur($('#m_amac'), T.isleme_amaci || [], false, false);
                doldur($('#m_imha'), T.imha_yontemi || [], false, false);
                doldur($('#m_kisi_grubu'), T.kisi_grubu || [], false, false);
                doldur($('#m_alici'), T.alici_grubu || [], false, false);
                doldur($('#m_yurtdisi_alici'), T.alici_grubu || [], false, false);
                doldur($('#m_durum'), T.kayit_durumu || [], false, false);

                // Tek firmalı kullanıcıda filtre hazır gelir
                if (firmalar.length === 1) {
                    $('#f_firma').val(firmalar[0].firma_id).trigger('change');
                    filtre.firma_id = firmalar[0].firma_id;
                    tablo.ajax.reload();
                }
                loadStats();
            }, 'json').fail(() => showToast('Tanımlar yüklenemedi', 'error'));
        }

        function filtreDepartmanlari(firmaId) {
            const $d = $('#f_departman');
            $d.empty().append(new Option('', ''));
            if (!firmaId) { $d.trigger('change.select2'); return; }
            $.post('', { action: 'firma_yapisi', firma_id: firmaId }, function(r) {
                if (r.success) r.data.departmanlar.forEach(d => $d.append(new Option(d.adi, d.id)));
                $d.trigger('change.select2');
            }, 'json');
        }

        function firmaYapisiYukle(firmaId, callback) {
            yapi = { departmanlar: [], faaliyetler: [] };
            if (!firmaId) { if (callback) callback(); return; }
            $.post('', { action: 'firma_yapisi', firma_id: firmaId }, function(r) {
                if (r.success) yapi = r.data;
                if (callback) callback();
            }, 'json').fail(() => showToast('Firma departmanları yüklenemedi', 'error'));
        }

        // Firmanın departmanları + tanımlardaki öneriler (firmada zaten olanlar hariç)
        function departmanlariDoldur(secili) {
            const $d = $('#m_departman').empty().append(new Option('', ''));
            const kullanilan = yapi.departmanlar.map(d => d.secenek_id).filter(Boolean).map(String);
            const adlar = yapi.departmanlar.map(d => d.adi.toLocaleLowerCase('tr'));

            if (yapi.departmanlar.length) {
                const $g = $('<optgroup>').attr('label', 'Firmanın departmanları');
                yapi.departmanlar.forEach(d => $g.append(new Option(d.adi, 'd:' + d.id)));
                $d.append($g);
            }
            const oneriler = (T.departman || []).filter(s => !kullanilan.includes(String(s.id)) && !adlar.includes(s.adi.toLocaleLowerCase('tr')));
            if (oneriler.length) {
                const $g = $('<optgroup>').attr('label', 'Öneriler');
                oneriler.forEach(s => $g.append(new Option(s.adi + (s.sektor ? ' (' + s.sektor + ')' : ''), 's:' + s.id)));
                $d.append($g);
            }
            $d.val(secili || '').trigger('change.select2');
        }

        // Seçili departmanın faaliyetleri + o departmanın faaliyet önerileri
        function faaliyetleriDoldur(secili) {
            const $f = $('#m_faaliyet').empty();
            const dep = $('#m_departman').val() || '';
            let depSecenekId = null;
            let firmaFaaliyetleri = [];

            if (dep.startsWith('d:')) {
                const d = yapi.departmanlar.find(x => 'd:' + x.id === dep);
                depSecenekId = d ? d.secenek_id : null;
                firmaFaaliyetleri = yapi.faaliyetler.filter(x => 'd:' + x.departman_id === dep);
            } else if (dep.startsWith('s:')) {
                depSecenekId = dep.substring(2);
            }

            if (firmaFaaliyetleri.length) {
                const $g = $('<optgroup>').attr('label', 'Departmanın faaliyetleri');
                firmaFaaliyetleri.forEach(x => $g.append(new Option(x.adi, 'f:' + x.id)));
                $f.append($g);
            }
            const adlar = firmaFaaliyetleri.map(x => x.adi.toLocaleLowerCase('tr'));
            const oneriler = (T.faaliyet || []).filter(s =>
                (depSecenekId ? s.ust_id == depSecenekId : true) && !adlar.includes(s.adi.toLocaleLowerCase('tr')));
            if (dep && oneriler.length) {
                const $g = $('<optgroup>').attr('label', 'Öneriler');
                oneriler.forEach(s => $g.append(new Option(s.adi, 's:' + s.id)));
                $f.append($g);
            }
            $f.val(secili || []).trigger('change.select2');
        }

        // Özel nitelikli veride m.6, genel veride m.5 şartları listelenir; ikisi aynı kayıtta karışamaz
        function hukukiSebepleriDoldur(seciliIdler) {
            const secili = ($('#m_veri_turu').val() || []).map(String);
            const vtler = (T.veri_turu || []).filter(s => secili.includes(String(s.id)));
            const ozel = vtler.length > 0 && vtler.every(s => s.ozel == 1);
            const karisik = vtler.some(s => s.ozel == 1) && !ozel;
            $('#ozel_uyari_metin').text(karisik
                ? 'Özel nitelikli ve genel nitelikli veri türleri ayrı ayrı kaydedilmelidir.'
                : 'Özel nitelikli veri: yalnız KVKK m.6 işleme şartları seçilebilir.');
            $('#ozel_uyari').toggle(ozel || karisik);

            const $h = $('#m_hukuki_sebep');
            const onceki = seciliIdler || ($h.val() || []);
            $h.empty();
            if (vtler.length && !karisik) {
                (T.hukuki_sebep || []).filter(h => h.madde === (ozel ? '6' : '5')).forEach(h => {
                    const o = new Option(sebepEtiketi(h), h.id);
                    o.title = h.aciklama || '';
                    $h.append(o);
                });
            }
            $h.val(onceki.map(String).filter(id => $h.find('option[value="' + id + '"]').length)).trigger('change.select2');
        }

        function formuSifirla() {
            $('#kayitForm')[0].reset();
            $('#kvkk_kayit_id').val('');
            $('#kayitModal select').val(null).trigger('change.select2');
            $('#m_hukuki_sebep').empty().trigger('change.select2');
            $('#ozel_uyari, .yurtdisi-alan, #onay_bilgi').hide();
            const taslak = (T.kayit_durumu || []).find(s => s.kod === 'taslak');
            $('#m_durum').val(taslak ? taslak.id : null).trigger('change.select2');
            $('#m_firma').prop('disabled', false);
        }

        function yeniKayit() {
            formuSifirla();
            $('#kayitModalLabel').text('Yeni Envanter Satırı');
            const firmaId = $('#f_firma').val() || (firmalar.length === 1 ? firmalar[0].firma_id : '');
            $('#m_firma').val(firmaId).trigger('change.select2');
            firmaYapisiYukle(firmaId, function() {
                departmanlariDoldur();
                faaliyetleriDoldur();
                kayitModal.show();
            });
        }

        // Düzenleme ve kopyalama ortak: kopyada ID ve veri türü boşaltılır
        function formuDoldur(id, kopya) {
            $.post('', { action: 'get', id: id }, function(r) {
                if (!r.success) { showToast(r.message, 'error'); return; }
                const k = r.data;
                formuSifirla();
                yukleniyor = true;

                $('#kayitModalLabel').text(kopya ? 'Aynı Faaliyete Yeni Veri' : 'Envanter Satırını Düzenle');
                $('#kvkk_kayit_id').val(kopya ? '' : k.kvkk_kayit_id);
                $('#m_firma').val(k.firma_id).trigger('change.select2').prop('disabled', !kopya);

                firmaYapisiYukle(k.firma_id, function() {
                    departmanlariDoldur('d:' + k.departman_id);
                    faaliyetleriDoldur(['f:' + k.kvkk_kayit_faaliyet_id]);
                    $('#kvkk_faaliyet_surec_adi').val(k.surec_adi || '');

                    $('#m_veri_turu').val(kopya ? [] : [String(k.kvkk_kayit_veri_turu_id)]).trigger('change.select2');
                    $('#m_amac').val(k.iliskiler.isleme_amaci.map(String)).trigger('change.select2');
                    $('#m_kisi_grubu').val(k.iliskiler.kisi_grubu.map(String)).trigger('change.select2');
                    hukukiSebepleriDoldur(kopya ? [] : k.iliskiler.hukuki_sebep);
                    $('#hukuki_gerekce').val(kopya ? '' : (k.hukuki_gerekce || ''));

                    $('#kvkk_kayit_saklama_suresi').val(k.kvkk_kayit_saklama_suresi || '');
                    $('#kvkk_kayit_saklama_suresi_ay').val(k.kvkk_kayit_saklama_suresi_ay ?? '');
                    $('#kvkk_kayit_saklama_baslangic').val(k.kvkk_kayit_saklama_baslangic || '');
                    $('#kvkk_kayit_saklama_dayanak').val(k.kvkk_kayit_saklama_dayanak || '');
                    $('#m_imha').val(k.iliskiler.imha_yontemi.map(String)).trigger('change.select2');
                    $('#kvkk_kayit_imha_sorumlu').val(k.kvkk_kayit_imha_sorumlu || '');

                    $('#m_alici').val(k.iliskiler.alici_grubu.map(String)).trigger('change.select2');
                    $('#kvkk_kayit_yurtdisi').prop('checked', k.kvkk_kayit_yurtdisi == 1);
                    $('.yurtdisi-alan').toggle(k.kvkk_kayit_yurtdisi == 1);
                    $('#m_yurtdisi_alici').val(k.iliskiler.yurtdisi_alici.map(String)).trigger('change.select2');
                    $('#yurtdisi_ulke').val(k.yurtdisi_ulke || '');

                    if (!kopya) {
                        $('#m_durum').val(k.kvkk_kayit_durum_id).trigger('change.select2');
                        if (k.kvkk_kayit_onay_tarihi) {
                            $('#onay_metni').text(k.kvkk_kayit_onay_tarihi.substring(0, 16).replace(/(\d{4})-(\d{2})-(\d{2})/, '$3.$2.$1'));
                            $('#onay_bilgi').show();
                        }
                    }

                    yukleniyor = false;
                    kayitModal.show();
                });
            }, 'json').fail(() => showToast('Kayıt yüklenemedi', 'error'));
        }

        function duzenle(id) { formuDoldur(id, false); }
        function kopyala(id) { formuDoldur(id, true); }

        function kaydet() {
            // Firma düzenlemede kilitli: disabled alan gönderilmediği için açıkça eklenir
            const veri = $('#kayitForm').serializeArray();
            veri.push({ name: 'action', value: 'save' });
            veri.push({ name: 'firma_id', value: $('#m_firma').val() || '' });

            $.ajax({
                url: '',
                type: 'POST',
                data: $.param(veri),
                dataType: 'json',
                success: function(r) {
                    if (r.success) {
                        showToast(r.message, 'success');
                        kayitModal.hide();
                        tablo.ajax.reload(null, false);
                        loadStats();
                        if ($('#f_firma').val()) filtreDepartmanlari($('#f_firma').val());
                    } else {
                        showToast(r.message, 'error');
                    }
                },
                error: function() { showToast('Kayıt sırasında hata oluştu', 'error'); }
            });
        }

        function sil(id) {
            confirmAction('Bu envanter satırını silmek istediğinize emin misiniz?', 'Satır listeden kaldırılır.', function() {
                $.post('', { action: 'delete', id: id }, function(r) {
                    if (r.success) {
                        showSuccess('Silindi!', r.message);
                        tablo.ajax.reload(null, false);
                        loadStats();
                    } else {
                        showError('Hata!', r.message);
                    }
                }, 'json').fail(() => showError('Bağlantı Hatası!', 'Sunucuya ulaşılamıyor.'));
            });
        }
    </script>
</body>
</html>
