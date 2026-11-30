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
