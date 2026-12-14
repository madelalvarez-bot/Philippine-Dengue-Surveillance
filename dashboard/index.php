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

// 3. Area Spotlight & KPI Summary (DOH Surveillance)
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

// 4. Spotlight Regional Weather (handles both Region-level and City/Province->Region lookup)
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

// 5. Objective 1A: Regional comparison
$regStmt = $pdo->prepare("
    SELECT
        dr.region_code,
        dr.region_name,
        SUM(f.dengue_cases) AS total_cases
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

// 6. Objective 1B: Top 15 Cities & Provinces (with Critical Outbreak Weeks)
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

// 7. Objective 2A: Time Trend (Yearly / Quarterly / Monthly / Weekly)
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

// 8. Objective 2B: Weekly Seasonality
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

// 9. Objective 3: Cities vs. Provinces Death Rate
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

// 10. Objective 4A: Weather vs. Outbreak Levels (2016-2025)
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

// Build plain-English takeaways & Spotlight title
$spotlightTitle = 'Nationwide Summary';
if ($selectedLocation !== 'All') {
    $spotlightTitle = $selectedLocation . ' (' . $spotlightWeatherRegion . ')';
} elseif ($selectedRegion !== 'All') {
    $spotlightTitle = $selectedRegion . ' Summary';
} elseif ($selectedIsland !== 'All') {
    $spotlightTitle = $selectedIsland . ' Island Group';
}

$topRegion = $regional[0] ?? null;
$topLoc = $topLocalities[0] ?? null;
$peakPeriod = null;
foreach ($timeTrend as $t) {
    if ($peakPeriod === null || $t['total_cases'] > $peakPeriod['total_cases']) {
        $peakPeriod = $t;
    }
}
$peakWeek = null;
foreach ($epiWeeks as $w) {
    if ($peakWeek === null || $w['avg_cases'] > $peakWeek['avg_cases']) {
        $peakWeek = $w;
    }
}
$lowTier = $severityClimate[0] ?? null;
$highTier = end($severityClimate) ?: null;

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
  <title>Philippine Dengue Surveillance Overview</title>
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
  <style>
    :root {
      color-scheme: dark;
      --font-sans: 'Segoe UI', system-ui, -apple-system, sans-serif;
      --bg: #0f172a;
      --surface: #1e293b;
      --surface-2: #0f172a;
      --surface-3: #131c2e;
      --border: #334155;
      --border-hover: #475569;
      --text: #f8fafc;
      --muted: #cbd5e1;
      --subtle: #94a3b8;
      --teal: #2dd4bf;
      --teal-tint: rgba(45, 212, 191, 0.14);
      --teal-border: rgba(45, 212, 191, 0.38);
      --blue: #38bdf8;
      --blue-tint: rgba(56, 189, 248, 0.08);
      --blue-border: rgba(56, 189, 248, 0.28);
      --orange: #fb923c;
      --rose: #fb7185;
      --amber: #fbbf24;
      --slate-bar: #475569;
    }
    ::selection { background: var(--teal-tint); color: var(--text); }
    * { box-sizing: border-box; margin: 0; padding: 0; }
    html, body { overflow-x: clip; }
    body {
      font-family: var(--font-sans);
      background: var(--bg);
      color: var(--text);
      line-height: 1.55;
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
      align-items: center;
      gap: 14px;
      margin-bottom: 18px;
    }
    header h1 { font-size: 1.7rem; font-weight: 700; letter-spacing: -0.02em; text-wrap: balance; overflow-wrap: break-word; min-width: 0; }
    header p { color: var(--muted); font-size: 0.94rem; margin-top: 3px; }
    .badge {
      background: var(--teal-tint);
      color: var(--teal);
      border: 1px solid var(--teal-border);
      padding: 6px 14px;
      border-radius: 999px;
      font-size: 0.82rem;
      font-weight: 600;
    }
    .filter-bar {
      display: grid;
      grid-template-columns: repeat(12, 1fr);
      gap: 14px 16px;
      align-items: end;
      background: var(--surface);
      border: 1px solid var(--border);
      border-radius: 12px;
      padding: 16px 18px;
      margin-bottom: 18px;
    }
    .filter-group {
      display: flex;
      flex-direction: column;
      gap: 5px;
      grid-column: span 3;
    }
    .filter-group.wide { grid-column: span 6; }
    .filter-group.md { grid-column: span 4; }
    .filter-group.sm { grid-column: span 2; }
    @media (max-width: 1024px) {
      .filter-group, .filter-group.wide, .filter-group.md, .filter-group.sm { grid-column: span 6; }
    }
    @media (max-width: 640px) {
      .filter-group, .filter-group.wide, .filter-group.md, .filter-group.sm { grid-column: span 12; }
      .combo-row { flex-direction: column; }
      .combo-row input { flex: 0 0 auto; width: 100%; height: 36px; }
    }
    .filter-group label {
      color: var(--subtle);
      font-size: 0.8rem;
      font-weight: 600;
    }
    .combo-row { display: flex; gap: 8px; }
    .combo-row input[type="text"] { flex: 0 0 auto; width: 170px; }
    .combo-row select { flex: 1; min-width: 0; }
    @media (max-width: 640px) {
      .combo-row { flex-direction: column; }
      .combo-row input[type="text"] { width: 100%; }
    }
    select, input[type="text"], .reset-link {
      background: var(--surface-2);
      color: var(--text);
      border: 1px solid var(--border);
      padding: 8px 10px;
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
    .filter-actions {
      grid-column: span 6;
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 12px;
      height: 36px;
    }
    @media (max-width: 1024px) { .filter-actions { grid-column: span 12; } }
    .check-label {
      display: flex;
      align-items: center;
      gap: 8px;
      color: var(--muted);
      font-size: 0.84rem;
      cursor: pointer;
    }
    .reset-link {
      width: auto;
      display: inline-flex;
      align-items: center;
      text-decoration: none;
      color: var(--subtle);
      padding: 0 14px;
      white-space: nowrap;
    }
    .reset-link:hover { color: var(--text); border-color: var(--teal); }
    .spotlight {
      background: linear-gradient(135deg, var(--teal-tint), var(--blue-tint));
      border: 1px solid var(--teal-border);
      border-radius: 14px;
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
    .spotlight-head h2 { font-size: 1.15rem; color: var(--teal); }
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
    .spot-item {
      background: var(--surface-3);
      padding: 13px 15px;
    }
    .spot-item .label { font-size: 0.78rem; color: var(--subtle); font-weight: 600; }
    .spot-item .val { font-size: 1.4rem; font-weight: 700; margin-top: 4px; font-variant-numeric: tabular-nums; }
    .spot-item .hint { font-size: 0.76rem; color: var(--muted); margin-top: 2px; }
    .dq-strip {
      margin-top: 12px;
      font-size: 0.8rem;
      color: var(--subtle);
      display: flex;
      flex-wrap: wrap;
      gap: 16px;
    }
    .dq-strip strong { color: var(--muted); }
    .grid { display: grid; grid-template-columns: repeat(12, 1fr); gap: 20px; }
    .card {
      background: var(--surface);
      border: 1px solid var(--border);
      border-radius: 14px;
      padding: 20px;
      display: flex;
      flex-direction: column;
    }
    .span-12 { grid-column: span 12; }
    .span-7 { grid-column: span 7; }
    .span-6 { grid-column: span 6; }
    .span-5 { grid-column: span 5; }
    @media (max-width: 1024px) { .span-7, .span-6, .span-5 { grid-column: span 12; } }
    .card-title { font-size: 1.06rem; font-weight: 700; }
    .card-sub { font-size: 0.85rem; color: var(--subtle); margin-top: 2px; margin-bottom: 14px; }
    .chart-wrap { position: relative; height: 290px; }
    .chart-wrap.tall { height: 430px; }
    .empty-state {
      display: flex;
      align-items: center;
      justify-content: center;
      height: 100%;
      color: var(--subtle);
      font-size: 0.9rem;
      text-align: center;
      padding: 20px;
    }
    .takeaway {
      margin-top: 14px;
      padding: 10px 14px;
      background: var(--blue-tint);
      border: 1px solid var(--blue-border);
      border-radius: 8px;
      font-size: 0.87rem;
      color: var(--muted);
    }
    .takeaway strong { color: var(--text); }
    table { width: 100%; border-collapse: collapse; font-size: 0.85rem; margin-top: 12px; }
    th, td { text-align: left; padding: 8px 10px; border-bottom: 1px solid var(--border); }
    th { color: var(--subtle); font-size: 0.8rem; font-weight: 600; }
    td.num, th.num { text-align: right; font-variant-numeric: tabular-nums; }
    footer {
      margin-top: 26px;
      padding-top: 14px;
      border-top: 1px solid var(--border);
      color: var(--subtle);
      font-size: 0.82rem;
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
        <p>Explore dengue cases, deaths, outbreak hotspots, and weather conditions by region, city, or province</p>
      </div>
      <div class="badge">Live MySQL</div>
    </header>

    <form class="filter-bar" method="get">
      <div class="filter-group sm">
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

      <div class="filter-group sm">
        <label for="year">Year</label>
        <select name="year" id="year" onchange="this.form.submit()">
          <?php foreach ($allowedYears as $yr): ?>
            <option value="<?= htmlspecialchars($yr) ?>" <?= $selectedYear === $yr ? 'selected' : '' ?>>
              <?= $yr === 'All' ? 'All (2016–2021)' : htmlspecialchars($yr) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="filter-group sm">
        <label for="week">Week</label>
        <select name="week" id="week" onchange="this.form.submit()">
          <option value="All">All Weeks</option>
          <?php for ($w = 1; $w <= 53; $w++): ?>
            <option value="<?= $w ?>" <?= ((string)$selectedWeek === (string)$w) ? 'selected' : '' ?>>
              Week <?= $w ?>
            </option>
          <?php endfor; ?>
        </select>
      </div>
      <div class="filter-group sm">
        <label for="granularity">Chart #3 Timeline</label>
        <select name="granularity" id="granularity" onchange="this.form.submit()">
          <option value="year" <?= $granularity === 'year' ? 'selected' : '' ?>>Yearly</option>
          <option value="quarter" <?= $granularity === 'quarter' ? 'selected' : '' ?>>Quarterly</option>
          <option value="month" <?= $granularity === 'month' ? 'selected' : '' ?>>Monthly</option>
          <option value="week" <?= $granularity === 'week' ? 'selected' : '' ?>>Weekly</option>
        </select>
      </div>
      <div class="filter-actions">
        <label class="check-label">
          <input type="checkbox" name="clean_only" value="1" <?= $cleanOnly ? 'checked' : '' ?> onchange="this.form.submit()" />
          Show verified records only (exclude deaths &gt; cases)
        </label>
        <a href="index.php" class="reset-link">Reset Filters</a>
      </div>
    </form>

    <!-- Area Spotlight -->
    <section class="spotlight">
      <div class="spotlight-head">
        <h2>Area Spotlight: <?= htmlspecialchars($spotlightTitle) ?></h2>
        <span>
          <?php if ($selectedLocation !== 'All'): ?>
            Cases &amp; deaths are for <strong><?= htmlspecialchars($selectedLocation) ?></strong>; weather is measured at the regional level (<?= htmlspecialchars($spotlightWeatherRegion) ?>, 2016–2025).
          <?php else: ?>
            Cases &amp; deaths from DOH (<?= $selectedYear === 'All' ? '2016–2021' : htmlspecialchars($selectedYear) ?>), weather from UPRI (2016–2025)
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
          <div class="val" style="color: var(--orange);"><?= number_format((int)$kpi['critical_weeks']) ?></div>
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
      <div class="dq-strip">
        <span><strong>Data Quality Flags in View:</strong></span>
        <span>Total weekly rows: <strong><?= number_format((int)$kpi['total_rows']) ?></strong></span>
        <span>Zero-case weeks: <strong><?= number_format((int)$kpi['zero_case_rows']) ?></strong></span>
        <span>Flagged anomalies (deaths &gt; cases): <strong><?= number_format((int)$kpi['anomaly_rows']) ?></strong></span>
        <span>Missing death counts: <strong><?= number_format((int)$kpi['missing_death_rows']) ?></strong></span>
      </div>
    </section>

    <div class="grid">
      <div class="card span-7">
        <div class="card-title">1. Which Regions Had the Most Cases?</div>
        <div class="card-sub">Total reported dengue cases by region (2016–2021)</div>
        <div class="chart-wrap tall">
          <?php if (empty($regional)): ?>
            <div class="empty-state">No surveillance records match your current filters. Try resetting Year or Week.</div>
          <?php else: ?>
            <canvas id="regionalChart"></canvas>
          <?php endif; ?>
        </div>
        <?php if ($topRegion): ?>
          <div class="takeaway">
            <strong>Key Takeaway:</strong> <strong><?= htmlspecialchars($topRegion['region_name']) ?> (<?= htmlspecialchars($topRegion['region_code']) ?>)</strong> recorded the most cases at <strong><?= number_format((int)$topRegion['total_cases']) ?></strong>.
          </div>
        <?php endif; ?>
      </div>

      <div class="card span-5">
        <div class="card-title">2. Hardest-Hit Cities &amp; Provinces</div>
        <div class="card-sub">Top 15 areas (Orange = City, Blue = Province)</div>
        <div class="chart-wrap tall">
          <?php if (empty($topLocalities)): ?>
            <div class="empty-state">No city or province records match your current filters.</div>
          <?php else: ?>
            <canvas id="topLocsChart"></canvas>
          <?php endif; ?>
        </div>
        <?php if ($topLoc): ?>
          <div class="takeaway">
            <strong>Key Takeaway:</strong> <strong><?= htmlspecialchars($topLoc['locality_name']) ?></strong> led with <strong><?= number_format((int)$topLoc['total_cases']) ?></strong> cases and <strong><?= number_format((int)$topLoc['critical_weeks']) ?></strong> critical outbreak weeks (200+ cases/week).
          </div>
        <?php endif; ?>
      </div>

      <div class="card span-6">
        <div class="card-title">3. How Did Cases Change Over Time?</div>
        <div class="card-sub">Dengue cases grouped <?= $granularity === 'year' ? 'by year' : ($granularity === 'month' ? 'by month' : ($granularity === 'week' ? 'by week' : 'every 3 months')) ?></div>
        <div class="chart-wrap">
          <?php if (empty($timeTrend)): ?>
            <div class="empty-state">No timeline data for the selected filters.</div>
          <?php else: ?>
            <canvas id="trendChart"></canvas>
          <?php endif; ?>
        </div>
        <?php if ($peakPeriod): ?>
          <div class="takeaway">
            <strong>Key Takeaway:</strong> The largest surge occurred in <strong><?= htmlspecialchars($peakPeriod['period']) ?></strong> with <strong><?= number_format((int)$peakPeriod['total_cases']) ?></strong> cases.
          </div>
        <?php endif; ?>
      </div>

      <div class="card span-6">
        <div class="card-title">4. What Time of Year Do Cases Peak?</div>
        <div class="card-sub">Average weekly cases from Week 1 (Jan) to Week 53 (Dec); orange bars mark rainy season</div>
        <div class="chart-wrap"><canvas id="epiWeekChart"></canvas></div>
        <?php if ($peakWeek): ?>
          <div class="takeaway">
            <strong>Key Takeaway:</strong> Cases climb during the rainy season (Weeks 23–48) and peak around <strong>Week <?= (int)$peakWeek['epi_week'] ?></strong> with an average of <strong><?= number_format((int)$peakWeek['avg_cases']) ?></strong> cases/week.
          </div>
        <?php endif; ?>
      </div>

      <div class="card span-5">
        <div class="card-title">5. Death Rate: Cities vs. Provinces</div>
        <div class="card-sub">Percentage of dengue cases resulting in death (verified records only)</div>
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
        <div class="card-title">6. Weather Conditions by Outbreak Level (2016–2025)</div>
        <div class="card-sub">Average weekly rainfall, temperature, and specific humidity across alert tiers</div>
        <div class="chart-wrap" style="height: 210px;"><canvas id="climateTierChart"></canvas></div>
        <table>
          <thead>
            <tr>
              <th>Outbreak Level</th>
              <th class="num">Avg Cases/Wk</th>
              <th class="num">Rain (mm)</th>
              <th class="num">Temp (°C)</th>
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
        <?php if ($lowTier && $highTier): ?>
          <div class="takeaway">
            <strong>Key Takeaway:</strong> <strong><?= htmlspecialchars($highTier['tier_label']) ?></strong> weeks averaged <strong><?= htmlspecialchars((string)$highTier['avg_rainfall_mm']) ?> mm</strong> of rain vs. <strong><?= htmlspecialchars((string)$lowTier['avg_rainfall_mm']) ?> mm</strong> during <strong><?= htmlspecialchars($lowTier['tier_label']) ?></strong> weeks.
          </div>
        <?php endif; ?>
      </div>
    </div>

    <footer>
      <span>Philippine Dengue Surveillance &amp; Climate Analytics (Group 4, BSIT)</span>
      <span>Data sources: DOH Epidemiology Bureau (2016–2021) &amp; UPRI (2016–2025)</span>
    </footer>
  </div>

  <script>
    // Live search filter for City / Province dropdown
    (function () {
      const searchInput = document.getElementById('locationSearch');
      const locSelect = document.getElementById('location');
      if (!searchInput || !locSelect) return;

      const allOptions = Array.from(locSelect.options).map(opt => ({
        value: opt.value,
        text: opt.text,
        selected: opt.selected
      }));

      searchInput.addEventListener('input', () => {
        const q = searchInput.value.trim().toLowerCase();
        const currentVal = locSelect.value;
        locSelect.innerHTML = '';

        const filtered = allOptions.filter(o => o.value === 'All' || o.text.toLowerCase().includes(q));
        filtered.forEach(o => {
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
          if (firstMatch) {
            locSelect.value = firstMatch.value;
            locSelect.form.submit();
          }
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
        datasets: [{ label: 'Cases', data: D.regional.map(r => r.total_cases), backgroundColor: tok('--teal'), borderRadius: 6 }]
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
          backgroundColor: D.top_localities.map(l => l.locality_type === 'City' ? tok('--orange') : tok('--blue')),
          borderRadius: 6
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
          tension: 0.3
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
          backgroundColor: D.epi_weeks.map(w => (w.epi_week >= 23 && w.epi_week <= 48) ? tok('--orange') : tok('--slate-bar')),
          borderRadius: 3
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
          borderRadius: 8,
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
          { label: 'Avg Rain (mm)', data: D.severity_climate.map(s => s.avg_rainfall_mm), backgroundColor: tok('--blue'), borderRadius: 6, yAxisID: 'y' },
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
