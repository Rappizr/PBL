

CREATE OR REPLACE VIEW public.v_manajemen_kamar AS
SELECT
    k.id                                              AS kamar_id,
    k.no_kamar,
    LOWER(TRIM(COALESCE(k.status_kamar, 'kosong')))   AS status_kamar,
    pk.id                                             AS penghuni_kamar_id,
    pk.tanggal_masuk,
    pk.tanggal_selesai,
    pk.skema_id,
    s.nama_skema                                      AS durasi_sewa,
    s.nominal                                         AS harga_sewa,
    s.tipe_periode,
    s.durasi_nilai,
    p.id                                              AS penghuni_id,
    p.nama,
    p.no_wa,
    p.email,
    p.kontak_wali,
    p.foto_ktp,
    p.pin,
    p.is_ketua_kos,
    p.nama_bank,
    p.no_rekening,
    LOWER(TRIM(COALESCE(p.status_akun, 'aktif')))     AS status_akun,
    p.freeze_reason,
    t_last.status_tagihan                             AS status_bayar,
    t_last.tanggal_janji_bayar,
    t_last.catatan_tunggakan,
    t_last.tanggal_jatuh_tempo                        AS tgl_jatuh_tempo_terakhir
FROM public.kamar k
LEFT JOIN LATERAL (
    SELECT *
    FROM public.penghuni_kamar
    WHERE kamar_id = k.id
    ORDER BY id DESC
    LIMIT 1
) pk ON LOWER(TRIM(COALESCE(k.status_kamar, 'kosong'))) = 'terisi'
LEFT JOIN public.penghuni p ON p.id = pk.penghuni_id
LEFT JOIN public.skema_sewa s ON s.id = pk.skema_id
LEFT JOIN LATERAL (
    SELECT
        status_tagihan,
        tanggal_janji_bayar,
        catatan_tunggakan,
        tanggal_jatuh_tempo
    FROM public.tagihan
    WHERE penghuni_kamar_id = pk.id
      AND kategori_iuran_id IS NULL         
    ORDER BY tanggal_jatuh_tempo DESC, id DESC
    LIMIT 1
) t_last ON true
ORDER BY
    NULLIF(regexp_replace(k.no_kamar, '\D', '', 'g'), '')::INTEGER ASC NULLS LAST,
    k.no_kamar ASC;

COMMENT ON VIEW public.v_manajemen_kamar IS
'View utama untuk halaman Manajemen Kamar & Penghuni. Menggabungkan data kamar, penghuni aktif, skema sewa, dan status pembayaran terakhir.';


CREATE OR REPLACE VIEW public.v_kamar_kosong AS
SELECT
    id          AS kamar_id,
    no_kamar,
    status_kamar
FROM public.kamar
WHERE LOWER(TRIM(status_kamar)) = 'kosong'
ORDER BY
    NULLIF(regexp_replace(no_kamar, '\D', '', 'g'), '')::INTEGER ASC NULLS LAST,
    no_kamar ASC;

COMMENT ON VIEW public.v_kamar_kosong IS
'Daftar kamar kosong yang siap ditempati penghuni baru.';


CREATE OR REPLACE VIEW public.v_penghuni_aktif AS
SELECT
    p.id                    AS penghuni_id,
    p.nama,
    p.no_wa,
    p.email,
    p.status_akun,
    p.is_ketua_kos,
    p.freeze_reason,
    k.id                    AS kamar_id,
    k.no_kamar,
    pk.id                   AS penghuni_kamar_id,
    pk.tanggal_masuk,
    pk.tanggal_selesai,
    s.nama_skema,
    s.nominal               AS harga_sewa
FROM public.penghuni p
INNER JOIN public.penghuni_kamar pk ON pk.penghuni_id = p.id
INNER JOIN public.kamar k ON k.id = pk.kamar_id
LEFT JOIN public.skema_sewa s ON s.id = pk.skema_id
WHERE LOWER(TRIM(COALESCE(k.status_kamar, ''))) = 'terisi'
  AND LOWER(TRIM(COALESCE(p.status_akun, 'aktif'))) IN ('aktif', 'freeze')
ORDER BY k.no_kamar;

COMMENT ON VIEW public.v_penghuni_aktif IS
'Daftar penghuni yang sedang aktif menempati kamar (termasuk yang di-freeze).';


DROP MATERIALIZED VIEW IF EXISTS public.mv_ringkasan_okupansi_kamar;

CREATE MATERIALIZED VIEW public.mv_ringkasan_okupansi_kamar AS
SELECT
    COUNT(*) FILTER (WHERE LOWER(TRIM(status_kamar)) = 'kosong')      AS total_kosong,
    COUNT(*) FILTER (WHERE LOWER(TRIM(status_kamar)) = 'terisi')      AS total_terisi,
    COUNT(*) FILTER (WHERE LOWER(TRIM(status_kamar)) = 'maintenance') AS total_maintenance,
    COUNT(*)                                                           AS total_kamar,
    ROUND(
        (COUNT(*) FILTER (WHERE LOWER(TRIM(status_kamar)) = 'terisi')::numeric
         / NULLIF(COUNT(*), 0) * 100), 2
    ) AS persen_okupansi,
    NOW() AS last_refreshed
FROM public.kamar
WITH DATA;

CREATE UNIQUE INDEX idx_mv_okupansi_singleton
    ON public.mv_ringkasan_okupansi_kamar ((true)); 

COMMENT ON MATERIALIZED VIEW public.mv_ringkasan_okupansi_kamar IS
'Ringkasan okupansi kamar. Refresh setelah perubahan status kamar.';


CREATE OR REPLACE FUNCTION public.fn_total_kamar()
RETURNS integer
LANGUAGE sql
STABLE
AS $$
    SELECT COUNT(*)::integer FROM public.kamar;
$$;


CREATE OR REPLACE FUNCTION public.fn_total_kamar_by_status(p_status character varying DEFAULT NULL)
RETURNS integer
LANGUAGE sql
STABLE
AS $$
    SELECT COUNT(*)::integer
    FROM public.kamar
    WHERE (p_status IS NULL)
       OR LOWER(TRIM(status_kamar)) = LOWER(TRIM(p_status));
$$;

COMMENT ON FUNCTION public.fn_total_kamar_by_status(character varying) IS
'Menghitung jumlah kamar berdasarkan status. Jika p_status NULL → total semua kamar.';


CREATE OR REPLACE FUNCTION public.fn_okupansi_kamar()
RETURNS TABLE (
    total_kosong      integer,
    total_terisi      integer,
    total_maintenance integer,
    total_kamar       integer,
    persen_okupansi   numeric
)
LANGUAGE sql
STABLE
AS $$
    SELECT
        COUNT(*) FILTER (WHERE LOWER(TRIM(status_kamar)) = 'kosong')::integer,
        COUNT(*) FILTER (WHERE LOWER(TRIM(status_kamar)) = 'terisi')::integer,
        COUNT(*) FILTER (WHERE LOWER(TRIM(status_kamar)) = 'maintenance')::integer,
        COUNT(*)::integer,
        ROUND(
            (COUNT(*) FILTER (WHERE LOWER(TRIM(status_kamar)) = 'terisi')::numeric
             / NULLIF(COUNT(*), 0) * 100), 2
        )
    FROM public.kamar;
$$;


CREATE OR REPLACE FUNCTION public.fn_get_kamar_by_no(p_no_kamar character varying)
RETURNS TABLE (
    kamar_id      integer,
    no_kamar      character varying,
    status_kamar  character varying,
    penghuni_id   integer,
    nama_penghuni character varying
)
LANGUAGE sql
STABLE
AS $$
    SELECT
        k.id,
        k.no_kamar,
        k.status_kamar,
        p.id,
        p.nama
    FROM public.kamar k
    LEFT JOIN public.penghuni_kamar pk ON pk.kamar_id = k.id
         AND LOWER(TRIM(k.status_kamar)) = 'terisi'
    LEFT JOIN public.penghuni p ON p.id = pk.penghuni_id
    WHERE LOWER(TRIM(k.no_kamar)) = LOWER(TRIM(p_no_kamar))
    ORDER BY pk.id DESC
    LIMIT 1;
$$;


CREATE OR REPLACE PROCEDURE public.sp_tambah_kamar(
    IN p_no_kamar      character varying,
    IN p_status_kamar  character varying DEFAULT 'kosong'
)
LANGUAGE plpgsql
AS $$
BEGIN
    IF TRIM(COALESCE(p_no_kamar, '')) = '' THEN
        RAISE EXCEPTION 'Nomor kamar tidak boleh kosong!';
    END IF;

    IF LOWER(TRIM(p_status_kamar)) NOT IN ('kosong', 'terisi', 'maintenance') THEN
        RAISE EXCEPTION 'Status kamar tidak valid! Gunakan: kosong, terisi, atau maintenance.';
    END IF;

    INSERT INTO public.kamar (no_kamar, status_kamar)
    VALUES (TRIM(p_no_kamar), LOWER(TRIM(p_status_kamar)));

    RAISE NOTICE 'Kamar berhasil ditambahkan (No: %, Status: %)',
                 TRIM(p_no_kamar), LOWER(TRIM(p_status_kamar));

EXCEPTION
    WHEN unique_violation THEN
        RAISE EXCEPTION 'Gagal: Nomor kamar "%" sudah terdaftar!', TRIM(p_no_kamar);
END;
$$;


CREATE OR REPLACE PROCEDURE public.sp_ubah_status_kamar(
    IN p_no_kamar     character varying,
    IN p_status_baru  character varying
)
LANGUAGE plpgsql
AS $$
DECLARE
    v_kamar_id integer;
BEGIN
    IF LOWER(TRIM(p_status_baru)) NOT IN ('kosong', 'terisi', 'maintenance') THEN
        RAISE EXCEPTION 'Status tidak valid!';
    END IF;

    SELECT id INTO v_kamar_id
    FROM public.kamar
    WHERE LOWER(TRIM(no_kamar)) = LOWER(TRIM(p_no_kamar))
    FOR UPDATE;

    IF v_kamar_id IS NULL THEN
        RAISE EXCEPTION 'Kamar "%" tidak ditemukan!', p_no_kamar;
    END IF;

    UPDATE public.kamar
    SET status_kamar = LOWER(TRIM(p_status_baru))
    WHERE id = v_kamar_id;

    RAISE NOTICE 'Status kamar % diubah menjadi %', p_no_kamar, p_status_baru;
END;
$$;


CREATE OR REPLACE PROCEDURE public.sp_pindah_kamar(
    IN p_no_kamar_asal   character varying,
    IN p_no_kamar_tujuan character varying
)
LANGUAGE plpgsql
AS $$
DECLARE
    v_kamar_asal_id   integer;
    v_kamar_tujuan_id integer;
    v_pk_id           integer;
BEGIN

    SELECT k.id, pk.id
    INTO v_kamar_asal_id, v_pk_id
    FROM public.kamar k
    LEFT JOIN public.penghuni_kamar pk ON pk.kamar_id = k.id
    WHERE LOWER(TRIM(k.no_kamar)) = LOWER(TRIM(p_no_kamar_asal))
      AND LOWER(TRIM(k.status_kamar)) = 'terisi'
    ORDER BY pk.id DESC
    LIMIT 1
    FOR UPDATE OF k;

    IF v_kamar_asal_id IS NULL OR v_pk_id IS NULL THEN
        RAISE EXCEPTION 'Kamar asal "%" tidak ditemukan atau tidak terisi!', p_no_kamar_asal;
    END IF;


    SELECT id INTO v_kamar_tujuan_id
    FROM public.kamar
    WHERE LOWER(TRIM(no_kamar)) = LOWER(TRIM(p_no_kamar_tujuan))
      AND LOWER(TRIM(status_kamar)) = 'kosong'
    FOR UPDATE;

    IF v_kamar_tujuan_id IS NULL THEN
        RAISE EXCEPTION 'Kamar tujuan "%" tidak tersedia (harus status kosong)!', p_no_kamar_tujuan;
    END IF;


    UPDATE public.penghuni_kamar
    SET kamar_id = v_kamar_tujuan_id
    WHERE id = v_pk_id;

    UPDATE public.kamar SET status_kamar = 'kosong'  WHERE id = v_kamar_asal_id;
    UPDATE public.kamar SET status_kamar = 'terisi'  WHERE id = v_kamar_tujuan_id;

    RAISE NOTICE 'Penghuni berhasil dipindah dari kamar % ke kamar %',
                 p_no_kamar_asal, p_no_kamar_tujuan;
END;
$$;


CREATE OR REPLACE PROCEDURE public.sp_hapus_kamar(
    IN p_no_kamar character varying
)
LANGUAGE plpgsql
AS $$
DECLARE
    v_kamar_id    integer;
    v_status      character varying;
BEGIN
    SELECT id, status_kamar
    INTO v_kamar_id, v_status
    FROM public.kamar
    WHERE LOWER(TRIM(no_kamar)) = LOWER(TRIM(p_no_kamar))
    FOR UPDATE;

    IF v_kamar_id IS NULL THEN
        RAISE EXCEPTION 'Kamar "%" tidak ditemukan!', p_no_kamar;
    END IF;

    IF LOWER(TRIM(v_status)) <> 'kosong' THEN
        RAISE EXCEPTION 'Kamar "%" masih %! Kosongkan dulu sebelum dihapus.', p_no_kamar, v_status;
    END IF;


    DELETE FROM public.penghuni_kamar WHERE kamar_id = v_kamar_id;
    DELETE FROM public.kamar WHERE id = v_kamar_id;

    RAISE NOTICE 'Kamar % berhasil dihapus.', p_no_kamar;
END;
$$;


CREATE OR REPLACE PROCEDURE public.sp_refresh_okupansi()
LANGUAGE plpgsql
AS $$
BEGIN
    REFRESH MATERIALIZED VIEW CONCURRENTLY public.mv_ringkasan_okupansi_kamar;
    RAISE NOTICE 'Materialized view mv_ringkasan_okupansi_kamar berhasil di-refresh.';
EXCEPTION
    WHEN OTHERS THEN
    
        REFRESH MATERIALIZED VIEW public.mv_ringkasan_okupansi_kamar;
        RAISE NOTICE 'Materialized view di-refresh (non-concurrent).';
END;
$$;


CREATE OR REPLACE FUNCTION public.fn_refresh_okupansi()
RETURNS void
LANGUAGE plpgsql
AS $$
BEGIN
    REFRESH MATERIALIZED VIEW public.mv_ringkasan_okupansi_kamar;
END;
$$;

