# ETL data warehouse PLK UNAIR (Pentaho PDI 9.4) - 5 dimensi

Jalankan **etl_plk_unair_dw.kjb** (Spoon: File > Open > Run). Job membuat database dan tabel sendiri, mengosongkan tabel (kecuali dim_pasien agar riwayat SCD2 terjaga), mengisi 5 dimensi, lalu 3 fakta.

- Dimensi: dim_waktu, dim_pasien (SCD2), dim_dokter (termasuk nama_poli), dim_obat, dim_diagnosis
- dim_diagnosis: 7 kelompok penyakit dari kode ICD-10 (J pernapasan, H00-H59 mata, H60-H95 telinga, K00-K14 gigi dan mulut, K20-K93/A00-A09 pencernaan, L kulit, selainnya Lainnya).
- jenis_penjaminan: Tunjangan Staf (kategori Staf PLK), BPJS Kesehatan, atau Bayar Sendiri.
- Fakta: fact_kunjungan, fact_peresepan_obat, fact_diagnosis. jenis_penjaminan dan kelompok_usia disimpan sebagai kolom di fakta.
- Koneksi: PLK.SRC = plk_unair, PLK.DW = dw_plk_unair, MYSQL.SERVER = database mysql (localhost:3306, root tanpa password)
- Penamaan step: ms_ sumber master, tr_ sumber transaksi, dim_ (di ktr fakta) tabel dimensi dari PLK.DW, lk_ lookup, ck_ surrogate key, URUTIN urutan kolom

Pindah dari versi 8 dimensi: hapus dulu database dw_plk_unair, lalu jalankan job. Versi lama ada di ../../arsip_versi_8_dimensi.
