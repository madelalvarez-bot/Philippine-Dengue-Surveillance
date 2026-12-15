-- ============================================================================
-- 07_analytics_queries.sql
-- Database: dengue_etl_dw
-- Purpose : Analytical SQL queries answering the 4 project objectives
-- ============================================================================

USE dengue_etl_dw;

-- ============================================================================
-- Objective 1A: Regional dengue cases, deaths, and CFR (2016-2021)
-- ============================================================================
SELECT
    dr.region_code,
    dr.region_name,
    dr.island_group,
    SUM(f.dengue_cases) AS total_cases,
    SUM(COALESCE(f.dengue_deaths, 0)) AS total_deaths,
    ROUND(
        SUM(CASE WHEN f.deaths_exceed_cases_flag = 0 AND f.dengue_deaths IS NOT NULL THEN f.dengue_deaths ELSE 0 END) * 100.0
        / NULLIF(SUM(CASE WHEN f.deaths_exceed_cases_flag = 0 AND f.dengue_deaths IS NOT NULL THEN f.dengue_cases ELSE 0 END), 0),
        2
    ) AS clean_cfr_pct
FROM fact_dengue_surveillance f
JOIN dim_region dr ON dr.region_key = f.region_key
GROUP BY dr.region_code, dr.region_name, dr.island_group
ORDER BY total_cases DESC;

-- ============================================================================
-- Objective 1B: Top 15 provinces and major cities by total dengue cases (2016-2021)
-- ============================================================================
SELECT
    dl.locality_name,
    dl.locality_type,
    dr.region_code,
    SUM(f.dengue_cases) AS total_cases,
    SUM(COALESCE(f.dengue_deaths, 0)) AS total_deaths
FROM fact_dengue_surveillance f
JOIN dim_location dl ON dl.location_key = f.location_key
JOIN dim_region dr ON dr.region_key = f.region_key
GROUP BY dl.locality_name, dl.locality_type, dr.region_code
ORDER BY total_cases DESC
LIMIT 15;

-- ============================================================================
-- Objective 2A: Annual & quarterly dengue trends (2016-2021)
-- ============================================================================
SELECT
    dd.year_number,
    dd.quarter_number,
    SUM(f.dengue_cases) AS total_cases,
    SUM(COALESCE(f.dengue_deaths, 0)) AS total_deaths
FROM fact_dengue_surveillance f
JOIN dim_date dd ON dd.date_key = f.date_key
GROUP BY dd.year_number, dd.quarter_number
ORDER BY dd.year_number, dd.quarter_number;

-- ============================================================================
-- Objective 2B: Seasonal outbreak peaks by epidemiological week & month
-- ============================================================================
SELECT
    dd.epi_week,
    ROUND(AVG(weekly_totals.week_cases), 1) AS avg_national_weekly_cases,
    MAX(weekly_totals.week_cases) AS peak_national_weekly_cases
FROM (
    SELECT
        dd.year_number,
        dd.epi_week,
        SUM(f.dengue_cases) AS week_cases
    FROM fact_dengue_surveillance f
    JOIN dim_date dd ON dd.date_key = f.date_key
    GROUP BY dd.year_number, dd.epi_week
) weekly_totals
JOIN dim_date dd
    ON dd.year_number = weekly_totals.year_number
   AND dd.epi_week = weekly_totals.epi_week
GROUP BY dd.epi_week
ORDER BY avg_national_weekly_cases DESC
LIMIT 15;

-- ============================================================================
-- Objective 3: Case Fatality Rate (CFR) comparison — Cities vs. Provinces
-- Excludes zero-case rows, missing death rows, and deaths > cases anomalies
-- ============================================================================
SELECT
    dl.locality_type,
    COUNT(*) AS valid_reporting_weeks,
    SUM(f.dengue_cases) AS total_cases,
    SUM(f.dengue_deaths) AS total_deaths,
    ROUND(SUM(f.dengue_deaths) * 100.0 / NULLIF(SUM(f.dengue_cases), 0), 3) AS aggregate_cfr_pct,
    ROUND(AVG(f.case_fatality_rate) * 100.0, 3) AS avg_weekly_cfr_pct
FROM fact_dengue_surveillance f
JOIN dim_location dl ON dl.location_key = f.location_key
WHERE f.zero_cases_flag = 0
  AND f.deaths_exceed_cases_flag = 0
  AND f.dengue_deaths IS NOT NULL
GROUP BY dl.locality_type
ORDER BY aggregate_cfr_pct DESC;

-- ============================================================================
-- Objective 4A: Climate conditions vs. dengue severity tiers (UPRI 2016-2025)
-- ============================================================================
SELECT
    dst.tier_code,
    dst.tier_label,
    COUNT(*) AS region_week_count,
    ROUND(AVG(fc.regional_dengue_cases), 1) AS avg_weekly_cases,
    ROUND(AVG(fc.rainfall_mm), 2) AS avg_rainfall_mm,
    ROUND(AVG(fc.mean_temperature_c), 2) AS avg_temp_c,
    ROUND(AVG(fc.specific_humidity), 2) AS avg_specific_humidity
FROM fact_regional_dengue_climate fc
JOIN dim_severity_tier dst ON dst.severity_tier_key = fc.severity_tier_key
WHERE fc.plausibility_flag = 0
GROUP BY dst.severity_tier_key, dst.tier_code, dst.tier_label
ORDER BY avg_weekly_cases ASC;

-- ============================================================================
-- Objective 4B: Regional dengue & climate summary by peak vs. non-peak season
-- ============================================================================
SELECT
    dr.region_code,
    CASE WHEN fc.is_peak_season_flag = 1 THEN 'Peak (Jun-Nov)' ELSE 'Off-Peak (Dec-May)' END AS season,
    COUNT(*) AS weeks_observed,
    SUM(fc.regional_dengue_cases) AS total_cases,
    ROUND(AVG(fc.regional_dengue_cases), 1) AS avg_weekly_cases,
    ROUND(AVG(fc.rainfall_mm), 2) AS avg_rainfall_mm,
    ROUND(AVG(fc.mean_temperature_c), 2) AS avg_temp_c,
    ROUND(AVG(fc.specific_humidity), 2) AS avg_specific_humidity
FROM fact_regional_dengue_climate fc
JOIN dim_region dr ON dr.region_key = fc.region_key
WHERE fc.plausibility_flag = 0
GROUP BY dr.region_code, fc.is_peak_season_flag
ORDER BY dr.region_code, fc.is_peak_season_flag DESC;

-- ============================================================================
-- OLAP Operations (Section X / Appendix A)
-- ============================================================================

-- 1. Roll-up: Weekly cases and deaths aggregated by year + grand total
SELECT
    dd.year_number,
    COUNT(*)                         AS report_rows,
    SUM(f.dengue_cases)              AS total_cases,
    SUM(COALESCE(f.dengue_deaths,0)) AS total_deaths
FROM fact_dengue_surveillance f
JOIN dim_date dd ON dd.date_key = f.date_key
GROUP BY dd.year_number WITH ROLLUP;

-- 2. Drill-down: 2019 broken down by quarter and month
SELECT
    dd.quarter_number,
    dd.month_number,
    dd.month_name,
    SUM(f.dengue_cases) AS total_cases
FROM fact_dengue_surveillance f
JOIN dim_date dd ON dd.date_key = f.date_key
WHERE dd.year_number = 2019
GROUP BY dd.quarter_number, dd.month_number, dd.month_name
ORDER BY dd.quarter_number, dd.month_number;

-- 3. Slice: Visayas island group regions
SELECT
    dr.region_code,
    dr.region_name,
    SUM(f.dengue_cases) AS total_cases
FROM fact_dengue_surveillance f
JOIN dim_region dr ON dr.region_key = f.region_key
WHERE dr.island_group = 'Visayas'
GROUP BY dr.region_code, dr.region_name
ORDER BY total_cases DESC;

-- 4. Dice: 2018-2019, Luzon & Visayas, Cities with >= 3,000 cases
SELECT
    dd.year_number,
    dr.island_group,
    dl.locality_name,
    SUM(f.dengue_cases) AS total_cases
FROM fact_dengue_surveillance f
JOIN dim_date     dd ON dd.date_key     = f.date_key
JOIN dim_region   dr ON dr.region_key   = f.region_key
JOIN dim_location dl ON dl.location_key = f.location_key
WHERE dd.year_number IN (2018, 2019)
  AND dr.island_group IN ('Luzon', 'Visayas')
  AND dl.locality_type = 'City'
GROUP BY dd.year_number, dr.island_group, dl.locality_name
HAVING SUM(f.dengue_cases) >= 3000
ORDER BY dd.year_number, total_cases DESC;

-- 5. Pivot: Year x Quarter cross-tab
SELECT
    dd.year_number AS year,
    SUM(CASE WHEN dd.quarter_number = 1 THEN f.dengue_cases ELSE 0 END) AS Q1,
    SUM(CASE WHEN dd.quarter_number = 2 THEN f.dengue_cases ELSE 0 END) AS Q2,
    SUM(CASE WHEN dd.quarter_number = 3 THEN f.dengue_cases ELSE 0 END) AS Q3,
    SUM(CASE WHEN dd.quarter_number = 4 THEN f.dengue_cases ELSE 0 END) AS Q4,
    SUM(f.dengue_cases) AS total_cases
FROM fact_dengue_surveillance f
JOIN dim_date dd ON dd.date_key = f.date_key
GROUP BY dd.year_number
ORDER BY dd.year_number;
