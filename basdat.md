-- VIEW
SELECT * FROM v_manajemen_kamar;
SELECT * FROM v_kamar_kosong;
SELECT * FROM v_penghuni_aktif;

-- MATERIALIZED VIEW
SELECT * FROM mv_ringkasan_okupansi_kamar;

-- FUNCTION
SELECT fn_total_kamar();
SELECT fn_total_kamar_by_status('kosong');
SELECT * FROM fn_okupansi_kamar();
SELECT * FROM fn_get_kamar_by_no('01');

-- STORED PROCEDURE
CALL sp_tambah_kamar('25', 'kosong');
CALL sp_ubah_status_kamar('25', 'maintenance');
CALL sp_pindah_kamar('05', '25');
CALL sp_hapus_kamar('25');
CALL sp_refresh_okupansi();