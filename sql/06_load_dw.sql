-- ============================================================================
-- 06_load_dw.sql
-- Database: dengue_etl_dw
-- Purpose : Populate conformed dimensions and both fact tables from staging
-- ============================================================================

USE dengue_etl_dw;

-- Clear fact tables before reloading dimensions
SET FOREIGN_KEY_CHECKS = 0;
TRUNCATE TABLE fact_dengue_surveillance;
TRUNCATE TABLE fact_regional_dengue_climate;
TRUNCATE TABLE dim_severity_tier;
TRUNCATE TABLE dim_region;
TRUNCATE TABLE dim_location;
TRUNCATE TABLE dim_date;
SET FOREIGN_KEY_CHECKS = 1;

-- ============================================================================
-- 1. Populate dim_region (all 17 Philippine administrative regions)
-- ============================================================================
INSERT INTO dim_region (region_code, region_name, island_group) VALUES
('NCR',         'National Capital Region',                        'Luzon'),
('CAR',         'Cordillera Administrative Region',               'Luzon'),
('REGION I',    'Ilocos Region',                                  'Luzon'),
('REGION II',   'Cagayan Valley',                                 'Luzon'),
('REGION III',  'Central Luzon',                                  'Luzon'),
('REGION IV-A', 'CALABARZON',                                     'Luzon'),
('MIMAROPA',    'MIMAROPA',                                       'Luzon'),
('REGION V',    'Bicol Region',                                   'Luzon'),
('REGION VI',   'Western Visayas',                                'Visayas'),
('REGION VII',  'Central Visayas',                                'Visayas'),
('REGION VIII', 'Eastern Visayas',                                'Visayas'),
('REGION IX',   'Zamboanga Peninsula',                            'Mindanao'),
('REGION X',    'Northern Mindanao',                              'Mindanao'),
('REGION XI',   'Davao Region',                                   'Mindanao'),
('REGION XII',  'SOCCSKSARGEN',                                   'Mindanao'),
('REGION XIII', 'Caraga',                                         'Mindanao'),
('BARMM',       'Bangsamoro Autonomous Region in Muslim Mindanao', 'Mindanao');

-- ============================================================================
-- 2. Populate dim_severity_tier
-- ============================================================================
INSERT INTO dim_severity_tier (tier_code, tier_label, case_threshold_desc) VALUES
('LOW',      'Low',                 '0 to 9 weekly dengue cases'),
('MODERATE', 'Moderate',            '10 to 49 weekly dengue cases'),
('HIGH',     'High',                '50 to 199 weekly dengue cases'),
('CRITICAL', 'Critical / Outbreak', '200 or more weekly dengue cases');

-- ============================================================================
-- 3. Populate dim_location (from staged DOH localities)
-- ============================================================================
INSERT INTO dim_location (locality_name, province_name, locality_type)
SELECT DISTINCT
    s.locality_name_clean,
    CASE
        WHEN s.locality_type = 'Province' THEN s.locality_name_clean
        ELSE NULL
    END AS province_name,
    s.locality_type
FROM dengue_etl_staging.stg_doh_dengue s
WHERE s.locality_name_clean IS NOT NULL
ORDER BY s.locality_name_clean;

-- ============================================================================
-- 4. Populate dim_date (union of all dates from DOH and UPRI staging tables)
-- ============================================================================
INSERT INTO dim_date (full_date, epi_week, year_number, month_number, month_name, quarter_number)
SELECT DISTINCT
    d.dt AS full_date,
    WEEK(d.dt, 3) AS epi_week,
    YEAR(d.dt) AS year_number,
    MONTH(d.dt) AS month_number,
    MONTHNAME(d.dt) AS month_name,
    QUARTER(d.dt) AS quarter_number
FROM (
    SELECT report_date AS dt FROM dengue_etl_staging.stg_doh_dengue WHERE report_date IS NOT NULL
    UNION
    SELECT week_start_date AS dt FROM dengue_etl_staging.stg_upri_regional_climate WHERE week_start_date IS NOT NULL
) d
ORDER BY d.dt;

-- ============================================================================
-- 5. Populate fact_dengue_surveillance
-- ============================================================================
INSERT INTO fact_dengue_surveillance (
    date_key,
    location_key,
    region_key,
    severity_tier_key,
    dengue_cases,
    dengue_deaths,
    case_fatality_rate,
    has_mortality_flag,
    is_peak_season_flag,
    zero_cases_flag,
    deaths_exceed_cases_flag,
    invalid_date_flag,
    missing_location_flag
)
SELECT
    dd.date_key,
    dl.location_key,
    dr.region_key,
    dst.severity_tier_key,
    COALESCE(s.dengue_cases, 0),
    s.dengue_deaths,
    s.case_fatality_rate,
    s.has_mortality_flag,
    s.is_peak_season_flag,
    s.zero_cases_flag,
    s.deaths_exceed_cases_flag,
    s.invalid_date_flag,
    s.missing_location_flag
FROM dengue_etl_staging.stg_doh_dengue s
JOIN dim_date dd
    ON dd.full_date = s.report_date
JOIN dim_location dl
    ON dl.locality_name = s.locality_name_clean
JOIN dim_region dr
    ON dr.region_code = s.region_code_clean
JOIN dim_severity_tier dst
    ON dst.tier_code = CASE
        WHEN COALESCE(s.dengue_cases, 0) < 10  THEN 'LOW'
        WHEN COALESCE(s.dengue_cases, 0) < 50  THEN 'MODERATE'
        WHEN COALESCE(s.dengue_cases, 0) < 200 THEN 'HIGH'
        ELSE 'CRITICAL'
    END;

-- ============================================================================
-- 6. Populate fact_regional_dengue_climate
-- ============================================================================
INSERT INTO fact_regional_dengue_climate (
    date_key,
    region_key,
    severity_tier_key,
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
    dd.date_key,
    dr.region_key,
    dst.severity_tier_key,
    COALESCE(s.regional_dengue_cases, 0),
    s.rainfall_mm,
    s.mean_temperature_c,
    s.specific_humidity,
    s.is_peak_season_flag,
    s.zero_cases_flag,
    s.invalid_date_flag,
    s.dekadal_approx_flag,
    s.plausibility_flag
FROM dengue_etl_staging.stg_upri_regional_climate s
JOIN dim_date dd
    ON dd.full_date = s.week_start_date
JOIN dim_region dr
    ON dr.region_code = s.region_code_clean
JOIN dim_severity_tier dst
    ON dst.tier_code = CASE
        WHEN COALESCE(s.regional_dengue_cases, 0) < 10  THEN 'LOW'
        WHEN COALESCE(s.regional_dengue_cases, 0) < 50  THEN 'MODERATE'
        WHEN COALESCE(s.regional_dengue_cases, 0) < 200 THEN 'HIGH'
        ELSE 'CRITICAL'
    END;

-- ============================================================================
-- 7. Data Warehouse Verification Counts
-- ============================================================================
SELECT 'dim_date' AS table_name, COUNT(*) AS row_count FROM dim_date
UNION ALL
SELECT 'dim_location', COUNT(*) FROM dim_location
UNION ALL
SELECT 'dim_region', COUNT(*) FROM dim_region
UNION ALL
SELECT 'dim_severity_tier', COUNT(*) FROM dim_severity_tier
UNION ALL
SELECT 'fact_dengue_surveillance', COUNT(*) FROM fact_dengue_surveillance
UNION ALL
SELECT 'fact_regional_dengue_climate', COUNT(*) FROM fact_regional_dengue_climate;
