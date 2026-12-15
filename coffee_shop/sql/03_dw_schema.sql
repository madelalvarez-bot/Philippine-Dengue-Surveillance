-- ============================================================================
-- 03_dw_schema.sql
-- Database: coffee_etl_dw
-- Purpose : Star schema matching Coffee_Shop_Sales_DW_Proposal.docx
--           1 central fact table (fact_sales) + 4 dimension tables
-- ============================================================================

CREATE DATABASE IF NOT EXISTS coffee_etl_dw
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE coffee_etl_dw;

DROP TABLE IF EXISTS fact_sales;
DROP TABLE IF EXISTS dim_product;
DROP TABLE IF EXISTS dim_store;
DROP TABLE IF EXISTS dim_time;
DROP TABLE IF EXISTS dim_date;

-- ============================================================================
-- Dimension 1: dim_date
-- ============================================================================
CREATE TABLE dim_date (
    date_key        INT UNSIGNED NOT NULL AUTO_INCREMENT,
    full_date       DATE         NOT NULL,
    `year`          SMALLINT UNSIGNED NOT NULL,
    `quarter`       TINYINT UNSIGNED  NOT NULL,
    month_number    TINYINT UNSIGNED  NOT NULL,
    month_name      VARCHAR(15)  NOT NULL,
    `year_month`    CHAR(7)      NOT NULL,
    week_of_year    TINYINT UNSIGNED  NOT NULL,
    day_of_month    TINYINT UNSIGNED  NOT NULL,
    day_of_week_num TINYINT UNSIGNED  NOT NULL,
    day_name        VARCHAR(15)  NOT NULL,
    is_weekend      TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (date_key),
    UNIQUE KEY uq_dim_date_full (full_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- Dimension 2: dim_time (1,440 rows at 1-minute granularity)
-- ============================================================================
CREATE TABLE dim_time (
    time_key    INT UNSIGNED NOT NULL AUTO_INCREMENT,
    hour_24     TINYINT UNSIGNED NOT NULL,
    minute      TINYINT UNSIGNED NOT NULL,
    hour_label  VARCHAR(15) NOT NULL,
    daypart     ENUM('Morning', 'Afternoon', 'Evening') NOT NULL,
    PRIMARY KEY (time_key),
    UNIQUE KEY uq_dim_time_hm (hour_24, minute)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- Dimension 3: dim_store
-- ============================================================================
CREATE TABLE dim_store (
    store_key      INT UNSIGNED NOT NULL AUTO_INCREMENT,
    store_id       INT          NOT NULL,
    store_location VARCHAR(100) NOT NULL,
    PRIMARY KEY (store_key),
    UNIQUE KEY uq_dim_store_id (store_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- Dimension 4: dim_product
-- ============================================================================
CREATE TABLE dim_product (
    product_key      INT UNSIGNED NOT NULL AUTO_INCREMENT,
    product_id       INT          NOT NULL,
    product_category VARCHAR(100) NOT NULL,
    product_type     VARCHAR(100) NOT NULL,
    product_detail   VARCHAR(150) NOT NULL,
    product_size     VARCHAR(20)  NOT NULL,
    PRIMARY KEY (product_key),
    UNIQUE KEY uq_dim_product_id (product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- Fact Table: fact_sales
-- Grain: One row per product line item at one store, date, and minute
-- ============================================================================
CREATE TABLE fact_sales (
    sales_key       BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    date_key        INT UNSIGNED NOT NULL,
    time_key        INT UNSIGNED NOT NULL,
    store_key       INT UNSIGNED NOT NULL,
    product_key     INT UNSIGNED NOT NULL,
    transaction_qty INT          NOT NULL,
    unit_price      DECIMAL(10,2) NOT NULL,
    sales_amount    DECIMAL(12,2) NOT NULL,
    PRIMARY KEY (sales_key),
    KEY idx_fact_date (date_key),
    KEY idx_fact_time (time_key),
    KEY idx_fact_store (store_key),
    KEY idx_fact_product (product_key),
    CONSTRAINT fk_fact_date    FOREIGN KEY (date_key)    REFERENCES dim_date (date_key),
    CONSTRAINT fk_fact_time    FOREIGN KEY (time_key)    REFERENCES dim_time (time_key),
    CONSTRAINT fk_fact_store   FOREIGN KEY (store_key)   REFERENCES dim_store (store_key),
    CONSTRAINT fk_fact_product FOREIGN KEY (product_key) REFERENCES dim_product (product_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
