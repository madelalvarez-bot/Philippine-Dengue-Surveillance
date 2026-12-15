-- ============================================================================
-- 07_analytics_queries.sql
-- Database: coffee_etl_dw
-- Purpose : All 5 OLAP operations + KPI & pricing queries for Section X
-- ============================================================================

USE coffee_etl_dw;

-- 1. Core KPIs
SELECT
    COUNT(*) AS total_transactions,
    SUM(transaction_qty) AS total_units_sold,
    SUM(sales_amount) AS total_revenue,
    ROUND(AVG(sales_amount), 2) AS avg_transaction_value
FROM fact_sales;

-- 2. OLAP Roll-up: Month -> Quarter -> Grand Total (WITH ROLLUP)
SELECT
    dd.quarter,
    dd.`year_month`,
    COUNT(*) AS transactions,
    SUM(f.transaction_qty) AS units_sold,
    SUM(f.sales_amount) AS total_revenue
FROM fact_sales f
JOIN dim_date dd ON dd.date_key = f.date_key
GROUP BY dd.quarter, dd.`year_month` WITH ROLLUP;

-- 3. OLAP Drill-down: Coffee Category -> Product Type -> Cup Size
SELECT
    dp.product_category,
    dp.product_type,
    dp.product_size,
    SUM(f.transaction_qty) AS units_sold,
    SUM(f.sales_amount) AS total_revenue
FROM fact_sales f
JOIN dim_product dp ON dp.product_key = f.product_key
WHERE dp.product_category = 'Coffee'
GROUP BY dp.product_category, dp.product_type, dp.product_size
ORDER BY total_revenue DESC;

-- 4. OLAP Slice: Single Store (Hell's Kitchen) by Daypart
SELECT
    ds.store_location,
    dt.daypart,
    COUNT(*) AS transactions,
    SUM(f.sales_amount) AS total_revenue
FROM fact_sales f
JOIN dim_store ds ON ds.store_key = f.store_key
JOIN dim_time dt  ON dt.time_key = f.time_key
WHERE ds.store_location = 'Hell''s Kitchen'
GROUP BY ds.store_location, dt.daypart
ORDER BY total_revenue DESC;

-- 5. OLAP Dice: Coffee + Morning + Weekdays across Stores
SELECT
    ds.store_location,
    dp.product_category,
    dt.daypart,
    COUNT(*) AS transactions,
    SUM(f.sales_amount) AS total_revenue
FROM fact_sales f
JOIN dim_store ds   ON ds.store_key = f.store_key
JOIN dim_product dp ON dp.product_key = f.product_key
JOIN dim_time dt    ON dt.time_key = f.time_key
JOIN dim_date dd    ON dd.date_key = f.date_key
WHERE dp.product_category = 'Coffee'
  AND dt.daypart = 'Morning'
  AND dd.is_weekend = 0
GROUP BY ds.store_location, dp.product_category, dt.daypart
ORDER BY total_revenue DESC;

-- 6. OLAP Pivot: Month x Store Revenue Cross-Tab
SELECT
    dd.`year_month`,
    dd.month_name,
    SUM(CASE WHEN ds.store_location = 'Lower Manhattan' THEN f.sales_amount ELSE 0 END) AS lower_manhattan,
    SUM(CASE WHEN ds.store_location = 'Hell''s Kitchen' THEN f.sales_amount ELSE 0 END) AS hells_kitchen,
    SUM(CASE WHEN ds.store_location = 'Astoria' THEN f.sales_amount ELSE 0 END) AS astoria,
    SUM(f.sales_amount) AS total_revenue
FROM fact_sales f
JOIN dim_date dd  ON dd.date_key = f.date_key
JOIN dim_store ds ON ds.store_key = f.store_key
GROUP BY dd.month_number, dd.`year_month`, dd.month_name
ORDER BY dd.month_number;

-- 7. Pricing Analysis: 15 Products with Varying Unit Prices
SELECT
    dp.product_id,
    dp.product_category,
    dp.product_detail,
    MIN(f.unit_price) AS min_price,
    MAX(f.unit_price) AS max_price,
    COUNT(DISTINCT f.unit_price) AS price_variants
FROM fact_sales f
JOIN dim_product dp ON dp.product_key = f.product_key
GROUP BY dp.product_id, dp.product_category, dp.product_detail
HAVING COUNT(DISTINCT f.unit_price) > 1
ORDER BY price_variants DESC, dp.product_id;
