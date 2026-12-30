<?php
/**
 * Form Helper
 * Form ekleme / düzenleme işlemleri (Form Yönetimi ve Formlarım sayfaları ortak kullanır)
 */

/**
 * Formu firma kapsamı kontrolüyle getirir
 *
 * @param array|null $firmaScopeIds null = sınırsız
 * @return array|null
 */
function formKapsamliGetir($db, $firmaScopeIds, $formId)
{
    $form = $db->fetchOne("SELECT * FROM dbo.Formlar WHERE form_id = ?", [(int)$formId]);
    if (!$form) {
        return null;
    }
    if ($firmaScopeIds !== null && !in_array((int)$form['firma_id'], $firmaScopeIds, true)) {
        return null;
    }
    return $form;
}

/**
 * Formu ve seçili alanlarını getirir (düzenleme modalı için)
 */
function formDetayGetir($db, $firmaScopeIds, $formId)
{
    $form = formKapsamliGetir($db, $firmaScopeIds, $formId);
    if (!$form) {
        return null;
    }
    $form['alanlar'] = $db->fetchAll("
        SELECT form_alan_id, form_alani_zorunlu
        FROM dbo.Form_Alanlari
        WHERE form_id = ? AND form_alani_durum = 1
    ", [$form['form_id']]) ?: [];
    return $form;
}

/**
 * Metinleri kopyalanabilecek formlar: firmanın kendi formları ve metninde unvan yer tutucusu olan
 * diğer formlar (yer tutucusuz metin, başka firmanın unvanını taşır). Aynı sektördekiler önce gelir.
 */
function formMetinKaynaklari($db, $firmaScopeIds, $firmaId, $haricFormId = 0)
{
    [$scopeSql, $scopeParams] = PageAuth::firmaScopeWhere($firmaScopeIds, 'f.firma_id');
    return $db->fetchAll("
        SELECT f.form_id, f.form_adi, fi.firma_adi, d.form_dil_adi,
               CASE WHEN f.firma_id = h.firma_id THEN 'firma'
                    WHEN fi.firma_sektor_id = h.firma_sektor_id THEN 'sektor'
                    ELSE 'diger' END AS grup
        FROM dbo.Formlar f
        JOIN dbo.Firmalar fi ON fi.firma_id = f.firma_id
        JOIN dbo.Firmalar h ON h.firma_id = ?
        LEFT JOIN dbo.tanim_FormDilleri d ON d.form_dil_id = f.form_dil_id
        WHERE $scopeSql AND f.form_id <> ?
          AND NULLIF(LTRIM(f.form_aydinlatma_metni), '') IS NOT NULL
          AND (f.firma_id = h.firma_id OR f.form_aydinlatma_metni LIKE '%{{firma_ticari_unvan}}%')
        ORDER BY CASE WHEN f.firma_id = h.firma_id THEN 0 WHEN fi.firma_sektor_id = h.firma_sektor_id THEN 1 ELSE 2 END,
                 fi.firma_adi, f.form_adi
    ", array_merge([(int)$firmaId], $scopeParams, [(int)$haricFormId])) ?: [];
}

/**
 * Kaynak formun metinleri ve (firma farklıysa) metinde kalan kaynak firma bilgileri
 *
 * @return array|null ['metinler' => [alan => metin], 'kalanlar' => ['Unvan', ...]]
 */
function formMetinleriGetir($db, $firmaScopeIds, $kaynakFormId, $firmaId)
{
    $form = formKapsamliGetir($db, $firmaScopeIds, $kaynakFormId);
    if (!$form) {
        return null;
    }
    $metinler = [];
    foreach (['form_aydinlatma_metni', 'form_acik_riza_metni', 'form_etk_metni', 'form_gps_metni', 'form_tesekkur_metni'] as $alan) {
        if (trim((string)$form[$alan]) !== '') {
            $metinler[$alan] = $form[$alan];
        }
    }

    $kalanlar = [];
    if ((int)$form['firma_id'] !== (int)$firmaId) {
        $sade = function ($metin) {
            return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtoupper(strtr((string)$metin, ['i' => 'İ', 'ı' => 'I']), 'UTF-8'));
        };
        $hepsi = $sade(implode(' ', $metinler));
        $firma = $db->fetchOne("
            SELECT firma_ticari_unvan, firma_adi, firma_adres, firma_vkn_tc, firma_telefon, firma_email, firma_kep_adresi, firma_internet_sitesi
            FROM dbo.Firmalar WHERE firma_id = ?
        ", [$form['firma_id']]) ?: [];
        $etiketler = [
            'firma_ticari_unvan' => 'Unvan', 'firma_adi' => 'Firma adı', 'firma_adres' => 'Adres', 'firma_vkn_tc' => 'Vergi / TC no',
            'firma_telefon' => 'Telefon', 'firma_email' => 'E-posta', 'firma_kep_adresi' => 'KEP adresi', 'firma_internet_sitesi' => 'İnternet sitesi',
        ];
        foreach ($etiketler as $alan => $etiket) {
            $deger = trim((string)($firma[$alan] ?? ''));
            if ($alan === 'firma_telefon') {
                $deger = substr(preg_replace('/\D/', '', $deger), -10);
            } elseif ($alan === 'firma_internet_sitesi') {
                $deger = preg_replace('#^(https?://)?(www\.)?|/+$#i', '', $deger);
            }
            $deger = $sade($deger);
            if (mb_strlen($deger) >= 6 && mb_strpos($hepsi, $deger) !== false) {
                $kalanlar[] = $etiket;
            }
        }
    }
    return ['metinler' => $metinler, 'kalanlar' => $kalanlar];
}

/**
 * Formu ekler veya günceller (form_id > 0 ise günceller)
 *
 * @param array      $permissions  can_add / can_edit
 * @param array|null $firmaScopeIds null = sınırsız
 * @param array      $post         $_POST verisi
 * @return array ['success' => bool, 'message' => string, 'form_id' => int]
 */
function formKaydet($db, array $user, array $permissions, $firmaScopeIds, array $post)
{
    $formId = (int)($post['form_id'] ?? 0);

    if ($formId > 0 && empty($permissions['can_edit'])) {
        return ['success' => false, 'message' => 'Düzenleme yetkiniz yok'];
    }
    if ($formId === 0 && empty($permissions['can_add'])) {
        return ['success' => false, 'message' => 'Ekleme yetkiniz yok'];
    }

    $firmaId = (int)($post['firma_id'] ?? 0);
    $formAdi = trim($post['form_adi'] ?? '');

    if ($firmaId <= 0 || ($firmaScopeIds !== null && !in_array($firmaId, $firmaScopeIds, true))) {
        return ['success' => false, 'message' => 'Geçerli bir firma seçin'];
    }
    if ($formAdi === '' || mb_strlen($formAdi) > 200) {
        return ['success' => false, 'message' => 'Form adı zorunludur (en fazla 200 karakter)'];
    }

    $mevcut = null;
    if ($formId > 0) {
        $mevcut = formKapsamliGetir($db, $firmaScopeIds, $formId);
        if (!$mevcut) {
            return ['success' => false, 'message' => 'Form bulunamadı veya erişim yetkiniz yok'];
        }
    }

    // Alan seçimleri: tanımlı alanlar üzerinden doğrulanır
    $tanimliAlanlar = $db->fetchAll("SELECT form_alan_id, form_alan_sabit FROM dbo.tanim_FormAlanlari WHERE form_alan_durum = 1") ?: [];
    $eklenenler = array_map('intval', (array)($post['alan_eklensin'] ?? []));
    $zorunlular = array_map('intval', (array)($post['alan_zorunlu'] ?? []));
    $secilenAlanlar = [];
    foreach ($tanimliAlanlar as $alan) {
        $alanId = (int)$alan['form_alan_id'];
        if ((int)$alan['form_alan_sabit'] === 1) {
            $secilenAlanlar[$alanId] = 1; // sabit alan her zaman eklenir ve zorunludur
        } elseif (in_array($alanId, $eklenenler, true)) {
            $secilenAlanlar[$alanId] = in_array($alanId, $zorunlular, true) ? 1 : 0;
        }
    }

    $dilId = (int)($post['form_dil_id'] ?? 0);
    $metin = function ($anahtar) use ($post) {
        $deger = trim($post[$anahtar] ?? '');
        return $deger === '' ? null : $deger;
    };

    $veri = [
        'firma_id'              => $firmaId,
        'form_adi'              => $formAdi,
        'form_dil_id'           => $dilId > 0 ? $dilId : null,
        'form_aydinlatma_metni' => $metin('form_aydinlatma_metni'),
        'form_acik_riza_metni'  => $metin('form_acik_riza_metni'),
        'form_etk_metni'        => $metin('form_etk_metni'),
        'form_etk_zorunlu'      => isset($post['form_etk_zorunlu']) ? 1 : 0,
        'form_gps_metni'        => $metin('form_gps_metni'),
        'form_gps_zorunlu'      => isset($post['form_gps_zorunlu']) ? 1 : 0,
        'form_tesekkur_metni'   => $metin('form_tesekkur_metni'),
        'form_sms_onay'         => isset($post['form_sms_onay']) ? 1 : 0,
        'form_durum'            => isset($post['form_durum']) ? 1 : 0,
    ];

    $simdi = date('Y-m-d H:i:s');
    $conn = $db->getConnection();
    sqlsrv_begin_transaction($conn);

    try {
        if ($formId > 0) {
            $veri['form_guncelleyen_kullanici_id'] = $user['kullanici_id'];
            $veri['form_guncelleme_tarihi'] = $simdi;
            $db->update('dbo.Formlar', $veri, ['form_id' => $formId]);
        } else {
            $veri['form_uniqid'] = bin2hex(random_bytes(8));
            $veri['form_olusturan_kullanici_id'] = $user['kullanici_id'];
            $veri['form_olusturma_tarihi'] = $simdi;
            $formId = (int)$db->insert('dbo.Formlar', $veri);
        }

        // Alanlar: listeden çıkanlar silinir, kalanlar güncellenir, yeniler eklenir
        $eskiAlanlar = $db->fetchAll("SELECT form_alan_id FROM dbo.Form_Alanlari WHERE form_id = ?", [$formId]) ?: [];
        $eskiIdler = array_map('intval', array_column($eskiAlanlar, 'form_alan_id'));

        foreach ($eskiIdler as $eskiId) {
            if (!isset($secilenAlanlar[$eskiId])) {
                $db->delete('dbo.Form_Alanlari', ['form_id' => $formId, 'form_alan_id' => $eskiId]);
            }
        }

        $sira = 0;
        foreach ($secilenAlanlar as $alanId => $zorunlu) {
            $sira++;
            if (in_array($alanId, $eskiIdler, true)) {
                $db->update('dbo.Form_Alanlari', [
                    'form_alani_zorunlu'                  => $zorunlu,
                    'form_alani_sira_no'                  => $sira,
                    'form_alani_durum'                    => 1,
                    'form_alani_guncelleyen_kullanici_id' => $user['kullanici_id'],
                    'form_alani_guncelleme_tarihi'        => $simdi,
                ], ['form_id' => $formId, 'form_alan_id' => $alanId]);
            } else {
                $db->insert('dbo.Form_Alanlari', [
                    'form_id'                           => $formId,
                    'form_alan_id'                      => $alanId,
                    'form_alani_zorunlu'                => $zorunlu,
                    'form_alani_sira_no'                => $sira,
                    'form_alani_olusturan_kullanici_id' => $user['kullanici_id'],
                    'form_alani_olusturma_tarihi'       => $simdi,
                ]);
            }
        }

        sqlsrv_commit($conn);
    } catch (Throwable $e) {
        sqlsrv_rollback($conn);
        throw $e;
    }

    return [
        'success' => true,
        'message' => $mevcut ? 'Form güncellendi' : 'Form oluşturuldu',
        'form_id' => $formId,
    ];
}
