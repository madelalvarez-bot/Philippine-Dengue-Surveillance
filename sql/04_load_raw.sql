-- ============================================================================
-- 04_load_raw.sql
-- Database: dengue_raw_dataset
-- Purpose : Bulk-load both raw CSV files into dengue_raw_dataset
-- Run with: mysql --local-infile=1 -u root < sql/04_load_raw.sql
-- ============================================================================

USE dengue_raw_dataset;

TRUNCATE TABLE raw_doh_dengue;
LOAD DATA LOCAL INFILE 'C:/Users/Welmar/Documents/Dengue/Philippine-Dengue-Surveillance/doh-epi-dengue-data-2016-2021 (3).csv'
INTO TABLE raw_doh_dengue
CHARACTER SET utf8mb4
FIELDS TERMINATED BY ','
OPTIONALLY ENCLOSED BY '"'
LINES TERMINATED BY '\n'
IGNORE 1 LINES
(loc, cases, deaths, report_date, region);

TRUNCATE TABLE raw_upri_regional_climate;
LOAD DATA LOCAL INFILE 'C:/Users/Welmar/Documents/Dengue/Philippine-Dengue-Surveillance/data/upri_regional_dengue_climate.csv'
INTO TABLE raw_upri_regional_climate
CHARACTER SET utf8mb4
FIELDS TERMINATED BY ','
OPTIONALLY ENCLOSED BY '"'
LINES TERMINATED BY '\r\n'
IGNORE 1 LINES
(region, yr, wn, dc_doh, rf_hdx, temp_era5_land, sh_era5_land, flag_dekadal_approx, flag_plausibility);

SELECT 'raw_doh_dengue' AS table_name, COUNT(*) AS row_count FROM raw_doh_dengue
UNION ALL
SELECT 'raw_upri_regional_climate' AS table_name, COUNT(*) AS row_count FROM raw_upri_regional_climate;
