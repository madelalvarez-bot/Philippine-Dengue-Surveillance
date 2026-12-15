-- ============================================================================
-- 02_staging_schema.sql
-- Database: coffee_etl_staging
-- Purpose : Cleaned, typed, and enriched POS transactions before DW load
-- ============================================================================

CREATE DATABASE IF NOT EXISTS coffee_etl_staging
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE coffee_etl_staging;

DROP TABLE IF EXISTS stg_coffee_sales;
CREATE TABLE stg_coffee_sales (
    stg_id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    raw_id           BIGINT UNSIGNED NOT NULL,
    transaction_id   INT          NOT NULL,
    full_date        DATE         NOT NULL,
    hour_24          TINYINT UNSIGNED NOT NULL,
    minute           TINYINT UNSIGNED NOT NULL,
    transaction_qty  INT          NOT NULL,
    store_id         INT          NOT NULL,
    store_location   VARCHAR(100) NOT NULL,
    product_id       INT          NOT NULL,
    unit_price       DECIMAL(10,2) NOT NULL,
    sales_amount     DECIMAL(12,2) NOT NULL,
    product_category VARCHAR(100) NOT NULL,
    product_type     VARCHAR(100) NOT NULL,
    product_detail   VARCHAR(150) NOT NULL,
    product_size     VARCHAR(20)  NOT NULL,
    staged_at        TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (stg_id),
    KEY idx_stg_date (full_date),
    KEY idx_stg_store (store_id),
    KEY idx_stg_product (product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
