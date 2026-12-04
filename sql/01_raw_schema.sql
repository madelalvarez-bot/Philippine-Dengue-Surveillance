-- ============================================================================
-- 01_raw_schema.sql
-- Database: dengue_raw_dataset
-- Purpose : Stores unmodified raw data ingested from DOH-Epi CSV and UPRI XLSX
-- ============================================================================

CREATE DATABASE IF NOT EXISTS dengue_raw_dataset
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE dengue_raw_dataset;

-- Raw table for DOH-Epi Dengue Data 2016-2021.csv
-- All columns stored as VARCHAR initially so HXL rows, blanks, or malformed
-- dates never fail ingestion.
DROP TABLE IF EXISTS raw_doh_dengue;
CREATE TABLE raw_doh_dengue (
    raw_id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    loc             VARCHAR(150) NULL,
    cases           VARCHAR(50)  NULL,
    deaths          VARCHAR(50)  NULL,
    report_date     VARCHAR(50)  NULL,
    region          VARCHAR(150) NULL,
    ingested_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (raw_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Raw table for UPRI Regional Data (extracted from Dengue_Environmental Vars_Dataset.xlsx)
DROP TABLE IF EXISTS raw_upri_regional_climate;
CREATE TABLE raw_upri_regional_climate (
    raw_id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    region               VARCHAR(50)  NULL,
    yr                   VARCHAR(20)  NULL,
    wn                   VARCHAR(20)  NULL,
    dc_doh               VARCHAR(50)  NULL,
    rf_hdx               VARCHAR(50)  NULL,
    temp_era5_land       VARCHAR(50)  NULL,
    sh_era5_land         VARCHAR(50)  NULL,
    flag_dekadal_approx  VARCHAR(20)  NULL,
    flag_plausibility    VARCHAR(20)  NULL,
    ingested_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (raw_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
