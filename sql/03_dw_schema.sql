-- ============================================================================
-- 03_dw_schema.sql
-- Database: dengue_etl_dw
-- Purpose : Galaxy (fact constellation) star-schema data warehouse
--           4 conformed dimension tables + 2 fact tables at distinct grains
-- ============================================================================

CREATE DATABASE IF NOT EXISTS dengue_etl_dw
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE dengue_etl_dw;

-- Drop fact tables first due to foreign key constraints
DROP TABLE IF EXISTS fact_dengue_surveillance;
DROP TABLE IF EXISTS fact_regional_dengue_climate;
DROP TABLE IF EXISTS dim_severity_tier;
DROP TABLE IF EXISTS dim_region;
DROP TABLE IF EXISTS dim_location;
DROP TABLE IF EXISTS dim_date;

-- ============================================================================
-- Dimension 1: dim_date
-- ============================================================================
CREATE TABLE dim_date (
    date_key        INT UNSIGNED NOT NULL AUTO_INCREMENT,
    full_date       DATE         NOT NULL,
    epi_week        TINYINT UNSIGNED  NOT NULL,
    year_number     SMALLINT UNSIGNED NOT NULL,
    month_number    TINYINT UNSIGNED  NOT NULL,
    month_name      VARCHAR(15)  NOT NULL,
    quarter_number  TINYINT UNSIGNED  NOT NULL,
    PRIMARY KEY (date_key),
    UNIQUE KEY uq_dim_date_full_date (full_date),
    KEY idx_dim_date_yr_wk (year_number, epi_week)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- Dimension 2: dim_location (for province/city-level surveillance grain)
-- ============================================================================
CREATE TABLE dim_location (
    location_key    INT UNSIGNED NOT NULL AUTO_INCREMENT,
    locality_name   VARCHAR(150) NOT NULL,
    province_name   VARCHAR(150) NULL,
    locality_type   ENUM('City', 'Province', 'Unknown') NOT NULL DEFAULT 'Unknown',
    PRIMARY KEY (location_key),
    UNIQUE KEY uq_dim_location_name (locality_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- Dimension 3: dim_region (conformed across both fact tables)
-- ============================================================================
CREATE TABLE dim_region (
    region_key      INT UNSIGNED NOT NULL AUTO_INCREMENT,
    region_code     VARCHAR(30)  NOT NULL,
    region_name     VARCHAR(120) NOT NULL,
    island_group    ENUM('Luzon', 'Visayas', 'Mindanao') NOT NULL,
    PRIMARY KEY (region_key),
    UNIQUE KEY uq_dim_region_code (region_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- Dimension 4: dim_severity_tier (conformed across both fact tables)
-- ============================================================================
CREATE TABLE dim_severity_tier (
    severity_tier_key   INT UNSIGNED NOT NULL AUTO_INCREMENT,
    tier_code           VARCHAR(20)  NOT NULL,
    tier_label          VARCHAR(50)  NOT NULL,
    case_threshold_desc VARCHAR(150) NOT NULL,
    PRIMARY KEY (severity_tier_key),
    UNIQUE KEY uq_dim_severity_tier_code (tier_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- Fact 1: fact_dengue_surveillance
-- Grain: One row per province or major city per reporting week (DOH 2016-2021)
-- ============================================================================
CREATE TABLE fact_dengue_surveillance (
    surveillance_id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    date_key                 INT UNSIGNED NOT NULL,
    location_key             INT UNSIGNED NOT NULL,
    region_key               INT UNSIGNED NOT NULL,
    severity_tier_key        INT UNSIGNED NOT NULL,
    dengue_cases             INT          NOT NULL DEFAULT 0,
    dengue_deaths            INT          NULL,
    case_fatality_rate       DECIMAL(8,4) NULL,
    has_mortality_flag       TINYINT(1)   NOT NULL DEFAULT 0,
    is_peak_season_flag      TINYINT(1)   NOT NULL DEFAULT 0,
    zero_cases_flag          TINYINT(1)   NOT NULL DEFAULT 0,
    deaths_exceed_cases_flag TINYINT(1)   NOT NULL DEFAULT 0,
    invalid_date_flag        TINYINT(1)   NOT NULL DEFAULT 0,
    missing_location_flag    TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (surveillance_id),
    UNIQUE KEY uq_fact_surv_grain (date_key, location_key, region_key),
    KEY idx_fact_surv_region (region_key),
    KEY idx_fact_surv_severity (severity_tier_key),
    CONSTRAINT fk_fact_surv_date
        FOREIGN KEY (date_key) REFERENCES dim_date (date_key),
    CONSTRAINT fk_fact_surv_location
        FOREIGN KEY (location_key) REFERENCES dim_location (location_key),
    CONSTRAINT fk_fact_surv_region
        FOREIGN KEY (region_key) REFERENCES dim_region (region_key),
    CONSTRAINT fk_fact_surv_severity
        FOREIGN KEY (severity_tier_key) REFERENCES dim_severity_tier (severity_tier_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- Fact 2: fact_regional_dengue_climate
-- Grain: One row per region per epidemiological week (UPRI 2016-2025)
-- ============================================================================
CREATE TABLE fact_regional_dengue_climate (
    climate_surveillance_id  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    date_key                 INT UNSIGNED NOT NULL,
    region_key               INT UNSIGNED NOT NULL,
    severity_tier_key        INT UNSIGNED NOT NULL,
    regional_dengue_cases    INT          NOT NULL DEFAULT 0,
    rainfall_mm              DECIMAL(10,4) NULL,
    mean_temperature_c       DECIMAL(6,3)  NULL,
    specific_humidity        DECIMAL(10,6) NULL,
    is_peak_season_flag      TINYINT(1)    NOT NULL DEFAULT 0,
    zero_cases_flag          TINYINT(1)    NOT NULL DEFAULT 0,
    invalid_date_flag        TINYINT(1)    NOT NULL DEFAULT 0,
    dekadal_approx_flag      TINYINT(1)    NOT NULL DEFAULT 0,
    plausibility_flag        TINYINT(1)    NOT NULL DEFAULT 0,
    PRIMARY KEY (climate_surveillance_id),
    UNIQUE KEY uq_fact_clim_grain (date_key, region_key),
    KEY idx_fact_clim_region (region_key),
    KEY idx_fact_clim_severity (severity_tier_key),
    CONSTRAINT fk_fact_clim_date
        FOREIGN KEY (date_key) REFERENCES dim_date (date_key),
    CONSTRAINT fk_fact_clim_region
        FOREIGN KEY (region_key) REFERENCES dim_region (region_key),
    CONSTRAINT fk_fact_clim_severity
        FOREIGN KEY (severity_tier_key) REFERENCES dim_severity_tier (severity_tier_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
