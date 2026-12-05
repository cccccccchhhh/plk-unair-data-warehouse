# Data Warehouse, ETL, OLAP, dan Dashboard PLK UNAIR

Project mata kuliah Basis Data (Kelompok B): data warehouse untuk Sistem Pusat Layanan Kesehatan (PLK) Universitas Airlangga.

- **Database operasional**: `plk_unair` (MariaDB/MySQL XAMPP)
- **Data warehouse**: `dw_plk_unair`, skema galaxy dengan 3 tabel fakta dan 5 tabel dimensi
- **ETL**: Pentaho Data Integration 9.4 (8 transformation + 1 job)
- **OLAP**: cube Mondrian 3.5 (`plk_unair_olap.xml`), diuji dengan MDX
- **Dashboard**: Laravel 12 yang mengambil angka dari cube lewat XMLA (drill-down, roll-up, slice, dice, pivot)

## Isi repository

| Folder / berkas | Isi |
|---|---|
| `laporan/` | Laporan project (format laporan kelompok), laporan akhir, dan laporan step-by-step (.docx dan .pdf) |
| `PLK_Laravel_update_DW.zip` | Proyek Laravel lengkap (tanpa `vendor`, `node_modules`, dan `.env`) |
| `data-warehouse/pentaho/` | `etl_plk_unair_dw.kjb`, 5 ktr dimensi, 3 ktr fakta, DDL, README |
| `data-warehouse/olap/` | Skema cube `plk_unair_olap.xml` dan 19 query uji `uji_mdx.mdx` |
| `data-warehouse/seed_dummy_plk_unair.sql` | Data dummy untuk `plk_unair` |
| `mondrian/` | `datasources.xml` untuk webapp Mondrian di Tomcat, serta `XmlaClient.php` dan `CubeQuery.php` (penghubung Laravel ke cube) |

## Rancangan data warehouse

| Tabel fakta | Grain | Dimensi |
|---|---|---|
| `fact_kunjungan` | satu antrean | waktu, pasien, dokter (+ jenis_penjaminan, kelompok_usia) |
| `fact_peresepan_obat` | satu obat di satu resep | waktu, pasien, dokter, obat (+ jenis_penjaminan, status_pembayaran) |
| `fact_diagnosis` | satu diagnosis | waktu, pasien, dokter, diagnosis (+ kelompok_usia) |

- `dim_pasien` memakai SCD tipe 2 (riwayat status BPJS).
- `dim_dokter` sudah memuat nama poli (drill-down Poli ke Dokter).
- `dim_diagnosis` punya 7 kelompok penyakit: saluran pernapasan, gigi dan mulut, telinga, mata, kulit, pencernaan, dan lainnya.
- Jenis penjaminan: BPJS Kesehatan, Bayar Sendiri, dan Tunjangan Staf (pasien Staf PLK).

## Cara menjalankan

1. Nyalakan Apache, MySQL, dan Tomcat di XAMPP.
2. Import database `plk_unair` lalu jalankan `data-warehouse/seed_dummy_plk_unair.sql`.
3. Buka `etl_plk_unair_dw.kjb` di Spoon (atau jalankan dengan Kitchen). Job ini membuat database `dw_plk_unair`, tabelnya, lalu mengisinya.
4. Server OLAP: salin webapp `mondrian-3.5.0` di `C:\xampp\tomcat\webapps` menjadi `mondrian-plk`, taruh `plk_unair_olap.xml` di `WEB-INF\schema`, ganti `WEB-INF\datasources.xml` dengan berkas di folder `mondrian/`, dan arahkan parameter `DataSourcesConfig` di `WEB-INF\web.xml` ke berkas itu.
5. Ekstrak `PLK_Laravel_update_DW.zip`, salin `.env.example` menjadi `.env`, isi `MONDRIAN_XMLA_URL=http://localhost:8080/mondrian-plk/xmla`, jalankan `composer install`, `php artisan key:generate`, lalu `php artisan serve`.
6. Masuk sebagai admin, buka menu **Analisis Data Warehouse**.

Langkah lengkap dan penjelasannya ada di folder `laporan/`.

## Catatan

Seluruh data adalah data dummy fiktif (Januari sampai November 2026), bukan data pasien sungguhan.
