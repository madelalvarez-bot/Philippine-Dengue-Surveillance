-- ============================================================================
-- 08_scd_demo.sql
-- Database: coffee_etl_dw
-- Purpose : SCD Type 1 demonstration (rolled back) for Section IX screenshots
-- ============================================================================

USE coffee_etl_dw;

START TRANSACTION;

-- 1. Before: check product_id = 32 (Ethiopia Rg) and linked facts
SELECT dp.product_key, dp.product_id, dp.product_detail, dp.product_size,
       COUNT(f.sales_key) AS linked_facts, SUM(f.sales_amount) AS total_sales
FROM dim_product dp
JOIN fact_sales f ON f.product_key = dp.product_key
WHERE dp.product_id = 32
GROUP BY dp.product_key, dp.product_id, dp.product_detail, dp.product_size;

-- 2. SCD Type 1 Overwrite: standardize label to 'Ethiopia Regular'
UPDATE dim_product
SET product_detail = 'Ethiopia Regular'
WHERE product_id = 32;

-- 3. After: same surrogate key and linked facts, updated label
SELECT dp.product_key, dp.product_id, dp.product_detail, dp.product_size,
       COUNT(f.sales_key) AS linked_facts, SUM(f.sales_amount) AS total_sales
FROM dim_product dp
JOIN fact_sales f ON f.product_key = dp.product_key
WHERE dp.product_id = 32
GROUP BY dp.product_key, dp.product_id, dp.product_detail, dp.product_size;

ROLLBACK;
