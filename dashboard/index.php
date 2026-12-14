<?php
require_once __DIR__ . '/db.php';

// 1. Read & validate filter inputs
$selectedIsland = $_GET['island'] ?? 'All';
$allowedIslands = ['All', 'Luzon', 'Visayas', 'Mindanao'];
if (!in_array($selectedIsland, $allowedIslands, true)) {
    $selectedIsland = 'All';
}

$selectedYear = $_GET['year'] ?? 'All';
$allowedYears = ['All', '2016', '2017', '2018', '2019', '2020', '2021'];
if (!in_array($selectedYear, $allowedYears, true)) {
    $selectedYear = 'All';
}

$selectedWeek = $_GET['week'] ?? 'All';
if ($selectedWeek !== 'All' && (!ctype_digit((string)$selectedWeek) || (int)$selectedWeek < 1 || (int)$selectedWeek > 53)) {
    $selectedWeek = 'All';
}

$granularity = $_GET['granularity'] ?? 'quarter';
if (!in_array($granularity, ['year', 'quarter', 'month', 'week'], true)) {
    $granularity = 'quarter';
}

$cleanOnly = isset($_GET['clean_only']) && $_GET['clean_only'] === '1';

// Load valid regions (filtered by island if chosen)
if ($selectedIsland !== 'All') {
    $rListStmt = $pdo->prepare("SELECT region_code, region_name FROM dim_region WHERE island_group = :island ORDER BY region_code");
    $rListStmt->execute([':island' => $selectedIsland]);
} else {
    $rListStmt = $pdo->query("SELECT region_code, region_name FROM dim_region ORDER BY region_code");
}
$regionOptions = $rListStmt->fetchAll();
$validRegionCodes = array_column($regionOptions, 'region_code');

$selectedRegion = $_GET['region'] ?? 'All';
if ($selectedRegion !== 'All' && !in_array($selectedRegion, $validRegionCodes, true)) {
    $selectedRegion = 'All';
}

// Load valid cities/provinces (filtered by selected island/region)
$locOptWhere = [];
$locOptParams = [];
if ($selectedIsland !== 'All') {
    $locOptWhere[] = 'dr.island_group = :island';
    $locOptParams[':island'] = $selectedIsland;
}
if ($selectedRegion !== 'All') {
    $locOptWhere[] = 'dr.region_code = :reg';
    $locOptParams[':reg'] = $selectedRegion;
}
$locOptSql = $locOptWhere ? ('WHERE ' . implode(' AND ', $locOptWhere)) : '';
$locListStmt = $pdo->prepare("
    SELECT DISTINCT dl.locality_name, dl.locality_type
    FROM fact_dengue_surveillance f
    JOIN dim_location dl ON dl.location_key = f.location_key
    JOIN dim_region dr ON dr.region_key = f.region_key
    $locOptSql
    ORDER BY dl.locality_name
");
$locListStmt->execute($locOptParams);
$locationOptions = $locListStmt->fetchAll();
$validLocationNames = array_column($locationOptions, 'locality_name');

$selectedLocation = $_GET['location'] ?? 'All';
if ($selectedLocation !== 'All' && !in_array($selectedLocation, $validLocationNames, true)) {
    $selectedLocation = 'All';
}

// 2. Build reusable WHERE clause for fact_dengue_surveillance
$dohWhere = [];
$dohParams = [];
if ($selectedIsland !== 'All') {
    $dohWhere[] = 'dr.island_group = :island';
    $dohParams[':island'] = $selectedIsland;
}
if ($selectedRegion !== 'All') {
    $dohWhere[] = 'dr.region_code = :reg';
    $dohParams[':reg'] = $selectedRegion;
}
if ($selectedLocation !== 'All') {
    $dohWhere[] = 'dl.locality_name = :loc';
    $dohParams[':loc'] = $selectedLocation;
}
if ($selectedYear !== 'All') {
    $dohWhere[] = 'dd.year_number = :yr';
    $dohParams[':yr'] = (int)$selectedYear;
}
if ($selectedWeek !== 'All') {
    $dohWhere[] = 'dd.epi_week = :wk';
    $dohParams[':wk'] = (int)$selectedWeek;
}
if ($cleanOnly) {
    $dohWhere[] = 'f.deaths_exceed_cases_flag = 0';
}
$dohWhereSql = $dohWhere ? ('WHERE ' . implode(' AND ', $dohWhere)) : '';

// 3. Area Spotlight & KPI Summary
$kpiStmt = $pdo->prepare("
    SELECT
        COALESCE(SUM(f.dengue_cases), 0) AS total_doh_cases,
        COALESCE(SUM(COALESCE(f.dengue_deaths, 0)), 0) AS total_doh_deaths,
        COUNT(*) AS total_rows,
        COUNT(DISTINCT f.location_key) AS active_localities,
        COUNT(DISTINCT f.region_key) AS active_regions,
        SUM(CASE WHEN dst.tier_code = 'CRITICAL' THEN 1 ELSE 0 END) AS critical_weeks,
        SUM(f.zero_cases_flag) AS zero_case_rows,
        SUM(f.deaths_exceed_cases_flag) AS anomaly_rows,
        SUM(CASE WHEN f.dengue_deaths IS NULL THEN 1 ELSE 0 END) AS missing_death_rows,
        ROUND(
            SUM(CASE WHEN f.deaths_exceed_cases_flag = 0 AND f.dengue_deaths IS NOT NULL THEN f.dengue_deaths ELSE 0 END) * 100.0
            / NULLIF(SUM(CASE WHEN f.deaths_exceed_cases_flag = 0 AND f.dengue_deaths IS NOT NULL THEN f.dengue_cases ELSE 0 END), 0),
            2
        ) AS overall_cfr_pct
    FROM fact_dengue_surveillance f
    JOIN dim_region dr ON dr.region_key = f.region_key
    JOIN dim_location dl ON dl.location_key = f.location_key
    JOIN dim_date dd ON dd.date_key = f.date_key
    JOIN dim_severity_tier dst ON dst.severity_tier_key = f.severity_tier_key
    $dohWhereSql
");
$kpiStmt->execute($dohParams);
$kpi = $kpiStmt->fetch();

// 4. Spotlight Regional Weather
$spotlightWeatherRegion = $selectedRegion;
if ($spotlightWeatherRegion === 'All' && $selectedLocation !== 'All') {
    $rLookup = $pdo->prepare("
        SELECT dr.region_code
        FROM fact_dengue_surveillance f
        JOIN dim_location dl ON dl.location_key = f.location_key
        JOIN dim_region dr ON dr.region_key = f.region_key
        WHERE dl.locality_name = :loc
        LIMIT 1
    ");
    $rLookup->execute([':loc' => $selectedLocation]);
    $foundReg = $rLookup->fetchColumn();
    if ($foundReg) {
        $spotlightWeatherRegion = $foundReg;
    }
}

$spotClimWhere = ['fc.plausibility_flag = 0'];
$spotClimParams = [];
if ($spotlightWeatherRegion !== 'All') {
    $spotClimWhere[] = 'dr.region_code = :reg';
    $spotClimParams[':reg'] = $spotlightWeatherRegion;
} elseif ($selectedIsland !== 'All') {
    $spotClimWhere[] = 'dr.island_group = :island';
    $spotClimParams[':island'] = $selectedIsland;
}
$spotClimSql = 'WHERE ' . implode(' AND ', $spotClimWhere);

$spotWeatherWhere = $spotClimWhere;
$spotWeatherParams = $spotClimParams;
if ($selectedWeek !== 'All') {
    $spotWeatherWhere[] = 'dd.epi_week = :wk';
    $spotWeatherParams[':wk'] = (int)$selectedWeek;
}
$spotWeatherSql = 'WHERE ' . implode(' AND ', $spotWeatherWhere);

$spotWeatherStmt = $pdo->prepare("
    SELECT
        ROUND(AVG(fc.rainfall_mm), 1) AS avg_rain,
        ROUND(AVG(fc.mean_temperature_c), 1) AS avg_temp,
        ROUND(AVG(fc.specific_humidity), 1) AS avg_humidity
    FROM fact_regional_dengue_climate fc
    JOIN dim_region dr ON dr.region_key = fc.region_key
    JOIN dim_date dd ON dd.date_key = fc.date_key
    $spotWeatherSql
");
$spotWeatherStmt->execute($spotWeatherParams);
$spotWeather = $spotWeatherStmt->fetch();

// 5. Regional Comparison
$regStmt = $pdo->prepare("
    SELECT dr.region_code, dr.region_name, SUM(f.dengue_cases) AS total_cases
    FROM fact_dengue_surveillance f
    JOIN dim_region dr ON dr.region_key = f.region_key
    JOIN dim_location dl ON dl.location_key = f.location_key
    JOIN dim_date dd ON dd.date_key = f.date_key
    $dohWhereSql
    GROUP BY dr.region_code, dr.region_name
    ORDER BY total_cases DESC
");
$regStmt->execute($dohParams);
$regional = $regStmt->fetchAll();

// 6. Top 15 Cities & Provinces
$locStmt = $pdo->prepare("
    SELECT
        dl.locality_name,
        dl.locality_type,
        SUM(f.dengue_cases) AS total_cases,
        SUM(CASE WHEN dst.tier_code = 'CRITICAL' THEN 1 ELSE 0 END) AS critical_weeks
    FROM fact_dengue_surveillance f
    JOIN dim_location dl ON dl.location_key = f.location_key
    JOIN dim_region dr ON dr.region_key = f.region_key
    JOIN dim_date dd ON dd.date_key = f.date_key
    JOIN dim_severity_tier dst ON dst.severity_tier_key = f.severity_tier_key
    $dohWhereSql
    GROUP BY dl.locality_name, dl.locality_type
    ORDER BY total_cases DESC
    LIMIT 15
");
$locStmt->execute($dohParams);
$topLocalities = $locStmt->fetchAll();

// 7. Time Trend (Yearly / Quarterly / Monthly / Weekly)
if ($granularity === 'year') {
    $timeSelect = "CAST(dd.year_number AS CHAR) AS period, dd.year_number AS sort1, 1 AS sort2";
    $timeGroup = "dd.year_number";
} elseif ($granularity === 'month') {
    $timeSelect = "CONCAT(LEFT(dd.month_name, 3), ' ', dd.year_number) AS period, dd.year_number AS sort1, dd.month_number AS sort2";
    $timeGroup = "dd.year_number, dd.month_number, dd.month_name";
} elseif ($granularity === 'week') {
    $timeSelect = "CONCAT(dd.year_number, ' W', LPAD(dd.epi_week, 2, '0')) AS period, dd.year_number AS sort1, dd.epi_week AS sort2";
    $timeGroup = "dd.year_number, dd.epi_week";
} else {
    $timeSelect = "CONCAT(dd.year_number, ' Q', dd.quarter_number) AS period, dd.year_number AS sort1, dd.quarter_number AS sort2";
    $timeGroup = "dd.year_number, dd.quarter_number";
}
$trendStmt = $pdo->prepare("
    SELECT $timeSelect, SUM(f.dengue_cases) AS total_cases
    FROM fact_dengue_surveillance f
    JOIN dim_region dr ON dr.region_key = f.region_key
    JOIN dim_location dl ON dl.location_key = f.location_key
    JOIN dim_date dd ON dd.date_key = f.date_key
    $dohWhereSql
    GROUP BY $timeGroup
    ORDER BY sort1, sort2
");
$trendStmt->execute($dohParams);
$timeTrend = $trendStmt->fetchAll();

// 8. Weekly Seasonality
$epiStmt = $pdo->prepare("
    SELECT w.epi_week, ROUND(AVG(w.week_cases), 0) AS avg_cases
    FROM (
        SELECT dd.year_number, dd.epi_week, SUM(f.dengue_cases) AS week_cases
        FROM fact_dengue_surveillance f
        JOIN dim_region dr ON dr.region_key = f.region_key
        JOIN dim_location dl ON dl.location_key = f.location_key
        JOIN dim_date dd ON dd.date_key = f.date_key
        $dohWhereSql
        GROUP BY dd.year_number, dd.epi_week
    ) w
    GROUP BY w.epi_week
    ORDER BY w.epi_week
");
$epiStmt->execute($dohParams);
$epiWeeks = $epiStmt->fetchAll();

// 9. Year x Quarter OLAP Pivot Table
$pivotStmt = $pdo->prepare("
    SELECT
        dd.year_number AS yr,
        SUM(CASE WHEN dd.quarter_number = 1 THEN f.dengue_cases ELSE 0 END) AS q1,
        SUM(CASE WHEN dd.quarter_number = 2 THEN f.dengue_cases ELSE 0 END) AS q2,
        SUM(CASE WHEN dd.quarter_number = 3 THEN f.dengue_cases ELSE 0 END) AS q3,
        SUM(CASE WHEN dd.quarter_number = 4 THEN f.dengue_cases ELSE 0 END) AS q4,
        SUM(f.dengue_cases) AS total_cases
    FROM fact_dengue_surveillance f
    JOIN dim_region dr ON dr.region_key = f.region_key
    JOIN dim_location dl ON dl.location_key = f.location_key
    JOIN dim_date dd ON dd.date_key = f.date_key
    $dohWhereSql
    GROUP BY dd.year_number
    ORDER BY dd.year_number
");
$pivotStmt->execute($dohParams);
$pivotRows = $pivotStmt->fetchAll();

// 10. Cities vs. Provinces Death Rate
$cfrExtra = $dohWhere ? ('AND ' . implode(' AND ', $dohWhere)) : '';
$cfrStmt = $pdo->prepare("
    SELECT
        dl.locality_type,
        SUM(f.dengue_cases) AS total_cases,
        SUM(f.dengue_deaths) AS total_deaths,
        ROUND(SUM(f.dengue_deaths) * 100.0 / NULLIF(SUM(f.dengue_cases), 0), 2) AS aggregate_cfr_pct
    FROM fact_dengue_surveillance f
    JOIN dim_location dl ON dl.location_key = f.location_key
    JOIN dim_region dr ON dr.region_key = f.region_key
    JOIN dim_date dd ON dd.date_key = f.date_key
    WHERE f.zero_cases_flag = 0
      AND f.deaths_exceed_cases_flag = 0
      AND f.dengue_deaths IS NOT NULL
      $cfrExtra
    GROUP BY dl.locality_type
    ORDER BY aggregate_cfr_pct DESC
");
$cfrStmt->execute($dohParams);
$cfrByType = $cfrStmt->fetchAll();

// 11. Weather vs. Outbreak Levels (2016-2025)
$climStmt = $pdo->prepare("
    SELECT
        dst.tier_label,
        ROUND(AVG(fc.regional_dengue_cases), 0) AS avg_cases,
        ROUND(AVG(fc.rainfall_mm), 1) AS avg_rainfall_mm,
        ROUND(AVG(fc.mean_temperature_c), 1) AS avg_temp_c,
        ROUND(AVG(fc.specific_humidity), 1) AS avg_humidity
    FROM fact_regional_dengue_climate fc
    JOIN dim_severity_tier dst ON dst.severity_tier_key = fc.severity_tier_key
    JOIN dim_region dr ON dr.region_key = fc.region_key
    $spotClimSql
    GROUP BY dst.severity_tier_key, dst.tier_label
    ORDER BY avg_cases ASC
");
$climStmt->execute($spotClimParams);
$severityClimate = $climStmt->fetchAll();

$spotlightTitle = 'Nationwide Summary';
if ($selectedLocation !== 'All') {
    $spotlightTitle = $selectedLocation . ' (' . $spotlightWeatherRegion . ')';
} elseif ($selectedRegion !== 'All') {
    $spotlightTitle = $selectedRegion . ' Summary';
} elseif ($selectedIsland !== 'All') {
    $spotlightTitle = $selectedIsland . ' Island Group';
}

$chartPayload = [
    'regional' => $regional,
    'top_localities' => $topLocalities,
    'time_trend' => $timeTrend,
    'epi_weeks' => $epiWeeks,
    'cfr_by_type' => $cfrByType,
    'severity_climate' => $severityClimate,
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Philippine Dengue Surveillance</title>
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
  <style>
    :root {
      color-scheme: light;
      --font-sans: 'Segoe UI', system-ui, -apple-system, sans-serif;
      --bg: #f6f7f5;
      --surface: #ffffff;
      --surface-2: #f8fafc;
      --border: #e2e8f0;
      --border-hover: #cbd5e1;
      --text: #0f172a;
      --muted: #475569;
      --subtle: #526071;
      --teal: #0f766e;
      --teal-tint: #f0fdfa;
      --teal-border: #99f6e4;
      --blue: #0369a1;
      --blue-tint: rgba(3, 105, 161, 0.10);
      --alert: #c2410c;
      --amber: #b45309;
      --rose: #be123c;
      --slate-bar: #cbd5e1;
    }
    ::selection { background: var(--teal-tint); color: var(--teal); }
    * { box-sizing: border-box; margin: 0; padding: 0; }
    html, body { overflow-x: clip; }
    body {
      font-family: var(--font-sans);
      background: var(--bg);
      color: var(--text);
      line-height: 1.5;
      padding: 24px;
    }
    @media (prefers-reduced-motion: reduce) {
      *, *::before, *::after { transition: none !important; animation: none !important; }
    }
    .container { max-width: 1340px; margin: 0 auto; }
    header {
      display: flex;
      flex-wrap: wrap;
      justify-content: space-between;
      align-items: flex-end;
      gap: 14px;
      padding-bottom: 16px;
      border-bottom: 1px solid var(--border);
      margin-bottom: 18px;
    }
    header h1 { font-size: 1.65rem; font-weight: 700; letter-spacing: -0.02em; text-wrap: balance; overflow-wrap: break-word; min-width: 0; }
    header p { color: var(--muted); font-size: 0.94rem; margin-top: 2px; }
    .badge {
      background: var(--teal-tint);
      color: var(--teal);
      border: 1px solid var(--teal-border);
      padding: 5px 12px;
      border-radius: 999px;
      font-size: 0.8rem;
      font-weight: 600;
    }
    .filter-bar {
      display: grid;
      grid-template-columns: repeat(12, 1fr);
      gap: 12px 14px;
      align-items: end;
      background: var(--surface);
      border: 1px solid var(--border);
      border-radius: 12px;
      padding: 14px 16px;
      margin-bottom: 18px;
    }
    .filter-group { display: flex; flex-direction: column; gap: 4px; grid-column: span 2; }
    .filter-group.md { grid-column: span 3; }
    .filter-group.wide { grid-column: span 5; }
    @media (max-width: 1024px) { .filter-group, .filter-group.md, .filter-group.wide { grid-column: span 6; } }
    @media (max-width: 640px) { .filter-group, .filter-group.md, .filter-group.wide { grid-column: span 12; } }
    .filter-group label { color: var(--subtle); font-size: 0.78rem; font-weight: 600; }
    select, input[type="text"], .reset-link {
      background: var(--surface-2);
      color: var(--text);
      border: 1px solid var(--border);
      padding: 7px 10px;
      border-radius: 8px;
      font-size: 0.85rem;
      height: 36px;
      width: 100%;
      transition: border-color 0.15s ease;
    }
    select:hover, input[type="text"]:hover { border-color: var(--border-hover); }
    select:focus-visible, input[type="text"]:focus-visible, input[type="checkbox"]:focus-visible, .reset-link:focus-visible {
      outline: 2px solid var(--teal);
      outline-offset: 2px;
    }
    input[type="checkbox"] { accent-color: var(--teal); width: 16px; height: 16px; cursor: pointer; }
    select { cursor: pointer; }
    .combo-row { display: flex; gap: 8px; }
    .combo-row input[type="text"] { flex: 0 0 auto; width: 165px; }
    .combo-row select { flex: 1; min-width: 0; }
    @media (max-width: 640px) {
      .combo-row { flex-direction: column; }
      .combo-row input[type="text"] { width: 100%; }
    }
    .filter-actions {
      grid-column: span 12;
      display: flex;
      justify-content: space-between;
      align-items: center;
      flex-wrap: wrap;
      gap: 10px;
      padding-top: 8px;
      border-top: 1px solid var(--border);
    }
    .check-label { display: flex; align-items: center; gap: 8px; color: var(--muted); font-size: 0.84rem; cursor: pointer; }
    .reset-link {
      width: auto;
      display: inline-flex;
      align-items: center;
      text-decoration: none;
      color: var(--muted);
      padding: 0 14px;
      height: 32px;
      white-space: nowrap;
    }
    .reset-link:hover { color: var(--text); border-color: var(--teal); }
    .spotlight {
      background: var(--surface);
      border: 1px solid var(--border);
      border-radius: 12px;
      padding: 18px 20px;
      margin-bottom: 20px;
    }
    .spotlight-head {
      display: flex;
      flex-wrap: wrap;
      justify-content: space-between;
      align-items: baseline;
      gap: 10px;
      margin-bottom: 14px;
    }
    .spotlight-head h2 { font-size: 1.1rem; color: var(--teal); font-weight: 700; }
    .spotlight-head span { font-size: 0.82rem; color: var(--subtle); }
    .spot-grid {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(155px, 1fr));
      gap: 1px;
      background: var(--border);
      border: 1px solid var(--border);
      border-radius: 10px;
      overflow: hidden;
    }
    .spot-item { background: var(--surface-2); padding: 12px 14px; }
    .spot-item .label { font-size: 0.78rem; color: var(--subtle); font-weight: 600; }
    .spot-item .val { font-size: 1.4rem; font-weight: 700; margin-top: 3px; font-variant-numeric: tabular-nums; }
    .spot-item .hint { font-size: 0.76rem; color: var(--muted); margin-top: 2px; }
    .grid { display: grid; grid-template-columns: repeat(12, 1fr); gap: 18px; }
    .card {
      background: var(--surface);
      border: 1px solid var(--border);
      border-radius: 12px;
      padding: 18px 20px;
      display: flex;
      flex-direction: column;
    }
    .span-12 { grid-column: span 12; }
    .span-7 { grid-column: span 7; }
    .span-6 { grid-column: span 6; }
    .span-5 { grid-column: span 5; }
    @media (max-width: 1024px) { .span-7, .span-6, .span-5 { grid-column: span 12; } }
    .card-head {
      display: flex;
      justify-content: space-between;
      align-items: flex-start;
      gap: 12px;
      margin-bottom: 12px;
    }
    .card-title { font-size: 1.02rem; font-weight: 700; }
    .card-sub { font-size: 0.84rem; color: var(--subtle); margin-top: 2px; }
    .inline-select { width: auto; min-width: 118px; height: 32px; padding: 4px 8px; font-size: 0.82rem; }
    .chart-wrap { position: relative; height: 280px; }
    .chart-wrap.tall { height: 420px; }
    .empty-state { display: flex; align-items: center; justify-content: center; height: 100%; color: var(--subtle); font-size: 0.9rem; text-align: center; padding: 20px; }
    table { width: 100%; border-collapse: collapse; font-size: 0.84rem; margin-top: 10px; }
    th, td { text-align: left; padding: 8px 10px; border-bottom: 1px solid var(--border); }
    th { color: var(--subtle); font-size: 0.8rem; font-weight: 600; background: var(--surface-2); }
    td.num, th.num { text-align: right; font-variant-numeric: tabular-nums; }
    .table-wrap { overflow-x: auto; }
    footer {
      margin-top: 24px;
      padding-top: 14px;
      border-top: 1px solid var(--border);
      color: var(--subtle);
      font-size: 0.8rem;
      display: flex;
      justify-content: space-between;
      flex-wrap: wrap;
      gap: 10px;
    }
  </style>
</head>
<body>
  <div class="container">
    <header>
      <div>
        <h1>Philippine Dengue Surveillance Summary</h1>
        <p>Regional, provincial, and city dengue trends paired with meteorological records</p>
      </div>
      <div class="badge">Live MySQL</div>
    </header>

    <form class="filter-bar" method="get" id="filterForm">
      <div class="filter-group">
        <label for="island">Island Group</label>
        <select name="island" id="island" onchange="this.form.submit()">
          <?php foreach ($allowedIslands as $isl): ?>
            <option value="<?= htmlspecialchars($isl) ?>" <?= $selectedIsland === $isl ? 'selected' : '' ?>>
              <?= $isl === 'All' ? 'All Islands' : htmlspecialchars($isl) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="filter-group md">
        <label for="region">Region</label>
        <select name="region" id="region" onchange="this.form.submit()">
          <option value="All">All Regions</option>
          <?php foreach ($regionOptions as $r): ?>
            <option value="<?= htmlspecialchars($r['region_code']) ?>" <?= $selectedRegion === $r['region_code'] ? 'selected' : '' ?>>
              <?= htmlspecialchars($r['region_code'] . ' – ' . $r['region_name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="filter-group wide">
        <label for="locationSearch">City or Province</label>
        <div class="combo-row">
          <input type="text" id="locationSearch" placeholder="Type to search..." autocomplete="off" />
          <select name="location" id="location" onchange="this.form.submit()">
            <option value="All">All Cities &amp; Provinces</option>
            <?php foreach ($locationOptions as $loc): ?>
              <option value="<?= htmlspecialchars($loc['locality_name']) ?>" <?= $selectedLocation === $loc['locality_name'] ? 'selected' : '' ?>>
                <?= htmlspecialchars($loc['locality_name'] . ' (' . $loc['locality_type'] . ')') ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
      <div class="filter-group">
        <label for="year">Year</label>
        <select name="year" id="year" onchange="this.form.submit()">
          <?php foreach ($allowedYears as $yr): ?>
            <option value="<?= htmlspecialchars($yr) ?>" <?= $selectedYear === $yr ? 'selected' : '' ?>>
              <?= $yr === 'All' ? 'All (2016–2021)' : htmlspecialchars($yr) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="filter-actions">
        <div style="display:flex;align-items:center;gap:16px;flex-wrap:wrap;">
          <div style="display:flex;align-items:center;gap:8px;">
            <label for="week" style="color:var(--subtle);font-size:0.82rem;font-weight:600;">Epi Week</label>
            <select name="week" id="week" class="inline-select" onchange="this.form.submit()">
              <option value="All">All Weeks</option>
              <?php for ($w = 1; $w <= 53; $w++): ?>
                <option value="<?= $w ?>" <?= ((string)$selectedWeek === (string)$w) ? 'selected' : '' ?>>Week <?= $w ?></option>
              <?php endfor; ?>
            </select>
          </div>
          <label class="check-label">
            <input type="checkbox" name="clean_only" value="1" <?= $cleanOnly ? 'checked' : '' ?> onchange="this.form.submit()" />
            Verified records only (exclude deaths &gt; cases)
          </label>
        </div>
        <a href="index.php" class="reset-link">Reset Filters</a>
      </div>

      <!-- Area Spotlight -->
      <section class="spotlight" style="grid-column: span 12; margin: 4px 0 0 0; border: 0; padding: 12px 0 0 0; border-top: 1px solid var(--border); border-radius: 0;">
        <div class="spotlight-head">
          <h2>Area Spotlight: <?= htmlspecialchars($spotlightTitle) ?></h2>
          <span>
            <?php if ($selectedLocation !== 'All'): ?>
              Cases &amp; deaths for <strong><?= htmlspecialchars($selectedLocation) ?></strong>; weather from <?= htmlspecialchars($spotlightWeatherRegion) ?> (2016–2025)
            <?php else: ?>
              Surveillance from DOH (<?= $selectedYear === 'All' ? '2016–2021' : htmlspecialchars($selectedYear) ?>), weather from UPRI (2016–2025)
            <?php endif; ?>
          </span>
        </div>
        <div class="spot-grid">
          <div class="spot-item">
            <div class="label">Total Dengue Cases</div>
            <div class="val"><?= number_format((int)$kpi['total_doh_cases']) ?></div>
            <div class="hint"><?= (int)$kpi['active_localities'] ?> area(s) across <?= (int)$kpi['active_regions'] ?> region(s)</div>
          </div>
          <div class="spot-item">
            <div class="label">Reported Deaths</div>
            <div class="val"><?= number_format((int)$kpi['total_doh_deaths']) ?></div>
            <div class="hint">Death rate: <?= htmlspecialchars((string)($kpi['overall_cfr_pct'] ?? 0)) ?>%</div>
          </div>
          <div class="spot-item">
            <div class="label">Critical Outbreak Weeks</div>
            <div class="val" style="color: var(--alert);"><?= number_format((int)$kpi['critical_weeks']) ?></div>
            <div class="hint">Weeks with 200+ cases</div>
          </div>
          <div class="spot-item">
            <div class="label">Avg Weekly Rainfall</div>
            <div class="val" style="color: var(--blue);"><?= htmlspecialchars((string)($spotWeather['avg_rain'] ?? 'N/A')) ?> mm</div>
            <div class="hint"><?= $spotlightWeatherRegion !== 'All' ? htmlspecialchars($spotlightWeatherRegion) . ' avg' : 'National avg' ?></div>
          </div>
          <div class="spot-item">
            <div class="label">Avg Temperature</div>
            <div class="val" style="color: var(--amber);"><?= htmlspecialchars((string)($spotWeather['avg_temp'] ?? 'N/A')) ?> °C</div>
            <div class="hint">ERA5-Land regional mean</div>
          </div>
          <div class="spot-item">
            <div class="label">Avg Specific Humidity</div>
            <div class="val" style="color: var(--teal);"><?= htmlspecialchars((string)($spotWeather['avg_humidity'] ?? 'N/A')) ?></div>
            <div class="hint">g/kg moisture in air</div>
          </div>
        </div>
      </section>

      <div class="grid" style="grid-column: span 12; margin-top: 6px;">
        <div class="card span-7">
          <div class="card-head">
            <div>
              <div class="card-title">Dengue Cases by Region</div>
              <div class="card-sub">Total reported cases per administrative region (2016–2021)</div>
            </div>
          </div>
          <div class="chart-wrap tall">
            <?php if (empty($regional)): ?>
              <div class="empty-state">No surveillance records match your current filters.</div>
            <?php else: ?>
              <canvas id="regionalChart"></canvas>
            <?php endif; ?>
          </div>
        </div>

        <div class="card span-5">
          <div class="card-head">
            <div>
              <div class="card-title">Top 15 Cities &amp; Provinces</div>
              <div class="card-sub">Terracotta = City, Blue = Province (with critical outbreak weeks)</div>
            </div>
          </div>
          <div class="chart-wrap tall">
            <?php if (empty($topLocalities)): ?>
              <div class="empty-state">No city or province records match your current filters.</div>
            <?php else: ?>
              <canvas id="topLocsChart"></canvas>
            <?php endif; ?>
          </div>
        </div>

        <div class="card span-6">
          <div class="card-head">
            <div>
              <div class="card-title">Case Trend Over Time</div>
              <div class="card-sub">Grouped <?= $granularity === 'year' ? 'by year' : ($granularity === 'month' ? 'by month' : ($granularity === 'week' ? 'by week' : 'every 3 months')) ?></div>
            </div>
            <select name="granularity" id="granularity" class="inline-select" aria-label="Trend timeline grouping" onchange="this.form.submit()">
              <option value="year" <?= $granularity === 'year' ? 'selected' : '' ?>>Yearly</option>
              <option value="quarter" <?= $granularity === 'quarter' ? 'selected' : '' ?>>Quarterly</option>
              <option value="month" <?= $granularity === 'month' ? 'selected' : '' ?>>Monthly</option>
              <option value="week" <?= $granularity === 'week' ? 'selected' : '' ?>>Weekly</option>
            </select>
          </div>
          <div class="chart-wrap">
            <?php if (empty($timeTrend)): ?>
              <div class="empty-state">No timeline data for the selected filters.</div>
            <?php else: ?>
              <canvas id="trendChart"></canvas>
            <?php endif; ?>
          </div>
        </div>

        <div class="card span-6">
          <div class="card-head">
            <div>
              <div class="card-title">Seasonal Peak by Epidemiological Week</div>
              <div class="card-sub">Average weekly cases (Weeks 1–53; terracotta marks rainy season)</div>
            </div>
          </div>
          <div class="chart-wrap"><canvas id="epiWeekChart"></canvas></div>
        </div>

        <div class="card span-12">
          <div class="card-head">
            <div>
              <div class="card-title">Year &times; Quarter Case Pivot (OLAP Cross-Tab)</div>
              <div class="card-sub">Side-by-side quarterly comparison showing consistent Q3 rainy-season peaks</div>
            </div>
          </div>
          <div class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Year</th>
                  <th class="num">Q1 (Jan–Mar)</th>
                  <th class="num">Q2 (Apr–Jun)</th>
                  <th class="num">Q3 (Jul–Sep)</th>
                  <th class="num">Q4 (Oct–Dec)</th>
                  <th class="num">Annual Total</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($pivotRows as $p): ?>
                  <tr>
                    <td><strong><?= (int)$p['yr'] ?></strong></td>
                    <td class="num"><?= number_format((int)$p['q1']) ?></td>
                    <td class="num"><?= number_format((int)$p['q2']) ?></td>
                    <td class="num"><strong><?= number_format((int)$p['q3']) ?></strong></td>
                    <td class="num"><?= number_format((int)$p['q4']) ?></td>
                    <td class="num"><strong><?= number_format((int)$p['total_cases']) ?></strong></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>

        <div class="card span-5">
          <div class="card-head">
            <div>
              <div class="card-title">Death Rate: Cities vs. Provinces</div>
              <div class="card-sub">Case fatality rate using verified records only</div>
            </div>
          </div>
          <div class="chart-wrap" style="height: 190px;"><canvas id="cfrChart"></canvas></div>
          <table>
            <thead>
              <tr>
                <th>Area Type</th>
                <th class="num">Cases</th>
                <th class="num">Deaths</th>
                <th class="num">Death Rate</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($cfrByType as $row): ?>
                <tr>
                  <td><strong><?= htmlspecialchars($row['locality_type']) ?>s</strong></td>
                  <td class="num"><?= number_format((int)$row['total_cases']) ?></td>
                  <td class="num"><?= number_format((int)$row['total_deaths']) ?></td>
                  <td class="num"><strong><?= htmlspecialchars((string)$row['aggregate_cfr_pct']) ?>%</strong></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>

        <div class="card span-7">
          <div class="card-head">
            <div>
              <div class="card-title">Weather Conditions by Outbreak Level (2016–2025)</div>
              <div class="card-sub">Average weekly rainfall, temperature, and specific humidity across alert tiers</div>
            </div>
          </div>
          <div class="chart-wrap" style="height: 210px;"><canvas id="climateTierChart"></canvas></div>
          <table>
            <thead>
              <tr>
                <th>Outbreak Level</th>
                <th class="num">Avg Cases/Wk</th>
                <th class="num">Rain (mm)</th>
                <th class="num">Temp (&deg;C)</th>
                <th class="num">Humidity</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($severityClimate as $row): ?>
                <tr>
                  <td><strong><?= htmlspecialchars($row['tier_label']) ?></strong></td>
                  <td class="num"><?= number_format((int)$row['avg_cases']) ?></td>
                  <td class="num"><?= htmlspecialchars((string)$row['avg_rainfall_mm']) ?></td>
                  <td class="num"><?= htmlspecialchars((string)$row['avg_temp_c']) ?></td>
                  <td class="num"><?= htmlspecialchars((string)$row['avg_humidity']) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </form>

    <footer>
      <span>Data quality flags in view: <?= number_format((int)$kpi['total_rows']) ?> rows (<?= number_format((int)$kpi['zero_case_rows']) ?> zero-case, <?= number_format((int)$kpi['anomaly_rows']) ?> deaths &gt; cases, <?= number_format((int)$kpi['missing_death_rows']) ?> missing deaths)</span>
      <span>Sources: DOH Epidemiology Bureau (2016–2021) and UPRI (2016–2025)</span>
    </footer>
  </div>

  <script>
    (function () {
      const searchInput = document.getElementById('locationSearch');
      const locSelect = document.getElementById('location');
      if (!searchInput || !locSelect) return;

      const allOptions = Array.from(locSelect.options).map(opt => ({
        value: opt.value, text: opt.text, selected: opt.selected
      }));

      searchInput.addEventListener('input', () => {
        const q = searchInput.value.trim().toLowerCase();
        const currentVal = locSelect.value;
        locSelect.innerHTML = '';
        allOptions.filter(o => o.value === 'All' || o.text.toLowerCase().includes(q)).forEach(o => {
          const opt = document.createElement('option');
          opt.value = o.value;
          opt.text = o.text;
          if (o.value === currentVal) opt.selected = true;
          locSelect.appendChild(opt);
        });
      });

      searchInput.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
          e.preventDefault();
          const firstMatch = Array.from(locSelect.options).find(o => o.value !== 'All');
          if (firstMatch) { locSelect.value = firstMatch.value; locSelect.form.submit(); }
        }
      });
    })();

    const D = <?= json_encode($chartPayload, JSON_NUMERIC_CHECK) ?>;
    const css = getComputedStyle(document.documentElement);
    const tok = (name) => css.getPropertyValue(name).trim();
    const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    Chart.defaults.color = tok('--muted');
    Chart.defaults.borderColor = tok('--border');
    Chart.defaults.font.family = tok('--font-sans');
    if (reduceMotion) Chart.defaults.animation = false;

    const regEl = document.getElementById('regionalChart');
    if (regEl) new Chart(regEl, {
      type: 'bar',
      data: {
        labels: D.regional.map(r => `${r.region_name} (${r.region_code})`),
        datasets: [{ label: 'Cases', data: D.regional.map(r => r.total_cases), backgroundColor: tok('--teal'), borderRadius: 4 }]
      },
      options: { indexAxis: 'y', responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } } }
    });

    const locEl = document.getElementById('topLocsChart');
    if (locEl) new Chart(locEl, {
      type: 'bar',
      data: {
        labels: D.top_localities.map(l => `${l.locality_name} (${l.critical_weeks} crit wks)`),
        datasets: [{
          label: 'Cases',
          data: D.top_localities.map(l => l.total_cases),
          backgroundColor: D.top_localities.map(l => l.locality_type === 'City' ? tok('--alert') : tok('--blue')),
          borderRadius: 4
        }]
      },
      options: { indexAxis: 'y', responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } } }
    });

    const trendEl = document.getElementById('trendChart');
    if (trendEl) new Chart(trendEl, {
      type: 'line',
      data: {
        labels: D.time_trend.map(t => t.period),
        datasets: [{
          label: 'Cases',
          data: D.time_trend.map(t => t.total_cases),
          borderColor: tok('--blue'),
          backgroundColor: tok('--blue-tint'),
          fill: true,
          tension: 0.25
        }]
      },
      options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } } }
    });

    new Chart(document.getElementById('epiWeekChart'), {
      type: 'bar',
      data: {
        labels: D.epi_weeks.map(w => `Wk ${w.epi_week}`),
        datasets: [{
          label: 'Avg Cases',
          data: D.epi_weeks.map(w => w.avg_cases),
          backgroundColor: D.epi_weeks.map(w => (w.epi_week >= 23 && w.epi_week <= 48) ? tok('--alert') : tok('--slate-bar')),
          borderRadius: 2
        }]
      },
      options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } } }
    });

    new Chart(document.getElementById('cfrChart'), {
      type: 'bar',
      data: {
        labels: D.cfr_by_type.map(c => `${c.locality_type}s`),
        datasets: [{
          label: 'Death Rate (%)',
          data: D.cfr_by_type.map(c => c.aggregate_cfr_pct),
          backgroundColor: [tok('--rose'), tok('--teal')],
          borderRadius: 6,
          barThickness: 48
        }]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: { legend: { display: false } },
        scales: { y: { beginAtZero: true, title: { display: true, text: 'Death Rate (%)' } } }
      }
    });

    new Chart(document.getElementById('climateTierChart'), {
      type: 'bar',
      data: {
        labels: D.severity_climate.map(s => s.tier_label),
        datasets: [
          { label: 'Avg Rain (mm)', data: D.severity_climate.map(s => s.avg_rainfall_mm), backgroundColor: tok('--blue'), borderRadius: 4, yAxisID: 'y' },
          { label: 'Avg Temp (°C)', data: D.severity_climate.map(s => s.avg_temp_c), type: 'line', borderColor: tok('--amber'), backgroundColor: tok('--amber'), yAxisID: 'y1' },
          { label: 'Avg Humidity', data: D.severity_climate.map(s => s.avg_humidity), type: 'line', borderColor: tok('--teal'), backgroundColor: tok('--teal'), yAxisID: 'y1' }
        ]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        scales: {
          y: { position: 'left', title: { display: true, text: 'Rainfall (mm)' } },
          y1: { position: 'right', title: { display: true, text: 'Temp (°C) / Humidity' }, grid: { display: false } }
        }
      }
    });
  </script>
</body>
</html>
