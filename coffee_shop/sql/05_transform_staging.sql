-- ============================================================================
-- 05_transform_staging.sql
-- Database: coffee_etl_staging
-- Purpose : Clean, type-cast, parse cup sizes, and compute sales_amount
-- ============================================================================

USE coffee_etl_staging;

TRUNCATE TABLE stg_coffee_sales;

INSERT INTO stg_coffee_sales (
    raw_id,
    transaction_id,
    full_date,
    hour_24,
    minute,
    transaction_qty,
    store_id,
    store_location,
    product_id,
    unit_price,
    sales_amount,
    product_category,
    product_type,
    product_detail,
    product_size
)
SELECT
    r.raw_id,
    CAST(TRIM(r.transaction_id) AS UNSIGNED) AS transaction_id,
    STR_TO_DATE(TRIM(r.transaction_date), '%c/%e/%y') AS full_date,
    HOUR(STR_TO_DATE(TRIM(r.transaction_time), '%H:%i:%s')) AS hour_24,
    MINUTE(STR_TO_DATE(TRIM(r.transaction_time), '%H:%i:%s')) AS minute,
    CAST(TRIM(r.transaction_qty) AS SIGNED) AS transaction_qty,
    CAST(TRIM(r.store_id) AS SIGNED) AS store_id,
    TRIM(r.store_location) AS store_location,
    CAST(TRIM(r.product_id) AS SIGNED) AS product_id,
    CAST(TRIM(r.unit_price) AS DECIMAL(10,2)) AS unit_price,
    ROUND(CAST(TRIM(r.transaction_qty) AS DECIMAL(12,2)) * CAST(TRIM(r.unit_price) AS DECIMAL(10,2)), 2) AS sales_amount,
    TRIM(r.product_category) AS product_category,
    TRIM(r.product_type) AS product_type,
    TRIM(REPLACE(r.product_detail, '\r', '')) AS product_detail,
    CASE
        WHEN TRIM(REPLACE(r.product_detail, '\r', '')) LIKE '% Sm' THEN 'Sm'
        WHEN TRIM(REPLACE(r.product_detail, '\r', '')) LIKE '% Rg' THEN 'Rg'
        WHEN TRIM(REPLACE(r.product_detail, '\r', '')) LIKE '% Lg' THEN 'Lg'
        ELSE 'Standard'
    END AS product_size
FROM coffee_raw_dataset.raw_coffee_sales r;

SELECT
    COUNT(*) AS staged_rows,
    SUM(transaction_qty) AS total_units,
    SUM(sales_amount) AS total_revenue
FROM stg_coffee_sales;
