-- ============================================================================
-- 06_load_dw.sql
-- Database: coffee_etl_dw
-- Purpose : Populate 4 dimension tables (incl. 1,440-row dim_time) & fact_sales
-- ============================================================================

USE coffee_etl_dw;

SET FOREIGN_KEY_CHECKS = 0;
TRUNCATE TABLE fact_sales;
TRUNCATE TABLE dim_product;
TRUNCATE TABLE dim_store;
TRUNCATE TABLE dim_time;
TRUNCATE TABLE dim_date;
SET FOREIGN_KEY_CHECKS = 1;

-- ============================================================================
-- 1. Populate dim_date
-- ============================================================================
INSERT INTO dim_date (
    full_date,
    `year`,
    `quarter`,
    month_number,
    month_name,
    `year_month`,
    week_of_year,
    day_of_month,
    day_of_week_num,
    day_name,
    is_weekend
)
SELECT DISTINCT
    s.full_date,
    YEAR(s.full_date),
    QUARTER(s.full_date),
    MONTH(s.full_date),
    MONTHNAME(s.full_date),
    DATE_FORMAT(s.full_date, '%Y-%m'),
    WEEK(s.full_date, 3),
    DAYOFMONTH(s.full_date),
    DAYOFWEEK(s.full_date),
    DAYNAME(s.full_date),
    CASE WHEN DAYOFWEEK(s.full_date) IN (1, 7) THEN 1 ELSE 0 END
FROM coffee_etl_staging.stg_coffee_sales s
ORDER BY s.full_date;

-- ============================================================================
-- 2. Pre-populate dim_time at 1-minute granularity (24 x 60 = 1,440 rows)
-- ============================================================================
INSERT INTO dim_time (hour_24, minute, hour_label, daypart)
SELECT
    h.n AS hour_24,
    m.n AS minute,
    DATE_FORMAT(MAKETIME(h.n, 0, 0), '%l:00 %p') AS hour_label,
    CASE
        WHEN h.n < 12 THEN 'Morning'
        WHEN h.n < 17 THEN 'Afternoon'
        ELSE 'Evening'
    END AS daypart
FROM (
    SELECT 0 AS n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5
    UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9 UNION ALL SELECT 10 UNION ALL SELECT 11
    UNION ALL SELECT 12 UNION ALL SELECT 13 UNION ALL SELECT 14 UNION ALL SELECT 15 UNION ALL SELECT 16 UNION ALL SELECT 17
    UNION ALL SELECT 18 UNION ALL SELECT 19 UNION ALL SELECT 20 UNION ALL SELECT 21 UNION ALL SELECT 22 UNION ALL SELECT 23
) h
CROSS JOIN (
    SELECT d1.n * 10 + d2.n AS n
    FROM (SELECT 0 AS n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5) d1
    CROSS JOIN (SELECT 0 AS n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) d2
) m
ORDER BY h.n, m.n;

-- ============================================================================
-- 3. Populate dim_store
-- ============================================================================
INSERT INTO dim_store (store_id, store_location)
SELECT DISTINCT s.store_id, s.store_location
FROM coffee_etl_staging.stg_coffee_sales s
ORDER BY s.store_id;

-- ============================================================================
-- 4. Populate dim_product
-- ============================================================================
INSERT INTO dim_product (product_id, product_category, product_type, product_detail, product_size)
SELECT
    s.product_id,
    MIN(s.product_category),
    MIN(s.product_type),
    MIN(s.product_detail),
    MIN(s.product_size)
FROM coffee_etl_staging.stg_coffee_sales s
GROUP BY s.product_id
ORDER BY s.product_id;

-- ============================================================================
-- 5. Populate fact_sales
-- ============================================================================
INSERT INTO fact_sales (
    date_key,
    time_key,
    store_key,
    product_key,
    transaction_qty,
    unit_price,
    sales_amount
)
SELECT
    dd.date_key,
    dt.time_key,
    ds.store_key,
    dp.product_key,
    s.transaction_qty,
    s.unit_price,
    s.sales_amount
FROM coffee_etl_staging.stg_coffee_sales s
JOIN dim_date dd    ON dd.full_date = s.full_date
JOIN dim_time dt    ON dt.hour_24 = s.hour_24 AND dt.minute = s.minute
JOIN dim_store ds   ON ds.store_id = s.store_id
JOIN dim_product dp ON dp.product_id = s.product_id;

-- ============================================================================
-- 6. Populate Pre-Aggregated ROLAP Cube (fast dashboard slicing)
-- ============================================================================
DROP TABLE IF EXISTS agg_sales_cube;
CREATE TABLE agg_sales_cube (
    month_number TINYINT NOT NULL,
    `year_month` CHAR(7) NOT NULL,
    month_name VARCHAR(15) NOT NULL,
    is_weekend TINYINT(1) NOT NULL,
    hour_24 TINYINT NOT NULL,
    hour_label VARCHAR(15) NOT NULL,
    daypart VARCHAR(15) NOT NULL,
    store_location VARCHAR(100) NOT NULL,
    product_id INT NOT NULL,
    product_category VARCHAR(100) NOT NULL,
    product_type VARCHAR(100) NOT NULL,
    product_detail VARCHAR(150) NOT NULL,
    product_size VARCHAR(20) NOT NULL,
    txns INT NOT NULL,
    units INT NOT NULL,
    revenue DECIMAL(14,2) NOT NULL,
    min_price DECIMAL(10,2) NOT NULL,
    max_price DECIMAL(10,2) NOT NULL,
    INDEX idx_cube_store (store_location),
    INDEX idx_cube_cat (product_category),
    INDEX idx_cube_month (month_number),
    INDEX idx_cube_daypart (daypart)
) ENGINE=InnoDB;

INSERT INTO agg_sales_cube
SELECT
    dd.month_number,
    dd.`year_month`,
    dd.month_name,
    dd.is_weekend,
    dt.hour_24,
    TRIM(dt.hour_label) AS hour_label,
    dt.daypart,
    ds.store_location,
    dp.product_id,
    dp.product_category,
    dp.product_type,
    dp.product_detail,
    dp.product_size,
    COUNT(*) AS txns,
    SUM(f.transaction_qty) AS units,
    SUM(f.sales_amount) AS revenue,
    MIN(f.unit_price) AS min_price,
    MAX(f.unit_price) AS max_price
FROM fact_sales f
JOIN dim_date dd    ON dd.date_key = f.date_key
JOIN dim_time dt    ON dt.time_key = f.time_key
JOIN dim_store ds   ON ds.store_key = f.store_key
JOIN dim_product dp ON dp.product_key = f.product_key
GROUP BY
    dd.month_number, dd.`year_month`, dd.month_name, dd.is_weekend,
    dt.hour_24, TRIM(dt.hour_label), dt.daypart,
    ds.store_location,
    dp.product_id, dp.product_category, dp.product_type, dp.product_detail, dp.product_size;

-- ============================================================================
-- 7. Verification Summary
-- ============================================================================
SELECT 'dim_date' AS table_name, COUNT(*) AS row_count FROM dim_date
UNION ALL SELECT 'dim_time', COUNT(*) FROM dim_time
UNION ALL SELECT 'dim_store', COUNT(*) FROM dim_store
UNION ALL SELECT 'dim_product', COUNT(*) FROM dim_product
UNION ALL SELECT 'fact_sales', COUNT(*) FROM fact_sales
UNION ALL SELECT 'agg_sales_cube', COUNT(*) FROM agg_sales_cube;
