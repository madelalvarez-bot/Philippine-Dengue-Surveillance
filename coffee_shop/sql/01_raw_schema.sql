-- ============================================================================
-- 01_raw_schema.sql
-- Database: coffee_raw_dataset
-- Purpose : Stores unmodified raw CSV rows from Coffee-Shop-Sales (2).csv
-- ============================================================================

CREATE DATABASE IF NOT EXISTS coffee_raw_dataset
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE coffee_raw_dataset;

DROP TABLE IF EXISTS raw_coffee_sales;
CREATE TABLE raw_coffee_sales (
    raw_id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    transaction_id   VARCHAR(50)  NULL,
    transaction_date VARCHAR(50)  NULL,
    transaction_time VARCHAR(50)  NULL,
    transaction_qty  VARCHAR(50)  NULL,
    store_id         VARCHAR(50)  NULL,
    store_location   VARCHAR(100) NULL,
    product_id       VARCHAR(50)  NULL,
    unit_price       VARCHAR(50)  NULL,
    product_category VARCHAR(100) NULL,
    product_type     VARCHAR(100) NULL,
    product_detail   VARCHAR(150) NULL,
    ingested_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (raw_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
