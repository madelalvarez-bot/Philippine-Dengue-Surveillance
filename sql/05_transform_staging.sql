-- ============================================================================
-- 05_transform_staging.sql
-- Database: dengue_etl_staging
-- Purpose : Clean, standardize, align weeks, and compute quality/status flags
--           Reads from dengue_raw_dataset -> writes to dengue_etl_staging
-- ============================================================================

USE dengue_etl_staging;

-- ----------------------------------------------------------------------------
-- 1. Transform DOH provincial/city weekly surveillance records
-- ----------------------------------------------------------------------------
TRUNCATE TABLE stg_doh_dengue;

INSERT INTO stg_doh_dengue (
    raw_id,
    locality_name_clean,
    locality_type,
    region_code_clean,
    region_name_clean,
    report_date,
    epi_week,
    year_number,
    dengue_cases,
    dengue_deaths,
    case_fatality_rate,
    has_mortality_flag,
    is_peak_season_flag,
    zero_cases_flag,
    deaths_exceed_cases_flag,
    invalid_date_flag,
    missing_location_flag,
    missing_deaths_flag
)
SELECT
    r.raw_id,
    NULLIF(UPPER(TRIM(REPLACE(r.loc, '\r', ''))), '') AS locality_name_clean,
    CASE
        WHEN UPPER(TRIM(r.loc)) LIKE '%CITY%'
          OR UPPER(TRIM(r.loc)) IN ('MANILA', 'PATEROS', 'TACLOBAN') THEN 'City'
        WHEN NULLIF(TRIM(r.loc), '') IS NULL THEN 'Unknown'
        ELSE 'Province'
    END AS locality_type,
    CASE UPPER(TRIM(REPLACE(r.region, '\r', '')))
        WHEN 'BARMM'                         THEN 'BARMM'
        WHEN 'CAR'                           THEN 'CAR'
        WHEN 'CARAGA'                        THEN 'REGION XIII'
        WHEN 'NATIONAL CAPITAL REGION'       THEN 'NCR'
        WHEN 'REGION I-ILOCOS REGION'        THEN 'REGION I'
        WHEN 'REGION II-CAGAYAN VALLEY'      THEN 'REGION II'
        WHEN 'REGION III-CENTRAL LUZON'      THEN 'REGION III'
        WHEN 'REGION IV-A-CALABARZON'        THEN 'REGION IV-A'
        WHEN 'REGION IVB-MIMAROPA'           THEN 'MIMAROPA'
        WHEN 'REGION V-BICOL REGION'         THEN 'REGION V'
        WHEN 'REGION VI-WESTERN VISAYAS'     THEN 'REGION VI'
        WHEN 'REGION VII-CENTRAL VISAYAS'    THEN 'REGION VII'
        WHEN 'REGION VII-EASTERN VISAYAS'    THEN 'REGION VIII' -- Fixes raw DOH label typo
        WHEN 'REGION IX-ZAMBOANGA PENINSULA' THEN 'REGION IX'
        WHEN 'REGION X-NORTHERN MINDANAO'    THEN 'REGION X'
        WHEN 'REGION XI-DAVAO REGION'        THEN 'REGION XI'
        WHEN 'REGION XII-SOCCSKSARGEN'       THEN 'REGION XII'
        ELSE UPPER(TRIM(REPLACE(r.region, '\r', '')))
    END AS region_code_clean,
    CASE UPPER(TRIM(REPLACE(r.region, '\r', '')))
        WHEN 'BARMM'                         THEN 'Bangsamoro Autonomous Region in Muslim Mindanao'
        WHEN 'CAR'                           THEN 'Cordillera Administrative Region'
        WHEN 'CARAGA'                        THEN 'Caraga'
        WHEN 'NATIONAL CAPITAL REGION'       THEN 'National Capital Region'
        WHEN 'REGION I-ILOCOS REGION'        THEN 'Ilocos Region'
        WHEN 'REGION II-CAGAYAN VALLEY'      THEN 'Cagayan Valley'
        WHEN 'REGION III-CENTRAL LUZON'      THEN 'Central Luzon'
        WHEN 'REGION IV-A-CALABARZON'        THEN 'CALABARZON'
        WHEN 'REGION IVB-MIMAROPA'           THEN 'MIMAROPA'
        WHEN 'REGION V-BICOL REGION'         THEN 'Bicol Region'
        WHEN 'REGION VI-WESTERN VISAYAS'     THEN 'Western Visayas'
        WHEN 'REGION VII-CENTRAL VISAYAS'    THEN 'Central Visayas'
        WHEN 'REGION VII-EASTERN VISAYAS'    THEN 'Eastern Visayas'
        WHEN 'REGION IX-ZAMBOANGA PENINSULA' THEN 'Zamboanga Peninsula'
        WHEN 'REGION X-NORTHERN MINDANAO'    THEN 'Northern Mindanao'
        WHEN 'REGION XI-DAVAO REGION'        THEN 'Davao Region'
        WHEN 'REGION XII-SOCCSKSARGEN'       THEN 'SOCCSKSARGEN'
        ELSE UPPER(TRIM(REPLACE(r.region, '\r', '')))
    END AS region_name_clean,
    STR_TO_DATE(TRIM(REPLACE(r.report_date, '\r', '')), '%c/%e/%Y') AS report_date,
    WEEK(STR_TO_DATE(TRIM(REPLACE(r.report_date, '\r', '')), '%c/%e/%Y'), 3) AS epi_week,
    YEAR(STR_TO_DATE(TRIM(REPLACE(r.report_date, '\r', '')), '%c/%e/%Y')) AS year_number,
    CAST(NULLIF(TRIM(r.cases), '') AS SIGNED) AS dengue_cases,
    CAST(NULLIF(TRIM(r.deaths), '') AS SIGNED) AS dengue_deaths,
    CASE
        WHEN NULLIF(TRIM(r.cases), '') IS NULL
          OR CAST(NULLIF(TRIM(r.cases), '') AS SIGNED) <= 0
          OR NULLIF(TRIM(r.deaths), '') IS NULL THEN NULL
        ELSE ROUND(
            CAST(TRIM(r.deaths) AS DECIMAL(12,4)) / CAST(TRIM(r.cases) AS DECIMAL(12,4)),
            4
        )
    END AS case_fatality_rate,
    CASE
        WHEN NULLIF(TRIM(r.deaths), '') IS NOT NULL
         AND CAST(TRIM(r.deaths) AS SIGNED) > 0 THEN 1
        ELSE 0
    END AS has_mortality_flag,
    CASE
        WHEN MONTH(STR_TO_DATE(TRIM(REPLACE(r.report_date, '\r', '')), '%c/%e/%Y')) BETWEEN 6 AND 11 THEN 1
        ELSE 0
    END AS is_peak_season_flag,
    CASE
        WHEN CAST(NULLIF(TRIM(r.cases), '') AS SIGNED) = 0 THEN 1
        ELSE 0
    END AS zero_cases_flag,
    CASE
        WHEN NULLIF(TRIM(r.deaths), '') IS NOT NULL
         AND NULLIF(TRIM(r.cases), '') IS NOT NULL
         AND CAST(TRIM(r.deaths) AS SIGNED) > CAST(TRIM(r.cases) AS SIGNED) THEN 1
        ELSE 0
    END AS deaths_exceed_cases_flag,
    CASE
        WHEN STR_TO_DATE(TRIM(REPLACE(r.report_date, '\r', '')), '%c/%e/%Y') IS NULL THEN 1
        ELSE 0
    END AS invalid_date_flag,
    CASE
        WHEN NULLIF(TRIM(r.loc), '') IS NULL THEN 1
        ELSE 0
    END AS missing_location_flag,
    CASE
        WHEN NULLIF(TRIM(r.deaths), '') IS NULL THEN 1
        ELSE 0
    END AS missing_deaths_flag
FROM dengue_raw_dataset.raw_doh_dengue r
WHERE TRIM(r.loc) NOT LIKE '#%';

-- ----------------------------------------------------------------------------
-- 2. Transform UPRI regional dengue & meteorological weekly records
-- ----------------------------------------------------------------------------
TRUNCATE TABLE stg_upri_regional_climate;

INSERT INTO stg_upri_regional_climate (
    raw_id,
    region_code_clean,
    week_start_date,
    year_number,
    epi_week,
    regional_dengue_cases,
    rainfall_mm,
    mean_temperature_c,
    specific_humidity,
    is_peak_season_flag,
    zero_cases_flag,
    invalid_date_flag,
    dekadal_approx_flag,
    plausibility_flag
)
SELECT
    r.raw_id,
    UPPER(TRIM(REPLACE(r.region, '\r', ''))) AS region_code_clean,
    DATE_ADD(MAKEDATE(CAST(TRIM(r.yr) AS UNSIGNED), 1), INTERVAL (CAST(TRIM(r.wn) AS UNSIGNED) - 1) * 7 DAY) AS week_start_date,
    CAST(TRIM(r.yr) AS UNSIGNED) AS year_number,
    CAST(TRIM(r.wn) AS UNSIGNED) AS epi_week,
    CAST(NULLIF(TRIM(r.dc_doh), '') AS SIGNED) AS regional_dengue_cases,
    CAST(NULLIF(TRIM(r.rf_hdx), '') AS DECIMAL(10,4)) AS rainfall_mm,
    CAST(NULLIF(TRIM(r.temp_era5_land), '') AS DECIMAL(6,3)) AS mean_temperature_c,
    CAST(NULLIF(TRIM(r.sh_era5_land), '') AS DECIMAL(10,6)) AS specific_humidity,
    CASE
        WHEN MONTH(DATE_ADD(MAKEDATE(CAST(TRIM(r.yr) AS UNSIGNED), 1), INTERVAL (CAST(TRIM(r.wn) AS UNSIGNED) - 1) * 7 DAY)) BETWEEN 6 AND 11 THEN 1
        ELSE 0
    END AS is_peak_season_flag,
    CASE
        WHEN CAST(NULLIF(TRIM(r.dc_doh), '') AS SIGNED) = 0 THEN 1
        ELSE 0
    END AS zero_cases_flag,
    CASE
        WHEN DATE_ADD(MAKEDATE(CAST(TRIM(r.yr) AS UNSIGNED), 1), INTERVAL (CAST(TRIM(r.wn) AS UNSIGNED) - 1) * 7 DAY) IS NULL THEN 1
        ELSE 0
    END AS invalid_date_flag,
    CASE WHEN TRIM(r.flag_dekadal_approx) = '1' THEN 1 ELSE 0 END AS dekadal_approx_flag,
    CASE WHEN TRIM(REPLACE(r.flag_plausibility, '\r', '')) = '1' THEN 1 ELSE 0 END AS plausibility_flag
FROM dengue_raw_dataset.raw_upri_regional_climate r;

-- Staging verification summary
SELECT
    'stg_doh_dengue' AS table_name,
    COUNT(*) AS total_rows,
    SUM(zero_cases_flag) AS zero_cases,
    SUM(deaths_exceed_cases_flag) AS deaths_exceed_cases,
    SUM(missing_deaths_flag) AS missing_deaths,
    SUM(invalid_date_flag) AS invalid_dates
FROM stg_doh_dengue
UNION ALL
SELECT
    'stg_upri_regional_climate' AS table_name,
    COUNT(*) AS total_rows,
    SUM(zero_cases_flag) AS zero_cases,
    0 AS deaths_exceed_cases,
    0 AS missing_deaths,
    SUM(invalid_date_flag) AS invalid_dates
FROM stg_upri_regional_climate;
