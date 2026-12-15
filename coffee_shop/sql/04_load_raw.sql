-- ============================================================================
-- 04_load_raw.sql
-- Database: coffee_raw_dataset
-- Purpose : Bulk-load Coffee-Shop-Sales (2).csv into raw_coffee_sales
-- ============================================================================

USE coffee_raw_dataset;

TRUNCATE TABLE raw_coffee_sales;
LOAD DATA LOCAL INFILE 'C:/Users/Welmar/Documents/Dengue/Philippine-Dengue-Surveillance/coffee_shop/Coffee-Shop-Sales (2).csv'
INTO TABLE raw_coffee_sales
CHARACTER SET utf8mb4
FIELDS TERMINATED BY ','
OPTIONALLY ENCLOSED BY '"'
LINES TERMINATED BY '\n'
IGNORE 1 LINES
(transaction_id, transaction_date, transaction_time, transaction_qty, store_id, store_location, product_id, unit_price, product_category, product_type, product_detail);

SELECT 'raw_coffee_sales' AS table_name, COUNT(*) AS row_count FROM raw_coffee_sales;
