<?php
// modules/components/notif_helper.php

if (!function_exists('getSitemanSidebarNotif')) {
    function getSitemanSidebarNotif(?PDO $pdo): array
    {
        $initNotif = [
            'verifikasi' => 0,
            'tagihan'    => 0,
            'kamar'      => 0,
            'iuran'      => 0,
        ];

        if (!($pdo instanceof PDO) || empty($_SESSION['user'])) {
            return $initNotif;
        }

        $role_user = $_SESSION['user']['role'] ?? 'penghuni';
        $is_pj     = !empty($_SESSION['user']['is_pj']) || !empty($_SESSION['user']['is_ketua_kos']) || ($role_user === 'pj');
        $uid       = (int)($_SESSION['user']['id'] ?? 0);

        $cacheKey = 'sidebar_notif_' . $role_user . '_' . $uid;
        $isGet    = (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET');

        if ($isGet && isset($_SESSION[$cacheKey], $_SESSION[$cacheKey . '_ts']) && (time() - (int)$_SESSION[$cacheKey . '_ts']) < 30) {
            return $_SESSION[$cacheKey];
        }

        $isPemilikInit = ($role_user === 'pemilik');
        $isKetuaInit   = $is_pj;

        try {
            if ($isPemilikInit) {
                // 1 query gabungan untuk Pemilik (sinkron dengan aturan pengingat H-2, tenggang, & freeze)
                $row = $pdo->query("
                    SELECT
                        (SELECT COUNT(*) FROM pembayaran WHERE LOWER(TRIM(COALESCE(status_verifikasi, 'pending'))) = 'pending') AS jml_verif,
                        (SELECT COUNT(DISTINCT pk.id)
                         FROM tagihan t
                         JOIN penghuni_kamar pk ON pk.id = t.penghuni_kamar_id
                         JOIN penghuni p ON p.id = pk.penghuni_id
                         JOIN kamar k ON k.id = pk.kamar_id
                         WHERE t.kategori_iuran_id IS NOT NULL
                           AND LOWER(TRIM(COALESCE(k.status_kamar, 'kosong'))) = 'terisi'
                           AND LOWER(TRIM(COALESCE(t.status_tagihan, 'belum_bayar'))) <> 'lunas'
                           AND (
                               t.tanggal_jatuh_tempo::date <= (CURRENT_DATE + INTERVAL '2 days')
                               OR (LOWER(TRIM(COALESCE(p.status_akun, 'aktif'))) = 'freeze'
                                   AND LOWER(TRIM(COALESCE(p.freeze_reason, ''))) = 'iuran')
                           )
                           AND NOT EXISTS (
                               SELECT 1 FROM pembayaran b
                               WHERE b.tagihan_id = t.id
                                 AND LOWER(TRIM(COALESCE(b.status_verifikasi, 'pending'))) = 'pending'
                           )) AS jml_iuran,
                        (SELECT COUNT(DISTINCT k.id)
                         FROM kamar k
                         JOIN penghuni_kamar pk ON pk.kamar_id = k.id
                         JOIN penghuni p ON p.id = pk.penghuni_id
                         LEFT JOIN tagihan t ON t.penghuni_kamar_id = pk.id
                           AND t.kategori_iuran_id IS NULL
                           AND LOWER(TRIM(COALESCE(t.status_tagihan, 'belum_bayar'))) <> 'lunas'
                         WHERE LOWER(TRIM(COALESCE(k.status_kamar, 'kosong'))) = 'terisi'
                           AND (
                               (t.id IS NOT NULL AND t.tanggal_jatuh_tempo::date <= (CURRENT_DATE + INTERVAL '2 days'))
                               OR LOWER(TRIM(COALESCE(p.status_akun, 'aktif'))) = 'freeze'
                           )) AS jml_kamar
                ")->fetch(PDO::FETCH_ASSOC);

                if ($row) {
                    $initNotif['verifikasi'] = (int)$row['jml_verif'];
                    $initNotif['iuran']      = (int)$row['jml_iuran'];
                    $initNotif['kamar']      = (int)$row['jml_kamar'];
                }
            } elseif ($uid > 0) {
                $stmtTag = $pdo->prepare("
                    SELECT COUNT(*) FROM tagihan t
                    JOIN penghuni_kamar pk ON pk.id = t.penghuni_kamar_id
                    WHERE pk.penghuni_id = :pid
                      AND LOWER(TRIM(COALESCE(t.status_tagihan, 'belum_bayar'))) <> 'lunas'
                      AND t.tanggal_jatuh_tempo::date <= (CURRENT_DATE + INTERVAL '7 days')
                ");
                $stmtTag->execute([':pid' => $uid]);
                $initNotif['tagihan'] = (int)$stmtTag->fetchColumn();

                if ($isKetuaInit) {
                    $rowKetua = $pdo->query("
                        SELECT
                            (SELECT COUNT(*)
                             FROM pembayaran p
                             JOIN tagihan t ON t.id = p.tagihan_id
                             WHERE LOWER(TRIM(COALESCE(p.status_verifikasi, 'pending'))) = 'pending'
                               AND t.kategori_iuran_id IS NOT NULL) AS jml_verif,
                            (SELECT COUNT(DISTINCT pk.id)
                             FROM tagihan t
                             JOIN penghuni_kamar pk ON pk.id = t.penghuni_kamar_id
                             JOIN penghuni p ON p.id = pk.penghuni_id
                             JOIN kamar k ON k.id = pk.kamar_id
                             WHERE t.kategori_iuran_id IS NOT NULL
                               AND LOWER(TRIM(COALESCE(k.status_kamar, 'kosong'))) = 'terisi'
                               AND LOWER(TRIM(COALESCE(t.status_tagihan, 'belum_bayar'))) <> 'lunas'
                               AND (
                                   t.tanggal_jatuh_tempo::date <= (CURRENT_DATE + INTERVAL '2 days')
                                   OR (LOWER(TRIM(COALESCE(p.status_akun, 'aktif'))) = 'freeze'
                                       AND LOWER(TRIM(COALESCE(p.freeze_reason, ''))) = 'iuran')
                               )
                               AND NOT EXISTS (
                                   SELECT 1 FROM pembayaran b
                                   WHERE b.tagihan_id = t.id
                                     AND LOWER(TRIM(COALESCE(b.status_verifikasi, 'pending'))) = 'pending'
                               )) AS jml_iuran
                    ")->fetch(PDO::FETCH_ASSOC);

                    if ($rowKetua) {
                        $initNotif['verifikasi'] = (int)$rowKetua['jml_verif'];
                        $initNotif['iuran']      = (int)$rowKetua['jml_iuran'];
                    }
                }
            }

            $_SESSION[$cacheKey]         = $initNotif;
            $_SESSION[$cacheKey . '_ts'] = time();
        } catch (Throwable $e) {}

        return $initNotif;
    }
}

if (!function_exists('formatBadgeCount')) {
    function formatBadgeCount(int $n): string
    {
        return $n > 99 ? '99+' : (string)$n;
    }
}