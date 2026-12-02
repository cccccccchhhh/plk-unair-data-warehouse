-- Struktur data warehouse dw_plk_unair. Dijalankan otomatis oleh job etl_plk_unair_dw.kjb (langkah buat_database dan buat_tabel).
CREATE DATABASE IF NOT EXISTS dw_plk_unair CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE dw_plk_unair;

CREATE TABLE IF NOT EXISTS dim_waktu (
    sk_waktu          INT UNSIGNED      NOT NULL,
    tanggal           DATE              NOT NULL,
    hari_ke           TINYINT UNSIGNED  NOT NULL,
    nama_hari         VARCHAR(10)       NOT NULL,
    minggu_ke         TINYINT UNSIGNED  NOT NULL,
    bulan             TINYINT UNSIGNED  NOT NULL,
    nama_bulan        VARCHAR(10)       NOT NULL,
    kuartal           TINYINT UNSIGNED  NOT NULL,
    semester_akademik VARCHAR(20)       NOT NULL,
    tahun             SMALLINT UNSIGNED NOT NULL,
    is_akhir_pekan    TINYINT UNSIGNED  NOT NULL,
    PRIMARY KEY (sk_waktu),
    UNIQUE KEY uk_dim_waktu_tanggal (tanggal)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS dim_pasien (
    sk_pasien       INT UNSIGNED      NOT NULL AUTO_INCREMENT,
    version         INT               NULL,
    berlaku_mulai   DATETIME          NULL,
    berlaku_sampai  DATETIME          NULL,
    patient_id      BIGINT UNSIGNED   NULL,
    no_rekam_medis  VARCHAR(20)       NULL,
    jenis_kelamin   VARCHAR(10)       NULL,
    tanggal_lahir   DATE              NULL,
    tahun_lahir     SMALLINT UNSIGNED NULL,
    kategori_pasien VARCHAR(20)       NULL,
    status_bpjs     VARCHAR(10)       NULL,
    PRIMARY KEY (sk_pasien),
    KEY idx_dim_pasien_nk (patient_id, berlaku_mulai, berlaku_sampai)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS dim_dokter (
    sk_dokter     INT UNSIGNED    NOT NULL,
    doctor_id     BIGINT UNSIGNED NOT NULL,
    nama_dokter   VARCHAR(100)    NOT NULL,
    no_sip        VARCHAR(50)     NOT NULL,
    jenis_kelamin VARCHAR(10)     NOT NULL,
    nama_poli     VARCHAR(40)     NOT NULL,
    PRIMARY KEY (sk_dokter),
    UNIQUE KEY uk_dim_dokter_nk (doctor_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS dim_obat (
    sk_obat      INT UNSIGNED    NOT NULL,
    medicine_id  BIGINT UNSIGNED NOT NULL,
    nama_obat    VARCHAR(100)    NOT NULL,
    satuan       VARCHAR(20)     NOT NULL,
    status_aktif TINYINT UNSIGNED NOT NULL,
    PRIMARY KEY (sk_obat),
    UNIQUE KEY uk_dim_obat_nk (medicine_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS dim_diagnosis (
    sk_diagnosis      INT UNSIGNED NOT NULL,
    kode_icd          VARCHAR(10)  NOT NULL,
    nama_diagnosis    VARCHAR(150) NOT NULL,
    kelompok_penyakit VARCHAR(50)  NOT NULL,
    PRIMARY KEY (sk_diagnosis),
    UNIQUE KEY uk_dim_diagnosis_icd (kode_icd)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS fact_kunjungan (
    sk_kunjungan         BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    sk_waktu             INT UNSIGNED      NOT NULL,
    sk_pasien            INT UNSIGNED      NOT NULL,
    sk_dokter            INT UNSIGNED      NOT NULL,
    jenis_penjaminan     VARCHAR(20)       NOT NULL,
    kelompok_usia        VARCHAR(25)       NOT NULL,
    appointment_id       BIGINT UNSIGNED   NOT NULL,
    nomor_antrean        INT UNSIGNED      NOT NULL,
    jumlah_antrean       TINYINT UNSIGNED  NOT NULL DEFAULT 1,
    jumlah_hadir         TINYINT UNSIGNED  NOT NULL,
    durasi_layanan_menit INT UNSIGNED      NULL,
    PRIMARY KEY (sk_kunjungan),
    UNIQUE KEY uk_fact_kunjungan_appt (appointment_id),
    CONSTRAINT fk_fk_waktu  FOREIGN KEY (sk_waktu)  REFERENCES dim_waktu(sk_waktu),
    CONSTRAINT fk_fk_pasien FOREIGN KEY (sk_pasien) REFERENCES dim_pasien(sk_pasien),
    CONSTRAINT fk_fk_dokter FOREIGN KEY (sk_dokter) REFERENCES dim_dokter(sk_dokter)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS fact_peresepan_obat (
    sk_peresepan      BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    sk_waktu          INT UNSIGNED      NOT NULL,
    sk_pasien         INT UNSIGNED      NOT NULL,
    sk_dokter         INT UNSIGNED      NOT NULL,
    sk_obat           INT UNSIGNED      NOT NULL,
    jenis_penjaminan  VARCHAR(20)       NOT NULL,
    status_pembayaran VARCHAR(20)       NOT NULL,
    prescription_id   BIGINT UNSIGNED   NOT NULL,
    jumlah_obat       INT UNSIGNED      NOT NULL,
    harga_satuan      DECIMAL(12,2)     NOT NULL,
    nilai_obat        DECIMAL(14,2)     NOT NULL,
    PRIMARY KEY (sk_peresepan),
    UNIQUE KEY uk_fact_peresepan_item (prescription_id, sk_obat),
    CONSTRAINT fk_fp_waktu  FOREIGN KEY (sk_waktu)  REFERENCES dim_waktu(sk_waktu),
    CONSTRAINT fk_fp_pasien FOREIGN KEY (sk_pasien) REFERENCES dim_pasien(sk_pasien),
    CONSTRAINT fk_fp_dokter FOREIGN KEY (sk_dokter) REFERENCES dim_dokter(sk_dokter),
    CONSTRAINT fk_fp_obat   FOREIGN KEY (sk_obat)   REFERENCES dim_obat(sk_obat)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS fact_diagnosis (
    sk_fakta_diagnosis BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    sk_waktu           INT UNSIGNED      NOT NULL,
    sk_pasien          INT UNSIGNED      NOT NULL,
    sk_dokter          INT UNSIGNED      NOT NULL,
    sk_diagnosis       INT UNSIGNED      NOT NULL,
    kelompok_usia      VARCHAR(25)       NOT NULL,
    diagnosis_id       BIGINT UNSIGNED   NOT NULL,
    visit_id           BIGINT UNSIGNED   NOT NULL,
    jumlah_kasus       TINYINT UNSIGNED  NOT NULL DEFAULT 1,
    dirujuk            TINYINT UNSIGNED  NOT NULL,
    PRIMARY KEY (sk_fakta_diagnosis),
    UNIQUE KEY uk_fact_diagnosis_src (diagnosis_id),
    CONSTRAINT fk_fd_waktu     FOREIGN KEY (sk_waktu)     REFERENCES dim_waktu(sk_waktu),
    CONSTRAINT fk_fd_pasien    FOREIGN KEY (sk_pasien)    REFERENCES dim_pasien(sk_pasien),
    CONSTRAINT fk_fd_dokter    FOREIGN KEY (sk_dokter)    REFERENCES dim_dokter(sk_dokter),
    CONSTRAINT fk_fd_diagnosis FOREIGN KEY (sk_diagnosis) REFERENCES dim_diagnosis(sk_diagnosis)
) ENGINE=InnoDB;
