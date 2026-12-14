# Philippine Dengue Surveillance Data Warehouse and Analytics System
**Complete Project Documentation (Simple & Humanized Draft)**

---

## TITLE PAGE
- **Project Title:** Philippine Dengue Surveillance Data Warehouse and Analytics System
- **Names of Proponents:**
  - Karl Rechie C. Cualteros
  - Madel Alvarez
  - Jollysa Mae Ramalla
  - Welmar V. Batoto
- **Course / Section:** BSIT – Advanced Database Systems *(Add your exact section)*
- **Instructor:** *(Add your instructor's name)*
- **Date of Submission:** *(Add submission date)*

---

## I. Background of the Study
In the Philippines, health offices track dengue cases and deaths every week across provinces, major cities, and regions. At the same time, weather and climate researchers track weekly rainfall, temperature, and humidity. Looking at these two kinds of records together helps us understand when outbreaks usually start, which places are hit the hardest, and how rainy weather connects to sudden spikes in dengue cases.

However, before we built this project, the raw data was scattered across two separate files with different formats and levels of detail:
1. **DOH Epidemiology Bureau CSV (`doh-epi-dengue-data-2016-2021 (3).csv`):** Contains **32,701 weekly rows** at the **city/province** level from January 2016 to January 2021 across 126 areas and 17 regions.
2. **UPRI Environmental Dataset (`Dengue_Environmental Vars_Dataset.xlsx` – `Regional Data` sheet):** Contains **7,072 weekly rows** at the **regional** level from 2016 to 2025 (excluding 2020–2021), including rainfall, temperature, and specific humidity.

Because these files were raw and unorganized, you could not easily run reports or build charts from them right away. They had messy text (like mixed capitalization and region label typos), an extra metadata row at the top, missing death counts, and impossible values (like weeks where reported deaths were higher than reported cases). To solve this, our group built a three-stage MySQL data warehouse (`dengue_raw_dataset` → `dengue_etl_staging` → `dengue_etl_dw`) and a live PHP dashboard so anyone can explore the cleaned data easily.

---

## II. Problem Statement
Before our data warehouse and dashboard, analyzing historical Philippine dengue data had four main problems:
1. **Different levels of detail (grain mismatch):** The DOH file reports cases by **city or province**, while the UPRI weather file reports by **region**. Joining them directly in one flat table would double-count cases and produce wrong totals.
2. **Dirty and inconsistent raw data:** The raw CSV has an HXL metadata row (`#adm2+name...`), inconsistent region capitalization (`2,871` rows), a region label typo (`REGION VII-EASTERN VISAYAS` instead of `REGION VIII`), `3,153` zero-case rows, `1` missing death count (`QUEZON CITY` on `5/7/2017`), and `586` rows where deaths exceed cases.
3. **Hard-to-query spreadsheets:** Raw CSV and Excel files do not support fast filtering across years, quarters, regions, or severity levels.
4. **Lack of an easy visual tool:** Non-technical users need simple charts and plain-English takeaways instead of raw database tables.

---

## III. Significance of the Project
Our project makes historical dengue and weather data easier to trust, query, and understand:
- **For Health Workers & Local Officials:** They can quickly look up their region, province, or city to see total cases, death rates, how many weeks reached critical outbreak levels (`200+` cases/week), and which months are riskiest.
- **For Researchers & Analysts:** Keeping two separate fact tables at their exact grains prevents double-counting, while quality flags let analysts filter out bad rows without deleting the original historical records.
- **For Decision-Makers:** The live PHP dashboard turns complex SQL queries into simple charts and one-sentence takeaways that anyone can read during planning or disaster preparedness meetings.

---

## IV. Data Dictionary

### A. Source 1: DOH Dengue Surveillance (`raw_doh_dengue`)
| Column Name | Data Type | Description |
|---|---|---|
| `loc` | `VARCHAR(150)` | Name of the reporting province or major city (e.g., `CAVITE`, `QUEZON CITY`). |
| `cases` | `VARCHAR(50)` | Weekly reported dengue cases (stored as text in raw to safely catch blanks/metadata). |
| `deaths` | `VARCHAR(50)` | Weekly reported dengue deaths. |
| `report_date` | `VARCHAR(50)` | Reporting week date in `M/D/YYYY` format (e.g., `1/10/2016`). |
| `region` | `VARCHAR(150)` | Administrative region name from the DOH report. |

### B. Source 2: UPRI Regional Dengue & Weather (`raw_upri_regional_climate`)
| Column Name | Data Type | Description |
|---|---|---|
| `region` | `VARCHAR(50)` | Short region code (e.g., `NCR`, `REGION IV-A`, `BARMM`). |
| `yr` | `VARCHAR(20)` | Reporting year (`2016–2019`, `2022–2025`). |
| `wn` | `VARCHAR(20)` | Epidemiological week number (`1–52`). |
| `dc_doh` | `VARCHAR(50)` | Regional weekly dengue cases. |
| `rf_hdx` | `VARCHAR(50)` | Regional weekly rainfall in millimeters (`mm`). |
| `temp_era5_land` | `VARCHAR(50)` | Weekly mean temperature in degrees Celsius (`°C`). |
| `sh_era5_land` | `VARCHAR(50)` | Weekly specific humidity (`g/kg`). |
| `flag_dekadal_approx` | `VARCHAR(20)` | `1` if rainfall was approximated from 10-day (dekadal) data, else `0`. |
| `flag_plausibility` | `VARCHAR(20)` | `1` if the row failed UPRI plausibility checks, else `0`. |

---

## V. Data Quality Assessment
When we inspected the raw datasets before loading them into our warehouse, we found several real-world data issues:
1. **Metadata header row:** Line 2 of the DOH CSV contains HXL tags (`#adm2+name`, `#affected+infected`, etc.) instead of real data. We skipped this row during staging (`WHERE TRIM(r.loc) NOT LIKE '#%'`).
2. **Inconsistent capitalization & typos:** `2,871` rows in the DOH CSV had mixed-case region names (e.g., `Region I-ILOCOS REGION`), and Eastern Visayas was mislabeled as `REGION VII-EASTERN VISAYAS` instead of `REGION VIII`.
3. **City vs. Province naming:** `TACLOBAN`, `MANILA`, and `PATEROS` did not have the word `CITY` in their names, so we explicitly mapped them as `City` in staging (`45` cities and `81` provinces = `126` areas).
4. **Zero-case weeks:** `3,153` rows in the DOH CSV have `0` cases. We marked them with `zero_cases_flag = 1` so we avoid dividing by zero when computing death rates.
5. **Missing death count:** `1` row (`QUEZON CITY`, `48` cases on `5/7/2017`) has a blank death count. We stored it as `NULL` and set `missing_deaths_flag = 1`.
6. **Deaths exceeding cases:** `586` rows report more deaths than cases (likely due to delayed death reporting). Instead of deleting these historical rows, we marked them with `deaths_exceed_cases_flag = 1` so queries and the dashboard's *"Clean records only"* toggle can exclude them when calculating death rates.

---

## VI. Data Warehouse Schema
We implemented a **Galaxy Schema (Fact Constellation)** in MySQL (`dengue_etl_dw`). Instead of forcing both datasets into one table, we used **two fact tables** connected to **four conformed dimension tables**:
- **Fact 1 (`fact_dengue_surveillance`)** connects to `dim_date`, `dim_location`, `dim_region`, and `dim_severity_tier`.
- **Fact 2 (`fact_regional_dengue_climate`)** connects to `dim_date`, `dim_region`, and `dim_severity_tier`.

*(Insert your **Figure 1** MySQL Workbench EER Diagram PNG here.)*

---

## VII. Fact Table Design

### 1. `fact_dengue_surveillance`
- **Purpose:** Stores weekly dengue cases, deaths, and quality flags for each city or province (`2016–2021`).
- **Grain:** One row per city/province per reporting week (`32,701` rows).
- **Primary Key:** `surveillance_id` (`BIGINT UNSIGNED`)
- **Foreign Keys:** `date_key`, `location_key`, `region_key`, `severity_tier_key`
- **Measures:** `dengue_cases`, `dengue_deaths`, `case_fatality_rate`
- **Flags:** `has_mortality_flag`, `is_peak_season_flag`, `zero_cases_flag`, `deaths_exceed_cases_flag`, `invalid_date_flag`, `missing_location_flag`

### 2. `fact_regional_dengue_climate`
- **Purpose:** Stores weekly regional dengue cases alongside rainfall, temperature, and specific humidity (`2016–2025`, excluding `2020–2021`).
- **Grain:** One row per region per epidemiological week (`7,072` rows).
- **Primary Key:** `climate_surveillance_id` (`BIGINT UNSIGNED`)
- **Foreign Keys:** `date_key`, `region_key`, `severity_tier_key`
- **Measures:** `regional_dengue_cases`, `rainfall_mm`, `mean_temperature_c`, `specific_humidity`
- **Flags:** `is_peak_season_flag`, `zero_cases_flag`, `invalid_date_flag`, `dekadal_approx_flag`, `plausibility_flag`

---

## VIII. Dimension Table Design
1. **`dim_date`** (`625` rows)
   - **Purpose:** Lets us group and filter cases by date, epidemiological week, month, quarter, and year.
   - **Primary Key:** `date_key` | **Attributes:** `full_date`, `epi_week`, `year_number`, `month_number`, `month_name`, `quarter_number`.
2. **`dim_location`** (`126` rows: `45` cities, `81` provinces)
   - **Purpose:** Identifies each reporting city or province and whether it is a `City` or `Province`.
   - **Primary Key:** `location_key` | **Attributes:** `locality_name`, `province_name`, `locality_type`.
3. **`dim_region`** (`17` rows)
   - **Purpose:** Standardizes all 17 Philippine regions and groups them into `Luzon`, `Visayas`, and `Mindanao`.
   - **Primary Key:** `region_key` | **Attributes:** `region_code`, `region_name`, `island_group`.
4. **`dim_severity_tier`** (`4` rows)
   - **Purpose:** Classifies each weekly report into an alert level (`Low`: 0–9, `Moderate`: 10–49, `High`: 50–199, `Critical / Outbreak`: 200+ cases).
   - **Primary Key:** `severity_tier_key` | **Attributes:** `tier_code`, `tier_label`, `case_threshold_desc`.

---

## IX. Implemented Slowly Changing Dimension (SCD) Types
In our warehouse, we used **SCD Type 0 (Retain Original)** and **SCD Type 1 (Overwrite)**:
- **SCD Type 0 (`dim_date`):** Calendar dates, quarters, and months never change once created.
- **SCD Type 1 (`dim_region` and `dim_location`):** Used when fixing spelling/classification mistakes in dimension attributes without keeping the wrong label as a separate row.
  - *Example:* In our raw data, `TACLOBAN` was initially classified as `Province` because it did not have the word `CITY` in its name. We corrected it using **SCD Type 1** overwrite in `05_transform_staging.sql` and reloaded `dim_location`.

```sql
-- Before (in dim_location):
-- location_key = 117 | locality_name = 'TACLOBAN' | locality_type = 'Province'

-- SCD Type 1 Update (Overwrite):
UPDATE dengue_etl_dw.dim_location
SET locality_type = 'City',
    province_name = NULL
WHERE locality_name = 'TACLOBAN';

-- After:
-- location_key = 117 | locality_name = 'TACLOBAN' | locality_type = 'City'
```
*(Note: If your instructor also requires an **SCD Type 2** demonstration with `effective_date` and `is_current`, we can add a small SCD Type 2 example table for `dim_region` or `dim_severity_tier`.)*

---

## X. Implemented OLAP Operations (ROLAP in MySQL)
Because our warehouse runs in MySQL and uses SQL `JOIN` and `GROUP BY` queries, it follows a **Relational OLAP (ROLAP)** design. *(Take screenshots of running each query below in MySQL/phpMyAdmin for your final document.)*

### 1. Roll-up (Aggregating from weeks up to years and quarters)
- **Purpose:** Summarizes weekly cases into yearly and quarterly totals so we can see big multi-year trends.
```sql
SELECT dd.year_number, dd.quarter_number, SUM(f.dengue_cases) AS total_cases
FROM fact_dengue_surveillance f
JOIN dim_date dd ON dd.date_key = f.date_key
GROUP BY dd.year_number, dd.quarter_number
ORDER BY dd.year_number, dd.quarter_number;
```
- **Interpretation:** Cases surged sharply in **2019 Q3** (`229,900` cases), making 2019 the worst outbreak year (`441,902` total cases).

### 2. Drill-down (Breaking down a region into its cities and provinces)
- **Purpose:** Moves from a broad regional total down to specific cities and provinces inside `REGION IV-A`.
```sql
SELECT dl.locality_name, dl.locality_type, SUM(f.dengue_cases) AS total_cases
FROM fact_dengue_surveillance f
JOIN dim_location dl ON dl.location_key = f.location_key
JOIN dim_region dr ON dr.region_key = f.region_key
WHERE dr.region_code = 'REGION IV-A'
GROUP BY dl.locality_name, dl.locality_type
ORDER BY total_cases DESC;
```
- **Interpretation:** Within CALABARZON (`REGION IV-A`), **Cavite** (`44,169`) and **Laguna** (`42,013`) account for the largest share of cases.

### 3. Slice (Filtering one dimension—e.g., Island Group = `Visayas`)
- **Purpose:** Focuses only on Visayas regions to compare them fairly.
```sql
SELECT dr.region_code, dr.region_name, SUM(f.dengue_cases) AS total_cases
FROM fact_dengue_surveillance f
JOIN dim_region dr ON dr.region_key = f.region_key
WHERE dr.island_group = 'Visayas'
GROUP BY dr.region_code, dr.region_name
ORDER BY total_cases DESC;
```
- **Interpretation:** In the Visayas, **Western Visayas (`REGION VI`)** had `117,563` cases, followed by **Central Visayas (`REGION VII`)** with `110,726`.

### 4. Dice (Filtering multiple dimensions—Cities vs. Provinces with clean records only)
- **Purpose:** Compares clean death rates (`CFR`) by filtering out zero-case rows, missing death counts, and `deaths > cases` anomalies.
```sql
SELECT dl.locality_type, SUM(f.dengue_cases) AS total_cases, SUM(f.dengue_deaths) AS total_deaths,
       ROUND(SUM(f.dengue_deaths) * 100.0 / NULLIF(SUM(f.dengue_cases), 0), 2) AS cfr_pct
FROM fact_dengue_surveillance f
JOIN dim_location dl ON dl.location_key = f.location_key
WHERE f.zero_cases_flag = 0 AND f.deaths_exceed_cases_flag = 0 AND f.dengue_deaths IS NOT NULL
GROUP BY dl.locality_type;
```
- **Interpretation:** **Cities** had a clean death rate of **0.52%** (`1,391` deaths out of `269,989` cases), slightly higher than **Provinces** at **0.42%** (`3,695` deaths out of `879,353` cases).

### 5. Pivot (Turning Quarters into columns across Years)
- **Purpose:** Displays each year as a row and Quarters `Q1`–`Q4` as side-by-side columns for easy seasonal comparison.
```sql
SELECT dd.year_number AS Year,
       SUM(CASE WHEN dd.quarter_number = 1 THEN f.dengue_cases ELSE 0 END) AS Q1,
       SUM(CASE WHEN dd.quarter_number = 2 THEN f.dengue_cases ELSE 0 END) AS Q2,
       SUM(CASE WHEN dd.quarter_number = 3 THEN f.dengue_cases ELSE 0 END) AS Q3,
       SUM(CASE WHEN dd.quarter_number = 4 THEN f.dengue_cases ELSE 0 END) AS Q4,
       SUM(f.dengue_cases) AS Total
FROM fact_dengue_surveillance f
JOIN dim_date dd ON dd.date_key = f.date_key
GROUP BY dd.year_number
ORDER BY dd.year_number;
```
- **Interpretation:** Every full year (`2016–2019`) shows its highest column in **Q3 (July–September)**, confirming a consistent rainy-season peak.

---

## XI. Business Questions
1. Which Philippine regions, provinces, and major cities had the highest total dengue cases and deaths from 2016 to 2021?
2. How did dengue cases change over time (yearly, quarterly, monthly), and which epidemiological weeks consistently peak?
3. How do case fatality rates (death rates) compare between cities and provinces after filtering out data anomalies?
4. How do regional rainfall, temperature, and specific humidity relate to higher dengue severity tiers from 2016 to 2025?

---

## XII. Dashboard Design and Layout
We built a live PHP + MySQL dashboard (`dashboard/index.php`) using Chart.js that connects directly to `dengue_etl_dw`.
- **Interactive Filters:** Users can slice by **Island**, **Region**, **City / Province** (with a live search box), **Year**, **Week** (1–53), **Trend Granularity** (Yearly/Quarterly/Monthly/Weekly), and a **"Clean records only"** toggle.
- **Area Spotlight Card:** Displays Total Cases, Reported Deaths, Death Rate, Critical Outbreak Weeks (`200+` cases/week), Regional Weather (`Rainfall`, `Temperature`, `Specific Humidity`), and Data Quality Flag counts.
- **6 Visualizations:** Regional Cases, Top 15 Cities & Provinces, Time Trend, Weekly Seasonality (`Wk 1–53`), Cities vs. Provinces Death Rate, and Weather by Outbreak Level. Each chart includes a plain-English **Key Takeaway** box.

*(Insert screenshots of your live PHP dashboard here, showing both the Nationwide view and a filtered City/Province Spotlight view.)*

---

## XIII. Key Performance Indicators (KPIs)
| KPI Name | Description | Calculation / Formula |
|---|---|---|
| **Total Dengue Cases** | Total reported cases in the selected area/period. | `SUM(dengue_cases)` |
| **Reported Deaths** | Total reported dengue deaths in the selected area/period. | `SUM(COALESCE(dengue_deaths, 0))` |
| **Clean Death Rate (CFR %)** | Percentage of cases resulting in death, excluding zero-case, missing-death, and `deaths > cases` rows. | `(SUM(dengue_deaths) / SUM(dengue_cases)) * 100` (where flags = `0`) |
| **Critical Outbreak Weeks** | Number of weeks where an area reached 200 or more cases. | `COUNT(*)` where `tier_code = 'CRITICAL'` |
| **Avg Weekly Rainfall (mm)** | Average regional rainfall during the observed weeks. | `AVG(rainfall_mm)` (where `plausibility_flag = 0`) |
| **Avg Temperature (°C) & Humidity** | Average regional air temperature and specific humidity. | `AVG(mean_temperature_c)`, `AVG(specific_humidity)` |

---

## XIV. Summary of Analytical Findings
1. **Hardest-Hit Regions & Areas (Question 1):** **CALABARZON (`REGION IV-A`)** led all regions with **163,177** cases (`2016–2021`), followed by **Central Luzon (`REGION III`)** with **132,158** and **Western Visayas (`REGION VI`)** with **117,563**. At the local level, **Cavite** (`44,169`), **Laguna** (`42,013`), **Cebu** (`39,957`), **Iloilo** (`37,155`), and **Quezon City** (`35,280`) recorded the highest totals.
2. **Seasonal Peaks & 2019 Outbreak (Question 2):** **2019** was the worst year on record with **441,902** cases, peaking in **2019 Q3** (`229,900` cases). Across all years, cases reliably climb during the rainy season (Weeks 23–48, June–November).
3. **Cities vs. Provinces Death Rate (Question 3):** Using verified records (`zero_cases_flag = 0`, `deaths_exceed_cases_flag = 0`, `dengue_deaths IS NOT NULL`), **Cities** had a slightly higher overall death rate (**0.52%**) than **Provinces** (**0.42%**).
4. **Weather & Outbreak Severity (Question 4):** In the 2016–2025 regional climate dataset, **Critical / Outbreak** weeks (`3,296` region-weeks, averaging `547.1` cases/week) averaged **59.61 mm** of weekly rainfall, compared to **45.00 mm** during **Moderate** weeks and **47.70 mm** during **High** weeks, while temperatures stayed warm around **25.18–25.27 °C**.

---

## XV. Recommendations
1. **Start vector-control campaigns before June (Week 23):** Because dengue surges consistently peak in Q3 (July–September), local health offices should schedule clean-up drives, larvicide application, and public awareness campaigns in **April–May** before the rainy season starts.
2. **Prioritize high-frequency Critical Outbreak areas:** Focus extra hospital capacity and rapid test kits on repeat hotspots like **Cavite, Laguna, Cebu, Iloilo, and Quezon City**.
3. **Improve death-reporting timeliness:** Because `586` raw rows had `deaths > cases` (often from delayed reporting), health offices should enforce weekly reconciliation between hospital death logs and case reports.
4. **Monitor regional rainfall spikes as an early warning:** Pair weekly rainfall monitoring (`59+ mm/week` averages during critical weeks) with local case counts to trigger early community alerts.

---

## XVI. References
1. **Department of Health – Epidemiology Bureau (via Humanitarian Data Exchange):** *DOH-Epi Dengue Data 2016–2021* (`doh-epi-dengue-data-2016-2021 (3).csv`).
2. **University of the Philippines Resilience Institute – Research and Creative Work Division:** *Dengue Environmental Variables Dataset (`Dengue_Environmental Vars_Dataset.xlsx`)* — Weekly dengue incidence linked to meteorological variables (CHIRPS/HDX rainfall, ERA5-Land temperature and specific humidity).
3. **Software & Tools:** XAMPP (MariaDB `10.4.32` / MySQL & PHP), MySQL Workbench (EER Schema Modeling), Chart.js `4.4.3` (Dashboard Visualizations), PowerShell (`run_etl.ps1`).
