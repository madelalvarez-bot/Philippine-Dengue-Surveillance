<?php
require_once __DIR__ . '/db.php';

$forceRefresh = isset($_GET['refresh']) && $_GET['refresh'] === '1';
$isAjax       = isset($_GET['ajax']) && $_GET['ajax'] === '1';
$cacheTtl     = 3600;
$cacheDir     = sys_get_temp_dir();

// 1. Active Navbar Page: overview | hours | menu
$tab = $_GET['tab'] ?? 'overview';
if (!in_array($tab, ['overview', 'hours', 'menu'], true)) {
    $tab = 'overview';
}

// 2. Cache static dimension lists
$metaCacheFile = $cacheDir . '/coffee_dw_meta_v2.json';
$meta = null;
if (!$forceRefresh && is_file($metaCacheFile) && (time() - filemtime($metaCacheFile)) < $cacheTtl) {
    $meta = json_decode((string)file_get_contents($metaCacheFile), true);
}
if (!is_array($meta) || empty($meta['stores']) || empty($meta['months'])) {
    $meta = [
        'stores' => $pdo->query("SELECT store_location FROM dim_store ORDER BY store_location")->fetchAll(PDO::FETCH_COLUMN),
        'types'  => $pdo->query("SELECT DISTINCT product_type FROM dim_product ORDER BY product_type")->fetchAll(PDO::FETCH_COLUMN),
        'months' => $pdo->query("SELECT DISTINCT month_number, month_name FROM dim_date ORDER BY month_number")->fetchAll(),
    ];
    @file_put_contents($metaCacheFile, json_encode($meta), LOCK_EX);
}

$storeOptions = $meta['stores'];
$typeOptions  = $meta['types'];
$monthOptions = $meta['months'];

// 3. Filter state
$selectedStore = $_GET['store'] ?? 'All';
if ($selectedStore !== 'All' && !in_array($selectedStore, $storeOptions, true)) {
    $selectedStore = 'All';
}

$validMonths = array_map('strval', array_column($monthOptions, 'month_number'));
$selectedMonth = $_GET['month'] ?? 'All';
if ($selectedMonth !== 'All' && !in_array((string)$selectedMonth, $validMonths, true)) {
    $selectedMonth = 'All';
}

$selectedDaypart = $_GET['daypart'] ?? 'All';
if (!in_array($selectedDaypart, ['All', 'Morning', 'Afternoon', 'Evening'], true)) {
    $selectedDaypart = 'All';
}

$searchQuery = trim($_GET['q'] ?? '');

$granularity = $_GET['granularity'] ?? ($selectedMonth !== 'All' ? 'day' : 'month');
if (!in_array($granularity, ['month', 'week', 'day'], true)) {
    $granularity = $selectedMonth !== 'All' ? 'day' : 'month';
}
if ($selectedMonth !== 'All' && $granularity === 'month') {
    $granularity = 'day';
}

// 4. Query agg_sales_cube with file cache
$cacheKey = md5(json_encode([
    $selectedStore, $selectedMonth, $selectedDaypart, $searchQuery, $granularity
]));
$dataCacheFile = $cacheDir . '/coffee_dw_data_v3_' . $cacheKey . '.json';
$data = null;
if (!$forceRefresh && is_file($dataCacheFile) && (time() - filemtime($dataCacheFile)) < $cacheTtl) {
    $data = json_decode((string)file_get_contents($dataCacheFile), true);
}

if (!is_array($data) || !array_key_exists('totalRevenue', $data)) {
    $cWhere = [];
    $cParams = [];
    if ($selectedStore !== 'All') {
        $cWhere[] = 'store_location = :store';
        $cParams[':store'] = $selectedStore;
    }
    if ($selectedMonth !== 'All') {
        $cWhere[] = 'month_number = :mo';
        $cParams[':mo'] = (int)$selectedMonth;
    }
    if ($selectedDaypart !== 'All') {
        $cWhere[] = 'daypart = :dp';
        $cParams[':dp'] = $selectedDaypart;
    }
    if ($searchQuery !== '') {
        $cWhere[] = '(product_type LIKE :q1 OR product_detail LIKE :q2)';
        $cParams[':q1'] = '%' . $searchQuery . '%';
        $cParams[':q2'] = '%' . $searchQuery . '%';
    }
    $cubeWhereSql = $cWhere ? ('WHERE ' . implode(' AND ', $cWhere)) : '';

    $coreStmt = $pdo->prepare("
        SELECT
            store_location, month_number, `year_month`, month_name, is_weekend,
            SUM(txns) AS txns, SUM(units) AS units, SUM(revenue) AS revenue
        FROM agg_sales_cube
        $cubeWhereSql
        GROUP BY store_location, month_number, `year_month`, month_name, is_weekend
        ORDER BY month_number, store_location
    ");
    $coreStmt->execute($cParams);

    $totalRevenue = 0.0;
    $totalTx = 0;
    $totalUnits = 0;
    $weekdayRev = 0.0;
    $weekendRev = 0.0;
    $storeMap = [];
    $pivotMap = [];

    foreach ($coreStmt->fetchAll() as $r) {
        $rev = (float)$r['revenue'];
        $tx  = (int)$r['txns'];
        $un  = (int)$r['units'];
        $st  = $r['store_location'];
        $ym  = $r['year_month'];

        $totalRevenue += $rev;
        $totalTx      += $tx;
        $totalUnits   += $un;
        if ((int)$r['is_weekend'] === 1) $weekendRev += $rev;
        else $weekdayRev += $rev;

        if (!isset($storeMap[$st])) {
            $storeMap[$st] = ['store_location' => $st, 'txns' => 0, 'units' => 0, 'revenue' => 0.0];
        }
        $storeMap[$st]['txns']    += $tx;
        $storeMap[$st]['units']   += $un;
        $storeMap[$st]['revenue'] += $rev;

        if (!isset($pivotMap[$ym])) {
            $pivotMap[$ym] = [
                'month_number'    => (int)$r['month_number'],
                'year_month'      => $ym,
                'month_name'      => $r['month_name'],
                'lower_manhattan' => 0.0,
                'hells_kitchen'   => 0.0,
                'astoria'         => 0.0,
                'total_revenue'   => 0.0,
            ];
        }
        if ($st === 'Lower Manhattan') $pivotMap[$ym]['lower_manhattan'] += $rev;
        elseif ($st === "Hell's Kitchen") $pivotMap[$ym]['hells_kitchen'] += $rev;
        elseif ($st === 'Astoria') $pivotMap[$ym]['astoria'] += $rev;
        $pivotMap[$ym]['total_revenue'] += $rev;
    }

    $byStore = array_values($storeMap);
    usort($byStore, fn($a, $b) => $b['revenue'] <=> $a['revenue']);
    $pivotRows = array_values($pivotMap);
    $avgTxValue = $totalTx > 0 ? round($totalRevenue / $totalTx, 2) : 0.0;

    $prodStmt = $pdo->prepare("
        SELECT product_category, product_size, SUM(units) AS units, SUM(revenue) AS revenue
        FROM agg_sales_cube
        $cubeWhereSql
        GROUP BY product_category, product_size
    ");
    $prodStmt->execute($cParams);
    $catMap = [];
    $sizeMap = [];
    foreach ($prodStmt->fetchAll() as $r) {
        $c = $r['product_category'];
        $sz = $r['product_size'];
        $catMap[$c] = ($catMap[$c] ?? 0.0) + (float)$r['revenue'];
        $sizeMap[$sz] = ($sizeMap[$sz] ?? 0) + (int)$r['units'];
    }
    arsort($catMap);
    arsort($sizeMap);
    $sizeLabels = ['Sm' => 'Small (Sm)', 'Rg' => 'Regular (Rg)', 'Lg' => 'Large (Lg)', 'Standard' => 'Standard / No Size'];
    $byCategory = [];
    foreach ($catMap as $c => $rev) $byCategory[] = ['product_category' => $c, 'revenue' => round($rev, 2)];
    $bySize = [];
    foreach ($sizeMap as $sz => $un) $bySize[] = ['product_size' => $sizeLabels[$sz] ?? $sz, 'units' => $un];

    $hourStmt = $pdo->prepare("
        SELECT hour_24, hour_label, daypart, SUM(revenue) AS revenue
        FROM agg_sales_cube
        $cubeWhereSql
        GROUP BY hour_24, hour_label, daypart
        ORDER BY hour_24
    ");
    $hourStmt->execute($cParams);
    $byHour = $hourStmt->fetchAll();
    $peakHour = null;
    foreach ($byHour as $hr) {
        if ($peakHour === null || (float)$hr['revenue'] > (float)$peakHour['rev']) {
            $peakHour = ['hour_label' => $hr['hour_label'], 'rev' => $hr['revenue']];
        }
    }

    if ($granularity === 'month') {
        $timeTrend = array_map(fn($p) => [
            'period'  => $p['month_name'],
            'revenue' => round($p['total_revenue'], 2)
        ], $pivotRows);
    } else {
        $fWhere = [];
        $fParams = [];
        $fJoins = ['JOIN dim_date dd ON dd.date_key = f.date_key'];
        if ($selectedStore !== 'All') { $fJoins[] = 'JOIN dim_store ds ON ds.store_key = f.store_key'; $fWhere[] = 'ds.store_location = :store'; $fParams[':store'] = $selectedStore; }
        if ($searchQuery !== '') {
            $fJoins[] = 'JOIN dim_product dp ON dp.product_key = f.product_key';
            $fWhere[] = '(dp.product_type LIKE :q1 OR dp.product_detail LIKE :q2)';
            $fParams[':q1'] = '%' . $searchQuery . '%';
            $fParams[':q2'] = '%' . $searchQuery . '%';
        }
        if ($selectedDaypart !== 'All') { $fJoins[] = 'JOIN dim_time dt ON dt.time_key = f.time_key'; $fWhere[] = 'dt.daypart = :dp'; $fParams[':dp'] = $selectedDaypart; }
        if ($selectedMonth !== 'All') { $fWhere[] = 'dd.month_number = :mo'; $fParams[':mo'] = (int)$selectedMonth; }
        $fWhereSql = $fWhere ? ('WHERE ' . implode(' AND ', $fWhere)) : '';

        $tSel = $granularity === 'day'
            ? "DATE_FORMAT(dd.full_date, '%b %e') AS period, dd.full_date AS sort1"
            : "CONCAT('Wk ', LPAD(dd.week_of_year, 2, '0')) AS period, dd.week_of_year AS sort1";
        $tGrp = $granularity === 'day' ? "dd.full_date" : "dd.week_of_year";
        $trendStmt = $pdo->prepare("
            SELECT $tSel, SUM(f.sales_amount) AS revenue
            FROM fact_sales f " . implode(' ', $fJoins) . "
            $fWhereSql
            GROUP BY $tGrp
            ORDER BY sort1
        ");
        $trendStmt->execute($fParams);
        $timeTrend = $trendStmt->fetchAll();
    }

    $priceStmt = $pdo->prepare("
        SELECT product_detail, product_category, MIN(min_price) AS min_price, MAX(max_price) AS max_price
        FROM agg_sales_cube
        $cubeWhereSql
        GROUP BY product_id, product_detail, product_category
        HAVING MIN(min_price) < MAX(max_price)
        ORDER BY (MAX(max_price) - MIN(min_price)) DESC
        LIMIT 8
    ");
    $priceStmt->execute($cParams);
    $priceVariants = $priceStmt->fetchAll();

    $data = [
        'totalRevenue'  => $totalRevenue,
        'totalTx'       => $totalTx,
        'totalUnits'    => $totalUnits,
        'avgTxValue'    => $avgTxValue,
        'weekdayRev'    => $weekdayRev,
        'weekendRev'    => $weekendRev,
        'byStore'       => $byStore,
        'pivotRows'     => $pivotRows,
        'byCategory'    => $byCategory,
        'bySize'        => $bySize,
        'byHour'        => $byHour,
        'peakHour'      => $peakHour,
        'timeTrend'     => $timeTrend,
        'priceVariants' => $priceVariants,
    ];
    @file_put_contents($dataCacheFile, json_encode($data), LOCK_EX);
}

$data['state'] = [
    'store'       => $selectedStore,
    'month'       => (string)$selectedMonth,
    'daypart'     => $selectedDaypart,
    'q'           => $searchQuery,
    'granularity' => $granularity,
    'topBranch'   => $data['byStore'][0]['store_location'] ?? 'N/A',
    'topCat'      => $data['byCategory'][0]['product_category'] ?? 'N/A',
];

if ($isAjax) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}

extract($data);
$topBranch = $data['state']['topBranch'];
$topCat    = $data['state']['topCat'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Maven Roasters — Coffee Shop Sales Dashboard</title>
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
  <style>
    :root {
      color-scheme: light;
      --font-sans: 'Inter', 'Segoe UI', system-ui, -apple-system, sans-serif;
      --bg: #f6f6f4;
      --surface: #ffffff;
      --surface-2: #f5f5f4;
      --border: #e7e5e4;
      --text: #1c1917;
      --muted: #57534e;
      --subtle: #78716c;
      --espresso: #6c2d12;
      --caramel: #c2590a;
      --caramel-tint: rgba(194, 89, 10, 0.1);
      --sage: #0f766e;
      --crema: #d97706;
    }
    ::selection { background: var(--caramel-tint); color: var(--espresso); }
    * { box-sizing: border-box; margin: 0; padding: 0; }
    html, body { overflow-x: clip; }
    body { font-family: var(--font-sans); background: var(--bg); color: var(--text); line-height: 1.5; -webkit-font-smoothing: antialiased; }
    @media (prefers-reduced-motion: reduce) {
      *, *::before, *::after { transition: none !important; animation: none !important; }
    }
    /* Sticky 3-Page Navbar */
    .navbar {
      position: sticky;
      top: 0;
      z-index: 40;
      background: rgba(255, 255, 255, 0.94);
      backdrop-filter: blur(10px);
      border-bottom: 1px solid var(--border);
      padding: 0 24px;
    }
    .nav-wrap {
      max-width: 1280px;
      margin: 0 auto;
      min-height: 62px;
      display: flex;
      flex-wrap: wrap;
      align-items: center;
      justify-content: space-between;
      gap: 14px;
      padding: 8px 0;
    }
    .nav-left { display: flex; align-items: center; gap: 24px; flex-wrap: wrap; }
    .brand { display: inline-flex; align-items: center; gap: 10px; text-decoration: none; color: var(--text); font-weight: 700; font-size: 1.04rem; }
    .brand-mark {
      width: 30px; height: 30px; border-radius: 8px; background: var(--espresso); color: #ffffff;
      display: inline-flex; align-items: center; justify-content: center; font-size: 0.9rem; font-weight: 800;
    }
    .nav-pages { display: flex; align-items: center; flex-wrap: wrap; gap: 6px; }
    .nav-page {
      padding: 7px 14px; border-radius: 8px; color: var(--muted); background: transparent; border: 0;
      font-family: inherit; font-size: 0.88rem; font-weight: 600; cursor: pointer;
      transition: background-color 0.15s ease, color 0.15s ease;
    }
    .nav-page:hover { background: var(--surface-2); color: var(--text); }
    .nav-page.active { background: var(--espresso); color: #ffffff; }
    .menu-search { display: flex; align-items: center; gap: 6px; flex: 0 1 280px; width: 100%; }
    .menu-search input {
      flex: 1; min-width: 0; height: 36px; padding: 0 12px; border-radius: 8px;
      border: 1px solid var(--border); background: var(--surface-2); color: var(--text); font-size: 0.85rem;
    }
    .menu-search button {
      height: 36px; padding: 0 14px; border-radius: 8px; border: 1px solid var(--espresso);
      background: var(--espresso); color: #ffffff; font-size: 0.84rem; font-weight: 600; cursor: pointer;
    }
    input:focus-visible, button:focus-visible, a:focus-visible { outline: 2px solid var(--crema); outline-offset: 2px; }

    .main { max-width: 1280px; margin: 0 auto; padding: 22px 24px 36px; }
    @media (max-width: 640px) { .navbar { padding: 0 16px; } .main { padding: 16px; } }

    .filter-box {
      background: var(--surface); border: 1px solid var(--border); border-radius: 14px;
      padding: 16px 20px; margin-bottom: 18px; display: flex; flex-direction: column; gap: 10px;
    }
    .filter-row { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
    .filter-lbl { min-width: 96px; font-size: 0.8rem; font-weight: 700; color: var(--subtle); }
    .f-pill {
      padding: 5px 12px; border-radius: 999px; border: 1px solid var(--border);
      background: var(--surface-2); color: var(--muted); font-family: inherit; font-size: 0.82rem; font-weight: 600;
      cursor: pointer; transition: border-color 0.15s ease, background-color 0.15s ease, color 0.15s ease;
    }
    .f-pill:hover { border-color: var(--espresso); color: var(--text); }
    .f-pill.active { background: var(--espresso); border-color: var(--espresso); color: #ffffff; }
    .reset-link {
      margin-left: auto; background: none; border: 0; font-family: inherit;
      font-size: 0.8rem; color: var(--caramel); font-weight: 600; text-decoration: underline; cursor: pointer;
    }
    .hidden { display: none !important; }

    .takeaway {
      background: #fffbeb; border: 1px solid #fde68a; border-radius: 12px;
      padding: 12px 16px; margin-bottom: 18px; font-size: 0.89rem; color: var(--text);
      transition: opacity 0.15s ease;
    }
    .takeaway strong { color: var(--espresso); }
    .is-loading .kpi-grid, .is-loading .tab-section { opacity: 0.65; transition: opacity 0.12s ease; }

    .kpi-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; margin-bottom: 18px; }
    @media (max-width: 900px) { .kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    @media (max-width: 520px) { .kpi-grid { grid-template-columns: minmax(0, 1fr); } }
    .kpi { background: var(--surface); border: 1px solid var(--border); border-radius: 14px; padding: 16px 18px; }
    .kpi .lbl { font-size: 0.78rem; font-weight: 600; color: var(--subtle); }
    .kpi .val { font-size: 1.65rem; font-weight: 800; letter-spacing: -0.02em; margin-top: 4px; font-variant-numeric: tabular-nums; }
    .kpi .sub { font-size: 0.78rem; color: var(--muted); margin-top: 2px; }

    .grid { display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); gap: 18px; }
    .span-12 { grid-column: span 12; }
    .span-7 { grid-column: span 7; }
    .span-6 { grid-column: span 6; }
    .span-5 { grid-column: span 5; }
    @media (max-width: 1024px) { .span-7, .span-6, .span-5 { grid-column: span 12; } }
    .panel { background: var(--surface); border: 1px solid var(--border); border-radius: 14px; padding: 20px 22px; min-width: 0; }
    .panel-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 10px; margin-bottom: 12px; flex-wrap: wrap; }
    .panel-title { font-size: 1.04rem; font-weight: 700; letter-spacing: -0.01em; }
    .panel-sub { font-size: 0.83rem; color: var(--subtle); margin-top: 2px; }
    .seg-group { display: inline-flex; border: 1px solid var(--border); border-radius: 8px; overflow: hidden; background: var(--surface-2); }
    .seg-btn {
      padding: 5px 10px; font-family: inherit; font-size: 0.8rem; font-weight: 600;
      background: transparent; border: 0; border-right: 1px solid var(--border); color: var(--muted); cursor: pointer;
    }
    .seg-btn:last-child { border-right: 0; }
    .seg-btn.active { background: var(--espresso); color: #ffffff; }
    .chart-wrap { position: relative; height: 280px; }
    .empty-state { display: flex; align-items: center; justify-content: center; height: 100%; color: var(--subtle); font-size: 0.9rem; }
    .branch-row { margin-top: 14px; }
    .branch-meta { display: flex; justify-content: space-between; font-size: 0.86rem; margin-bottom: 5px; }
    .branch-track { height: 10px; background: var(--surface-2); border-radius: 999px; overflow: hidden; }
    .branch-fill { height: 100%; background: var(--caramel); border-radius: 999px; transition: width 0.25s ease; }
    .table-wrap { overflow-x: auto; }
    table { width: 100%; border-collapse: collapse; font-size: 0.85rem; margin-top: 4px; }
    th, td { text-align: left; padding: 9px 10px; border-bottom: 1px solid var(--border); }
    th { color: var(--subtle); font-size: 0.78rem; font-weight: 600; background: var(--surface-2); }
    td.num, th.num { text-align: right; font-variant-numeric: tabular-nums; }
    .split-cards { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; margin-top: 12px; }
    .split-box { background: var(--surface-2); border-radius: 10px; padding: 14px; }
    .split-box .lbl { font-size: 0.78rem; color: var(--subtle); font-weight: 600; }
    .split-box .val { font-size: 1.25rem; font-weight: 700; margin-top: 2px; font-variant-numeric: tabular-nums; }
    footer { margin-top: 24px; padding-top: 14px; border-top: 1px solid var(--border); color: var(--subtle); font-size: 0.8rem; display: flex; justify-content: space-between; flex-wrap: wrap; gap: 10px; }
  </style>
</head>
<body>
  <!-- Sticky 3-Page Navbar (0ms client-side tab switching) -->
  <header class="navbar">
    <div class="nav-wrap">
      <div class="nav-left">
        <a href="index.php" class="brand" id="brandReset">
          <span class="brand-mark" aria-hidden="true">M</span>
          <span>Maven Roasters</span>
        </a>
        <nav class="nav-pages" aria-label="Dashboard pages">
          <button type="button" data-tab="overview" class="nav-page <?= $tab === 'overview' ? 'active' : '' ?>">Overview</button>
          <button type="button" data-tab="hours" class="nav-page <?= $tab === 'hours' ? 'active' : '' ?>">Hours &amp; Branches</button>
          <button type="button" data-tab="menu" class="nav-page <?= $tab === 'menu' ? 'active' : '' ?>">Menu &amp; Pricing</button>
        </nav>
      </div>
      <form class="menu-search" id="searchForm">
        <input type="text" id="searchInput" list="menuSuggestions" value="<?= htmlspecialchars($searchQuery) ?>" placeholder="Search drink or pastry..." aria-label="Search menu item" />
        <datalist id="menuSuggestions">
          <?php foreach ($typeOptions as $pt): ?>
            <option value="<?= htmlspecialchars($pt) ?>"></option>
          <?php endforeach; ?>
        </datalist>
        <button type="submit">Find</button>
      </form>
    </div>
  </header>

  <main class="main" id="appRoot">
    <!-- One Clear Filter Box -->
    <section class="filter-box" aria-label="Filters">
      <div class="filter-row">
        <span class="filter-lbl">1. Branch:</span>
        <button type="button" data-filter="store" data-val="All" class="f-pill <?= $selectedStore === 'All' ? 'active' : '' ?>">All Branches</button>
        <?php foreach ($storeOptions as $st): ?>
          <button type="button" data-filter="store" data-val="<?= htmlspecialchars($st) ?>" class="f-pill <?= $selectedStore === $st ? 'active' : '' ?>"><?= htmlspecialchars($st) ?></button>
        <?php endforeach; ?>
        <button type="button" id="clearFiltersBtn" class="reset-link <?= ($selectedStore === 'All' && $selectedMonth === 'All' && $selectedDaypart === 'All' && $searchQuery === '') ? 'hidden' : '' ?>">Clear all filters</button>
      </div>

      <div class="filter-row">
        <span class="filter-lbl">2. Month:</span>
        <button type="button" data-filter="month" data-val="All" class="f-pill <?= $selectedMonth === 'All' ? 'active' : '' ?>">All Months (Jan–Jun)</button>
        <?php foreach ($monthOptions as $mo): ?>
          <button type="button" data-filter="month" data-val="<?= htmlspecialchars((string)$mo['month_number']) ?>" class="f-pill <?= (string)$selectedMonth === (string)$mo['month_number'] ? 'active' : '' ?>">
            <?= htmlspecialchars(substr($mo['month_name'], 0, 3)) ?>
          </button>
        <?php endforeach; ?>
      </div>

      <div class="filter-row">
        <span class="filter-lbl">3. Time of Day:</span>
        <button type="button" data-filter="daypart" data-val="All" class="f-pill <?= $selectedDaypart === 'All' ? 'active' : '' ?>">All Day</button>
        <button type="button" data-filter="daypart" data-val="Morning" class="f-pill <?= $selectedDaypart === 'Morning' ? 'active' : '' ?>">Morning (6–11 AM)</button>
        <button type="button" data-filter="daypart" data-val="Afternoon" class="f-pill <?= $selectedDaypart === 'Afternoon' ? 'active' : '' ?>">Afternoon (12–5 PM)</button>
        <button type="button" data-filter="daypart" data-val="Evening" class="f-pill <?= $selectedDaypart === 'Evening' ? 'active' : '' ?>">Evening (6–8 PM)</button>
        <span id="searchBadge" class="f-pill active <?= $searchQuery === '' ? 'hidden' : '' ?>">Item: &ldquo;<?= htmlspecialchars($searchQuery) ?>&rdquo;</span>
      </div>
    </section>

    <!-- Plain-English Summary -->
    <div class="takeaway" id="takeawayBox">
      <strong>Quick Summary:</strong>
      In this selection, the shop made <strong id="sumRev">$<?= number_format($totalRevenue, 2) ?></strong> from <strong id="sumTx"><?= number_format($totalTx) ?></strong> orders
      (average <strong id="sumAvg">$<?= number_format($avgTxValue, 2) ?></strong> per order).
      The busiest hour is <strong id="sumPeak"><?= htmlspecialchars($peakHour['hour_label'] ?? 'N/A') ?></strong>,
      the top branch is <strong id="sumBranch"><?= htmlspecialchars($topBranch) ?></strong>, and the #1 category is <strong id="sumCat"><?= htmlspecialchars($topCat) ?></strong>.
    </div>

    <!-- 4 Simple KPIs -->
    <section class="kpi-grid" aria-label="Key numbers">
      <div class="kpi">
        <div class="lbl">Total Sales</div>
        <div class="val" id="kpiRev" style="color: var(--espresso);">$<?= number_format($totalRevenue, 2) ?></div>
        <div class="sub">Gross POS revenue</div>
      </div>
      <div class="kpi">
        <div class="lbl">Total Orders</div>
        <div class="val" id="kpiTx"><?= number_format($totalTx) ?></div>
        <div class="sub" id="kpiUnits"><?= number_format($totalUnits) ?> items sold</div>
      </div>
      <div class="kpi">
        <div class="lbl">Average Order</div>
        <div class="val" id="kpiAvg">$<?= number_format($avgTxValue, 2) ?></div>
        <div class="sub">Spent per receipt</div>
      </div>
      <div class="kpi">
        <div class="lbl">Busiest Hour</div>
        <div class="val" id="kpiPeak" style="color: var(--caramel);"><?= htmlspecialchars($peakHour['hour_label'] ?? 'N/A') ?></div>
        <div class="sub" id="kpiTopCat">Top category: <?= htmlspecialchars($topCat) ?></div>
      </div>
    </section>

    <!-- PAGE 1: OVERVIEW -->
    <section class="grid tab-section <?= $tab === 'overview' ? '' : 'hidden' ?>" data-section="overview">
      <div class="panel span-7">
        <div class="panel-head">
          <div>
            <div class="panel-title" id="trendTitle"><?= $selectedMonth === 'All' ? 'Are Sales Growing Month by Month?' : 'Daily Sales Trend for Selected Month' ?></div>
            <div class="panel-sub">Shows total revenue over time so managers can spot slow periods vs. peak days.</div>
          </div>
          <div class="seg-group" id="granGroup" role="group" aria-label="Timeline view">
            <button type="button" data-gran="month" class="seg-btn <?= $granularity === 'month' ? 'active' : '' ?> <?= $selectedMonth !== 'All' ? 'hidden' : '' ?>">Monthly</button>
            <button type="button" data-gran="week" class="seg-btn <?= $granularity === 'week' ? 'active' : '' ?>">Weekly</button>
            <button type="button" data-gran="day" class="seg-btn <?= $granularity === 'day' ? 'active' : '' ?>">Daily</button>
          </div>
        </div>
        <div class="chart-wrap">
          <canvas id="trendChart"></canvas>
          <div class="empty-state hidden" id="trendEmpty">No sales match the selected filters.</div>
        </div>
      </div>

      <div class="panel span-5">
        <div class="panel-title">Which Branch Earns the Most?</div>
        <div class="panel-sub">Compares total sales across all 3 coffee shop locations.</div>
        <div id="branchShareList"></div>
      </div>
    </section>

    <!-- PAGE 2: HOURS & BRANCHES -->
    <section class="grid tab-section <?= $tab === 'hours' ? '' : 'hidden' ?>" data-section="hours">
      <div class="panel span-7">
        <div class="panel-head">
          <div>
            <div class="panel-title">What Time Is the Shop Busiest?</div>
            <div class="panel-sub" id="hourSub">
              <?= $selectedDaypart === 'All'
                ? 'Orange bars show the Morning Rush (6–11 AM) so managers know when to schedule more baristas.'
                : 'Showing hourly revenue for ' . htmlspecialchars($selectedDaypart) . ' hours.' ?>
            </div>
          </div>
        </div>
        <div class="chart-wrap">
          <canvas id="hourChart"></canvas>
          <div class="empty-state hidden" id="hourEmpty">No hourly data for this selection.</div>
        </div>
      </div>

      <div class="panel span-5">
        <div class="panel-title">Weekdays vs. Weekends</div>
        <div class="panel-sub">Helps compare commuter rush (Mon–Fri) against weekend traffic (Sat–Sun).</div>
        <div class="split-cards">
          <div class="split-box">
            <div class="lbl">Weekdays (Mon–Fri)</div>
            <div class="val" id="wdRev">$<?= number_format($weekdayRev, 2) ?></div>
            <div class="panel-sub" id="wdPct"></div>
          </div>
          <div class="split-box">
            <div class="lbl">Weekends (Sat–Sun)</div>
            <div class="val" id="weRev">$<?= number_format($weekendRev, 2) ?></div>
            <div class="panel-sub" id="wePct"></div>
          </div>
        </div>
      </div>

      <div class="panel span-12">
        <div class="panel-head">
          <div>
            <div class="panel-title" id="pivotTitle"><?= $selectedStore === 'All' ? 'Monthly Sales Comparison by Branch' : 'Monthly Sales for ' . htmlspecialchars($selectedStore) ?></div>
            <div class="panel-sub" id="pivotSub"><?= $selectedStore === 'All' ? 'Side-by-side revenue table for every month and store location.' : 'Monthly revenue breakdown for the selected branch.' ?></div>
          </div>
        </div>
        <div class="table-wrap" id="pivotTableWrap"></div>
      </div>
    </section>

    <!-- PAGE 3: MENU & PRICING -->
    <section class="grid tab-section <?= $tab === 'menu' ? '' : 'hidden' ?>" data-section="menu">
      <div class="panel span-7">
        <div class="panel-head">
          <div>
            <div class="panel-title">Which Menu Categories Earn the Most?</div>
            <div class="panel-sub">Shows which product groups bring in the most revenue for inventory planning.</div>
          </div>
        </div>
        <div class="chart-wrap">
          <canvas id="catChart"></canvas>
          <div class="empty-state hidden" id="catEmpty">No category data for this selection.</div>
        </div>
      </div>

      <div class="panel span-5">
        <div class="panel-head">
          <div>
            <div class="panel-title">Which Cup Size Is Most Popular?</div>
            <div class="panel-sub">Share of units sold by cup size to guide cup &amp; lid ordering.</div>
          </div>
        </div>
        <div class="chart-wrap">
          <canvas id="sizeChart"></canvas>
          <div class="empty-state hidden" id="sizeEmpty">No cup size data for this selection.</div>
        </div>
      </div>

      <div class="panel span-12">
        <div class="panel-head">
          <div>
            <div class="panel-title">Items Sold at Multiple Prices</div>
            <div class="panel-sub">Products whose unit price varies across sizes, stores, or promotions (useful for auditing menu prices).</div>
          </div>
        </div>
        <div class="table-wrap" id="priceTableWrap"></div>
      </div>
    </section>

    <footer>
      <span>Coffee Shop Retail Sales Data Warehouse (coffee_etl_dw)</span>
      <span>Group 2 (BSIT)</span>
    </footer>
  </main>

  <script>
    const INITIAL_DATA = <?= json_encode($data, JSON_UNESCAPED_SLASHES) ?>;
    let activeTab = <?= json_encode($tab) ?>;
    let state = { ...INITIAL_DATA.state };

    const fmtUSD = (v, dec = 2) => '$' + Number(v || 0).toLocaleString(undefined, { minimumFractionDigits: dec, maximumFractionDigits: dec });
    const fmtInt = v => Number(v || 0).toLocaleString();
    const esc = s => String(s).replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));

    Chart.defaults.font.family = "'Inter', 'Segoe UI', system-ui, sans-serif";
    Chart.defaults.color = '#57534e';

    const charts = {};
    const memCache = new Map();
    const stateKey = s => [s.store, s.month, s.daypart, s.q, s.granularity].join('|');
    memCache.set(stateKey(state), INITIAL_DATA);

    function initCharts(d) {
      charts.trend = new Chart(document.getElementById('trendChart'), {
        type: 'line',
        data: {
          labels: d.timeTrend.map(r => r.period),
          datasets: [{
            label: 'Revenue ($)',
            data: d.timeTrend.map(r => Number(r.revenue)),
            borderColor: '#6c2d12',
            backgroundColor: 'rgba(194, 89, 10, 0.12)',
            fill: true, tension: 0.3, borderWidth: 2.5, pointRadius: 4, pointBackgroundColor: '#c2590a'
          }]
        },
        options: {
          responsive: true, maintainAspectRatio: false,
          animation: { duration: 240 },
          plugins: { legend: { display: false }, tooltip: { callbacks: { label: c => ' ' + fmtUSD(c.parsed.y, 0) } } },
          scales: { y: { grid: { color: '#e7e5e4' }, ticks: { callback: v => Number(v).toLocaleString() } }, x: { grid: { display: false } } }
        }
      });

      charts.hour = new Chart(document.getElementById('hourChart'), {
        type: 'bar',
        data: {
          labels: d.byHour.map(r => r.hour_label),
          datasets: [{
            label: 'Revenue ($)',
            data: d.byHour.map(r => Number(r.revenue)),
            backgroundColor: d.byHour.map(r => r.daypart === 'Morning' ? '#c2590a' : '#d6d3d1'),
            borderRadius: 5
          }]
        },
        options: {
          responsive: true, maintainAspectRatio: false,
          animation: { duration: 240 },
          plugins: { legend: { display: false }, tooltip: { callbacks: { label: c => ' ' + fmtUSD(c.parsed.y, 0) } } },
          scales: { y: { grid: { color: '#e7e5e4' } }, x: { grid: { display: false } } }
        }
      });

      charts.cat = new Chart(document.getElementById('catChart'), {
        type: 'bar',
        data: {
          labels: d.byCategory.map(r => r.product_category),
          datasets: [{
            label: 'Revenue ($)',
            data: d.byCategory.map(r => Number(r.revenue)),
            backgroundColor: '#0f766e',
            borderRadius: 5
          }]
        },
        options: {
          indexAxis: 'y', responsive: true, maintainAspectRatio: false,
          animation: { duration: 240 },
          plugins: { legend: { display: false }, tooltip: { callbacks: { label: c => ' ' + fmtUSD(c.parsed.x, 0) } } },
          scales: { x: { grid: { color: '#e7e5e4' } }, y: { grid: { display: false } } }
        }
      });

      charts.size = new Chart(document.getElementById('sizeChart'), {
        type: 'doughnut',
        data: {
          labels: d.bySize.map(r => r.product_size),
          datasets: [{
            data: d.bySize.map(r => Number(r.units)),
            backgroundColor: ['#6c2d12', '#c2590a', '#0f766e', '#d97706'],
            borderWidth: 2, borderColor: '#ffffff'
          }]
        },
        options: {
          responsive: true, maintainAspectRatio: false, cutout: '62%',
          animation: { duration: 240 },
          plugins: { legend: { position: 'bottom', labels: { boxWidth: 12 } } }
        }
      });
    }

    function renderData(d) {
      const s = d.state;
      // KPIs & Summary
      document.getElementById('sumRev').textContent = fmtUSD(d.totalRevenue);
      document.getElementById('sumTx').textContent = fmtInt(d.totalTx);
      document.getElementById('sumAvg').textContent = fmtUSD(d.avgTxValue);
      document.getElementById('sumPeak').textContent = d.peakHour ? d.peakHour.hour_label : 'N/A';
      document.getElementById('sumBranch').textContent = s.topBranch;
      document.getElementById('sumCat').textContent = s.topCat;

      document.getElementById('kpiRev').textContent = fmtUSD(d.totalRevenue);
      document.getElementById('kpiTx').textContent = fmtInt(d.totalTx);
      document.getElementById('kpiUnits').textContent = fmtInt(d.totalUnits) + ' items sold';
      document.getElementById('kpiAvg').textContent = fmtUSD(d.avgTxValue);
      document.getElementById('kpiPeak').textContent = d.peakHour ? d.peakHour.hour_label : 'N/A';
      document.getElementById('kpiTopCat').textContent = 'Top category: ' + s.topCat;

      // Branch Share bars
      const branchBox = document.getElementById('branchShareList');
      if (!d.byStore.length) {
        branchBox.innerHTML = '<p class="panel-sub" style="margin-top:16px;">No branch sales match the selected filters.</p>';
      } else {
        branchBox.innerHTML = d.byStore.map(st => {
          const share = d.totalRevenue > 0 ? ((st.revenue / d.totalRevenue) * 100).toFixed(1) : '0.0';
          return `<div class="branch-row">
            <div class="branch-meta"><strong>${esc(st.store_location)}</strong><span>${fmtUSD(st.revenue)} (${share}%)</span></div>
            <div class="branch-track"><div class="branch-fill" style="width:${share}%;"></div></div>
          </div>`;
        }).join('');
      }

      // Weekdays vs Weekends
      const wkSum = d.weekdayRev + d.weekendRev;
      document.getElementById('wdRev').textContent = fmtUSD(d.weekdayRev);
      document.getElementById('weRev').textContent = fmtUSD(d.weekendRev);
      document.getElementById('wdPct').textContent = (wkSum > 0 ? ((d.weekdayRev / wkSum) * 100).toFixed(1) : '0.0') + '% of sales';
      document.getElementById('wePct').textContent = (wkSum > 0 ? ((d.weekendRev / wkSum) * 100).toFixed(1) : '0.0') + '% of sales';

      // Trend title & granularity visibility
      document.getElementById('trendTitle').textContent = s.month === 'All' ? 'Are Sales Growing Month by Month?' : 'Daily Sales Trend for Selected Month';
      const monthGranBtn = document.querySelector('[data-gran="month"]');
      monthGranBtn.classList.toggle('hidden', s.month !== 'All');
      document.querySelectorAll('[data-gran]').forEach(b => b.classList.toggle('active', b.dataset.gran === s.granularity));

      // Hourly subtitle
      document.getElementById('hourSub').textContent = s.daypart === 'All'
        ? 'Orange bars show the Morning Rush (6–11 AM) so managers know when to schedule more baristas.'
        : 'Showing hourly revenue for ' + s.daypart + ' hours.';

      // Pivot table (hide unselected branch columns)
      document.getElementById('pivotTitle').textContent = s.store === 'All' ? 'Monthly Sales Comparison by Branch' : 'Monthly Sales for ' + s.store;
      document.getElementById('pivotSub').textContent = s.store === 'All' ? 'Side-by-side revenue table for every month and store location.' : 'Monthly revenue breakdown for the selected branch.';
      const showLM = s.store === 'All' || s.store === 'Lower Manhattan';
      const showHK = s.store === 'All' || s.store === "Hell's Kitchen";
      const showAS = s.store === 'All' || s.store === 'Astoria';
      const showTot = s.store === 'All';
      document.getElementById('pivotTableWrap').innerHTML = `<table><thead><tr><th>Month</th>${showLM ? '<th class="num">Lower Manhattan</th>' : ''}${showHK ? '<th class="num">Hell\'s Kitchen</th>' : ''}${showAS ? '<th class="num">Astoria</th>' : ''}${showTot ? '<th class="num">Total</th>' : ''}</tr></thead><tbody>` +
        d.pivotRows.map(p => `<tr><td><strong>${esc(p.month_name)}</strong></td>${showLM ? `<td class="num">${fmtUSD(p.lower_manhattan)}</td>` : ''}${showHK ? `<td class="num">${fmtUSD(p.hells_kitchen)}</td>` : ''}${showAS ? `<td class="num">${fmtUSD(p.astoria)}</td>` : ''}${showTot ? `<td class="num"><strong>${fmtUSD(p.total_revenue)}</strong></td>` : ''}</tr>`).join('') +
        `</tbody></table>`;

      // Price variants table
      document.getElementById('priceTableWrap').innerHTML = `<table><thead><tr><th>Product</th><th>Category</th><th class="num">Lowest Price</th><th class="num">Highest Price</th></tr></thead><tbody>` +
        (d.priceVariants.length
          ? d.priceVariants.map(pv => `<tr><td><strong>${esc(pv.product_detail)}</strong></td><td>${esc(pv.product_category)}</td><td class="num">${fmtUSD(pv.min_price)}</td><td class="num">${fmtUSD(pv.max_price)}</td></tr>`).join('')
          : `<tr><td colspan="4">No multi-price items match the selected filters.</td></tr>`) +
        `</tbody></table>`;

      // Smoothly update charts
      const toggleChart = (key, emptyId, hasData) => {
        document.getElementById(key + 'Chart').classList.toggle('hidden', !hasData);
        document.getElementById(emptyId).classList.toggle('hidden', hasData);
      };

      toggleChart('trend', 'trendEmpty', d.timeTrend.length > 0);
      charts.trend.data.labels = d.timeTrend.map(r => r.period);
      charts.trend.data.datasets[0].data = d.timeTrend.map(r => Number(r.revenue));
      charts.trend.update();

      toggleChart('hour', 'hourEmpty', d.byHour.length > 0);
      charts.hour.data.labels = d.byHour.map(r => r.hour_label);
      charts.hour.data.datasets[0].data = d.byHour.map(r => Number(r.revenue));
      charts.hour.data.datasets[0].backgroundColor = d.byHour.map(r => r.daypart === 'Morning' ? '#c2590a' : '#d6d3d1');
      charts.hour.update();

      toggleChart('cat', 'catEmpty', d.byCategory.length > 0);
      charts.cat.data.labels = d.byCategory.map(r => r.product_category);
      charts.cat.data.datasets[0].data = d.byCategory.map(r => Number(r.revenue));
      charts.cat.update();

      toggleChart('size', 'sizeEmpty', d.bySize.length > 0);
      charts.size.data.labels = d.bySize.map(r => r.product_size);
      charts.size.data.datasets[0].data = d.bySize.map(r => Number(r.units));
      charts.size.update();
    }

    function syncFilterPills() {
      document.querySelectorAll('[data-filter]').forEach(btn => {
        const f = btn.dataset.filter;
        btn.classList.toggle('active', String(state[f]) === String(btn.dataset.val));
      });
      const hasAny = state.store !== 'All' || state.month !== 'All' || state.daypart !== 'All' || state.q !== '';
      document.getElementById('clearFiltersBtn').classList.toggle('hidden', !hasAny);
      const badge = document.getElementById('searchBadge');
      badge.classList.toggle('hidden', state.q === '');
      if (state.q !== '') badge.innerHTML = 'Item: &ldquo;' + esc(state.q) + '&rdquo;';
    }

    function pushUrl() {
      const p = new URLSearchParams();
      if (activeTab !== 'overview') p.set('tab', activeTab);
      if (state.store !== 'All') p.set('store', state.store);
      if (state.month !== 'All') p.set('month', state.month);
      if (state.daypart !== 'All') p.set('daypart', state.daypart);
      if (state.q !== '') p.set('q', state.q);
      if ((state.month === 'All' && state.granularity !== 'month') || (state.month !== 'All' && state.granularity !== 'day')) {
        p.set('granularity', state.granularity);
      }
      const qs = p.toString();
      history.replaceState(null, '', qs ? ('?' + qs) : 'index.php');
    }

    async function applyFilters() {
      if (state.month !== 'All' && state.granularity === 'month') state.granularity = 'day';
      syncFilterPills();
      pushUrl();

      const key = stateKey(state);
      if (memCache.has(key)) {
        renderData(memCache.get(key));
        return;
      }

      const root = document.getElementById('appRoot');
      root.classList.add('is-loading');
      try {
        const p = new URLSearchParams({ ajax: '1', store: state.store, month: state.month, daypart: state.daypart, q: state.q, granularity: state.granularity });
        const res = await fetch('index.php?' + p.toString());
        const d = await res.json();
        memCache.set(key, d);
        renderData(d);
      } finally {
        root.classList.remove('is-loading');
      }
    }

    // 0ms Navbar Tab Switching
    document.querySelectorAll('[data-tab]').forEach(btn => {
      btn.addEventListener('click', () => {
        activeTab = btn.dataset.tab;
        document.querySelectorAll('[data-tab]').forEach(b => b.classList.toggle('active', b.dataset.tab === activeTab));
        document.querySelectorAll('[data-section]').forEach(sec => sec.classList.toggle('hidden', sec.dataset.section !== activeTab));
        pushUrl();
        Object.values(charts).forEach(ch => ch && ch.resize());
      });
    });

    // Smooth Filter Pills
    document.querySelectorAll('[data-filter]').forEach(btn => {
      btn.addEventListener('click', () => {
        const f = btn.dataset.filter;
        const v = btn.dataset.val;
        if (f === 'month' && v === 'All' && state.month !== 'All') state.granularity = 'month';
        state[f] = v;
        applyFilters();
      });
    });

    // Timeline Granularity Toggle
    document.querySelectorAll('[data-gran]').forEach(btn => {
      btn.addEventListener('click', () => {
        state.granularity = btn.dataset.gran;
        applyFilters();
      });
    });

    // Search Form
    document.getElementById('searchForm').addEventListener('submit', e => {
      e.preventDefault();
      state.q = document.getElementById('searchInput').value.trim();
      applyFilters();
    });

    // Clear All Filters
    document.getElementById('clearFiltersBtn').addEventListener('click', () => {
      state = { store: 'All', month: 'All', daypart: 'All', q: '', granularity: 'month', topBranch: state.topBranch, topCat: state.topCat };
      document.getElementById('searchInput').value = '';
      applyFilters();
    });

    document.getElementById('brandReset').addEventListener('click', e => {
      e.preventDefault();
      activeTab = 'overview';
      document.querySelectorAll('[data-tab]').forEach(b => b.classList.toggle('active', b.dataset.tab === 'overview'));
      document.querySelectorAll('[data-section]').forEach(sec => sec.classList.toggle('hidden', sec.dataset.section !== 'overview'));
      state = { store: 'All', month: 'All', daypart: 'All', q: '', granularity: 'month', topBranch: state.topBranch, topCat: state.topCat };
      document.getElementById('searchInput').value = '';
      applyFilters();
    });

    // Boot
    initCharts(INITIAL_DATA);
    renderData(INITIAL_DATA);
  </script>
</body>
</html>
