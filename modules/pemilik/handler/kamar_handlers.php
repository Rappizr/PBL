<?php
require_once __DIR__ . '/../../../config/supabase_storage.php';

/** @var PDO $pdo */
$current_page = $current_page ?? ($_GET['page'] ?? 'manajemen_kamar');
$error_simpan = $error_simpan ?? '';

// Helper internal untuk menyegarkan Materialized View okupansi & v_manajemen_kamar (jika bertipe matview)
$refreshOkupansiView = function () use ($pdo) {
    try {
        $pdo->exec("CALL sp_refresh_okupansi()");
    } catch (PDOException $e) {
    }
    try {
        $pdo->exec("REFRESH MATERIALIZED VIEW v_manajemen_kamar");
    } catch (PDOException $e) {
    }
};

// 1. HANDLER: TAMBAH / UPDATE SKEMA SEWA DINAMIS
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['simpan_skema_baru'])) {
    $id_skema     = (int) ($_POST['id_skema'] ?? 0);
    $nama_skema   = trim($_POST['nama_skema'] ?? '');
    $tipe_periode = trim($_POST['tipe_periode'] ?? 'bulan');
    $durasi_nilai = (int) ($_POST['durasi_nilai'] ?? 1);

    $harga_raw    = trim($_POST['nominal'] ?? ($_POST['harga_default'] ?? '0'));
    $harga_bersih = str_replace('.', '', $harga_raw);
    $nominal      = (float) $harga_bersih;

    if ($nama_skema !== '' && $durasi_nilai > 0) {
        try {
            if ($id_skema > 0) {
                $stmt = $pdo->prepare("
                    UPDATE skema_sewa 
                    SET nama_skema = :nama, 
                        tipe_periode = :tipe, 
                        durasi_nilai = :durasi, 
                        nominal = :nominal
                    WHERE id = :id
                ");
                $stmt->execute([
                    ':nama'    => $nama_skema,
                    ':tipe'    => $tipe_periode,
                    ':durasi'  => $durasi_nilai,
                    ':nominal' => $nominal,
                    ':id'      => $id_skema
                ]);
                $_SESSION['pesan_sukses'] = "Skema sewa '{$nama_skema}' berhasil diperbarui!";
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO skema_sewa (nama_skema, tipe_periode, durasi_nilai, nominal)
                    VALUES (:nama, :tipe, :durasi, :nominal)
                    ON CONFLICT (nama_skema) DO UPDATE 
                    SET tipe_periode = EXCLUDED.tipe_periode, 
                        durasi_nilai = EXCLUDED.durasi_nilai, 
                        nominal = EXCLUDED.nominal
                ");
                $stmt->execute([
                    ':nama'    => $nama_skema,
                    ':tipe'    => $tipe_periode,
                    ':durasi'  => $durasi_nilai,
                    ':nominal' => $nominal
                ]);
                $_SESSION['pesan_sukses'] = "Skema sewa '{$nama_skema}' berhasil ditambahkan!";
            }

            $refreshOkupansiView();
            header("Location: /?page=" . urlencode($current_page) . "&modal=kelola_skema");
            exit;
        } catch (PDOException $e) {
            $error_simpan = "Gagal memproses skema sewa: " . $e->getMessage();
        }
    } else {
        $error_simpan = "Nama skema dan durasi wajib diisi.";
    }
}

// 2. HANDLER: HAPUS SKEMA SEWA
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hapus_skema_item'])) {
    $id_skema = (int) ($_POST['id_skema'] ?? 0);
    if ($id_skema > 0) {
        try {
            $stmt = $pdo->prepare("DELETE FROM skema_sewa WHERE id = :id");
            $stmt->execute([':id' => $id_skema]);
            $_SESSION['pesan_sukses'] = "Skema sewa berhasil dihapus!";

            header("Location: /?page=" . urlencode($current_page) . "&modal=kelola_skema");
            exit;
        } catch (PDOException $e) {
            $error_simpan = "Gagal menghapus skema: " . $e->getMessage();
        }
    }
}

// 3. HANDLER: TAMBAH KAMAR (menggunakan Stored Procedure sp_tambah_kamar)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['simpan_kamar'])) {
    $no_kamar = preg_replace('/[^0-9]/', '', trim($_POST['no_kamar'] ?? ''));

    if ($no_kamar !== '') {
        try {
            $stmt = $pdo->prepare("CALL sp_tambah_kamar(:no_kamar, 'kosong')");
            $stmt->execute([':no_kamar' => $no_kamar]);

            $refreshOkupansiView();

            $_SESSION['pesan_sukses'] = "Kamar {$no_kamar} berhasil ditambahkan!";
            header("Location: /?page=" . urlencode($current_page));
            exit;
        } catch (PDOException $e) {
            $msg = $e->getMessage();
            if (stripos($msg, 'sudah terdaftar') !== false) {
                $_SESSION['error_simpan'] = "Nomor kamar {$no_kamar} sudah terdaftar!";
            } else {
                $_SESSION['error_simpan'] = "Gagal menambah kamar: " . $msg;
            }
            header("Location: /?page=" . urlencode($current_page));
            exit;
        }
    } else {
        $error_simpan = "Nomor kamar wajib diisi angka.";
    }
}

// 4. HANDLER: TAMBAH PENGHUNI
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['simpan_penghuni'])) {
    $isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

    $nama_raw     = trim($_POST['nama'] ?? '');
    $nama_clean   = preg_replace('/[^a-zA-Z\s\'\.]/', '', $nama_raw);
    $nama         = ucwords(strtolower($nama_clean));

    $kamar_nomor  = trim($_POST['kamar_nomor'] ?? '');
    $no_wa        = preg_replace('/[^0-9]/', '', trim($_POST['no_wa'] ?? ''));
    $email        = trim($_POST['email'] ?? '');
    $kontak_wali  = preg_replace('/[^0-9]/', '', trim($_POST['kontak_wali'] ?? ''));
    $pin          = preg_replace('/[^0-9]/', '', trim($_POST['pin'] ?? '123456'));
    $is_ketua_kos = (isset($_POST['is_ketua_kos']) && $_POST['is_ketua_kos'] === '1') ? 'true' : 'false';
    $skema_id     = (int) ($_POST['skema_id'] ?? 0);
    $tgl_mulai    = $_POST['tgl_mulai'] ?? date('Y-m-d');

    $responseError = function($pesan) use ($isAjax, $current_page) {
        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['status' => 'error', 'message' => $pesan]);
            exit;
        }
        $_SESSION['error_simpan'] = $pesan;
        header("Location: /?page=" . urlencode($current_page) . "&modal=tambah_penghuni");
        exit;
    };

    if (empty($nama)) $responseError("Nama lengkap wajib diisi.");
    if (empty($kamar_nomor)) $responseError("Nomor kamar wajib dipilih.");
    if (strlen($no_wa) < 10 || strlen($no_wa) > 15 || !str_starts_with($no_wa, '08')) $responseError("Nomor WA tidak valid.");

    $kontak_wali_val = null;
    if ($kontak_wali !== '') {
        if (strlen($kontak_wali) < 10 || strlen($kontak_wali) > 15 || !str_starts_with($kontak_wali, '08')) {
            $responseError("Nomor Wali tidak valid (harus diawali 08 dan 10-15 digit).");
        }
        $kontak_wali_val = $kontak_wali;
    }

    if (strlen($pin) !== 6) $responseError("PIN Akun harus 6 digit angka.");

    $maxBytesKtp = 2 * 1024 * 1024; // 2 MB
    $uploadErr   = $_FILES['foto_ktp']['error'] ?? UPLOAD_ERR_NO_FILE;
    if (empty($_FILES['foto_ktp']['name']) || $uploadErr !== UPLOAD_ERR_OK) {
        if ($uploadErr === UPLOAD_ERR_INI_SIZE || $uploadErr === UPLOAD_ERR_FORM_SIZE) {
            $responseError("Ukuran Foto KTP ditolak karena melebihi batas maksimal 2 MB.");
        }
        $responseError("Foto KTP wajib diunggah!");
    }

    if (($_FILES['foto_ktp']['size'] ?? 0) > $maxBytesKtp) {
        $responseError("Ukuran Foto KTP ditolak karena melebihi batas maksimal 2 MB.");
    }

    $ext_ktp = strtolower(pathinfo($_FILES['foto_ktp']['name'], PATHINFO_EXTENSION));
    if (!in_array($ext_ktp, ['jpg', 'jpeg', 'png', 'webp'], true)) {
        $responseError("Format Foto KTP harus berupa gambar (JPG, PNG, atau WEBP).");
    }

    if ($is_ketua_kos === 'true') {
        $stmtCek = $pdo->query("SELECT nama FROM penghuni WHERE is_ketua_kos = true AND LOWER(TRIM(COALESCE(status_akun, 'aktif'))) IN ('aktif', 'freeze') LIMIT 1");
        $ketuaAda = $stmtCek ? $stmtCek->fetch(PDO::FETCH_ASSOC) : null;
        if ($ketuaAda) {
            $responseError("Gagal! Sudah ada Ketua Kost aktif ({$ketuaAda['nama']}). Pergantian Ketua Kost hanya bisa dilakukan melalui Edit Penghuni.");
        }
    }

    $email_val = ($email === '') ? null : strtolower($email);

    if ($email_val !== null) {
        $stmtCekEmail = $pdo->prepare("SELECT id FROM penghuni WHERE LOWER(email) = LOWER(:email) AND LOWER(TRIM(COALESCE(status_akun, 'aktif'))) IN ('aktif', 'freeze') LIMIT 1");
        $stmtCekEmail->execute([':email' => $email_val]);
        if ($stmtCekEmail->fetch()) {
            $responseError("Email '{$email_val}' sudah terdaftar pada penghuni lain.");
        }
    }

    $stmtSkema = $pdo->prepare("SELECT * FROM skema_sewa WHERE id = :id LIMIT 1");
    $stmtSkema->execute([':id' => $skema_id]);
    $skema_pilih = $stmtSkema->fetch(PDO::FETCH_ASSOC);

    if (!$skema_pilih) {
        $stmtSkemaDefault = $pdo->query("SELECT * FROM skema_sewa ORDER BY id ASC LIMIT 1");
        $skema_pilih = $stmtSkemaDefault ? $stmtSkemaDefault->fetch(PDO::FETCH_ASSOC) : null;
        $skema_id = $skema_pilih ? (int)$skema_pilih['id'] : 0;
    }

    $tipe_periode = $skema_pilih['tipe_periode'] ?? 'bulan';
    $durasi_nilai = (int) ($skema_pilih['durasi_nilai'] ?? 1);

    if ($tipe_periode === 'hari') {
        $tgl_selesai = date('Y-m-d', strtotime("+{$durasi_nilai} days", strtotime($tgl_mulai)));
    } else {
        $tgl_selesai = date('Y-m-d', strtotime("+{$durasi_nilai} months", strtotime($tgl_mulai)));
    }

    // Upload langsung ke Supabase Storage bucket 'ktp' (ditolak jika > 2 MB)
    $nama_foto = uploadKeSupabase($_FILES['foto_ktp'], 'ktp');
    if ($nama_foto === false) {
        $responseError("Gagal mengunggah Foto KTP. Pastikan format JPG/PNG/WEBP dan ukuran maksimal 2 MB.");
    }

    try {
        $pdo->beginTransaction();

        $stmtKamar = $pdo->prepare("SELECT id FROM kamar WHERE no_kamar = :no LIMIT 1 FOR UPDATE");
        $stmtKamar->execute([':no' => $kamar_nomor]);
        $kamar = $stmtKamar->fetch(PDO::FETCH_ASSOC);

        if (!$kamar) throw new Exception("Kamar nomor {$kamar_nomor} tidak ditemukan.");

        $stmtP = $pdo->prepare("
            INSERT INTO penghuni (nama, no_wa, email, kontak_wali, foto_ktp, pin, status_akun, is_ketua_kos)
            VALUES (:nama, :no_wa, :email, :kontak_wali, :foto_ktp, :pin, 'aktif', {$is_ketua_kos})
            RETURNING id
        ");
        $stmtP->execute([
            ':nama'        => $nama,
            ':no_wa'       => $no_wa,
            ':email'       => $email_val,
            ':kontak_wali' => $kontak_wali_val,
            ':foto_ktp'    => $nama_foto,
            ':pin'         => $pin
        ]);
        $penghuni_id = $stmtP->fetchColumn();

        $stmtPK = $pdo->prepare("
            INSERT INTO penghuni_kamar (kamar_id, penghuni_id, tanggal_masuk, tanggal_selesai, skema_id)
            VALUES (:kamar_id, :penghuni_id, :tgl_masuk, :tgl_selesai, :skema_id)
            RETURNING id
        ");
        $stmtPK->execute([
            ':kamar_id'    => $kamar['id'],
            ':penghuni_id' => $penghuni_id,
            ':tgl_masuk'   => $tgl_mulai,
            ':tgl_selesai' => $tgl_selesai,
            ':skema_id'    => $skema_id
        ]);
        $penghuni_kamar_id = $stmtPK->fetchColumn();

        $tgl_jatuh_tempo = date('Y-m-d', strtotime('+7 days', strtotime($tgl_mulai)));
        $stmtTagihanSewa = $pdo->prepare("
            INSERT INTO tagihan (penghuni_kamar_id, kategori_iuran_id, skema_id, tanggal_awal_tagihan, tanggal_jatuh_tempo, status_tagihan)
            VALUES (:pk_id, NULL, :skema_id, :tgl_awal, :tgl_tempo, 'belum_bayar')
        ");
        $stmtTagihanSewa->execute([
            ':pk_id'     => $penghuni_kamar_id,
            ':skema_id'  => ($skema_id > 0 ? $skema_id : null),
            ':tgl_awal'  => $tgl_mulai,
            ':tgl_tempo' => $tgl_jatuh_tempo
        ]);

        $stmtIuran = $pdo->query("SELECT id, tanggal_mulai, tanggal_selesai FROM kategori_iuran ORDER BY id ASC LIMIT 1");
        $masterIuran = $stmtIuran ? $stmtIuran->fetch(PDO::FETCH_ASSOC) : null;

        if ($masterIuran && !empty($masterIuran['tanggal_mulai']) && !empty($masterIuran['tanggal_selesai'])) {
            $iuran_id        = (int)$masterIuran['id'];
            $tgl_awal_iuran  = $masterIuran['tanggal_mulai'];
            $tgl_tempo_iuran = $masterIuran['tanggal_selesai'];

            // Hanya buat tagihan iuran periode ini jika penghuni masuk minimal H-7 sebelum tanggal_mulai iuran
            $batas_masuk_iuran = date('Y-m-d', strtotime('-7 days', strtotime($tgl_awal_iuran)));

            if (strtotime($tgl_mulai) <= strtotime($batas_masuk_iuran)) {
                $stmtTagihanIuran = $pdo->prepare("
                    INSERT INTO tagihan (penghuni_kamar_id, kategori_iuran_id, tanggal_awal_tagihan, tanggal_jatuh_tempo, status_tagihan)
                    VALUES (:pk_id, :iuran_id, :tgl_awal, :tgl_tempo, 'belum_bayar')
                ");
                $stmtTagihanIuran->execute([
                    ':pk_id'     => $penghuni_kamar_id,
                    ':iuran_id'  => $iuran_id,
                    ':tgl_awal'  => $tgl_awal_iuran,
                    ':tgl_tempo' => $tgl_tempo_iuran
                ]);
            }
        }

        $pdo->prepare("UPDATE kamar SET status_kamar = 'terisi' WHERE id = :kamar_id")->execute([':kamar_id' => $kamar['id']]);

        $pdo->commit();
        $refreshOkupansiView();

        if (function_exists('bersihkanCacheNotifSiteman')) {
            bersihkanCacheNotifSiteman();
        }

        $pesan_sukses_tambah = "Penghuni {$nama} berhasil ditambahkan di Kamar {$kamar_nomor}!";
        $_SESSION['pesan_sukses'] = $pesan_sukses_tambah;

        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['status' => 'success', 'message' => $pesan_sukses_tambah]);
            exit;
        }

        header("Location: /?page=" . urlencode($current_page));
        exit;
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        hapusDariSupabase('ktp', $nama_foto);
        $responseError("Gagal menambah penghuni: " . $e->getMessage());
    }
}

// 5. HANDLER: SIMPAN DETAIL KAMAR & PENGHUNI
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['simpan_detail'])) {
    $nomor_kamar     = trim($_POST['nomor_kamar'] ?? '');
    $nama            = trim($_POST['nama'] ?? '');
    $no_wa           = preg_replace('/[^0-9]/', '', trim($_POST['no_wa'] ?? ''));
    $email           = trim($_POST['email'] ?? '');
    $kontak_wali     = preg_replace('/[^0-9]/', '', trim($_POST['kontak_wali'] ?? ''));
    $kontak_wali_val = ($kontak_wali === '') ? null : $kontak_wali;
    $pin_baru        = preg_replace('/[^0-9]/', '', trim($_POST['pin'] ?? ''));
    $is_ketua_kos    = (isset($_POST['is_ketua_kos']) && $_POST['is_ketua_kos'] === '1') ? 'true' : 'false';
    $skema_id        = (int) ($_POST['skema_id'] ?? 0);
    $tgl_mulai       = $_POST['tgl_mulai'] ?? date('Y-m-d');
    $status_bayar    = strtolower(trim($_POST['status_bayar'] ?? 'belum_bayar'));
    $status_simpan   = ($status_bayar === 'lunas') ? 'lunas' : 'belum_bayar';
    $email_val       = ($email === '') ? null : $email;

    $stmtSkema = $pdo->prepare("SELECT tipe_periode, durasi_nilai FROM skema_sewa WHERE id = :id LIMIT 1");
    $stmtSkema->execute([':id' => $skema_id]);
    $skmData = $stmtSkema->fetch(PDO::FETCH_ASSOC);

    $durasi = (int) ($skmData['durasi_nilai'] ?? 1);
    $tipe   = $skmData['tipe_periode'] ?? 'bulan';
    if ($tipe === 'hari') {
        $tgl_selesai = date('Y-m-d', strtotime("+{$durasi} days", strtotime($tgl_mulai)));
    } else {
        $tgl_selesai = date('Y-m-d', strtotime("+{$durasi} months", strtotime($tgl_mulai)));
    }

    $nama_foto_baru = null;
    $oldKtpToDelete = '';

    try {
        $maxBytesKtpDetail = 2 * 1024 * 1024; // 2 MB
        $errKtpDetail      = $_FILES['foto_ktp_baru']['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($errKtpDetail === UPLOAD_ERR_INI_SIZE || $errKtpDetail === UPLOAD_ERR_FORM_SIZE) {
            throw new Exception("Ukuran Foto KTP baru ditolak karena melebihi batas maksimal 2 MB.");
        }
        if (!empty($_FILES['foto_ktp_baru']['name']) && $errKtpDetail === UPLOAD_ERR_OK) {
            if (($_FILES['foto_ktp_baru']['size'] ?? 0) > $maxBytesKtpDetail) {
                throw new Exception("Ukuran Foto KTP baru ditolak karena melebihi batas maksimal 2 MB.");
            }
            $extCheck = strtolower(pathinfo($_FILES['foto_ktp_baru']['name'], PATHINFO_EXTENSION));
            if (!in_array($extCheck, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                throw new Exception("Format Foto KTP baru harus berupa JPG, PNG, atau WEBP.");
            }
        }

        $pdo->beginTransaction();

        $stmtCari = $pdo->prepare("
            SELECT k.id AS kamar_id, pk.id AS penghuni_kamar_id, pk.penghuni_id
            FROM kamar k
            JOIN penghuni_kamar pk ON k.id = pk.kamar_id
            JOIN penghuni p ON p.id = pk.penghuni_id
            WHERE k.no_kamar = :no
              AND LOWER(TRIM(COALESCE(p.status_akun, 'aktif'))) IN ('aktif', 'freeze')
            ORDER BY pk.id DESC
            LIMIT 1
        ");
        $stmtCari->execute([':no' => $nomor_kamar]);
        $data = $stmtCari->fetch(PDO::FETCH_ASSOC);

        if ($data) {
            $penghuni_id = $data['penghuni_id'];
            $pk_id       = $data['penghuni_kamar_id'];

            if ($is_ketua_kos === 'true') {
                $stmtCopot = $pdo->prepare("
                    UPDATE penghuni 
                    SET is_ketua_kos = false,
                        nama_bank = NULL,
                        no_rekening = NULL
                    WHERE is_ketua_kos = true AND id != :id
                ");
                $stmtCopot->execute([':id' => $penghuni_id]);
            }

            if (!empty($_FILES['foto_ktp_baru']['name']) && $errKtpDetail === UPLOAD_ERR_OK) {
                $uploadedName = uploadKeSupabase($_FILES['foto_ktp_baru'], 'ktp');
                if ($uploadedName === false) {
                    throw new Exception("Gagal mengunggah Foto KTP baru. Pastikan ukuran maksimal 2 MB dan format valid.");
                }

                $nama_foto_baru = $uploadedName;

                $stmtOldKtp = $pdo->prepare("SELECT foto_ktp FROM penghuni WHERE id = :id LIMIT 1");
                $stmtOldKtp->execute([':id' => $penghuni_id]);
                $oldKtp = basename((string)$stmtOldKtp->fetchColumn());
                if ($oldKtp !== '' && $oldKtp !== 'ktp_default.jpg' && strtolower($oldKtp) !== 'null') {
                    $oldKtpToDelete = $oldKtp;
                }
            }

            $sqlResetRek = ($is_ketua_kos === 'false')
                ? ", nama_bank = NULL, no_rekening = NULL"
                : "";

            $sqlUP = "
                UPDATE penghuni 
                SET nama = :nama, 
                    no_wa = :no_wa, 
                    email = :email, 
                    kontak_wali = :kontak_wali, 
                    is_ketua_kos = {$is_ketua_kos}
                    {$sqlResetRek}
            ";
            $paramsUP = [
                ':nama'        => $nama,
                ':no_wa'       => $no_wa,
                ':email'       => $email_val,
                ':kontak_wali' => $kontak_wali_val,
                ':id'          => $penghuni_id
            ];

            if ($pin_baru !== '') {
                $sqlUP .= ", pin = :pin";
                $paramsUP[':pin'] = $pin_baru;
            }
            if ($nama_foto_baru !== null) {
                $sqlUP .= ", foto_ktp = :foto_ktp";
                $paramsUP[':foto_ktp'] = $nama_foto_baru;
            }
            $sqlUP .= " WHERE id = :id";

            $stmtUP = $pdo->prepare($sqlUP);
            $stmtUP->execute($paramsUP);

            $stmtUPK = $pdo->prepare("
                UPDATE penghuni_kamar 
                SET skema_id = :skema_id,
                    tanggal_masuk = :tgl_masuk,
                    tanggal_selesai = :tgl_selesai
                WHERE id = :pk_id
            ");
            $stmtUPK->execute([
                ':skema_id'    => $skema_id,
                ':tgl_masuk'   => $tgl_mulai,
                ':tgl_selesai' => $tgl_selesai,
                ':pk_id'       => $pk_id
            ]);

            $tgl_jatuh_tempo_baru = date('Y-m-d', strtotime('+7 days', strtotime($tgl_mulai)));
            $stmtTagihan = $pdo->prepare("
                UPDATE tagihan 
                SET status_tagihan = :status_bayar,
                    tanggal_awal_tagihan = :tgl_awal,
                    tanggal_jatuh_tempo = :tgl_tempo,
                    skema_id = CASE 
                        WHEN LOWER(TRIM(COALESCE(status_tagihan, 'belum_bayar'))) <> 'lunas' 
                        THEN :skema_id 
                        ELSE skema_id 
                    END
                WHERE id = (
                    SELECT id FROM tagihan 
                    WHERE penghuni_kamar_id = :pk_id 
                      AND kategori_iuran_id IS NULL
                    ORDER BY tanggal_jatuh_tempo DESC LIMIT 1
                )
            ");
            $stmtTagihan->execute([
                ':status_bayar' => $status_simpan,
                ':tgl_awal'     => $tgl_mulai,
                ':tgl_tempo'    => $tgl_jatuh_tempo_baru,
                ':skema_id'     => ($skema_id > 0 ? $skema_id : null),
                ':pk_id'        => $pk_id
            ]);

            $pdo->prepare("
                DELETE FROM tagihan
                WHERE penghuni_kamar_id = :pk_id
                  AND kategori_iuran_id IS NOT NULL
                  AND LOWER(TRIM(COALESCE(status_tagihan, 'belum_bayar'))) <> 'lunas'
                  AND :tgl_masuk::date > (tanggal_awal_tagihan::date - INTERVAL '7 days')
            ")->execute([
                ':pk_id'     => $pk_id,
                ':tgl_masuk' => $tgl_mulai
            ]);

            $pdo->prepare("UPDATE penghuni SET status_akun = 'aktif', freeze_reason = NULL WHERE id = :id")
                ->execute([':id' => $penghuni_id]);
        }

        $pdo->commit();
        $refreshOkupansiView();

        // Hapus KTP lama di Supabase setelah transaksi berhasil
        if ($oldKtpToDelete !== '') {
            hapusDariSupabase('ktp', $oldKtpToDelete);
        }

        if (function_exists('bersihkanCacheNotifSiteman')) {
            bersihkanCacheNotifSiteman();
        }
        $_SESSION['pesan_sukses'] = "Detail penghuni Kamar {$nomor_kamar} berhasil diperbarui!";
        header("Location: /?page=" . urlencode($current_page));
        exit;
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($nama_foto_baru !== null) {
            hapusDariSupabase('ktp', $nama_foto_baru);
        }
        $_SESSION['error_simpan'] = "Gagal memperbarui data: " . $e->getMessage();
        header("Location: /?page=" . urlencode($current_page));
        exit;
    }
}

// 5B. HANDLER: BUKA FREEZE & SIMPAN TANGGAL JANJI BAYAR PADA TABEL TAGIHAN
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['buka_freeze_penghuni'])) {
    $nomor_kamar       = trim($_POST['nomor_kamar'] ?? '');
    $penghuni_id       = (int)($_POST['penghuni_id'] ?? 0);
    $tanggal_janji     = trim($_POST['tanggal_janji_bayar'] ?? '');
    $catatan_tunggakan = trim($_POST['catatan_tunggakan'] ?? '');

    if ($penghuni_id > 0 && $tanggal_janji !== '') {
        try {
            $pdo->beginTransaction();

            $stmtReason = $pdo->prepare("SELECT LOWER(TRIM(COALESCE(freeze_reason, 'sewa'))) FROM penghuni WHERE id = :pid");
            $stmtReason->execute([':pid' => $penghuni_id]);
            $reason = $stmtReason->fetchColumn() ?: 'sewa';

            $filterJenis = ($reason === 'iuran')
                ? "AND kategori_iuran_id IS NOT NULL"
                : "AND kategori_iuran_id IS NULL";

            $stmtUpdTagihan = $pdo->prepare("
                UPDATE tagihan
                SET tanggal_janji_bayar = :tgl_janji,
                    catatan_tunggakan = :catatan
                WHERE penghuni_kamar_id IN (
                    SELECT id FROM penghuni_kamar WHERE penghuni_id = :pid
                )
                AND LOWER(TRIM(status_tagihan)) != 'lunas'
                {$filterJenis}
            ");
            $stmtUpdTagihan->execute([
                ':tgl_janji' => $tanggal_janji,
                ':catatan'   => ($catatan_tunggakan !== '') ? $catatan_tunggakan : null,
                ':pid'       => $penghuni_id
            ]);

            $stmtUnfreeze = $pdo->prepare("
                UPDATE penghuni 
                SET status_akun = 'aktif',
                    freeze_reason = NULL
                WHERE id = :id
            ");
            $stmtUnfreeze->execute([':id' => $penghuni_id]);

            $pdo->commit();
            $refreshOkupansiView();

            if (function_exists('bersihkanCacheNotifSiteman')) {
                bersihkanCacheNotifSiteman();
            }
            $_SESSION['pesan_sukses'] = "Akun penghuni Kamar {$nomor_kamar} diaktifkan kembali hingga janji bayar " . date('d/m/Y', strtotime($tanggal_janji)) . ".";
            header("Location: /?page=" . urlencode($current_page));
            exit;
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error_simpan = "Gagal membuka freeze akun: " . $e->getMessage();
        }
    } else {
        $error_simpan = "Tanggal janji bayar wajib diisi untuk membuka freeze akun.";
    }
}

// 5C. HANDLER: TOLAK PENGAJUAN JANJI BAYAR (AKUN TETAP FREEZE)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['tolak_janji_bayar'])) {
    $nomor_kamar  = trim($_POST['nomor_kamar'] ?? '');
    $penghuni_id  = (int)($_POST['penghuni_id'] ?? 0);
    $alasan_tolak = trim($_POST['alasan_tolak_janji'] ?? '');

    if ($penghuni_id > 0) {
        try {
            $stmtReason = $pdo->prepare("SELECT LOWER(TRIM(COALESCE(freeze_reason, 'sewa'))) FROM penghuni WHERE id = :pid");
            $stmtReason->execute([':pid' => $penghuni_id]);
            $reason = $stmtReason->fetchColumn() ?: 'sewa';

            $filterJenis = ($reason === 'iuran')
                ? "AND kategori_iuran_id IS NOT NULL"
                : "AND kategori_iuran_id IS NULL";

            $catatanSimpan = '[Ditolak] ' . ($alasan_tolak !== '' ? $alasan_tolak : 'Tanggal pelunasan tidak disetujui. Silakan ajukan tanggal lebih awal.');

            $stmtTolak = $pdo->prepare("
                UPDATE tagihan
                SET tanggal_janji_bayar = NULL,
                    catatan_tunggakan = :catatan
                WHERE penghuni_kamar_id IN (
                    SELECT id FROM penghuni_kamar WHERE penghuni_id = :pid
                )
                AND LOWER(TRIM(status_tagihan)) != 'lunas'
                {$filterJenis}
            ");
            $stmtTolak->execute([
                ':catatan' => $catatanSimpan,
                ':pid'     => $penghuni_id
            ]);

            if (function_exists('bersihkanCacheNotifSiteman')) {
                bersihkanCacheNotifSiteman();
            }
            $_SESSION['pesan_sukses'] = "Pengajuan janji bayar Kamar {$nomor_kamar} ditolak. Akun penghuni tetap dalam status Freeze.";
            header("Location: /?page=" . urlencode($current_page));
            exit;
        } catch (PDOException $e) {
            $error_simpan = "Gagal menolak pengajuan janji bayar: " . $e->getMessage();
        }
    }
}

// 6. HANDLER: HAPUS PENGHUNI (Soft-Delete jika sudah ada riwayat transaksi agar Analisis Kas tetap utuh)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hapus_penghuni'])) {
    $nomor_kamar = trim($_POST['nomor_kamar'] ?? '');
    
    if ($nomor_kamar !== '') {
        try {
            $pdo->beginTransaction();
            
            $stmtCari = $pdo->prepare("
                SELECT k.id AS kamar_id, pk.id AS pk_id, pk.penghuni_id, p.foto_ktp
                FROM kamar k
                JOIN penghuni_kamar pk ON k.id = pk.kamar_id
                JOIN penghuni p ON p.id = pk.penghuni_id
                WHERE k.no_kamar = :no
                  AND LOWER(TRIM(COALESCE(p.status_akun, 'aktif'))) IN ('aktif', 'freeze')
                ORDER BY pk.id DESC
                LIMIT 1
            ");
            $stmtCari->execute([':no' => $nomor_kamar]);
            $row = $stmtCari->fetch(PDO::FETCH_ASSOC);

            $fotoKtpHapus = '';
            if ($row) {
                $penghuni_id  = (int)$row['penghuni_id'];
                $kamar_id     = (int)$row['kamar_id'];
                $pk_id        = (int)$row['pk_id'];
                $fotoKtpHapus = basename((string)($row['foto_ktp'] ?? ''));

                // Cek apakah penghuni sudah pernah melakukan transaksi (pembayaran atau buku_kas)
                $stmtCekTransaksi = $pdo->prepare("
                    SELECT (
                        SELECT COUNT(*)
                        FROM pembayaran b
                        JOIN tagihan t ON b.tagihan_id = t.id
                        JOIN penghuni_kamar pk ON t.penghuni_kamar_id = pk.id
                        WHERE pk.penghuni_id = :pid
                    ) + (
                        SELECT COUNT(*)
                        FROM buku_kas bk
                        WHERE bk.penghuni_id = :pid
                    )
                ");
                $stmtCekTransaksi->execute([':pid' => $penghuni_id]);
                $punyaTransaksi = ((int)$stmtCekTransaksi->fetchColumn() > 0);

                if ($punyaTransaksi) {
                    // SOFT-DELETE: Pertahankan data penghuni, tagihan lunas, & pembayaran agar pemasukan di Analisis Kas tidak hilang
                    $pdo->prepare("
                        UPDATE penghuni 
                        SET status_akun = 'nonaktif',
                            freeze_reason = NULL,
                            is_ketua_kos = false
                        WHERE id = :id
                    ")->execute([':id' => $penghuni_id]);

                    $pdo->prepare("
                        UPDATE penghuni_kamar 
                        SET tanggal_selesai = CURRENT_DATE 
                        WHERE id = :pk_id
                    ")->execute([':pk_id' => $pk_id]);

                    // Hapus hanya tagihan aktif yang belum lunas & belum pernah dibayar sama sekali
                    $pdo->prepare("
                        DELETE FROM tagihan t
                        WHERE t.penghuni_kamar_id = :pk_id
                          AND LOWER(TRIM(COALESCE(t.status_tagihan, 'belum_bayar'))) <> 'lunas'
                          AND NOT EXISTS (SELECT 1 FROM pembayaran b WHERE b.tagihan_id = t.id)
                    ")->execute([':pk_id' => $pk_id]);

                    $pdo->prepare("UPDATE kamar SET status_kamar = 'kosong' WHERE id = :kamar_id")->execute([':kamar_id' => $kamar_id]);

                    // Jangan hapus foto KTP dari Supabase agar histori penghuni lama tetap valid
                    $fotoKtpHapus = '';

                    $_SESSION['pesan_sukses'] = "Penghuni berhasil dikeluarkan (riwayat transaksi & nominal pemasukan tetap tersimpan di Analisis Kas).";
                } else {
                    // HARD-DELETE: Aman dihapus penuh karena belum pernah ada transaksi sama sekali
                    $pdo->prepare("DELETE FROM tagihan WHERE penghuni_kamar_id = :pk_id")->execute([':pk_id' => $pk_id]);
                    $pdo->prepare("DELETE FROM penghuni_kamar WHERE id = :pk_id")->execute([':pk_id' => $pk_id]);
                    $pdo->prepare("DELETE FROM penghuni WHERE id = :id")->execute([':id' => $penghuni_id]);
                    $pdo->prepare("UPDATE kamar SET status_kamar = 'kosong' WHERE id = :kamar_id")->execute([':kamar_id' => $kamar_id]);

                    $_SESSION['pesan_sukses'] = "Penghuni berhasil dikeluarkan dan data akunnya terhapus.";
                }
            }

            $pdo->commit();
            $refreshOkupansiView();

            if ($fotoKtpHapus !== '' && $fotoKtpHapus !== 'ktp_default.jpg' && strtolower($fotoKtpHapus) !== 'null') {
                hapusDariSupabase('ktp', $fotoKtpHapus);
            }

            if (function_exists('bersihkanCacheNotifSiteman')) {
                bersihkanCacheNotifSiteman();
            }
            header("Location: /?page=" . urlencode($current_page));
            exit;
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error_simpan = "Gagal menghapus penghuni: " . $e->getMessage();
        }
    }
}

// 7. HANDLER: PINDAH KAMAR PENGHUNI (menggunakan Stored Procedure sp_pindah_kamar)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['proses_pindah_kamar'])) {
    $nomor_kamar_asal   = trim($_POST['nomor_kamar_asal'] ?? '');
    $nomor_kamar_tujuan = trim($_POST['nomor_kamar_tujuan'] ?? '');

    if ($nomor_kamar_asal !== '' && $nomor_kamar_tujuan !== '' && $nomor_kamar_asal !== $nomor_kamar_tujuan) {
        try {
            $stmt = $pdo->prepare("CALL sp_pindah_kamar(:asal, :tujuan)");
            $stmt->execute([
                ':asal'   => $nomor_kamar_asal,
                ':tujuan' => $nomor_kamar_tujuan
            ]);

            $refreshOkupansiView();

            if (function_exists('bersihkanCacheNotifSiteman')) {
                bersihkanCacheNotifSiteman();
            }
            $_SESSION['pesan_sukses'] = "Penghuni berhasil dipindahkan ke Kamar {$nomor_kamar_tujuan}!";
            header("Location: /?page=" . urlencode($current_page));
            exit;
        } catch (PDOException $e) {
            $error_simpan = "Gagal memindahkan kamar: " . $e->getMessage();
        }
    } else {
        $error_simpan = "Pilih kamar tujuan yang valid.";
    }
}

// 8. HANDLER: HAPUS KAMAR (menggunakan Stored Procedure sp_hapus_kamar)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hapus_kamar'])) {
    $nomor_kamar = trim($_POST['nomor_kamar'] ?? '');
    try {
        $stmt = $pdo->prepare("CALL sp_hapus_kamar(:no)");
        $stmt->execute([':no' => $nomor_kamar]);

        $refreshOkupansiView();

        if (function_exists('bersihkanCacheNotifSiteman')) {
            bersihkanCacheNotifSiteman();
        }
        $_SESSION['pesan_sukses'] = "Kamar {$nomor_kamar} berhasil dihapus!";
        header("Location: /?page=" . urlencode($current_page));
        exit;
    } catch (PDOException $e) {
        $error_simpan = "Gagal menghapus kamar: " . $e->getMessage();
    }
}