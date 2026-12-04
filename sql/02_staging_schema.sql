-- ============================================================================
-- 02_staging_schema.sql
-- Database: dengue_etl_staging
-- Purpose : Cleaned, standardized, week-aligned records with quality flags
-- ============================================================================

CREATE DATABASE IF NOT EXISTS dengue_etl_staging
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE dengue_etl_staging;

-- Staging table for DOH provincial/city weekly surveillance records
DROP TABLE IF EXISTS stg_doh_dengue;
CREATE TABLE stg_doh_dengue (
    stg_id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    raw_id                   BIGINT UNSIGNED NOT NULL,
    locality_name_clean      VARCHAR(150) NULL,
    locality_type            ENUM('City', 'Province', 'Unknown') NOT NULL DEFAULT 'Unknown',
    region_code_clean        VARCHAR(30)  NULL,
    region_name_clean        VARCHAR(120) NULL,
    report_date              DATE         NULL,
    epi_week                 TINYINT UNSIGNED NULL,
    year_number              SMALLINT UNSIGNED NULL,
    dengue_cases             INT          NULL,
    dengue_deaths            INT          NULL,
    case_fatality_rate       DECIMAL(8,4) NULL,
    -- Status indicators
    has_mortality_flag       TINYINT(1)   NOT NULL DEFAULT 0,
    is_peak_season_flag      TINYINT(1)   NOT NULL DEFAULT 0,
    -- Data quality flags
    zero_cases_flag          TINYINT(1)   NOT NULL DEFAULT 0,
    deaths_exceed_cases_flag TINYINT(1)   NOT NULL DEFAULT 0,
    invalid_date_flag        TINYINT(1)   NOT NULL DEFAULT 0,
    missing_location_flag    TINYINT(1)   NOT NULL DEFAULT 0,
    missing_deaths_flag      TINYINT(1)   NOT NULL DEFAULT 0,
    staged_at                TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (stg_id),
    KEY idx_stg_doh_date (report_date),
    KEY idx_stg_doh_region (region_code_clean),
    KEY idx_stg_doh_loc (locality_name_clean)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Staging table for UPRI regional dengue & meteorological weekly records
DROP TABLE IF EXISTS stg_upri_regional_climate;
CREATE TABLE stg_upri_regional_climate (
    stg_id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    raw_id                BIGINT UNSIGNED NOT NULL,
    region_code_clean     VARCHAR(30)   NULL,
    week_start_date       DATE          NULL,
    year_number           SMALLINT UNSIGNED NULL,
    epi_week              TINYINT UNSIGNED  NULL,
    regional_dengue_cases INT           NULL,
    rainfall_mm           DECIMAL(10,4) NULL,
    mean_temperature_c    DECIMAL(6,3)  NULL,
    specific_humidity     DECIMAL(10,6) NULL,
    -- Status indicators
    is_peak_season_flag   TINYINT(1)    NOT NULL DEFAULT 0,
    -- Data quality flags
    zero_cases_flag       TINYINT(1)    NOT NULL DEFAULT 0,
    invalid_date_flag     TINYINT(1)    NOT NULL DEFAULT 0,
    dekadal_approx_flag   TINYINT(1)    NOT NULL DEFAULT 0,
    plausibility_flag     TINYINT(1)    NOT NULL DEFAULT 0,
    staged_at             TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (stg_id),
    KEY idx_stg_upri_yr_wn (year_number, epi_week),
    KEY idx_stg_upri_region (region_code_clean)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
