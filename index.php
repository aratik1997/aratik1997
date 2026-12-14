<?php
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/github.php';
require_once __DIR__ . '/includes/status.php';
require_once __DIR__ . '/includes/icons.php';

$data = load_data();

$profile = $data['profile'] ?? [];
$social = $data['social'] ?? [];
$education = $data['education'] ?? [];
$experience = $data['experience'] ?? [];
$skills = $data['skills'] ?? [];
$skillProgress = $data['skillProgress'] ?? [];
$gaming = $data['gaming'] ?? [];
$hobbies = $data['hobbies'] ?? [];
$travel = $data['travel'] ?? [];
$visited = array_values(array_filter(array_map('strtoupper', $travel['visited'] ?? [])));

// Private repos are for the admin's own reference only — never surfaced publicly.
$projects = array_values(array_filter($data['projects'] ?? [], fn ($p) => empty($p['private'])));

// Every public repo, read from GitHub itself (cached briefly); visitors'
// browsers refresh it again on load (assets/js/github-repos.js).
$githubUser = github_username($social['github'] ?? '');
$githubRepos = $githubUser ? github_public_repos($githubUser) : [];
$publicRepoUrls = array_flip(array_map(fn ($r) => strtolower(rtrim($r['url'], '/')), $githubRepos));

// The last stored health checks. Nothing is checked while the page renders;
// the browser asks status.php, which re-checks when they are a minute old.
$status = status_view(status_cached(), status_targets());
$upCount = count(array_filter($status['sites'], fn ($s) => $s['state'] === 'up'));

$startYear = (int) date('Y');
if (!empty($experience[0]['period']) && preg_match('/\d{4}/', $experience[0]['period'], $m)) {
    $startYear = (int) $m[0];
}
$yearsExperience = max(1, (int) date('Y') - $startYear);
$shippedCount = count(array_filter($projects, fn ($p) => !empty($p['website'])));

// The prompt name: the subdomain (atik.khandanilegacy.com → "atik"), or the
// second word of the name when running locally.
$hostLabel = strtolower(explode('.', $_SERVER['HTTP_HOST'] ?? '')[0] ?? '');
if ($hostLabel === '' || $hostLabel === 'www' || $hostLabel === 'localhost' || ctype_digit($hostLabel) || !str_contains($_SERVER['HTTP_HOST'] ?? '', '.')) {
    $hostLabel = explode(' ', trim($profile['name'] ?? ''))[1] ?? ($profile['name'] ?? '');
}
$handle = strtolower(preg_replace('/[^a-z0-9]/i', '', $hostLabel)) ?: 'dev';

// --- Career pipeline: education and work as stages, oldest first. ---
$stages = [];
foreach ($education as $edu) {
    $period = (string) ($edu['period'] ?? '');
    preg_match('/\d{4}/', $period, $ym);
    $running = stripos($period, 'present') !== false;
    $log = ['enrolled at ' . ($edu['school'] ?? '')];
    if (!empty($edu['grade'])) {
        $log[] = 'result: ' . $edu['grade'];
    }
    $log[] = $running ? 'status: in progress' : 'status: completed';
    $stages[] = [
        'kind' => 'study', 'title' => $edu['degree'] ?? '', 'org' => $edu['school'] ?? '',
        'url' => $edu['url'] ?? '', 'period' => $period, 'year' => (int) ($ym[0] ?? 0),
        'running' => $running, 'log' => $log,
    ];
}
foreach ($experience as $job) {
    $period = (string) ($job['period'] ?? '');
    preg_match('/\d{4}/', $period, $ym);
    $stages[] = [
        'kind' => 'work', 'title' => $job['role'] ?? '', 'org' => $job['company'] ?? '',
        'url' => '', 'period' => $period, 'year' => (int) ($ym[0] ?? 0),
        'running' => stripos($period, 'present') !== false, 'log' => $job['bullets'] ?? [],
    ];
}
usort($stages, fn ($a, $b) => [$a['year'], $a['kind'] === 'work'] <=> [$b['year'], $b['kind'] === 'work']);
// Open on the most recent stage that is still running, else the last one.
$activeStage = count($stages) - 1;
foreach ($stages as $i => $s) {
    if ($s['running']) {
        $activeStage = $i;
    }
}

// --- Service map geometry: you in the middle, core skills around you,
//     each measured skill wired to the core skill nearest it. ---
$W = 900; $H = 540; $cx = 450; $cy = 270;
$inner = [];
$nIn = max(1, count($skills));
foreach (array_values($skills) as $i => $label) {
    $a = deg2rad(-90 + $i * 360 / $nIn);
    $inner[] = ['label' => $label, 'a' => $a, 'x' => $cx + 165 * cos($a), 'y' => $cy + 110 * sin($a)];
}
$outer = [];
$nOut = max(1, count($skillProgress));
foreach (array_values($skillProgress) as $j => $sp) {
    $a = deg2rad(-90 + ($j + 0.5) * 360 / $nOut);
    $nearest = 0; $best = INF;
    foreach ($inner as $i => $in) {
        $d = abs(atan2(sin($a - $in['a']), cos($a - $in['a'])));
        if ($d < $best) { $best = $d; $nearest = $i; }
    }
    $outer[] = [
        'label' => $sp['label'] ?? '', 'pct' => max(0, min(100, (int) ($sp['percent'] ?? 0))),
        'x' => $cx + 330 * cos($a), 'y' => $cy + 212 * sin($a), 'hub' => $nearest,
    ];
}

// --- Contact channels. ---
$whatsappDigits = preg_replace('/\D/', '', $social['whatsapp'] ?? '');
$channels = array_values(array_filter([
    ['key' => 'github', 'label' => 'GitHub', 'url' => $social['github'] ?? ''],
    ['key' => 'linkedin', 'label' => 'LinkedIn', 'url' => $social['linkedin'] ?? ''],
    ['key' => 'whatsapp', 'label' => 'WhatsApp', 'url' => $whatsappDigits ? 'https://wa.me/' . $whatsappDigits : ''],
    ['key' => 'facebook', 'label' => 'Facebook', 'url' => $social['facebook'] ?? ''],
    ['key' => 'instagram', 'label' => 'Instagram', 'url' => $social['instagram'] ?? ''],
    ['key' => 'x', 'label' => 'X', 'url' => $social['x'] ?? ''],
    ['key' => 'threads', 'label' => 'Threads', 'url' => $social['threads'] ?? ''],
], fn ($c) => $c['url'] !== ''));

$categoryLabels = ['games' => 'Games', 'client' => 'Client work', 'college' => 'College', 'other' => 'Other'];
$categories = array_values(array_unique(array_map(fn ($p) => ($p['category'] ?? '') ?: 'other', $projects)));

// What the browser needs: the boot log's numbers and the command palette.
$ops = [
    'handle' => $handle,
    'counts' => ['repos' => count($githubRepos), 'sites' => count($status['sites']), 'regions' => count($visited), 'stages' => count($stages)],
    'email' => $profile['email'] ?? '',
    'phone' => $profile['phone'] ?? '',
    'visited' => $visited,
    'projects' => array_values(array_map(fn ($p) => [
        'name' => $p['name'] ?? '',
        'url' => ($p['website'] ?? '') ?: ($p['url'] ?? ''),
        'live' => !empty($p['website']),
    ], $projects)),
    'channels' => array_map(fn ($c) => ['label' => $c['label'], 'url' => $c['url']], $channels),
    'typed' => array_values(array_unique(array_filter(array_merge(
        [$profile['title'] ?? ''],
        array_map(fn ($x) => trim(($x['role'] ?? '') . ' @ ' . ($x['company'] ?? ''), ' @'), $experience)
    )))),
];

$nav = [
    ['status', 'Status'], ['deployments', 'Deployments'], ['pipeline', 'Pipeline'],
    ['topology', 'Stack'], ['repos', 'Repos'], ['regions', 'Regions'], ['contact', 'Contact'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= e($profile['name'] ?? 'Portfolio') ?> — <?= e(implode(' · ', $skills) ?: ($profile['title'] ?? '')) ?></title>
<meta name="description" content="<?= e($profile['about'] ?? '') ?>">
<meta name="theme-color" content="#070B10">
<link rel="icon" type="image/svg+xml" href="assets/img/favicon.svg">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500;700&family=Space+Grotesk:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/jsvectormap@1.5.3/dist/css/jsvectormap.min.css">
<link rel="stylesheet" href="<?= e(asset('assets/css/ops.css')) ?>">
<script>document.documentElement.classList.add('js');</script>
</head>
<body>

<a class="skip" href="#main">Skip to content</a>

<!-- =============== TOP BAR =============== -->
<header class="topbar">
  <a href="#top" class="brand" aria-label="Back to top">
    <span class="brand-dot" aria-hidden="true"></span><?= e($handle) ?>@prod
  </a>
  <nav class="topnav" aria-label="Sections">
    <?php foreach ($nav as [$id, $label]): ?>
    <a href="#<?= $id ?>" data-spy="<?= $id ?>"><?= $label ?></a>
    <?php endforeach; ?>
  </nav>
  <div class="topbar-right">
    <span class="clock" title="Local time in Dhaka"><span id="clock">--:--:--</span> <span class="dim">DHK</span></span>
    <button type="button" class="kbd-btn" data-palette-open aria-haspopup="dialog">
      <span aria-hidden="true">⌕</span> <span class="kbd-hint">Command</span> <kbd data-mod>Ctrl</kbd><kbd>K</kbd>
    </button>
  </div>
</header>

<main id="main">

<!-- =============== HERO =============== -->
<section id="top" class="hero">
  <div class="wrap hero-grid">
    <div class="hero-copy">
      <p class="prompt"><span class="ok">●</span> <?= e($handle) ?>@prod:~$ <span class="dim">whoami</span></p>
      <h1 class="hero-name"><?= e($profile['name'] ?? '') ?></h1>
      <p class="hero-role"><span id="typed"><?= e($ops['typed'][0] ?? '') ?></span><span class="caret" aria-hidden="true"></span></p>
      <p class="hero-about"><?= e($profile['about'] ?? '') ?></p>

      <ul class="services" aria-label="Core skills">
        <?php foreach ($skills as $s): ?>
        <li><span class="svc-dot" aria-hidden="true"></span><?= e($s) ?></li>
        <?php endforeach; ?>
      </ul>

      <div class="hero-actions">
        <a class="btn btn-primary" href="#deployments">View deployments</a>
        <a class="btn" href="resume.php">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3v12m0 0l-4-4m4 4l4-4M4 17v2a2 2 0 002 2h12a2 2 0 002-2v-2"/></svg>
          Résumé (PDF)
        </a>
        <button type="button" class="btn btn-ghost" data-palette-open><kbd data-mod>Ctrl</kbd><kbd>K</kbd> Jump anywhere</button>
      </div>
    </div>

    <figure class="operator">
      <div class="radar" aria-hidden="true"><span class="sweep"></span><span class="ring r1"></span><span class="ring r2"></span><span class="ring r3"></span></div>
      <img src="<?= e($profile['photo'] ?? 'assets/img/placeholder-avatar.svg') ?>" alt="<?= e($profile['name'] ?? '') ?>" width="260" height="260">
      <figcaption>
        <span class="tag"><span class="ok">●</span> on call</span>
        <span class="tag">Dhaka · UTC+6</span>
      </figcaption>
    </figure>
  </div>

  <div class="wrap">
    <dl class="kpis">
      <div class="kpi"><dt>Years in production</dt><dd data-count="<?= $yearsExperience ?>"><?= $yearsExperience ?>+</dd></div>
      <div class="kpi"><dt>Live websites</dt><dd data-count="<?= $shippedCount ?>"><?= $shippedCount ?></dd></div>
      <div class="kpi"><dt>Public repositories</dt><dd id="kpi-repos" data-count="<?= count($githubRepos) ?>"><?= count($githubRepos) ?: '—' ?></dd></div>
      <div class="kpi"><dt>Regions visited</dt><dd data-count="<?= count($visited) ?>"><?= count($visited) ?></dd></div>
    </dl>
  </div>
</section>

<!-- =============== /status — live health of shipped sites =============== -->
<section id="status" class="sec">
  <div class="wrap">
    <header class="sec-head">
      <p class="sec-path">~/status <span class="dim">--live</span></p>
      <h2>Production, right now</h2>
      <p class="sec-sub">Every site I've shipped, health-checked from this server while you read this. Real requests, real response times.</p>
    </header>

    <div class="panel status-board" id="status-board">
      <div class="panel-bar">
        <span class="summary" id="status-summary">
          <?php if ($status['checked_at']): ?>
          <span class="pill <?= $upCount === count($status['sites']) ? 'pill-ok' : 'pill-warn' ?>"><?= $upCount ?>/<?= count($status['sites']) ?> operational</span>
          <?php else: ?>
          <span class="pill">checking…</span>
          <?php endif; ?>
        </span>
        <span class="dim mono">last check <span id="status-age" data-ts="<?= (int) $status['checked_at'] ?>"><?= $status['checked_at'] ? '…' : 'pending' ?></span> · refreshes every 30s</span>
      </div>
      <div class="status-head mono" aria-hidden="true">
        <span>Service</span><span>State</span><span>HTTP</span><span>Response</span><span>Trend</span><span>Uptime</span>
      </div>
      <ul class="status-rows" id="status-rows">
        <?php foreach ($status['sites'] as $s): ?>
        <li class="status-row state-<?= e($s['state']) ?>" data-site="<?= e($s['name']) ?>">
          <a class="svc" href="<?= e($s['url']) ?>" target="_blank" rel="noopener">
            <img src="favicon.php?site=<?= rawurlencode($s['name']) ?>" alt="" width="22" height="22" loading="lazy">
            <span><strong><?= e($s['name']) ?></strong><span class="host"><?= e($s['host']) ?></span></span>
          </a>
          <span class="state" data-k="state"><span class="led" aria-hidden="true"></span><span data-k="label"><?= e($s['state']) ?></span></span>
          <span class="mono" data-k="code"><?= $s['code'] ?? '—' ?></span>
          <span class="mono" data-k="ms"><?= $s['ms'] !== null ? $s['ms'] . ' ms' : '—' ?></span>
          <span class="trend" data-k="trend" data-points="<?= e(implode(',', $s['trend'])) ?>"></span>
          <span class="mono" data-k="uptime"><?= $s['uptime'] !== null ? $s['uptime'] . '%' : '—' ?></span>
        </li>
        <?php endforeach; ?>
      </ul>
      <p class="panel-foot dim">Uptime and trend cover the last <?= STATUS_HISTORY ?> checks. A check runs at most once a minute, whenever someone has this page open.</p>
    </div>
  </div>
</section>

<!-- =============== /deployments — projects =============== -->
<section id="deployments" class="sec">
  <div class="wrap">
    <header class="sec-head">
      <p class="sec-path">~/deployments</p>
      <h2>Deployments</h2>
      <p class="sec-sub">Projects in production: multiplayer games people actually play, and sites clients actually run their business on.</p>
    </header>

    <div class="tabs" role="tablist" aria-label="Filter deployments">
      <button type="button" role="tab" class="tab is-on" aria-selected="true" data-filter="all">all <span class="dim"><?= count($projects) ?></span></button>
      <?php foreach ($categories as $cat):
        $n = count(array_filter($projects, fn ($p) => (($p['category'] ?? '') ?: 'other') === $cat)); ?>
      <button type="button" role="tab" class="tab" aria-selected="false" data-filter="<?= e($cat) ?>"><?= e(strtolower($categoryLabels[$cat] ?? $cat)) ?> <span class="dim"><?= $n ?></span></button>
      <?php endforeach; ?>
    </div>

    <div class="deploys" id="deploys">
      <?php foreach ($projects as $i => $p):
        $cat = ($p['category'] ?? '') ?: 'other';
        $live = $p['website'] ?? '';
        $source = $p['url'] ?? '';
        $sourcePublic = $source !== '' && isset($publicRepoUrls[strtolower(rtrim($source, '/'))]);
        $primary = $live ?: $source;
      ?>
      <article class="deploy" data-cat="<?= e($cat) ?>">
        <a class="shot" href="<?= e($primary) ?>" target="_blank" rel="noopener" tabindex="-1" aria-hidden="true">
          <?php if (!empty($p['image'])): ?>
          <img src="<?= e($p['image']) ?>" alt="" loading="lazy">
          <?php else: ?>
          <span class="shot-empty" style="--c: <?= e(lang_color($p['language'] ?? '')) ?>"><?= e($p['name'] ?? '') ?></span>
          <?php endif; ?>
          <span class="env"><?= $live ? 'prod' : 'repo' ?> · <?= e(strtolower($categoryLabels[$cat] ?? $cat)) ?></span>
        </a>
        <div class="deploy-body">
          <h3>
            <?php if ($live): ?><img class="fav" src="favicon.php?site=<?= rawurlencode($p['name'] ?? '') ?>" alt="" width="20" height="20" loading="lazy"><?php endif; ?>
            <?= e($p['name'] ?? '') ?>
          </h3>
          <p><?= !empty($p['description']) ? e($p['description']) : '<span class="dim">No description yet.</span>' ?></p>
          <div class="deploy-foot">
            <?php if (!empty($p['language'])): ?>
            <span class="lang"><span class="lang-dot" style="background: <?= e(lang_color($p['language'])) ?>"></span><?= e($p['language']) ?></span>
            <?php endif; ?>
            <span class="links">
              <?php if ($sourcePublic): ?><a href="<?= e($source) ?>" target="_blank" rel="noopener">source ↗</a><?php endif; ?>
              <?php if ($live): ?><a class="go" href="<?= e($live) ?>" target="_blank" rel="noopener">live ↗</a>
              <?php elseif (!$sourcePublic && $source): ?><a class="go" href="<?= e($source) ?>" target="_blank" rel="noopener">open ↗</a><?php endif; ?>
            </span>
          </div>
        </div>
      </article>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<!-- =============== /pipeline — education + experience =============== -->
<section id="pipeline" class="sec">
  <div class="wrap">
    <header class="sec-head">
      <p class="sec-path">~/pipeline <span class="dim">--career</span></p>
      <h2>Career pipeline</h2>
      <p class="sec-sub">Every stage that got me here, oldest first. Pick a stage to read its log.</p>
    </header>

    <div class="panel">
      <ol class="stages" role="tablist" aria-label="Career stages">
        <?php foreach ($stages as $i => $s): ?>
        <li>
          <button type="button" role="tab" id="stage-<?= $i ?>" class="stage<?= $s['running'] ? ' is-running' : '' ?><?= $i === $activeStage ? ' is-on' : '' ?>"
                  aria-selected="<?= $i === $activeStage ? 'true' : 'false' ?>" aria-controls="log-<?= $i ?>" data-stage="<?= $i ?>">
            <span class="stage-node" aria-hidden="true"><?= $s['running'] ? '' : '✓' ?></span>
            <span class="stage-kind"><?= $s['kind'] === 'work' ? 'deploy' : 'build' ?> · <?= e($s['period']) ?></span>
            <span class="stage-title"><?= e($s['title']) ?></span>
            <span class="stage-org"><?= e($s['org']) ?></span>
          </button>
        </li>
        <?php endforeach; ?>
      </ol>

      <?php foreach ($stages as $i => $s): ?>
      <div class="log" id="log-<?= $i ?>" role="tabpanel" aria-labelledby="stage-<?= $i ?>"<?= $i === $activeStage ? '' : ' hidden' ?>>
        <p class="log-line head"><span class="ts">[<?= e($s['year'] ?: '----') ?>]</span> ▶ stage: <?= e($s['title']) ?><?= $s['org'] ? ' @ ' . e($s['org']) : '' ?>
          <?php if ($s['url']): ?> <a href="<?= e($s['url']) ?>" target="_blank" rel="noopener">↗</a><?php endif; ?></p>
        <?php foreach ($s['log'] as $line): ?>
        <p class="log-line"><span class="ts">[<?= e($s['year'] ?: '----') ?>]</span> <span class="ok">✓</span> <?= e($line) ?></p>
        <?php endforeach; ?>
        <p class="log-line <?= $s['running'] ? 'warn' : 'ok' ?>"><span class="ts">[<?= $s['running'] ? 'now ' : e($s['year'] ?: '----') ?>]</span> <?= $s['running'] ? '● running — still in this stage' : '■ stage passed' ?></p>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<!-- =============== /topology — skills =============== -->
<section id="topology" class="sec">
  <div class="wrap">
    <header class="sec-head">
      <p class="sec-path">~/topology</p>
      <h2>Service map</h2>
      <p class="sec-sub">What I work with, wired to the core skill it serves. The ring on each node is how strong I am in it.</p>
    </header>

    <div class="topo">
      <div class="panel topo-map">
        <svg viewBox="0 0 <?= $W ?> <?= $H ?>" role="img" aria-label="Skill map: core skills around me, with each measured skill linked to the core skill it belongs to">
          <defs>
            <radialGradient id="hubGlow"><stop offset="0" stop-color="#3DDC97" stop-opacity=".35"/><stop offset="1" stop-color="#3DDC97" stop-opacity="0"/></radialGradient>
          </defs>
          <circle cx="<?= $cx ?>" cy="<?= $cy ?>" r="120" fill="url(#hubGlow)"/>
          <ellipse class="orbit" cx="<?= $cx ?>" cy="<?= $cy ?>" rx="165" ry="110"/>
          <ellipse class="orbit" cx="<?= $cx ?>" cy="<?= $cy ?>" rx="330" ry="212"/>

          <?php foreach ($inner as $i => $n): ?>
          <path id="edge-c<?= $i ?>" class="edge" data-hub="<?= $i ?>" d="M<?= round($cx, 1) ?> <?= round($cy, 1) ?> L<?= round($n['x'], 1) ?> <?= round($n['y'], 1) ?>"/>
          <?php endforeach; ?>
          <?php foreach ($outer as $j => $n): $h = $inner[$n['hub']] ?? null; if (!$h) continue; ?>
          <path id="edge-o<?= $j ?>" class="edge" data-hub="<?= $n['hub'] ?>" data-leaf="<?= $j ?>" d="M<?= round($h['x'], 1) ?> <?= round($h['y'], 1) ?> L<?= round($n['x'], 1) ?> <?= round($n['y'], 1) ?>"/>
          <?php endforeach; ?>

          <g class="packets" aria-hidden="true">
            <?php foreach ($inner as $i => $n): ?>
            <circle r="3" class="packet"><animateMotion dur="<?= 2.2 + $i * 0.35 ?>s" begin="-<?= $i * 0.6 ?>s" repeatCount="indefinite"><mpath href="#edge-c<?= $i ?>"/></animateMotion></circle>
            <?php endforeach; ?>
            <?php foreach ($outer as $j => $n): ?>
            <circle r="2.5" class="packet alt"><animateMotion dur="<?= 2.6 + ($j % 4) * 0.4 ?>s" begin="-<?= $j * 0.45 ?>s" repeatCount="indefinite"><mpath href="#edge-o<?= $j ?>"/></animateMotion></circle>
            <?php endforeach; ?>
          </g>

          <g class="node hub-core">
            <circle cx="<?= $cx ?>" cy="<?= $cy ?>" r="44"/>
            <text x="<?= $cx ?>" y="<?= $cy - 4 ?>"><?= e($handle) ?></text>
            <text x="<?= $cx ?>" y="<?= $cy + 14 ?>" class="sub">core</text>
          </g>

          <?php foreach ($inner as $i => $n): ?>
          <g class="node hub" data-hub="<?= $i ?>" tabindex="0">
            <rect x="<?= round($n['x'] - 64, 1) ?>" y="<?= round($n['y'] - 17, 1) ?>" width="128" height="34" rx="17"/>
            <text x="<?= round($n['x'], 1) ?>" y="<?= round($n['y'] + 4.5, 1) ?>"><?= e($n['label']) ?></text>
          </g>
          <?php endforeach; ?>

          <?php foreach ($outer as $j => $n):
            $x = round($n['x'] - 100, 1); $y = round($n['y'] - 21, 1);
            $circ = 2 * M_PI * 11; ?>
          <g class="node leaf" data-hub="<?= $n['hub'] ?>" data-leaf="<?= $j ?>" tabindex="0">
            <rect x="<?= $x ?>" y="<?= $y ?>" width="200" height="42" rx="8"/>
            <circle class="ring-bg" cx="<?= $x + 22 ?>" cy="<?= $y + 21 ?>" r="11"/>
            <circle class="ring" cx="<?= $x + 22 ?>" cy="<?= $y + 21 ?>" r="11"
                    stroke-dasharray="<?= round($circ * $n['pct'] / 100, 2) ?> <?= round($circ, 2) ?>"
                    transform="rotate(-90 <?= $x + 22 ?> <?= $y + 21 ?>)"/>
            <text class="leaf-label" x="<?= $x + 41 ?>" y="<?= $y + 18 ?>"><?= e($n['label']) ?></text>
            <text class="leaf-pct" x="<?= $x + 41 ?>" y="<?= $y + 33 ?>"><?= $n['pct'] ?>% health</text>
          </g>
          <?php endforeach; ?>
        </svg>
      </div>

      <div class="panel topo-list">
        <p class="panel-title mono">service health</p>
        <ul>
          <?php foreach ($outer as $j => $n): ?>
          <li data-leaf="<?= $j ?>" data-hub="<?= $n['hub'] ?>">
            <span class="name"><?= e($n['label']) ?></span>
            <span class="via dim">via <?= e($inner[$n['hub']]['label'] ?? '') ?></span>
            <span class="bar" aria-hidden="true"><span style="width: <?= $n['pct'] ?>%"></span></span>
            <span class="mono pct"><?= $n['pct'] ?>%</span>
          </li>
          <?php endforeach; ?>
        </ul>
      </div>
    </div>
  </div>
</section>

<!-- =============== /repos — live from GitHub =============== -->
<?php if ($githubUser): ?>
<section id="repos" class="sec">
  <div class="wrap">
    <header class="sec-head">
      <p class="sec-path">~/repos <span class="dim">--source=github --live</span></p>
      <h2>Repositories <span class="dim">(<span id="github-repo-count"><?= count($githubRepos) ?></span>)</span></h2>
      <p class="sec-sub">Every public repository, pulled from GitHub each time this page opens, most recently pushed first. Hover to pause.</p>
    </header>
  </div>
  <div id="github-repos" data-user="<?= e($githubUser) ?>"<?= empty($githubRepos) ? ' hidden' : '' ?>>
    <div class="repo-marquee" style="--repo-duration: <?= max(30, count($githubRepos) * 5) ?>s">
      <div class="repo-track" id="github-repo-track">
        <?php foreach ([false, true] as $isCopy): ?>
        <?php foreach ($githubRepos as $repo): ?>
        <a href="<?= e($repo['url']) ?>" target="_blank" rel="noopener" class="repo-card" data-pushed="<?= e($repo['pushed_at']) ?>"<?= $isCopy ? ' aria-hidden="true" tabindex="-1"' : '' ?>>
          <span class="repo-name"><?= e($repo['name']) ?></span>
          <span class="repo-desc"><?= $repo['description'] !== '' ? e($repo['description']) : '<span class="dim">No description yet.</span>' ?></span>
          <span class="repo-meta">
            <?php if ($repo['language'] !== ''): ?>
            <span class="lang"><span class="lang-dot" style="background: <?= e(lang_color($repo['language'])) ?>"></span><?= e($repo['language']) ?></span>
            <?php endif; ?>
            <?php if ($repo['stars'] > 0): ?><span>★ <?= $repo['stars'] ?></span><?php endif; ?>
            <span class="repo-time">pushed <?= e(time_ago($repo['pushed_at'])) ?></span>
          </span>
        </a>
        <?php endforeach; ?>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
  <div class="wrap">
    <a class="more" href="<?= e($social['github'] ?? '#') ?>" target="_blank" rel="noopener">all repositories on GitHub ↗</a>
  </div>
</section>
<?php endif; ?>

<!-- =============== /regions — travel =============== -->
<section id="regions" class="sec">
  <div class="wrap">
    <header class="sec-head">
      <p class="sec-path">~/regions</p>
      <h2>Regions online</h2>
      <p class="sec-sub"><?= e($travel['intro'] ?? '') ?></p>
    </header>
    <div class="regions">
      <div class="panel map-panel"><div id="region-map" role="img" aria-label="World map of the countries I have visited"></div></div>
      <div class="panel region-list">
        <p class="panel-title mono"><?= count($visited) ?> regions · home first</p>
        <ul>
          <?php foreach ($visited as $i => $code): ?>
          <li><span class="led" aria-hidden="true"></span><span class="country" data-code="<?= e($code) ?>"><?= e($code) ?></span><span class="mono dim"><?= $i === 0 ? 'home' : 'visited' ?></span></li>
          <?php endforeach; ?>
        </ul>
      </div>
    </div>
  </div>
</section>

<!-- =============== /off-duty — gaming + hobbies =============== -->
<section id="off-duty" class="sec">
  <div class="wrap">
    <header class="sec-head">
      <p class="sec-path">~/off-duty <span class="dim">$ top</span></p>
      <h2>Off-duty processes</h2>
      <p class="sec-sub"><?= e($gaming['intro'] ?? '') ?></p>
    </header>
    <div class="offduty">
      <div class="panel">
        <p class="panel-title mono">games · <?= count($gaming['games'] ?? []) ?> processes</p>
        <table class="proc">
          <thead><tr><th>PID</th><th>Process</th></tr></thead>
          <tbody>
            <?php foreach (($gaming['games'] ?? []) as $i => $game):
              $local = local_game_icon($game);
              $icon = $local ?? brand_icon_url($game); ?>
            <tr>
              <td class="mono dim"><?= 1997 + $i ?></td>
              <td><span class="proc-name">
                <?php if ($icon): ?><img src="<?= e($icon) ?>" alt="" width="16" height="16"><?php else: ?><span class="proc-icon" aria-hidden="true">▸</span><?php endif; ?>
                <?= e($game) ?></span></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="offduty-side">
        <div class="panel">
          <p class="panel-title mono">sessions</p>
          <ul class="sessions">
            <?php foreach (($gaming['platforms'] ?? []) as $pf):
              $inl = inline_brand_icon($pf['name'] ?? '');
              $pic = $inl ? null : brand_icon_url($pf['name'] ?? ''); ?>
            <li>
              <span class="pf">
                <?php if ($inl): ?><svg width="16" height="16" viewBox="<?= e($inl['viewBox']) ?>" fill="currentColor" aria-hidden="true"><?= $inl['path'] ?></svg>
                <?php elseif ($pic): ?><img src="<?= e($pic) ?>" alt="" width="16" height="16"><?php endif; ?>
                <?= e($pf['name'] ?? '') ?>
              </span>
              <?php if (!empty($pf['tag'])): ?>
              <button type="button" class="copy mono" data-copy="<?= e($pf['tag']) ?>" title="Copy gamer tag"><?= e($pf['tag']) ?></button>
              <?php endif; ?>
            </li>
            <?php endforeach; ?>
          </ul>
        </div>
        <div class="panel">
          <p class="panel-title mono">background services</p>
          <ul class="daemons">
            <?php foreach ($hobbies as $h): ?>
            <li><span class="led" aria-hidden="true"></span><?= e($h) ?></li>
            <?php endforeach; ?>
          </ul>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- =============== /contact =============== -->
<section id="contact" class="sec">
  <div class="wrap">
    <div class="panel ticket">
      <div class="ticket-copy">
        <p class="sec-path">~/contact <span class="dim">$ open-ticket</span></p>
        <h2>Have something to build or fix?</h2>
        <p class="sec-sub">Open a ticket on any channel. I read all of them.</p>
        <div class="ticket-actions">
          <?php if (!empty($profile['email'])): ?>
          <a class="btn btn-primary" href="mailto:<?= e($profile['email']) ?>">Email me</a>
          <button type="button" class="btn copy" data-copy="<?= e($profile['email']) ?>"><?= e($profile['email']) ?></button>
          <?php endif; ?>
          <?php if (!empty($profile['phone'])): ?>
          <a class="btn btn-ghost" href="tel:<?= e(preg_replace('/[^\d+]/', '', $profile['phone'])) ?>"><?= e($profile['phone']) ?></a>
          <?php endif; ?>
        </div>
      </div>
      <ul class="channels">
        <?php foreach ($channels as $c): $icon = $socialIcons[$c['key']] ?? null; ?>
        <li>
          <a href="<?= e($c['url']) ?>" target="_blank" rel="noopener">
            <?php if ($icon): ?><svg width="18" height="18" viewBox="<?= e($icon['viewBox']) ?>" fill="currentColor" aria-hidden="true"><?= $icon['path'] ?></svg><?php endif; ?>
            <span><?= e($c['label']) ?></span>
          </a>
        </li>
        <?php endforeach; ?>
      </ul>
      <?php if (!empty($social['wechat'])): ?>
      <p class="dim small">Also on WeChat: <?= e($social['wechat']) ?> (search this ID in the app).</p>
      <?php endif; ?>
    </div>
  </div>
</section>

</main>

<footer class="foot">
  <div class="wrap foot-inner mono">
    <span>© <?= date('Y') ?> <?= e($profile['name'] ?? '') ?></span>
    <span class="dim">served from Dhaka · press <kbd data-mod>Ctrl</kbd><kbd>K</kbd> to jump anywhere</span>
  </div>
</footer>

<!-- Command palette -->
<div class="palette" id="palette" role="dialog" aria-modal="true" aria-label="Command palette" hidden>
  <div class="palette-box">
    <div class="palette-input">
      <span aria-hidden="true">›</span>
      <input type="text" id="palette-q" placeholder="Jump to a section, open a project, copy my email…" autocomplete="off" spellcheck="false"
             role="combobox" aria-expanded="true" aria-controls="palette-list" aria-autocomplete="list">
      <kbd>Esc</kbd>
    </div>
    <ul id="palette-list" role="listbox" aria-label="Commands"></ul>
    <p class="palette-foot mono dim">↑↓ move · Enter run · Esc close</p>
  </div>
</div>

<div class="toast" id="toast" role="status" aria-live="polite"></div>

<script>window.OPS = <?= json_encode($ops, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>; window.LANG_COLORS = <?= json_encode(LANG_COLORS) ?>;</script>
<script src="https://cdn.jsdelivr.net/npm/jsvectormap@1.5.3/dist/js/jsvectormap.min.js" defer></script>
<script src="https://cdn.jsdelivr.net/npm/jsvectormap@1.5.3/dist/maps/world.js" defer></script>
<script src="<?= e(asset('assets/js/ops.js')) ?>" defer></script>
<script src="<?= e(asset('assets/js/github-repos.js')) ?>" defer></script>
</body>
</html>
