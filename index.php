<?php
declare(strict_types=1);

/**
 * Buffon'un Kibrit Deneyi — Canlı Sayısal Simülasyon Arayüzü
 */

$realPiStr = '3.1415926535897932384626433832795028841971693993751058209749445923078164062862089986280348253421170679';
$dataDir = __DIR__ . '/data';
$stateFile = $dataDir . '/state.json';
$configFile = __DIR__ . '/config.json';
$appConfig = [
    'allow_external_gpu_contributions' => true,
    'default_language' => 'auto',
];
if (is_readable($configFile)) {
    $cfgParsed = json_decode((string) @file_get_contents($configFile), true);
    if (is_array($cfgParsed)) {
        $appConfig = array_merge($appConfig, $cfgParsed);
    }
}
$allowExternalGpu = (bool) $appConfig['allow_external_gpu_contributions'];
$secureDir = '/tmp/kibritdeneyi_secure';
$secretFile = $secureDir . '/.hmac_secret';

if (!is_dir($secureDir)) {
    @mkdir($secureDir, 0o770, true);
    @chmod($secureDir, 0o770);
}

// Dışarıdan doğrudan API müdahalesini engellemek için IP'ye bağlı HMAC oturum belirteci
$hmacSecret = '';
if (is_readable($secretFile)) {
    $hmacSecret = trim((string) @file_get_contents($secretFile));
}
if (strlen($hmacSecret) < 32) {
    $hmacSecret = bin2hex(random_bytes(32));
    @file_put_contents($secretFile, $hmacSecret . "\n", LOCK_EX);
    @chmod($secretFile, 0o660);
}
$pageTs = (string) time();
$pageNonce = bin2hex(random_bytes(12));
$clientIp = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
$pageSig = hash_hmac('sha256', "page|$pageTs|$pageNonce|$clientIp", $hmacSecret);
$pageClientToken = "$pageTs.$pageNonce.$pageSig";

$initialData = null;
$isAlive = false;
if (is_readable($stateFile)) {
    $raw = @file_get_contents($stateFile);
    if ($raw !== false && $raw !== '') {
        $parsed = json_decode($raw, true);
        if (is_array($parsed)) {
            $age = microtime(true) - (float) ($parsed['engine']['updated_at'] ?? 0.0);
            $isAlive = (($parsed['engine']['status'] ?? '') === 'running') && ($age < 5.0);
            $initialData = $parsed;
        }
    }
}

$initN = (int) ($initialData['stats']['total_throws'] ?? 0);
$initK = (int) ($initialData['stats']['crossing_hits'] ?? 0);
$initPi = (float) ($initialData['stats']['pi_estimate'] ?? 0.0);
$initErr = (float) ($initialData['stats']['pi_error'] ?? 0.0);
$initSpeed = (float) ($initialData['engine']['throws_per_sec'] ?? 0.0);
$initPid = (int) ($initialData['engine']['pid'] ?? 0);

function fmtTrInt(int $n): string
{
    return number_format($n, 0, ',', '.');
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Buffon'un Kibrit Deneyi — Canlı Sayısal Simülasyon</title>
<script>
try {
    var pref = localStorage.getItem('kibrit_theme') || 'system';
    var dark = pref === 'dark' || (pref === 'system' && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);
    if (dark) document.documentElement.setAttribute('data-theme', 'dark');
} catch (_e) {}
</script>
<style>
:root {
    --paper: #faf8f4;
    --surface: #ffffff;
    --surface-subtle: #f4f1ea;
    --canvas-bg: #fcfbf8;
    --ink: #1a1a1a;
    --ink-inv: #ffffff;
    --ink-secondary: #4a4a4a;
    --ink-muted: #737373;
    --rule: #dcd7cc;
    --rule-soft: #ece8df;
    --rule-strong: #bdb6a7;
    --rule-dash: #c8c2b4;
    --progress-track: #e4dfd5;
    --primary-hover: #333333;
    --danger-bg: #fdf6f6;
    --danger-bg-hover: #faeaea;
    --danger-border: #d4a3a3;
    --ok-bg: #f2f9f4;
    --ok-border: #a7d7b6;
    --tooltip-bg: rgba(26, 26, 26, 0.96);
    --tooltip-fg: #ffffff;
    --popover-bg: #1e1e1c;
    --popover-fg: #f5f2eb;
    --accent-blue: #1d4ed8;
    --accent-crimson: #b91c1c;
    --accent-green: #15803d;
    --accent-amber: #a16207;
    --serif: Georgia, "Iowan Old Style", "Palatino Linotype", "Book Antiqua", Times, serif;
    --sans: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
    --mono: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", monospace;
}

html[data-theme="dark"] {
    --paper: #141413;
    --surface: #1c1c1a;
    --surface-subtle: #242320;
    --canvas-bg: #171715;
    --ink: #ebe8e1;
    --ink-inv: #141413;
    --ink-secondary: #b8b3a8;
    --ink-muted: #8a857b;
    --rule: #32312c;
    --rule-soft: #292824;
    --rule-strong: #4e4c45;
    --rule-dash: #47453f;
    --progress-track: #2e2d29;
    --primary-hover: #d4d0c7;
    --danger-bg: #2a1b1b;
    --danger-bg-hover: #382121;
    --danger-border: #7f3d3d;
    --ok-bg: #18271d;
    --ok-border: #2f6842;
    --tooltip-bg: rgba(235, 232, 225, 0.96);
    --tooltip-fg: #141413;
    --popover-bg: #ebe8e1;
    --popover-fg: #141413;
    --accent-blue: #60a5fa;
    --accent-crimson: #f87171;
    --accent-green: #4ade80;
    --accent-amber: #facc15;
}

* { box-sizing: border-box; margin: 0; padding: 0; }

body {
    background: var(--paper);
    color: var(--ink);
    font-family: var(--serif);
    font-size: 16px;
    line-height: 1.64;
    -webkit-font-smoothing: antialiased;
}

body.modal-open { overflow: hidden; }

.paper {
    max-width: 1160px;
    margin: 0 auto;
    padding: 36px 26px 76px;
}

/* Academic Hover Term */
.term {
    border-bottom: 1px dotted var(--rule-strong);
    cursor: help;
    transition: border-color 0.14s ease, color 0.14s ease;
}
.term:hover,
.term:focus {
    border-bottom-color: var(--ink);
    color: var(--ink);
    outline: none;
}

.term-popover {
    position: fixed;
    max-width: 340px;
    background: var(--popover-bg);
    color: var(--popover-fg);
    font-family: var(--sans);
    font-size: 0.79rem;
    line-height: 1.5;
    padding: 10px 13px;
    border-radius: 3px;
    box-shadow: 0 10px 28px rgba(0, 0, 0, 0.24);
    pointer-events: none;
    display: none;
    z-index: 200;
}
.term-popover strong {
    display: block;
    font-size: 0.8rem;
    margin-bottom: 3px;
    letter-spacing: 0.01em;
}

/* Editorial Masthead */
.masthead { margin-bottom: 30px; }

.kicker {
    font-family: var(--sans);
    font-size: 0.72rem;
    font-weight: 600;
    letter-spacing: 0.12em;
    text-transform: uppercase;
    color: var(--ink-muted);
    margin-bottom: 8px;
}

.masthead h1 {
    font-family: var(--serif);
    font-size: clamp(1.85rem, 3.1vw, 2.55rem);
    font-weight: 400;
    letter-spacing: -0.015em;
    line-height: 1.18;
    color: var(--ink);
    margin-bottom: 10px;
}

.masthead .abstract {
    font-family: var(--serif);
    font-style: italic;
    font-size: 1.02rem;
    color: var(--ink-secondary);
    max-width: 78ch;
    margin-bottom: 18px;
}

.meta-strip {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px 20px;
    padding: 10px 0;
    border-top: 1px solid var(--ink);
    border-bottom: 1px solid var(--rule);
    font-family: var(--sans);
    font-size: 0.8rem;
    color: var(--ink-secondary);
}

.meta-items {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px 18px;
}

.meta-item {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-variant-numeric: tabular-nums;
}

.meta-item strong {
    font-family: var(--mono);
    font-weight: 600;
    color: var(--ink);
}

.status-word { font-weight: 600; color: var(--accent-green); }
.status-word.offline { color: var(--accent-crimson); }

.meta-actions {
    display: inline-flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
}

.setting-toggle {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    font-family: var(--sans);
    font-size: 0.78rem;
    color: var(--ink);
    background: var(--surface);
    border: 1px solid var(--rule-strong);
    padding: 5px 11px;
    border-radius: 3px;
    cursor: pointer;
    transition: background 0.14s ease, border-color 0.14s ease;
}
.setting-toggle:hover { background: var(--surface-subtle); border-color: var(--ink); }
.setting-toggle[aria-expanded="true"] {
    background: var(--ink);
    color: var(--ink-inv);
    border-color: var(--ink);
}

/* Sections */
.section { margin-bottom: 36px; }

.section-heading {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    justify-content: space-between;
    gap: 8px 16px;
    padding-bottom: 7px;
    margin-bottom: 16px;
    border-bottom: 1px solid var(--rule);
}

.section-heading h2 {
    font-family: var(--serif);
    font-size: 1.24rem;
    font-weight: 400;
    color: var(--ink);
}

.section-heading .sec-num {
    font-family: var(--mono);
    font-size: 0.85rem;
    color: var(--ink-muted);
    margin-right: 8px;
}

.section-heading .sec-note {
    font-family: var(--sans);
    font-size: 0.78rem;
    color: var(--ink-muted);
}

/* Hero Block */
.hero-block {
    display: grid;
    grid-template-columns: 1.25fr 1fr;
    gap: 24px;
    background: var(--surface);
    border: 1px solid var(--rule);
    padding: 24px;
}

.pi-block {
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    gap: 16px;
    padding-right: 22px;
    border-right: 1px solid var(--rule);
}

.pi-kicker {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 12px;
    font-family: var(--sans);
    font-size: 0.75rem;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: var(--ink-muted);
}

.pi-kicker .matched-count {
    text-transform: none;
    letter-spacing: 0;
    font-family: var(--mono);
    color: var(--accent-green);
    font-weight: 600;
}

.pi-readout {
    font-family: var(--mono);
    font-size: clamp(1.9rem, 3.8vw, 3.1rem);
    font-weight: 600;
    letter-spacing: -0.02em;
    line-height: 1.15;
    font-variant-numeric: tabular-nums;
    overflow-wrap: anywhere;
}

.d-match { color: var(--accent-green); }
.d-diff {
    color: var(--accent-crimson);
    text-decoration: underline;
    text-decoration-thickness: 1.5px;
    text-underline-offset: 4px;
}
.d-tail { color: var(--ink-muted); }

.pi-reference {
    font-family: var(--mono);
    font-size: 0.84rem;
    color: var(--ink-secondary);
}

.equation-line {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px;
    padding: 12px 14px;
    background: var(--surface-subtle);
    border-left: 2px solid var(--ink);
    font-family: var(--mono);
    font-size: 0.9rem;
}

.frac { display: inline-flex; flex-direction: column; align-items: center; line-height: 1.25; }
.frac-num { padding: 0 6px 3px; border-bottom: 1px solid var(--ink); }
.frac-den { padding: 3px 6px 0; }

/* Key-Value Table */
.kv-table {
    width: 100%;
    border-collapse: collapse;
    font-family: var(--sans);
    font-size: 0.86rem;
}
.kv-table tr { border-bottom: 1px solid var(--rule); }
.kv-table tr:last-child { border-bottom: none; }
.kv-table th {
    text-align: left;
    font-weight: 500;
    color: var(--ink-secondary);
    padding: 9px 10px 9px 0;
    vertical-align: top;
}
.kv-table td {
    text-align: right;
    font-family: var(--mono);
    font-variant-numeric: tabular-nums;
    color: var(--ink);
    padding: 9px 0 9px 10px;
}
.kv-table .sub {
    display: block;
    font-family: var(--sans);
    font-size: 0.74rem;
    color: var(--ink-muted);
    margin-top: 2px;
}

/* Figures Grid */
.figures-grid {
    display: grid;
    grid-template-columns: 1.16fr 1fr;
    gap: 22px;
}

.figure-box {
    background: var(--surface);
    border: 1px solid var(--rule);
    padding: 18px;
    display: flex;
    flex-direction: column;
    gap: 12px;
}

.figure-toolbar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}

.btn-group {
    display: inline-flex;
    border: 1px solid var(--rule-strong);
    border-radius: 3px;
    overflow: hidden;
}

.seg-btn {
    border: none;
    border-right: 1px solid var(--rule-strong);
    background: var(--surface);
    color: var(--ink-secondary);
    font-family: var(--sans);
    font-size: 0.75rem;
    font-weight: 500;
    padding: 5px 9px;
    cursor: pointer;
}
.seg-btn:last-child { border-right: none; }
.seg-btn:hover { background: var(--surface-subtle); color: var(--ink); }
.seg-btn.active { background: var(--ink); color: var(--ink-inv); }

.ctrl-row { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; }

.btn {
    font-family: var(--sans);
    font-size: 0.76rem;
    font-weight: 500;
    padding: 5px 10px;
    border-radius: 3px;
    border: 1px solid var(--rule-strong);
    background: var(--surface);
    color: var(--ink);
    cursor: pointer;
    transition: background 0.14s ease, border-color 0.14s ease;
}
.btn:hover:not(:disabled) { background: var(--surface-subtle); border-color: var(--ink); }
.btn:disabled { opacity: 0.45; cursor: not-allowed; }
.btn.active { background: var(--ink); color: var(--ink-inv); border-color: var(--ink); }
.btn.primary { background: var(--ink); color: var(--ink-inv); border-color: var(--ink); }
.btn.primary:hover:not(:disabled) { background: var(--primary-hover); }
.btn.danger { color: var(--accent-crimson); border-color: var(--danger-border); background: var(--danger-bg); }
.btn.danger:hover:not(:disabled) { border-color: var(--accent-crimson); background: var(--danger-bg-hover); }
.btn.verify-ok { color: var(--accent-green); border-color: var(--ok-border); background: var(--ok-bg); }

.select-clean {
    font-family: var(--sans);
    font-size: 0.76rem;
    padding: 5px 8px;
    border: 1px solid var(--rule-strong);
    border-radius: 3px;
    background: var(--surface);
    color: var(--ink);
}

.canvas-stage {
    position: relative;
    border: 1px solid var(--rule);
    background: var(--canvas-bg);
}

#boardCanvas { display: block; width: 100%; aspect-ratio: 10 / 6; cursor: crosshair; }
#chartCanvas { display: block; width: 100%; height: 360px; }
#chartCanvas.free-mode { cursor: grab; }
#chartCanvas.free-mode.dragging { cursor: grabbing; }
#angleCanvas { display: block; width: 100%; height: 210px; }

.free-controls {
    display: none;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 8px;
    padding: 7px 10px;
    background: var(--surface-subtle);
    border: 1px solid var(--rule);
    font-family: var(--sans);
    font-size: 0.75rem;
    color: var(--ink-secondary);
}
.free-controls.show { display: flex; }

.fig-caption {
    font-family: var(--sans);
    font-size: 0.8rem;
    line-height: 1.5;
    color: var(--ink-secondary);
}
.fig-caption strong { color: var(--ink); }

.chart-tooltip {
    position: absolute;
    pointer-events: none;
    background: var(--tooltip-bg);
    color: var(--tooltip-fg);
    font-family: var(--mono);
    font-size: 0.74rem;
    line-height: 1.45;
    padding: 7px 10px;
    border-radius: 3px;
    display: none;
    z-index: 10;
    white-space: nowrap;
}

/* Manual Panel */
.manual-panel {
    display: none;
    flex-direction: column;
    gap: 10px;
    padding: 12px;
    background: var(--surface-subtle);
    border: 1px solid var(--rule);
}
.manual-panel.show { display: flex; }

.manual-stats {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 10px;
    padding-top: 8px;
    border-top: 1px solid var(--rule);
}

.stat-cell { min-width: 0; }
.stat-cell .cell-label {
    display: block;
    font-family: var(--sans);
    font-size: 0.7rem;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: var(--ink-muted);
    margin-bottom: 2px;
}
.stat-cell .cell-val {
    display: block;
    font-family: var(--mono);
    font-size: 0.88rem;
    font-weight: 600;
    color: var(--ink);
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.progress-box { display: none; flex-direction: column; gap: 4px; }
.progress-box.show { display: flex; }
.progress-meta {
    display: flex;
    justify-content: space-between;
    font-family: var(--mono);
    font-size: 0.75rem;
    color: var(--ink-secondary);
}
.progress-bar { height: 5px; background: var(--progress-track); overflow: hidden; }
.progress-bar-fill { height: 100%; width: 0%; background: var(--ink); transition: width 0.06s linear; }

/* Dedicated GPU Section (Closed by Default) */
.gpu-section {
    background: var(--surface);
    border: 1px solid var(--ink);
    padding: 22px 24px;
    margin-bottom: 34px;
}
.gpu-section[hidden] { display: none; }

.gpu-head {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    justify-content: space-between;
    gap: 10px;
    padding-bottom: 12px;
    margin-bottom: 16px;
    border-bottom: 1px solid var(--rule);
}
.gpu-head h2 { font-family: var(--serif); font-size: 1.18rem; font-weight: 400; }
.gpu-hw-meta { font-family: var(--mono); font-size: 0.77rem; color: var(--ink-secondary); }

.gpu-controls {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    margin-bottom: 10px;
}

.gpu-input {
    flex: 1 1 260px;
    min-width: 200px;
    font-family: var(--mono);
    font-size: 0.96rem;
    font-weight: 600;
    padding: 8px 11px;
    border: 1px solid var(--rule-strong);
    border-radius: 3px;
    background: var(--paper);
    color: var(--ink);
    outline: none;
}
.gpu-input:focus { border-color: var(--ink); background: var(--surface); }

.gpu-presets {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
    margin-bottom: 14px;
    font-family: var(--sans);
    font-size: 0.75rem;
    color: var(--ink-muted);
}

.gpu-results {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 14px 20px;
    padding-top: 14px;
    border-top: 1px solid var(--rule);
}

.gpu-submit-bar {
    margin-top: 14px;
    padding: 11px 14px;
    background: var(--surface-subtle);
    border: 1px solid var(--rule);
    display: flex;
    flex-direction: column;
    gap: 8px;
    font-family: var(--sans);
    font-size: 0.81rem;
    color: var(--ink-secondary);
}

.gpu-auto-check {
    display: inline-flex;
    align-items: center;
    gap: 9px;
    color: var(--ink);
    font-weight: 500;
    cursor: pointer;
    user-select: none;
}
.gpu-auto-check input {
    width: 15px;
    height: 15px;
    cursor: pointer;
}

.gpu-submit-status {
    font-family: var(--mono);
    font-size: 0.76rem;
    color: var(--ink-secondary);
}
.gpu-submit-status.ok { color: var(--accent-green); }
.gpu-submit-status.err { color: var(--accent-crimson); }

.gpu-note {
    margin-top: 12px;
    font-family: var(--sans);
    font-size: 0.77rem;
    color: var(--ink-muted);
}

/* Diagnostics */
.diag-layout {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 22px;
}

.panel-card {
    background: var(--surface);
    border: 1px solid var(--rule);
    padding: 18px 20px;
}

.panel-title {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    justify-content: space-between;
    gap: 8px;
    margin-bottom: 4px;
}
.panel-title h3 { font-family: var(--serif); font-size: 1.04rem; font-weight: 400; color: var(--ink); }
.panel-title .chi-stat { font-family: var(--mono); font-size: 0.77rem; color: var(--ink-secondary); }

.panel-desc {
    font-family: var(--sans);
    font-size: 0.78rem;
    color: var(--ink-muted);
    margin-bottom: 14px;
}

.residual-list { display: flex; flex-direction: column; gap: 10px; }
.res-row {
    display: grid;
    grid-template-columns: 56px 1fr 164px;
    align-items: center;
    gap: 12px;
    font-family: var(--mono);
    font-size: 0.76rem;
}
.res-track {
    position: relative;
    height: 16px;
    background: var(--surface-subtle);
    border: 1px solid var(--rule);
}
.res-zero { position: absolute; left: 50%; top: -2px; bottom: -2px; width: 1px; background: var(--ink); z-index: 2; }
.res-mark-neg, .res-mark-pos {
    position: absolute; top: 0; bottom: 0; width: 1px;
    border-left: 1px dashed var(--rule-dash);
}
.res-mark-neg { left: 16.67%; }
.res-mark-pos { left: 83.33%; }
.res-bar { position: absolute; top: 2px; bottom: 2px; transition: left 0.25s ease, width 0.25s ease; }
.res-bar.pos { background: var(--accent-blue); }
.res-bar.neg { background: var(--accent-crimson); }
.res-num { text-align: right; color: var(--ink-secondary); white-space: nowrap; }
.res-axis {
    display: grid;
    grid-template-columns: 56px 1fr 164px;
    gap: 12px;
    margin-top: 6px;
    font-family: var(--mono);
    font-size: 0.69rem;
    color: var(--ink-muted);
}
.res-axis-labels { display: flex; justify-content: space-between; }

/* Booktabs */
.booktabs {
    width: 100%;
    border-collapse: collapse;
    font-family: var(--sans);
    font-size: 0.84rem;
    font-variant-numeric: tabular-nums;
}
.booktabs thead th {
    text-align: left;
    font-weight: 600;
    color: var(--ink);
    padding: 8px 10px;
    border-top: 1.5px solid var(--ink);
    border-bottom: 1px solid var(--ink);
    font-size: 0.78rem;
}
.booktabs tbody td {
    padding: 8px 10px;
    border-bottom: 1px solid var(--rule-soft);
    font-family: var(--mono);
    font-size: 0.82rem;
    color: var(--ink);
}
.booktabs tbody td.prose-td { font-family: var(--sans); color: var(--ink-secondary); }
.booktabs tbody tr:last-child td { border-bottom: 1.5px solid var(--ink); }
.num-col { text-align: right !important; }

/* Bottom & History Sections */
.bottom-layout {
    display: grid;
    grid-template-columns: 1.1fr 1fr;
    gap: 24px;
}

.methods-prose p,
.history-prose p {
    margin-bottom: 13px;
    color: var(--ink-secondary);
    font-size: 0.94rem;
    max-width: 72ch;
}
.methods-prose p strong,
.history-prose p strong { color: var(--ink); font-weight: 600; }

.math-display {
    margin: 12px 0;
    padding: 10px 14px;
    background: var(--surface-subtle);
    border-left: 2px solid var(--rule-strong);
    font-family: var(--mono);
    font-size: 0.84rem;
    color: var(--ink);
}

.timeline {
    list-style: none;
    display: flex;
    flex-direction: column;
    gap: 14px;
    border-left: 1px solid var(--rule-strong);
    padding-left: 18px;
    margin-top: 8px;
}

.timeline li {
    position: relative;
}

.timeline .yr {
    font-family: var(--mono);
    font-size: 0.78rem;
    font-weight: 700;
    color: var(--ink);
    letter-spacing: 0.02em;
}

.timeline .tl-title {
    font-family: var(--serif);
    font-size: 0.96rem;
    font-weight: 600;
    color: var(--ink);
    margin-left: 8px;
}

.timeline p {
    margin-top: 3px;
    margin-bottom: 0;
    font-size: 0.9rem;
    color: var(--ink-secondary);
}

.history-grid {
    display: grid;
    grid-template-columns: 1.25fr 1fr;
    gap: 24px;
    align-items: start;
}

.paper-footer {
    margin-top: 44px;
    padding-top: 14px;
    border-top: 1px solid var(--rule);
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
    font-family: var(--sans);
    font-size: 0.77rem;
    color: var(--ink-muted);
}

.footer-link {
    background: none;
    border: none;
    color: var(--ink-secondary);
    font-family: var(--sans);
    font-size: 0.77rem;
    text-decoration: underline;
    cursor: pointer;
    padding: 0;
}
.footer-link:hover { color: var(--ink); }

/* Modals (Disclaimer & 1M Lock) */
.modal-backdrop {
    position: fixed;
    inset: 0;
    background: rgba(18, 18, 17, 0.72);
    display: none;
    place-items: center;
    padding: 18px;
    z-index: 150;
}
.modal-backdrop.show { display: grid; }

.modal-box {
    width: 100%;
    max-width: 520px;
    max-height: 90vh;
    overflow-y: auto;
    background: var(--surface);
    border: 1px solid var(--ink);
    padding: 24px 26px;
}

.modal-box h3 {
    font-family: var(--serif);
    font-size: 1.22rem;
    font-weight: 400;
    margin-bottom: 10px;
    color: var(--ink);
}

.modal-box p {
    font-family: var(--sans);
    font-size: 0.84rem;
    color: var(--ink-secondary);
    line-height: 1.56;
    margin-bottom: 12px;
}

.disclaimer-list {
    margin: 0 0 14px 18px;
    font-family: var(--sans);
    font-size: 0.82rem;
    color: var(--ink-secondary);
    line-height: 1.56;
}
.disclaimer-list li { margin-bottom: 7px; }
.disclaimer-list strong { color: var(--ink); }

.modal-check {
    display: flex;
    align-items: flex-start;
    gap: 9px;
    padding: 10px 12px;
    background: var(--surface-subtle);
    border: 1px solid var(--rule);
    font-family: var(--sans);
    font-size: 0.82rem;
    color: var(--ink);
    cursor: pointer;
    margin-bottom: 16px;
}
.modal-check input { margin-top: 3px; }
.modal-actions { display: flex; justify-content: flex-end; gap: 8px; }

/* Responsive Safety & Touch Ergonomics */
html, body { overflow-x: clip; max-width: 100%; }
.hero-block > *,
.figures-grid > *,
.diag-layout > *,
.bottom-layout > *,
.history-grid > * { min-width: 0; }
.table-scroll { width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; }
.term-popover { max-width: min(340px, calc(100vw - 24px)); }
.btn, .seg-btn, .setting-toggle, .select-clean, .footer-link { touch-action: manipulation; }
.kv-table td, .kv-table th { overflow-wrap: anywhere; }
.math-display { overflow-x: auto; max-width: 100%; }

/* Standard Desktop / Laptop (1280px - 1559px) */
@media (min-width: 1280px) and (max-width: 1559px) {
    .paper { max-width: 1240px; padding: 38px 30px 80px; }
    #chartCanvas { height: 380px; }
    #angleCanvas { height: 220px; }
}

/* Ultrawide Monitor Adaptations (21:9 & 32:9) */
@media (min-width: 1560px) {
    .paper { max-width: 1500px; padding: 40px 36px 84px; }
    .figures-grid { grid-template-columns: 1.15fr 1fr; gap: 28px; }
    #chartCanvas { height: 410px; }
    #angleCanvas { height: 235px; }
    .gpu-results { grid-template-columns: repeat(6, minmax(0, 1fr)); }
    .hero-block { grid-template-columns: 1.15fr 1fr; gap: 32px; }
}

@media (min-width: 2120px) {
    .paper { max-width: 1860px; padding: 44px 48px 92px; }
    .figures-grid { grid-template-columns: 1.12fr 1fr; gap: 34px; }
    #chartCanvas { height: 455px; }
    #angleCanvas { height: 255px; }
    .diag-layout { gap: 30px; }
    .bottom-layout { grid-template-columns: 1.15fr 1fr; gap: 34px; }
    .history-grid { grid-template-columns: 1.35fr 1fr; gap: 34px; }
}

/* Tablet & Narrow Desktop */
@media (max-width: 960px) {
    .paper { padding: 28px 20px 60px; }
    .hero-block,
    .figures-grid,
    .diag-layout,
    .bottom-layout,
    .history-grid { grid-template-columns: 1fr; }
    .pi-block {
        padding-right: 0;
        padding-bottom: 18px;
        border-right: none;
        border-bottom: 1px solid var(--rule);
    }
    .gpu-results { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    #chartCanvas { height: 320px; }
}

/* Mobile */
@media (max-width: 620px) {
    .paper { padding: 18px 12px 44px; }
    .masthead { margin-bottom: 22px; }
    .masthead .abstract { font-size: 0.94rem; }
    .meta-strip { gap: 10px 14px; }
    .meta-items { gap: 6px 12px; }
    .meta-actions { width: 100%; justify-content: flex-start; }
    .section { margin-bottom: 26px; }
    .hero-block,
    .figure-box,
    .panel-card,
    .gpu-section { padding: 14px; }
    .equation-line { font-size: 0.8rem; gap: 8px; padding: 10px 12px; }
    .kv-table { font-size: 0.81rem; }
    .kv-table th, .kv-table td { padding: 7px 6px 7px 0; }
    .btn, .seg-btn, .setting-toggle, .select-clean { min-height: 36px; padding: 6px 10px; }
    .btn-group { flex-wrap: wrap; max-width: 100%; }
    .figure-toolbar { gap: 8px; }
    .ctrl-row { gap: 6px; }
    #chartCanvas { height: 260px; }
    #angleCanvas { height: 185px; }
    .manual-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; }
    .gpu-input { flex: 1 1 100%; min-width: 0; width: 100%; min-height: 40px; }
    .gpu-results { grid-template-columns: 1fr; gap: 10px; }
    .res-row, .res-axis { grid-template-columns: 48px 1fr 116px; gap: 8px; font-size: 0.72rem; }
    .booktabs { font-size: 0.78rem; }
    .booktabs thead th, .booktabs tbody td { padding: 7px 8px; white-space: nowrap; }
    .booktabs tbody td.prose-td { white-space: normal; min-width: 150px; }
    .paper-footer { flex-direction: column; align-items: flex-start; gap: 8px; margin-top: 32px; }
    .modal-backdrop { padding: 12px; }
    .modal-box { padding: 18px 16px; }
    .modal-actions { flex-wrap: wrap; }
}

/* Small Mobile (<= 420px) */
@media (max-width: 420px) {
    .paper { padding: 14px 10px 36px; }
    .pi-readout { font-size: 1.65rem; }
    #chartCanvas { height: 230px; }
    #angleCanvas { height: 170px; }
    .res-row, .res-axis { grid-template-columns: 42px 1fr 94px; gap: 6px; font-size: 0.69rem; }
}
</style>
</head>
<body>
<div id="termPopover" class="term-popover" role="tooltip"></div>

<main class="paper">
    <header class="masthead">
        <div class="kicker" data-i18n="kicker">Deneysel Matematik Raporu · Canlı Monte Carlo Simülasyonu</div>
        <h1 data-i18n="h1">Buffon'un Kibrit Deneyi ile π Sayısının Kestirimi</h1>
        <p class="abstract" data-i18n-html="abstract">
            Paralel çizgiler arası mesafenin kibrit boyuna eşit seçildiği (<span class="term" tabindex="0"
            data-term="d = L Koşulu"
            data-desc="Paralel çizgiler arası mesafe (d) tam olarak bir kibrit boyuna (L) eşit tutulduğunda kesişim olasılığı sadeleşerek P = 2/π olur; böylece 2N / K oranı doğrudan π sayısına yakınsar."
            data-term-en="d = L Condition"
            data-desc-en="When the spacing between parallel lines (d) equals the matchstick length (L), the crossing probability simplifies to P = 2/π, so 2N / K converges directly to π.">d = L</span>)
            düzlemde, iki bağımsız rastgele sayı kaynağının (<span class="term" tabindex="0"
            data-term="Çift Rastgelelik (Dual-RNG XOR)"
            data-desc="Aynı anda iki bağımsız rastgele sayı kaynağının (PCG64DXSM ve işletim sistemi çekirdek CSPRNG) bit düzeyinde XOR ile birleştirilmesidir. XOR lemması gereği tekdüze dağılımı bozmadan rastgelelik kalitesini güvenceye alır."
            data-term-en="Dual Randomness (Dual-RNG XOR)"
            data-desc-en="Bitwise XOR combination of two independent random sources (PCG64DXSM and the OS kernel CSPRNG). By the XOR lemma, this preserves uniformity while ensuring high-grade randomness.">PCG64DXSM ⊕ CSPRNG</span>)
            birleşimiyle yürütülen sürekli atışlar üzerinden π sayısının deneysel yakınsaması ve istatistiksel doğrulaması.
        </p>
        <div class="meta-strip">
            <div class="meta-items">
                <span class="meta-item">
                    <span data-i18n="meta_status">Durum:</span>
                    <span id="liveText" class="status-word <?= $isAlive ? '' : 'offline' ?>">
                        <?= $isAlive ? 'Çalışıyor' : 'Bekleniyor' ?>
                    </span>
                </span>
                <span class="meta-item"><span data-i18n="meta_speed">Hız:</span> <strong id="headerSpeed"><?= fmtTrInt((int) round($initSpeed)) ?>/sn</strong></span>
                <span class="meta-item"><span data-i18n="meta_rng">Üreteç:</span> <strong id="headerRng">PCG64DXSM ⊕ CSPRNG</strong></span>
                <span class="meta-item"><span data-i18n="meta_uptime">Süre:</span> <strong id="headerUptime">—</strong></span>
            </div>
            <div class="meta-actions">
                <div class="btn-group" role="group" aria-label="Dil seçimi / Language">
                    <button id="btnLangTr" class="seg-btn active" type="button">TR</button>
                    <button id="btnLangEn" class="seg-btn" type="button">EN</button>
                </div>
                <div class="btn-group" role="group" aria-label="Tema seçimi">
                    <button id="btnThemeSystem" class="seg-btn active" type="button" data-i18n="theme_system">Sistem</button>
                    <button id="btnThemeLight" class="seg-btn" type="button" data-i18n="theme_light">Beyaz</button>
                    <button id="btnThemeDark" class="seg-btn" type="button" data-i18n="theme_dark">Koyu</button>
                </div>
                <button id="btnToggleGpu" class="setting-toggle" type="button" aria-expanded="false" aria-controls="gpuSection">
                    <span data-i18n="gpu_module_label">GPU Hesaplama Modülü</span>: <strong id="gpuToggleState">Kapalı</strong>
                </button>
            </div>
        </div>
    </header>

    <!-- AYRI GPU HESAPLAMA MODÜLÜ (VARSAYILAN OLARAK KAPALI) -->
    <section id="gpuSection" class="gpu-section" hidden>
        <div class="gpu-head">
            <div>
                <h2 data-i18n="gpu_title">İsteğe Bağlı GPU Hesaplama Modülü</h2>
                <div id="gpuStatusLine" class="gpu-hw-meta" data-i18n="gpu_checking">Donanım denetleniyor...</div>
            </div>
            <button id="btnCloseGpu" class="btn" type="button">Modülü Kapat</button>
        </div>

        <div class="gpu-controls">
            <input id="gpuCustomCount" class="gpu-input" type="text"
                   value="100.000.000"
                   placeholder="Sınırsız sayı girin (ör. 500000000, 100.000.000.000, 1 trilyon)"
                   data-i18n-placeholder="gpu_input_placeholder"
                   aria-label="GPU ile hesaplanacak kibrit sayısı">
            <button id="btnGpuRun" class="btn primary" type="button">GPU ile Hesapla</button>
            <button id="btnGpuStop" class="btn danger" type="button" style="display:none;">Durdur</button>
            <button id="btnGpuReset" class="btn" type="button">Sayacı Sıfırla</button>
        </div>

        <div class="gpu-presets">
            <span data-i18n="gpu_quick_fill">Hızlı doldur:</span>
            <button class="btn" data-gpu-preset="10000000" type="button" data-i18n="preset_10m">10 Milyon</button>
            <button class="btn" data-gpu-preset="100000000" type="button" data-i18n="preset_100m">100 Milyon</button>
            <button class="btn" data-gpu-preset="1000000000" type="button" data-i18n="preset_1b">1 Milyar</button>
            <button class="btn" data-gpu-preset="10000000000" type="button" data-i18n="preset_10b">10 Milyar</button>
            <button class="btn" data-gpu-preset="100000000000" type="button" data-i18n="preset_100b">100 Milyar</button>
            <button class="btn" data-gpu-preset="1000000000000" type="button" data-i18n="preset_1t">1 Trilyon</button>
        </div>

        <div id="gpuProgressBox" class="progress-box" style="margin-bottom:12px;">
            <div class="progress-meta">
                <span id="gpuProgressText" data-i18n="gpu_preparing">Hazırlanıyor...</span>
                <span id="gpuProgressPct">%0,0</span>
            </div>
            <div class="progress-bar">
                <div id="gpuProgressFill" class="progress-bar-fill"></div>
            </div>
        </div>

        <div class="gpu-results">
            <div class="stat-cell">
                <span class="cell-label" data-i18n="gpu_res_n">Toplam GPU Atışı (N)</span>
                <span id="gpuResN" class="cell-val">0</span>
            </div>
            <div class="stat-cell">
                <span class="cell-label" data-i18n="gpu_res_k">Çizgiye Değen (K)</span>
                <span id="gpuResK" class="cell-val">0</span>
            </div>
            <div class="stat-cell">
                <span class="cell-label" data-i18n="gpu_res_pi">Hesaplanan π̂ (12 Basamak)</span>
                <span id="gpuResPi" class="cell-val">—</span>
            </div>
            <div class="stat-cell">
                <span class="cell-label" data-i18n="gpu_res_err">Mutlak Sapma &amp; %95 Güven</span>
                <span id="gpuResErr" class="cell-val">—</span>
            </div>
            <div class="stat-cell">
                <span class="cell-label" data-i18n="gpu_res_speed">Ölçülen Hız</span>
                <span id="gpuResSpeed" class="cell-val">—</span>
            </div>
            <div class="stat-cell">
                <span class="cell-label" data-i18n="gpu_res_time">Süre &amp; Çekirdek</span>
                <span id="gpuResTime" class="cell-val">—</span>
            </div>
        </div>

        <div class="gpu-submit-bar">
            <?php if ($allowExternalGpu): ?>
            <label class="gpu-auto-check">
                <input id="chkGpuAutoSubmit" type="checkbox">
                <span data-i18n="gpu_auto_submit_label">
                    Hesaplanır hesaplanmaz sonucu otomatik olarak canlı deneye gönder (kriptografik doğrulamalı, üst sınır yok)
                </span>
            </label>
            <div id="gpuSubmitStatus" class="gpu-submit-status" data-i18n="gpu_submit_idle">
                Kutucuk kapalıyken hesaplamalar yalnızca cihazınızda kalır; açıldığında hesaplanır hesaplanmaz doğrulamalı olarak canlı deneye aktarılır.
            </div>
            <?php else: ?>
            <input id="chkGpuAutoSubmit" type="checkbox" disabled style="display:none;">
            <div id="gpuSubmitStatus" class="gpu-submit-status" data-i18n="gpu_submit_disabled">
                Dışarıdan sunucu katkısı yapılandırmada (config.json) kapalıdır. GPU hesaplamaları yalnızca yerel cihazınızda çalışır.
            </div>
            <?php endif; ?>
        </div>

        <p class="gpu-note" data-i18n="gpu_note">
            Noktalı (100.000.000.000), noktasız (100000000000) veya kısaltmalı (500m, 50mr, 1 trilyon) sınırsız büyüklükte
            tam sayı girebilirsiniz. Doğrudan dışarıdan manipülasyon ve sahte gönderimler oturum imzası, SHA-256 taahhüdü
            ve sunucu içi bit-düzeyi yeniden hesaplama denetimiyle engellenir.
        </p>
    </section>

    <!-- BÖLÜM 1: CANLI KESTİRİM ÖZETİ -->
    <section class="section">
        <div class="section-heading">
            <h2><span class="sec-num">1.</span><span data-i18n="sec1_title">Canlı Sayısal Kestirim</span></h2>
            <span class="sec-note" data-i18n="sec1_note">Sürekli yürütülen deney düzeneğinden gerçek zamanlı ölçüm</span>
        </div>

        <div class="hero-block">
            <div class="pi-block">
                <div class="pi-kicker">
                    <span data-i18n="pi_kicker">Deneysel π Kestirimi</span>
                    <span id="matchedDigitsBadge" class="matched-count" data-i18n="calculating">Hesaplanıyor...</span>
                </div>
                <div id="piDisplay" class="pi-readout">
                    <?= $initPi > 0 ? number_format($initPi, 10, '.', '') : '0.0000000000' ?>
                </div>
                <div id="piReferenceLine" class="pi-reference">
                    Referans değer: π = <?= substr($realPiStr, 0, 18) ?>...
                </div>
                <div class="equation-line">
                    <span>π̂ =</span>
                    <span class="frac">
                        <span class="frac-num">2 × <span id="formulaN"><?= fmtTrInt($initN) ?></span></span>
                        <span class="frac-den"><span id="formulaK"><?= fmtTrInt($initK) ?></span></span>
                    </span>
                    <span>=</span>
                    <strong id="formulaResult"><?= $initPi > 0 ? number_format($initPi, 8, '.', '') : '—' ?></strong>
                </div>
            </div>

            <table class="kv-table">
                <tbody>
                    <tr>
                        <th>
                            <span data-i18n="kv_total_n">Toplam Atılan Kibrit (N)</span>
                            <span id="statBatchInfo" class="sub">Son tur: +0 atış</span>
                        </th>
                        <td id="statTotal"><?= fmtTrInt($initN) ?></td>
                    </tr>
                    <tr>
                        <th>
                            <span data-i18n="kv_total_k">Çizgiye Değen Kibrit (K)</span>
                            <span id="statHitRatio" class="sub">Oran: — (Teorik 2/π = %63,6620)</span>
                        </th>
                        <td id="statHits"><?= fmtTrInt($initK) ?></td>
                    </tr>
                    <tr>
                        <th>
                            <span data-i18n="kv_abs_err">Mutlak Sapma |π̂ − π|</span>
                            <span id="statBest" class="sub">Yüzdelik hata: —</span>
                        </th>
                        <td id="statError"><?= $initN > 0 ? number_format($initErr, 8, '.', '') : '—' ?></td>
                    </tr>
                    <tr>
                        <th>
                            <span class="term" tabindex="0"
                                  data-i18n="kv_wilson"
                                  data-term="%95 Wilson Güven Aralığı"
                                  data-desc="Gerçek π sayısını hiç kullanmadan yalnızca deneyin kendi N ve K sayılarından hesaplanan olası değer aralığıdır. Aynı deney 100 kez tekrarlansa gerçek π yaklaşık 95 kez bu aralık içinde yer alır; atış sayısı arttıkça aralık daralır."
                                  data-term-en="95% Wilson Confidence Interval"
                                  data-desc-en="A plausible range for π computed solely from the experiment's own N and K counts without using true π. Over 100 repetitions, true π falls inside this interval ~95 times; it narrows as N grows.">
                                %95 Wilson Güven Aralığı
                            </span>
                            <span id="piStdInfo" class="sub">Teorik ±1σ: —</span>
                        </th>
                        <td id="piCiInfo">—</td>
                    </tr>
                    <tr>
                        <th>
                            <span data-i18n="kv_gpu_contrib">Doğrulanmış GPU Katkıları</span>
                            <span id="statGpuContribSub" class="sub">Kriptografik denetimden geçen topluluk atışları</span>
                        </th>
                        <td id="statGpuContrib">0</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>

    <!-- BÖLÜM 2: ŞEKİL 1 (TAHTA) VE ŞEKİL 2 (YAKINSAMA GRAFİĞİ) -->
    <section class="section">
        <div class="section-heading">
            <h2><span class="sec-num">2.</span><span data-i18n="sec2_title">Geometrik Gözlem ve Yakınsama Eğrisi</span></h2>
            <span class="sec-note" data-i18n="sec2_note">Şekil 1 canlı deney düzlemini, Şekil 2 ölçeğe bağlı yakınsama ve serbest inceleme görünümünü sunar</span>
        </div>

        <div class="figures-grid">
            <!-- ŞEKİL 1 -->
            <figure class="figure-box">
                <div class="figure-toolbar">
                    <div class="btn-group" role="tablist">
                        <button id="tabLive" class="seg-btn active" type="button">Canlı Akış</button>
                        <button id="tabSandbox" class="seg-btn" type="button">Manuel Deney</button>
                    </div>
                    <div class="ctrl-row">
                        <button id="btnAnimToggle" class="btn" type="button">Animasyonu Kapat</button>
                        <button id="btnSparks" class="btn active" type="button">Kesişim Noktası</button>
                        <select id="densitySelect" class="select-clean" aria-label="Görünür kibrit sayısı">
                            <option value="180" data-i18n="opt_180">180 kibrit</option>
                            <option value="300" selected data-i18n="opt_300">300 kibrit</option>
                            <option value="500" data-i18n="opt_500">500 kibrit</option>
                        </select>
                    </div>
                </div>

                <div class="canvas-stage">
                    <canvas id="boardCanvas"></canvas>
                </div>

                <div id="sandboxBar" class="manual-panel">
                    <div class="ctrl-row">
                        <button class="btn" data-drop="1" type="button">+1</button>
                        <button class="btn" data-drop="10" type="button">+10</button>
                        <button class="btn" data-drop="100" type="button">+100</button>
                        <button class="btn" data-drop="1000" type="button">+1.000</button>
                        <button class="btn" data-drop="10000" type="button">+10.000</button>
                        <button class="btn" data-drop="100000" type="button">+100.000</button>
                        <button id="btnDrop1M" class="btn danger" type="button">1.000.000 (Kilitli)</button>
                        <button id="btnRelock1M" class="btn" type="button" style="display:none;" data-i18n="btn_relock">Kilitle</button>
                        <button id="btnSandboxReset" class="btn" type="button" data-i18n="btn_reset">Sıfırla</button>
                    </div>

                    <div id="sandboxProgressWrap" class="progress-box">
                        <div class="progress-meta">
                            <span id="sandboxProgressText" data-i18n="calculating">Hesaplanıyor...</span>
                            <span id="sandboxProgressPct">%0</span>
                        </div>
                        <div class="progress-bar">
                            <div id="sandboxProgressFill" class="progress-bar-fill"></div>
                        </div>
                    </div>

                    <div class="manual-stats">
                        <div class="stat-cell">
                            <span class="cell-label" data-i18n="sb_n">Atılan (N)</span>
                            <span id="sbN" class="cell-val">0</span>
                        </div>
                        <div class="stat-cell">
                            <span class="cell-label" data-i18n="sb_k">Değen (K)</span>
                            <span id="sbK" class="cell-val">0</span>
                        </div>
                        <div class="stat-cell">
                            <span class="cell-label" data-i18n="sb_pi">Bulunan π̂</span>
                            <span id="sbPi" class="cell-val">—</span>
                        </div>
                        <div class="stat-cell">
                            <span class="cell-label" data-i18n="sb_err">Mutlak Sapma</span>
                            <span id="sbErr" class="cell-val">—</span>
                        </div>
                    </div>
                </div>

                <figcaption class="fig-caption" data-i18n-html="fig1_caption">
                    <strong>Şekil 1.</strong> Paralel çizgi aralığı bir kibrit boyuna eşit (d = L) düzlem. Koyu ve kırmızı uçlu
                    çubuklar çizgiyi kesen (sayılan), soluk çubuklar kesmeyen kibritleri; yeşil noktalar tam kesişim noktalarını gösterir.
                </figcaption>
            </figure>

            <!-- ŞEKİL 2 -->
            <figure class="figure-box">
                <div class="figure-toolbar">
                    <div class="btn-group" role="tablist">
                        <button id="chartModeLog" class="seg-btn active" type="button">Logaritmik</button>
                        <button id="chartModeRecent" class="seg-btn" type="button">Son Dönem</button>
                        <button id="chartModeError" class="seg-btn" type="button">Hata (log-log)</button>
                        <button id="chartModeFree" class="seg-btn" type="button">Serbest Mod</button>
                    </div>
                    <span id="chartRangeInfo" style="font-family:var(--mono);font-size:0.74rem;color:var(--ink-muted);">—</span>
                </div>

                <div id="freeControls" class="free-controls">
                    <span data-i18n="free_hint">Tekerlek ile yakınlaştırın, sürükleyerek gezinin; çift tıklayarak sıfırlayın.</span>
                    <div class="ctrl-row">
                        <button id="btnFreeZoomIn" class="btn" type="button">Yakınlaştır</button>
                        <button id="btnFreeZoomOut" class="btn" type="button">Uzaklaştır</button>
                        <button id="btnFreeReset" class="btn" type="button">Görünümü Sıfırla</button>
                    </div>
                </div>

                <div class="canvas-stage">
                    <canvas id="chartCanvas"></canvas>
                    <div id="chartTooltip" class="chart-tooltip"></div>
                </div>

                <figcaption id="chartCaption" class="fig-caption">
                    <strong>Şekil 2.</strong> Atış sayısı logaritmik eksende büyüdükçe π̂ eğrisinin gerçek π doğrusuna ve
                    <span class="term" tabindex="0"
                          data-term="Teorik ±1σ / ±2σ Güven Hunisi"
                          data-desc="Monte Carlo simülasyonlarında rastgele hata 1/√N oranında küçülür. Deney eğrisi yaklaşık %68 olasılıkla içteki ±1σ, %95 olasılıkla dıştaki ±2σ bandı içinde dalgalanır."
                          data-term-en="Theoretical ±1σ / ±2σ Confidence Funnel"
                          data-desc-en="In Monte Carlo simulations, random error shrinks as 1/√N. The empirical curve fluctuates inside ±1σ roughly 68% of the time and inside ±2σ roughly 95% of the time.">
                        teorik ±1σ / ±2σ güven hunisine
                    </span> yakınsaması.
                </figcaption>
            </figure>
        </div>
    </section>

    <!-- BÖLÜM 3: İSTATİSTİKSEL DOĞRULAMA VE SAPMA ANALİZİ -->
    <section class="section">
        <div class="section-heading">
            <h2><span class="sec-num">3.</span><span data-i18n="sec3_title">İstatistiksel Sağlık ve Sapma Analizi</span></h2>
            <span class="sec-note" data-i18n="sec3_note">
                Terimlerin üzerine gelerek ne anlama geldiklerini ve neden kullanıldıklarını inceleyebilirsiniz
            </span>
        </div>

        <div class="panel-card" style="margin-bottom:22px;">
            <div class="panel-title">
                <h3 data-i18n="tbl1_title">Tablo 1. İstatistiksel Tutarlılık Özeti</h3>
                <span id="zStatusText" class="chi-stat" data-i18n="measuring">Ölçülüyor</span>
            </div>
            <p class="panel-desc" data-i18n="tbl1_desc">
                Deneyin teorik Buffon dağılımıyla uyumu. İlk iki satır gerçek π sabitini kullanmadan doğrudan gözlenen atışlardan üretilir.
            </p>
            <div class="table-scroll">
            <table class="booktabs">
                <thead>
                    <tr>
                        <th data-i18n="tbl1_c1">Ölçüt</th>
                        <th class="num-col" data-i18n="tbl1_c2">Gözlenen Değer</th>
                        <th class="num-col" data-i18n="tbl1_c3">Teorik Beklenti</th>
                        <th class="num-col" data-i18n="tbl1_c4">Fark / Durum</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td class="prose-td">
                            <span class="term" tabindex="0"
                                  data-i18n="tbl1_r1"
                                  data-term="%95 Wilson Güven Aralığı [π_alt, π_üst]"
                                  data-desc="Gerçek π değerini hiç bilmeden, yalnızca deneydeki toplam atış (N) ve değme (K) sayılarından türetilen güven aralığıdır. Deneyin belirsizlik sınırlarını gösterir; N yüz katına çıktığında aralık on kat daralır."
                                  data-term-en="95% Wilson Confidence Interval [π_low, π_high]"
                                  data-desc-en="Confidence interval derived solely from N and K without knowing true π. It quantifies experimental uncertainty; multiplying N by 100 narrows the interval by 10×.">
                                %95 Wilson Güven Aralığı [π_alt, π_üst]
                            </span>
                        </td>
                        <td id="tblCi95" class="num-col">—</td>
                        <td class="num-col">π = 3.14159265</td>
                        <td id="tblCiNote" class="num-col prose-td">—</td>
                    </tr>
                    <tr>
                        <td class="prose-td">
                            <span class="term" tabindex="0"
                                  data-i18n="tbl1_r2"
                                  data-term="Ortalama Dikey İzdüşüm E[|sin θ|]"
                                  data-desc="Birim uzunluktaki bir kibritin paralel çizgilere dik eksene düşen gölgesi |sin θ| kadardır. Kibrit açıları gerçekten tüm yönlere eşit dağılıyorsa bu uzunluğun ortalaması tam 2/π ≈ 0,63661977 olur."
                                  data-term-en="Mean Vertical Projection E[|sin θ|]"
                                  data-desc-en="The perpendicular shadow of a unit-length needle onto the axis across parallel lines is |sin θ|. If angles are truly uniform, its expectation is exactly 2/π ≈ 0.63661977.">
                                Ortalama Dikey İzdüşüm E[|sin θ|]
                            </span>
                        </td>
                        <td id="tblMeanSin" class="num-col">—</td>
                        <td class="num-col">2/π = 0.63661977</td>
                        <td id="tblMeanSinDiff" class="num-col">—</td>
                    </tr>
                    <tr>
                        <td class="prose-td">
                            <span class="term" tabindex="0"
                                  data-i18n="tbl1_r3"
                                  data-term="Gözlenen Çizgiye Değme Oranı (K / N)"
                                  data-desc="Atılan tüm kibritler içinde herhangi bir paralel çizgiyi kesenlerin oranıdır. Büyük sayılar yasası gereği atış sayısı büyüdükçe 2/π sabitine yaklaşır."
                                  data-term-en="Observed Crossing Rate (K / N)"
                                  data-desc-en="Fraction of all thrown matchsticks that cross a parallel line. By the law of large numbers, this ratio converges to 2/π as N increases.">
                                Gözlenen Çizgiye Değme Oranı (K / N)
                            </span>
                        </td>
                        <td id="tblHitRate" class="num-col">—</td>
                        <td class="num-col">2/π = 0.63661977</td>
                        <td id="tblHitRateDiff" class="num-col">—</td>
                    </tr>
                    <tr>
                        <td class="prose-td">
                            <span class="term" tabindex="0"
                                  data-i18n="tbl1_r4"
                                  data-term="Standart Sapma Skoru (Z-Skoru)"
                                  data-desc="Gözlenen değme sayısının teorik ortalamadan kaç standart sapma (σ) uzakta olduğunu ölçer. -1,96σ ile +1,96σ arasındaki değerler tamamen normal rastgele dalgalanma olarak kabul edilir."
                                  data-term-en="Standard Score (Z-Score)"
                                  data-desc-en="Measures how many standard deviations (σ) the observed crossing count is from its theoretical mean. Values within ±1.96σ represent normal random fluctuation.">
                                Standart Sapma Skoru (Z-Skoru)
                            </span>
                        </td>
                        <td id="tblZScore" class="num-col">—</td>
                        <td class="num-col">0.000σ (±1.96σ)</td>
                        <td id="tblZNote" class="num-col prose-td">—</td>
                    </tr>
                </tbody>
            </table>
            </div>
        </div>

        <div class="diag-layout">
            <div class="panel-card">
                <div class="panel-title">
                    <h3 data-i18n="fig3_title">Şekil 3. Paralel Çizgi Sapmaları (y = 1..5)</h3>
                    <span id="chiLinesStat" class="chi-stat term" tabindex="0"
                          data-term="Ki-Kare (χ²) Tekdüzelik Testi (Çizgiler)"
                          data-desc="5 paralel çizginin her birine eşit sayıda (%20) kibrit değip değmediğini test eder. 4 serbestlik derecesinde %95 güven eşiği 9,49'dur; bu değerin altı konumsal tarafsızlığı doğrular."
                          data-term-en="Chi-Square (χ²) Uniformity Test (Lines)"
                          data-desc-en="Tests whether all 5 parallel lines receive equal crossings (20% each). With 4 degrees of freedom, the 95% critical threshold is 9.49; values below confirm positional unbiasedness.">
                        χ² = — (df=4)
                    </span>
                </div>
                <p class="panel-desc" data-i18n-html="fig3_desc">
                    Beklenen eşit paydan (%20)
                    <span class="term" tabindex="0"
                          data-term="Standartlaştırılmış Sapma z = (O − E) / √E"
                          data-desc="Milyonlarca atışta ham yüzdeler hep %20,00 gibi göründüğü için her çizginin beklenen sayıdan farkı kendi standart hatasına bölünür. Böylece küçük dalgalanmalar her ölçekte açıkça seçilir."
                          data-term-en="Standardized Residual z = (O − E) / √E"
                          data-desc-en="At millions of throws, raw percentages all look like 20.00%. Dividing each line's count difference by its standard error reveals fine-grained fluctuations at every scale.">
                        standartlaştırılmış sapma z = (O − E)/√E
                    </span>.
                    Sola uzayan çubuklar ortalamanın altını, sağa uzayanlar üstünü gösterir; kesikli çizgiler ±2σ sınırıdır.
                </p>
                <div id="lineResiduals" class="residual-list"></div>
                <div class="res-axis">
                    <span></span>
                    <div class="res-axis-labels">
                        <span>-3σ</span><span>-2σ</span><span>0</span><span>+2σ</span><span>+3σ</span>
                    </div>
                    <span style="text-align:right;" data-i18n="fig3_axis">Fark (kibrit) · z</span>
                </div>
            </div>

            <div class="panel-card">
                <div class="panel-title">
                    <h3 data-i18n="fig4_title">Şekil 4. Açı Tekdüzeliği Sapmaları (0°–180°, 18 Dilim)</h3>
                    <span id="chiAnglesStat" class="chi-stat term" tabindex="0"
                          data-term="Ki-Kare (χ²) Tekdüzelik Testi (Açılar)"
                          data-desc="18 adet 10°'lik açı diliminin eşit olasılıkla (%5,56) üretilip üretilmediğini sınar. 17 serbestlik derecesinde %95 güven eşiği 27,59'dur; altında kalması yönlerin tarafsız olduğunu gösterir."
                          data-term-en="Chi-Square (χ²) Uniformity Test (Angles)"
                          data-desc-en="Tests whether all 18 angular bins (10° each) are sampled uniformly (5.56% each). With 17 degrees of freedom, the 95% threshold is 27.59; values below confirm directional unbiasedness.">
                        χ² = — (df=17)
                    </span>
                </div>
                <p class="panel-desc" data-i18n="fig4_desc">
                    Her 10°'lik dilimin beklenen N/18 değerinden z-sapması. Sütunların ±2σ bandı içinde yukarı-aşağı dağılması
                    yönlerin tarafsız üretildiğini doğrular. Ayrıntı için sütunların üzerine gelin.
                </p>
                <div class="canvas-stage">
                    <canvas id="angleCanvas"></canvas>
                    <div id="angleTooltip" class="chart-tooltip"></div>
                </div>
            </div>
        </div>
    </section>

    <!-- BÖLÜM 4: ÖLÇEK KAYITLARI VE MATEMATİKSEL YÖNTEM -->
    <section class="section">
        <div class="section-heading">
            <h2><span class="sec-num">4.</span><span data-i18n="sec4_title">Ölçek Kayıtları ve Matematiksel Yöntem</span></h2>
            <span class="sec-note" data-i18n="sec4_note">Atış ölçeklerine göre yakınsama kayıtları ve deneyin olasılık kuramı</span>
        </div>

        <div class="bottom-layout">
            <div class="panel-card">
                <div class="panel-title">
                    <h3 data-i18n="tbl2_title">Tablo 2. Ölçek Bazlı Kilometre Taşları</h3>
                    <span id="milestoneCount" class="chi-stat">0 kayıt</span>
                </div>
                <p class="panel-desc" data-i18n="tbl2_desc">Belirli atış eşiklerine ulaşıldığı anda kaydedilen anlık π̂ değerleri.</p>
                <div style="overflow-x:auto;">
                    <table class="booktabs">
                        <thead>
                            <tr>
                                <th data-i18n="tbl2_c1">Atış (N)</th>
                                <th class="num-col" data-i18n="tbl2_c2">Değen (K)</th>
                                <th class="num-col" data-i18n="tbl2_c3">Kestirim π̂</th>
                                <th class="num-col" data-i18n="tbl2_c4">Mutlak Sapma</th>
                            </tr>
                        </thead>
                        <tbody id="milestonesBody">
                            <tr><td colspan="4" class="prose-td" style="text-align:center;" data-i18n="loading">Yükleniyor...</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="panel-card methods-prose">
                <div class="panel-title">
                    <h3 data-i18n="methods_title">Matematiksel Yöntem ve Yakınsama</h3>
                </div>
                <p data-i18n-html="methods_p1">
                    <strong>Geometrik Olasılık:</strong> Aralarındaki dik uzaklık <em>d</em> olan paralel doğrulara uzunluğu
                    <em>L = d</em> olan bir kibrit rastgele bırakıldığında, merkezinin en yakın çizgiye uzaklığı <em>y ∈ [0, d/2]</em>
                    ve açısı <em>θ ∈ [0, π)</em> tekdüze dağılır. Kesişim ancak <em>y ≤ (L/2) sin(θ)</em> olduğunda gerçekleşir:
                </p>
                <div class="math-display" data-i18n="methods_math">
                    P(kesişim) = (1/π) ∫₀^π sin(θ) dθ = 2/π ≈ 0.63661977  ⇒  π̂ = 2N / K
                </div>
                <p data-i18n-html="methods_p2">
                    <strong><span class="term" tabindex="0"
                          data-term="Birim Daire Reddetme Örneklemesi"
                          data-desc="π sayısını bulmaya çalışırken rastgele açı için π veya sin/cos kullanmak döngüsel olur. Bunun yerine [-1, 1]² karesinden seçilen (u, v) noktalarının yalnızca u² + v² ≤ 1 koşulunu sağlayanları alınır; elde edilen yön vektörü tam tekdüze açıya sahiptir."
                          data-term-en="Unit-Disk Rejection Sampling"
                          data-desc-en="Using π, sin, or cos to sample random angles while estimating π would be circular. Instead, (u, v) points from [-1, 1]² with u² + v² ≤ 1 yield an exact uniform direction vector.">
                        Döngüsellikten Kaçınma (Birim Daire Reddetme):
                    </span></strong>
                    Rastgele yön üretirken <code>π</code>, <code>sin</code> veya <code>cos</code> hiç kullanılmaz. Birim kare içinde
                    çift rastgelelikle üretilen <em>(u, v)</em> noktalarından birim daire içinde kalanlar kabul edilir ve kesişim
                    doğrudan <code>4 d² (u² + v²) ≤ v²</code> eşitsizliğiyle sınanır.
                </p>
                <p data-i18n-html="methods_p3">
                    <strong><span class="term" tabindex="0"
                          data-term="100 Kat Kuralı (1 / √N Yasası)"
                          data-desc="Binom varyansı gereği hata atış sayısının kareköküyle ters orantılı küçülür. Hatayı 10 kat azaltıp π'de +1 kesin basamak daha kazanmak için atış sayısını 10² = 100 kat artırmak gerekir."
                          data-term-en="100× Rule (1 / √N Law)"
                          data-desc-en="By binomial variance, error decreases inversely with √N. Reducing error by 10× to gain +1 reliable digit of π requires 10² = 100× more throws.">
                        Yakınsama Hızı (100 Kat Kuralı):
                    </span></strong>
                    Delta yöntemi uyarınca tahminin standart hatası <code>σ(π̂) = π √((π − 2) / (2N)) ≈ 2.374 / √N</code>
                    hızında küçülür. Bu nedenle π'de fazladan her bir basamak için yaklaşık 100 kat daha fazla atış gerekir.
                </p>
            </div>
        </div>
    </section>

    <!-- BÖLÜM 5: DENEYİN TARİHÇESİ VE BİLİMSEL MİRASI -->
    <section class="section">
        <div class="section-heading">
            <h2><span class="sec-num">5.</span><span data-i18n="sec5_title">Deneyin Tarihçesi ve Bilimsel Önemi</span></h2>
            <span class="sec-note" data-i18n="sec5_note">1733'ten günümüze geometrik olasılık kuramından modern Monte Carlo simülasyonlarına</span>
        </div>

        <div class="history-grid">
            <div class="panel-card history-prose">
                <div class="panel-title">
                    <h3 data-i18n="hist_title">Üç Yüzyıllık Gelişim Çizgisi</h3>
                </div>
                <p data-i18n-html="hist_intro">
                    Buffon'un iğne (kibrit) problemi, matematik tarihinde <strong>geometrik olasılık</strong> alanının kurucu
                    problemi ve modern <strong>Monte Carlo yöntemlerinin</strong> en eski örneği olarak kabul edilir. Rastgele
                    atılan düz bir çubuk ile çemberin çevre/çap oranı olan <strong>π</strong> sayısı arasında kurulan bu beklenmedik
                    bağ, olasılık kuramını kumar oyunlarından çıkarıp sürekli geometri ve integral hesabıyla buluşturmuştur.
                </p>
                <ol class="timeline">
                    <li>
                        <span class="yr">1733</span>
                        <span class="tl-title" data-i18n="tl1_t">Comte de Buffon ve İlk Sunum</span>
                        <p data-i18n-html="tl1_p">
                            Fransız doğa bilimci ve matematikçi Georges-Louis Leclerc, Comte de Buffon, Paris Kraliyet Bilimler
                            Akademisi'ne döşeme taşlarına madeni para atma (<em>franc-carreau</em>) oyunu üzerine bir bildiri sundu.
                            Çalışma, sonsuz sayıda olası konuma sahip sürekli geometrik nesneler için olasılık hesabı yapan ilk
                            sistematik yaklaşımdı.
                        </p>
                    </li>
                    <li>
                        <span class="yr">1777</span>
                        <span class="tl-title" data-i18n="tl2_t">Essai d'arithmétique morale'de İğne Problemi</span>
                        <p data-i18n-html="tl2_p">
                            Buffon, <em>Histoire Naturelle</em> eserinin ek cildinde ünlü iğne problemini yayımladı: eşit aralıklı
                            paralel çizgilere rastgele bırakılan bir iğnenin çizgiyi kesme olasılığının <code>2L / (πd)</code>
                            olduğunu integral hesabıyla kanıtladı.
                        </p>
                    </li>
                    <li>
                        <span class="yr">1812</span>
                        <span class="tl-title" data-i18n="tl3_t">Pierre-Simon Laplace'ın Tersine Çevirme Fikri</span>
                        <p data-i18n-html="tl3_p">
                            Laplace, <em>Théorie analytique des probabilités</em> adlı başyapıtında problemi dikdörtgen ızgaraya
                            genelleştirdi (Buffon–Laplace problemi) ve deneyi tersten okuyarak çok sayıda atışla <strong>π sayısının
                            deneysel olarak kestirilebileceğini</strong> ilk kez açıkça önerdi.
                        </p>
                    </li>
                    <li>
                        <span class="yr">1850–1864</span>
                        <span class="tl-title" data-i18n="tl4_t">İlk Fiziksel Denemeler: Wolf, Smith ve Yüzbaşı Fox</span>
                        <p data-i18n-html="tl4_p">
                            İsviçreli gökbilimci Rudolf Wolf (1850) 5.000 atışla 3.1596, Ambrose Smith (1855) 3.204 atışla 3.1553
                            buldu. Amerikan İç Savaşı'nda yaralanarak iyileşme sürecine giren Yüzbaşı O. C. Fox (1864) ise boş
                            vakitlerinde yaptığı 1.030 atışta 3.1595 değerine ulaştı.
                        </p>
                    </li>
                    <li>
                        <span class="yr">1860</span>
                        <span class="tl-title" data-i18n="tl5_t">Joseph-Émile Barbier ve "Buffon'un Eriştesi"</span>
                        <p data-i18n-html="tl5_p">
                            Barbier, iğnenin düz olmak zorunda olmadığını; eğrilmiş, bükülmüş hatta kapalı bir halka biçiminde olan
                            <em>L</em> uzunluğundaki herhangi bir eğrinin beklenen kesişim sayısının yine <code>2L / (πd)</code>
                            olduğunu integrale bile başvurmadan beklenti doğrusallığıyla zarif biçimde ispatladı.
                        </p>
                    </li>
                    <li>
                        <span class="yr">1901</span>
                        <span class="tl-title" data-i18n="tl6_t">Mario Lazzarini Vakası ve İstatistiksel Önyargı Dersi</span>
                        <p data-i18n-html="tl6_p">
                            İtalyan matematikçi Mario Lazzarini, 3.408 atış sonunda 1.808 kesişim sayarak <code>3.1415929</code>
                            (ilk 6 basamak doğru) bulduğunu açıkladı. Ancak daha sonra istatistikçiler bu sonucun 3.408 atışta
                            tesadüfen elde edilme olasılığının aşırı düşük olduğuna ve <code>355/113</code> rasyonel yaklaşımına
                            denk gelen durma anının seçilmiş olabileceğine dikkat çekti; bu olay deneysel durma önyargısı
                            (<em>stopping bias</em>) konusunda klasik bir ders örneği haline geldi.
                        </p>
                    </li>
                    <li>
                        <span class="yr" data-i18n="tl7_yr">1940'lar–Günümüz</span>
                        <span class="tl-title" data-i18n="tl7_t">Modern Monte Carlo Yöntemlerinin Öncüsü</span>
                        <p data-i18n-html="tl7_p">
                            Stanislaw Ulam, John von Neumann ve Nicholas Metropolis'in 1940'larda nükleer fizik hesaplamaları için
                            geliştirdiği Monte Carlo simülasyonları, Buffon'un rastgele örnekleme ile deterministik sabit/integral
                            hesaplama ilkesini bilgisayar çağına taşıdı. Bugün parçacık fiziğinden ışın izlemeye (ray tracing) ve
                            finansal risk modellemesine kadar geniş bir alanda kullanılmaktadır.
                        </p>
                    </li>
                </ol>
            </div>

            <div class="panel-card">
                <div class="panel-title">
                    <h3 data-i18n="tbl3_title">Tablo 3. Tarihsel Deneyler Karşılaştırması</h3>
                </div>
                <p class="panel-desc" data-i18n="tbl3_desc">
                    Kâğıt ve fiziksel iğnelerle yapılan tarihsel denemeler ile bu canlı sayısal simülasyonun ölçek karşılaştırması.
                </p>
                <div style="overflow-x:auto;">
                    <table class="booktabs">
                        <thead>
                            <tr>
                                <th data-i18n="tbl3_c1">Deneyci / Yıl</th>
                                <th class="num-col" data-i18n="tbl3_c2">Atış (N)</th>
                                <th class="num-col" data-i18n="tbl3_c3">Bulunan π̂</th>
                                <th class="num-col" data-i18n="tbl3_c4">Sapma</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td class="prose-td">Rudolf Wolf (1850)</td>
                                <td class="num-col">5.000</td>
                                <td class="num-col">3.159600</td>
                                <td class="num-col">0.018007</td>
                            </tr>
                            <tr>
                                <td class="prose-td">Ambrose Smith (1855)</td>
                                <td class="num-col">3.204</td>
                                <td class="num-col">3.155300</td>
                                <td class="num-col">0.013707</td>
                            </tr>
                            <tr>
                                <td class="prose-td">C. De Morgan (1860)</td>
                                <td class="num-col">600</td>
                                <td class="num-col">3.137000</td>
                                <td class="num-col">0.004593</td>
                            </tr>
                            <tr>
                                <td class="prose-td" data-i18n="hist_fox">Yüzbaşı O. C. Fox (1864)</td>
                                <td class="num-col">1.030</td>
                                <td class="num-col">3.159500</td>
                                <td class="num-col">0.017907</td>
                            </tr>
                            <tr>
                                <td class="prose-td">Mario Lazzarini (1901)*</td>
                                <td class="num-col">3.408</td>
                                <td class="num-col">3.141593</td>
                                <td class="num-col">0.0000003</td>
                            </tr>
                            <tr>
                                <td class="prose-td"><strong data-i18n="hist_live_sim">Bu Canlı Simülasyon</strong></td>
                                <td id="histLiveN" class="num-col"><?= fmtTrInt($initN) ?></td>
                                <td id="histLivePi" class="num-col"><?= $initPi > 0 ? number_format($initPi, 6, '.', '') : '—' ?></td>
                                <td id="histLiveErr" class="num-col"><?= $initN > 0 ? number_format($initErr, 6, '.', '') : '—' ?></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p class="gpu-note" style="margin-top:12px;" data-i18n="tbl3_footnote">
                    * Lazzarini'nin 1901 sonucu, durma önyargısı tartışması nedeniyle modern istatistik literatüründe şüpheli örnek olarak anılır.
                </p>
            </div>
        </div>
    </section>

    <footer class="paper-footer">
        <span data-i18n="footer_brand">Buffon'un Kibrit Deneyi · Canlı Sayısal Simülasyon Platformu</span>
        <div class="ctrl-row" style="gap:14px;">
            <span id="footerHeartbeat">Son güncelleme: —</span>
            <a href="https://github.com/djtvyutube/Buffons-needle-simulation" class="footer-link" target="_blank" rel="noopener noreferrer">GitHub</a>
            <button id="btnOpenDisclaimer" class="footer-link" type="button">Sorumluluk Reddi</button>
        </div>
    </footer>
</main>

<!-- GİRİŞ SORUMLULUK REDDİ VE KULLANIM KOŞULLARI -->
<div id="disclaimerModal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="disclaimerTitle">
    <div class="modal-box">
        <h3 id="disclaimerTitle">Sorumluluk Reddi ve Kullanım Koşulları</h3>
        <p data-i18n="disc_intro">
            Bu deney platformunu kullanmaya başlamadan önce aşağıdaki koşulları okumanız ve onaylamanız gerekmektedir:
        </p>
        <ol class="disclaimer-list">
            <li data-i18n-html="disc_1">
                <strong>Eğitim ve Gösterim Niteliği:</strong> Bu site yalnızca olasılık kuramı ve Monte Carlo yöntemlerini
                görselleştirmek amacıyla eğitim ve deneysel gösterim için "olduğu gibi" (as-is) sunulmaktadır. Üretilen sayısal
                kestirimler ticari, mühendislik veya kritik kararlara dayanak olarak kullanılamaz.
            </li>
            <li data-i18n-html="disc_2">
                <strong>Yerel Donanım (GPU / CPU) Sorumluluğu:</strong> İsteğe bağlı GPU Hesaplama Modülü ve tarayıcı içi
                yüksek adetli manuel simülasyonlar tamamen sizin seçiminizle kendi cihazınızda (ekran kartı, işlemci, bellek)
                çalıştırılır. Çok yüksek sayılar girilmesinden kaynaklanabilecek geçici yavaşlama, ısınma, pil tüketimi,
                tarayıcı kapanması veya donanım kaynaklı herhangi bir aksaklıktan site sahibi ve geliştiricisi hiçbir şekilde
                sorumlu tutulamaz.
            </li>
            <li data-i18n-html="disc_3">
                <strong>Kesintisizlik ve Veri Garantisi Olmaması:</strong> Sunucu bakımı, sıfırlama veya bağlantı kesintileri
                nedeniyle verilerin değişmesi ya da durmasından dolayı herhangi bir garanti verilmez.
            </li>
            <li data-i18n-html="disc_4">
                <strong>Doğrulamalı Katkı ve Güvenlik:</strong> Sunucuya gönderilen isteğe bağlı GPU katkıları kriptografik
                doğrulama ve hız sınırlarına tabidir; manipülasyon girişimleri otomatik olarak reddedilir.
            </li>
        </ol>
        <label class="modal-check">
            <input id="disclaimerCheckbox" type="checkbox">
            <span data-i18n="disc_check">Yukarıdaki sorumluluk reddi metnini okudum, anladım ve platformun kullanımından doğabilecek tüm sorumluluğun tarafıma ait olduğunu kabul ediyorum.</span>
        </label>
        <div class="modal-actions">
            <button id="btnAcceptDisclaimer" class="btn primary" type="button" disabled data-i18n="btnAcceptDisclaimer">Kabul Ediyorum ve Deneye Gir</button>
        </div>
    </div>
</div>

<!-- 1 MİLYON MANUEL KİLİT ONAY DİYALOĞU -->
<div id="unlockModal" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="unlockModalTitle">
    <div class="modal-box">
        <h3 id="unlockModalTitle" data-i18n="unlock_title">1.000.000 Manuel Atış Kilidini Aç</h3>
        <p data-i18n="unlock_body">
            Bu seçenek tarayıcı işlemcisinde (CPU) tek seferde 1.000.000 rastgele kibrit hesaplar.
            Zayıf cihazlarda yanlışlıkla tetiklenmemesi için varsayılan olarak kilitlidir.
            Daha yüksek adetler için üst şeritten ayrı GPU Hesaplama Modülünü açabilirsiniz.
        </p>
        <label class="modal-check">
            <input id="unlockCheckbox" type="checkbox">
            <span data-i18n="unlock_check">1.000.000 manuel kibrit seçeneğinin kilidini açmayı onaylıyorum.</span>
        </label>
        <div class="modal-actions">
            <button id="btnCancelUnlock" class="btn" type="button" data-i18n="unlock_cancel">Vazgeç</button>
            <button id="btnConfirmUnlock" class="btn primary" type="button" disabled data-i18n="unlock_confirm">Onayla ve Kilidi Aç</button>
        </div>
    </div>
</div>

<script>
(() => {
    const REAL_PI = 3.14159265358979323846;
    const REAL_PI_STR = "3.1415926535897932384626433832795028841971693993751058209749445923078164062862089986280348253421170679";
    const THEORETICAL_P = 2 / REAL_PI;
    const Z_95 = 1.959963984540054;
    const DISCLAIMER_KEY = 'kibrit_disclaimer_accepted_v1';
    const ALLOW_EXTERNAL_GPU = <?= $allowExternalGpu ? 'true' : 'false' ?>;
    const PAGE_TOKEN = <?= json_encode($pageClientToken, JSON_UNESCAPED_SLASHES) ?>;

    const els = {
        termPopover: document.getElementById('termPopover'),
        liveText: document.getElementById('liveText'),
        headerSpeed: document.getElementById('headerSpeed'),
        headerRng: document.getElementById('headerRng'),
        headerUptime: document.getElementById('headerUptime'),
        footerHeartbeat: document.getElementById('footerHeartbeat'),
        btnLangTr: document.getElementById('btnLangTr'),
        btnLangEn: document.getElementById('btnLangEn'),
        btnThemeSystem: document.getElementById('btnThemeSystem'),
        piReferenceLine: document.getElementById('piReferenceLine'),
        btnThemeLight: document.getElementById('btnThemeLight'),
        btnThemeDark: document.getElementById('btnThemeDark'),
        btnToggleGpu: document.getElementById('btnToggleGpu'),
        btnCloseGpu: document.getElementById('btnCloseGpu'),
        gpuToggleState: document.getElementById('gpuToggleState'),
        gpuSection: document.getElementById('gpuSection'),
        gpuStatusLine: document.getElementById('gpuStatusLine'),
        gpuCustomCount: document.getElementById('gpuCustomCount'),
        btnGpuRun: document.getElementById('btnGpuRun'),
        btnGpuStop: document.getElementById('btnGpuStop'),
        btnGpuReset: document.getElementById('btnGpuReset'),
        chkGpuAutoSubmit: document.getElementById('chkGpuAutoSubmit'),
        gpuSubmitStatus: document.getElementById('gpuSubmitStatus'),
        gpuProgressBox: document.getElementById('gpuProgressBox'),
        gpuProgressText: document.getElementById('gpuProgressText'),
        gpuProgressPct: document.getElementById('gpuProgressPct'),
        gpuProgressFill: document.getElementById('gpuProgressFill'),
        gpuResN: document.getElementById('gpuResN'),
        gpuResK: document.getElementById('gpuResK'),
        gpuResPi: document.getElementById('gpuResPi'),
        gpuResErr: document.getElementById('gpuResErr'),
        gpuResSpeed: document.getElementById('gpuResSpeed'),
        gpuResTime: document.getElementById('gpuResTime'),
        piDisplay: document.getElementById('piDisplay'),
        matchedDigitsBadge: document.getElementById('matchedDigitsBadge'),
        formulaN: document.getElementById('formulaN'),
        formulaK: document.getElementById('formulaK'),
        formulaResult: document.getElementById('formulaResult'),
        statTotal: document.getElementById('statTotal'),
        statBatchInfo: document.getElementById('statBatchInfo'),
        statHits: document.getElementById('statHits'),
        statHitRatio: document.getElementById('statHitRatio'),
        statError: document.getElementById('statError'),
        statBest: document.getElementById('statBest'),
        statGpuContrib: document.getElementById('statGpuContrib'),
        statGpuContribSub: document.getElementById('statGpuContribSub'),
        piCiInfo: document.getElementById('piCiInfo'),
        piStdInfo: document.getElementById('piStdInfo'),
        boardCanvas: document.getElementById('boardCanvas'),
        chartCanvas: document.getElementById('chartCanvas'),
        chartTooltip: document.getElementById('chartTooltip'),
        chartRangeInfo: document.getElementById('chartRangeInfo'),
        chartCaption: document.getElementById('chartCaption'),
        chartModeLog: document.getElementById('chartModeLog'),
        chartModeRecent: document.getElementById('chartModeRecent'),
        chartModeError: document.getElementById('chartModeError'),
        chartModeFree: document.getElementById('chartModeFree'),
        freeControls: document.getElementById('freeControls'),
        btnFreeZoomIn: document.getElementById('btnFreeZoomIn'),
        btnFreeZoomOut: document.getElementById('btnFreeZoomOut'),
        btnFreeReset: document.getElementById('btnFreeReset'),
        angleCanvas: document.getElementById('angleCanvas'),
        angleTooltip: document.getElementById('angleTooltip'),
        tabLive: document.getElementById('tabLive'),
        tabSandbox: document.getElementById('tabSandbox'),
        sandboxBar: document.getElementById('sandboxBar'),
        sandboxProgressWrap: document.getElementById('sandboxProgressWrap'),
        sandboxProgressText: document.getElementById('sandboxProgressText'),
        sandboxProgressPct: document.getElementById('sandboxProgressPct'),
        sandboxProgressFill: document.getElementById('sandboxProgressFill'),
        sbN: document.getElementById('sbN'),
        sbK: document.getElementById('sbK'),
        sbPi: document.getElementById('sbPi'),
        sbErr: document.getElementById('sbErr'),
        btnDrop1M: document.getElementById('btnDrop1M'),
        btnRelock1M: document.getElementById('btnRelock1M'),
        btnSandboxReset: document.getElementById('btnSandboxReset'),
        btnAnimToggle: document.getElementById('btnAnimToggle'),
        btnSparks: document.getElementById('btnSparks'),
        densitySelect: document.getElementById('densitySelect'),
        zStatusText: document.getElementById('zStatusText'),
        tblCi95: document.getElementById('tblCi95'),
        tblCiNote: document.getElementById('tblCiNote'),
        tblMeanSin: document.getElementById('tblMeanSin'),
        tblMeanSinDiff: document.getElementById('tblMeanSinDiff'),
        tblHitRate: document.getElementById('tblHitRate'),
        tblHitRateDiff: document.getElementById('tblHitRateDiff'),
        tblZScore: document.getElementById('tblZScore'),
        tblZNote: document.getElementById('tblZNote'),
        chiLinesStat: document.getElementById('chiLinesStat'),
        lineResiduals: document.getElementById('lineResiduals'),
        chiAnglesStat: document.getElementById('chiAnglesStat'),
        milestonesBody: document.getElementById('milestonesBody'),
        milestoneCount: document.getElementById('milestoneCount'),
        histLiveN: document.getElementById('histLiveN'),
        histLivePi: document.getElementById('histLivePi'),
        histLiveErr: document.getElementById('histLiveErr'),
        disclaimerModal: document.getElementById('disclaimerModal'),
        disclaimerCheckbox: document.getElementById('disclaimerCheckbox'),
        btnAcceptDisclaimer: document.getElementById('btnAcceptDisclaimer'),
        btnOpenDisclaimer: document.getElementById('btnOpenDisclaimer'),
        unlockModal: document.getElementById('unlockModal'),
        unlockCheckbox: document.getElementById('unlockCheckbox'),
        btnCancelUnlock: document.getElementById('btnCancelUnlock'),
        btnConfirmUnlock: document.getElementById('btnConfirmUnlock'),
    };

    function openDisclaimer(requireAccept) {
        els.disclaimerCheckbox.checked = !requireAccept;
        els.btnAcceptDisclaimer.disabled = requireAccept;
        els.btnAcceptDisclaimer.textContent = requireAccept
            ? L('Kabul Ediyorum ve Deneye Gir', 'I Accept and Enter')
            : L('Kapat', 'Close');
        els.disclaimerModal.classList.add('show');
        document.body.classList.add('modal-open');
    }

    function closeDisclaimer() {
        els.disclaimerModal.classList.remove('show');
        document.body.classList.remove('modal-open');
    }

    els.disclaimerCheckbox.addEventListener('change', () => {
        els.btnAcceptDisclaimer.disabled = !els.disclaimerCheckbox.checked;
    });

    els.btnAcceptDisclaimer.addEventListener('click', () => {
        if (!els.disclaimerCheckbox.checked) return;
        try { localStorage.setItem(DISCLAIMER_KEY, '1'); } catch (_e) {}
        closeDisclaimer();
    });

    els.btnOpenDisclaimer.addEventListener('click', () => openDisclaimer(false));

    function showTermPopover(el) {
        const useEn = app.lang === 'en';
        const title = (useEn && el.getAttribute('data-term-en')) || el.getAttribute('data-term') || '';
        const desc = (useEn && el.getAttribute('data-desc-en')) || el.getAttribute('data-desc') || '';
        if (!desc) return;
        els.termPopover.innerHTML = `<strong>${title}</strong>${desc}`;
        els.termPopover.style.display = 'block';
        const r = el.getBoundingClientRect();
        const pw = els.termPopover.offsetWidth || 300;
        const ph = els.termPopover.offsetHeight || 80;
        let left = r.left + r.width / 2 - pw / 2;
        left = Math.max(10, Math.min(window.innerWidth - pw - 10, left));
        let top = r.top - ph - 10;
        if (top < 10) top = r.bottom + 10;
        els.termPopover.style.left = `${Math.round(left)}px`;
        els.termPopover.style.top = `${Math.round(top)}px`;
    }

    function hideTermPopover() {
        els.termPopover.style.display = 'none';
    }

    function bindTermPopovers(root = document) {
        root.querySelectorAll('.term').forEach((el) => {
            if (el.dataset.termBound) return;
            el.dataset.termBound = '1';
            el.addEventListener('mouseenter', () => showTermPopover(el));
            el.addEventListener('mouseleave', hideTermPopover);
            el.addEventListener('focus', () => showTermPopover(el));
            el.addEventListener('blur', hideTermPopover);
            el.addEventListener('click', (e) => {
                e.stopPropagation();
                if (els.termPopover.style.display === 'block') hideTermPopover();
                else showTermPopover(el);
            });
        });
    }
    bindTermPopovers(document);
    document.addEventListener('click', hideTermPopover);
    window.addEventListener('scroll', hideTermPopover, { passive: true });

    const lineRowEls = [];
    for (let i = 1; i <= 5; i++) {
        const row = document.createElement('div');
        row.className = 'res-row';
        row.innerHTML = `
            <span class="res-line-lbl">Çizgi ${i}</span>
            <div class="res-track">
                <div class="res-mark-neg"></div>
                <div class="res-zero"></div>
                <div class="res-mark-pos"></div>
                <div class="res-bar pos" style="left:50%;width:0%;"></div>
            </div>
            <span class="res-num">—</span>`;
        els.lineResiduals.appendChild(row);
        lineRowEls.push({
            lbl: row.querySelector('.res-line-lbl'),
            bar: row.querySelector('.res-bar'),
            num: row.querySelector('.res-num'),
            row,
        });
    }

    const app = {
        lang: 'tr',
        lastApiData: null,
        mode: 'live',
        chartMode: 'log', // 'log' | 'recent' | 'error' | 'free'
        animEnabled: true,
        showSparks: true,
        maxVisibleSticks: 300,
        lastStickId: 0,
        board: { width: 10, height: 6, lines: [1, 2, 3, 4, 5] },
        liveSticks: [],
        pendingQueue: [],
        history: [],
        milestones: [],
        diagnostics: null,
        chartPointsScreen: [],
        angleBarRects: [],
        freeView: null, // { logMin, logMax, yMin, yMax }
        freeDrag: null,
        themePref: 'system',
        sandbox: { n: 0, k: 0, sticks: [], busy: false, unlocked1M: false },
        gpu: {
            open: false,
            busy: false,
            abort: false,
            totalN: 0n,
            totalK: 0n,
            lastVerifiableJob: null, // { jobId, sig, wgCount, passes, wgMap, submitted }
        },
        pollInFlight: false,
    };

    const L = (tr, en) => (app.lang === 'en' ? en : tr);
    const fmtInt = (n) => Math.round(n || 0).toLocaleString(app.lang === 'en' ? 'en-US' : 'tr-TR');
    function fmtBigIntTr(v) {
        const sep = app.lang === 'en' ? ',' : '.';
        return BigInt(v).toString().replace(/\B(?=(\d{3})+(?!\d))/g, sep);
    }
    function fmtCompact(n) {
        if (app.lang === 'en') {
            if (n >= 1e12) return (n / 1e12).toFixed(1) + 'T';
            if (n >= 1e9) return (n / 1e9).toFixed(1) + 'B';
            if (n >= 1e6) return (n / 1e6).toFixed(1) + 'M';
            if (n >= 1e3) return (n / 1e3).toFixed(0) + 'K';
            return String(Math.round(n));
        }
        if (n >= 1e12) return (n / 1e12).toFixed(1).replace('.', ',') + ' Tn';
        if (n >= 1e9) return (n / 1e9).toFixed(1).replace('.', ',') + ' Mr';
        if (n >= 1e6) return (n / 1e6).toFixed(1).replace('.', ',') + ' Mn';
        if (n >= 1e3) return (n / 1e3).toFixed(0) + ' B';
        return String(Math.round(n));
    }
    function fmtDuration(sec) {
        const s = Math.max(0, Math.floor(sec || 0));
        const d = Math.floor(s / 86400);
        const h = Math.floor((s % 86400) / 3600);
        const m = Math.floor((s % 3600) / 60);
        const rem = s % 60;
        if (d > 0) return `${d}g ${h}s ${m}dk`;
        if (h > 0) return `${h}s ${m}dk ${rem}sn`;
        if (m > 0) return `${m}dk ${rem}sn`;
        return `${rem}sn`;
    }
    function formatSpeedTr(perSec) {
        if (perSec >= 1e12) return `${(perSec / 1e12).toFixed(2).replace('.', ',')} Trilyon/sn`;
        if (perSec >= 1e9) return `${(perSec / 1e9).toFixed(2).replace('.', ',')} Milyar/sn`;
        if (perSec >= 1e6) return `${(perSec / 1e6).toFixed(1).replace('.', ',')} Milyon/sn`;
        if (perSec >= 1e3) return `${(perSec / 1e3).toFixed(1).replace('.', ',')} Bin/sn`;
        return `${Math.round(perSec)}/sn`;
    }
    function wilsonCi95(n, k) {
        if (n <= 0 || k <= 0) return null;
        const p = k / n;
        const z2 = Z_95 * Z_95;
        const denom = 1 + z2 / n;
        const center = (p + z2 / (2 * n)) / denom;
        const margin = (Z_95 * Math.sqrt((p * (1 - p)) / n + z2 / (4 * n * n))) / denom;
        return [2 / Math.min(1, center + margin), 2 / Math.max(1e-12, center - margin)];
    }

    function renderColoredPiStr(piStr) {
        if (!piStr || piStr === '—') return { html: '<span class="d-tail">—</span>', matchedDigits: 0 };
        let matchedDigits = 0, diverged = false, html = '';
        for (let i = 0; i < piStr.length; i++) {
            const ch = piStr[i];
            if (ch === '.') { html += `<span class="${diverged ? 'd-tail' : 'd-match'}">.</span>`; continue; }
            if (!diverged && i < REAL_PI_STR.length && ch === REAL_PI_STR[i]) {
                matchedDigits++;
                html += `<span class="d-match">${ch}</span>`;
            } else if (!diverged) {
                diverged = true;
                html += `<span class="d-diff">${ch}</span>`;
            } else {
                html += `<span class="d-tail">${ch}</span>`;
            }
        }
        return { html, matchedDigits };
    }

    function renderColoredPi(piVal, decimals = 10) {
        if (!piVal || !Number.isFinite(piVal)) return { html: '<span class="d-tail">0.0000000000</span>', matchedDigits: 0 };
        return renderColoredPiStr(piVal.toFixed(decimals));
    }

    function bigIntPiString(nBig, kBig, decimals = 12) {
        if (kBig <= 0n) return '—';
        const scale = 10n ** BigInt(decimals);
        const scaled = (2n * nBig * scale + (kBig / 2n)) / kBig;
        return `${(scaled / scale).toString()}.${(scaled % scale).toString().padStart(decimals, '0')}`;
    }

    function parseBigIntCount(raw) {
        let s = String(raw || '').trim().toLowerCase();
        if (!s) return 0n;
        let multPow = 0;
        if (s.endsWith('trilyon')) { multPow = 12; s = s.slice(0, -7).trim(); }
        else if (s.endsWith('milyar')) { multPow = 9; s = s.slice(0, -6).trim(); }
        else if (s.endsWith('milyon')) { multPow = 6; s = s.slice(0, -6).trim(); }
        else if (s.endsWith('tn') || s.endsWith('t')) { multPow = 12; s = s.replace(/(tn|t)$/, '').trim(); }
        else if (s.endsWith('mr') || s.endsWith('b')) { multPow = 9; s = s.replace(/(mr|b)$/, '').trim(); }
        else if (s.endsWith('mn') || s.endsWith('m')) { multPow = 6; s = s.replace(/(mn|m)$/, '').trim(); }
        else if (s.endsWith('k')) { multPow = 3; s = s.slice(0, -1).trim(); }

        if (multPow > 0) {
            s = s.replace(/[\s_]/g, '').replace(',', '.');
            if (!/^\d+(\.\d+)?$/.test(s)) return 0n;
            const parts = s.split('.');
            const whole = parts[0];
            const frac = (parts[1] || '').slice(0, multPow);
            return BigInt(whole + frac + '0'.repeat(multPow - frac.length));
        }
        const digits = s.replace(/[\s.,_]/g, '');
        if (!/^\d+$/.test(digits)) return 0n;
        return BigInt(digits);
    }

    const sysDarkQuery = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;

    function isDarkTheme() {
        return document.documentElement.getAttribute('data-theme') === 'dark';
    }

    function applyThemePref(pref) {
        app.themePref = pref;
        const dark = pref === 'dark' || (pref === 'system' && sysDarkQuery && sysDarkQuery.matches);
        if (dark) document.documentElement.setAttribute('data-theme', 'dark');
        else document.documentElement.removeAttribute('data-theme');

        els.btnThemeSystem.classList.toggle('active', pref === 'system');
        els.btnThemeLight.classList.toggle('active', pref === 'light');
        els.btnThemeDark.classList.toggle('active', pref === 'dark');
        try { localStorage.setItem('kibrit_theme', pref); } catch (_e) {}
        drawBoard();
        drawChart();
        drawAngleResiduals();
    }

    els.btnThemeSystem.addEventListener('click', () => applyThemePref('system'));
    els.btnThemeLight.addEventListener('click', () => applyThemePref('light'));
    els.btnThemeDark.addEventListener('click', () => applyThemePref('dark'));
    if (sysDarkQuery) {
        sysDarkQuery.addEventListener('change', () => {
            if (app.themePref === 'system') applyThemePref('system');
        });
    }

    function getCanvasPalette() {
        if (isDarkTheme()) {
            return {
                bg: '#171715', axis: '#d6d2c8', grid: '#2b2a25', gridSub: '#23221e',
                dash: '#57544c', label: '#a8a296', labelMuted: '#8a857b',
                blue: '#60a5fa', crimson: '#f87171', green: '#4ade80', amber: '#facc15',
                envOuter: 'rgba(96, 165, 250, 0.09)', envInner: 'rgba(96, 165, 250, 0.16)',
                boardLine: '#4a4842', boardLineText: '#78746b', scaleInk: '#a8a296',
                woodCross: (a) => `rgba(235, 198, 138, ${(0.92 * a).toFixed(3)})`,
                woodMiss: (a) => `rgba(168, 156, 136, ${(0.45 * a).toFixed(3)})`,
                tipCross: (a) => `rgba(248, 113, 113, ${(0.96 * a).toFixed(3)})`,
                tipMiss: (a) => `rgba(200, 115, 115, ${(0.48 * a).toFixed(3)})`,
                spark: (a) => `rgba(74, 222, 128, ${(0.95 * a).toFixed(3)})`,
            };
        }
        return {
            bg: '#fcfbf8', axis: '#1a1a1a', grid: '#e7e2d7', gridSub: '#efeae0',
            dash: '#b5afa2', label: '#52525b', labelMuted: '#737373',
            blue: '#1d4ed8', crimson: '#b91c1c', green: '#15803d', amber: '#a16207',
            envOuter: 'rgba(29, 78, 216, 0.06)', envInner: 'rgba(29, 78, 216, 0.11)',
            boardLine: '#9ca3af', boardLineText: '#94a3b8', scaleInk: '#52525b',
            woodCross: (a) => `rgba(120, 53, 15, ${(0.88 * a).toFixed(3)})`,
            woodMiss: (a) => `rgba(161, 148, 128, ${(0.55 * a).toFixed(3)})`,
            tipCross: (a) => `rgba(185, 28, 28, ${(0.95 * a).toFixed(3)})`,
            tipMiss: (a) => `rgba(185, 110, 110, ${(0.52 * a).toFixed(3)})`,
            spark: (a) => `rgba(21, 128, 61, ${(0.92 * a).toFixed(3)})`,
        };
    }

    function resizeCanvas(canvas) {
        const dpr = Math.min(window.devicePixelRatio || 1, 2);
        const rect = canvas.getBoundingClientRect();
        const w = Math.max(200, Math.round(rect.width));
        const h = Math.max(120, Math.round(rect.height));
        if (canvas.width !== Math.round(w * dpr) || canvas.height !== Math.round(h * dpr)) {
            canvas.width = Math.round(w * dpr);
            canvas.height = Math.round(h * dpr);
        }
        const ctx = canvas.getContext('2d');
        ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
        return { ctx, w, h };
    }

    function updateDiagnostics(st, diag) {
        const ciLow = st.pi_ci95_low, ciHigh = st.pi_ci95_high;
        if (ciLow != null && ciHigh != null) {
            const ciStr = `[${Number(ciLow).toFixed(6)}, ${Number(ciHigh).toFixed(6)}]`;
            els.piCiInfo.textContent = ciStr;
            els.tblCi95.textContent = ciStr;
            els.tblCiNote.textContent = (REAL_PI >= ciLow && REAL_PI <= ciHigh)
                ? L('Gerçek π aralık içinde', 'True π within interval')
                : L('Geçici sınır dışı salınım', 'Temporary boundary excursion');
        }
        const meanSin = Number(st.mean_abs_sin || 0);
        if (meanSin > 0) {
            const diffSin = meanSin - THEORETICAL_P;
            els.tblMeanSin.textContent = meanSin.toFixed(8);
            els.tblMeanSinDiff.textContent = `${diffSin >= 0 ? '+' : ''}${diffSin.toFixed(8)}`;
        }
        const hitRate = Number(st.hit_ratio || 0);
        if (hitRate > 0) {
            const diffHr = hitRate - THEORETICAL_P;
            els.tblHitRate.textContent = hitRate.toFixed(8);
            els.tblHitRateDiff.textContent = `${diffHr >= 0 ? '+' : ''}${diffHr.toFixed(8)}`;
        }
        const z = Number(st.z_score || 0);
        const absZ = Math.abs(z);
        els.tblZScore.textContent = `${z >= 0 ? '+' : ''}${z.toFixed(3)}σ`;
        els.tblZNote.textContent = absZ <= 1.96
            ? L('Normal (%95 güven bandı)', 'Normal (95% confidence band)')
            : (absZ <= 2.58 ? L('Hafif sapma (%99 bandı)', 'Mild deviation (99% band)') : L('Geçici uç dalgalanma', 'Temporary tail fluctuation'));
        els.zStatusText.textContent = `Z = ${z >= 0 ? '+' : ''}${z.toFixed(2)}σ · ${absZ <= 1.96 ? 'Normal' : L('Salınım', 'Excursion')}`;

        if (!diag) return;
        app.diagnostics = diag;

        const lh = diag.line_hits || [];
        const lSum = lh.reduce((a, b) => a + b, 0);
        if (lSum > 0 && lh.length === 5) {
            const expected = lSum / 5;
            const std = Math.sqrt(expected * (1 - 1 / 5));
            for (let i = 0; i < 5; i++) {
                const diff = lh[i] - expected;
                const zi = std > 0 ? diff / std : 0;
                const clampedZ = Math.max(-3, Math.min(3, zi));
                const halfPct = (Math.abs(clampedZ) / 3) * 50;
                const bar = lineRowEls[i].bar;
                bar.className = 'res-bar ' + (zi >= 0 ? 'pos' : 'neg');
                bar.style.left = zi >= 0 ? '50%' : `${(50 - halfPct).toFixed(2)}%`;
                bar.style.width = `${halfPct.toFixed(2)}%`;
                const sign = diff >= 0 ? '+' : '';
                const pctStr = app.lang === 'en' ? `${((lh[i] / lSum) * 100).toFixed(4)}%` : `%${((lh[i] / lSum) * 100).toFixed(4).replace('.', ',')}`;
                lineRowEls[i].lbl.textContent = L(`Çizgi ${i + 1}`, `Line ${i + 1}`);
                lineRowEls[i].num.textContent = `${sign}${fmtInt(Math.round(diff))} · ${zi >= 0 ? '+' : ''}${zi.toFixed(2)}σ`;
                lineRowEls[i].row.title = L(
                    `Çizgi ${i + 1}: ${fmtInt(lh[i])} değme (${pctStr}), fark ${sign}${fmtInt(Math.round(diff))}`,
                    `Line ${i + 1}: ${fmtInt(lh[i])} hits (${pctStr}), diff ${sign}${fmtInt(Math.round(diff))}`
                );
            }
        }
        if (diag.chi2_lines != null) {
            const pass = diag.chi2_lines <= (diag.chi2_lines_crit95 || 9.488);
            els.chiLinesStat.textContent = `χ² = ${diag.chi2_lines.toFixed(2)} / ${diag.chi2_lines_crit95} (${pass ? L('Tekdüze', 'Uniform') : L('Sapma', 'Deviation')})`;
        }
        if (diag.chi2_angles != null) {
            const pass = diag.chi2_angles <= (diag.chi2_angles_crit95 || 27.587);
            els.chiAnglesStat.textContent = `χ² = ${diag.chi2_angles.toFixed(2)} / ${diag.chi2_angles_crit95} (${pass ? L('Tekdüze', 'Uniform') : L('Sapma', 'Deviation')})`;
        }
        drawAngleResiduals();
    }

    function drawAngleResiduals() {
        const { ctx, w, h } = resizeCanvas(els.angleCanvas);
        const pal = getCanvasPalette();
        const pad = { top: 18, right: 14, bottom: 26, left: 40 };
        const pw = Math.max(40, w - pad.left - pad.right);
        const ph = Math.max(40, h - pad.top - pad.bottom);

        ctx.fillStyle = pal.bg;
        ctx.fillRect(0, 0, w, h);

        const ab = app.diagnostics && app.diagnostics.angle_bins;
        app.angleBarRects = [];
        if (!ab || ab.length !== 18) return;
        const total = ab.reduce((a, b) => a + b, 0);
        if (total <= 0) return;

        const expected = total / 18;
        const std = Math.sqrt(expected * (1 - 1 / 18));
        const zVals = ab.map((c) => (std > 0 ? (c - expected) / std : 0));
        const maxAbs = Math.max(2.6, Math.min(4.5, Math.ceil(Math.max(...zVals.map(Math.abs)) * 1.15 * 2) / 2));
        const yOf = (z) => pad.top + ((maxAbs - Math.max(-maxAbs, Math.min(maxAbs, z))) / (2 * maxAbs)) * ph;

        ctx.font = '500 10px ui-monospace, monospace';
        ctx.textAlign = 'right';
        ctx.textBaseline = 'middle';
        for (const zTick of [-2, 0, 2]) {
            const py = yOf(zTick);
            ctx.save();
            if (zTick === 0) { ctx.strokeStyle = pal.axis; ctx.lineWidth = 1.1; }
            else { ctx.setLineDash([4, 3]); ctx.strokeStyle = pal.dash; ctx.lineWidth = 1; }
            ctx.beginPath(); ctx.moveTo(pad.left, py); ctx.lineTo(pad.left + pw, py); ctx.stroke();
            ctx.restore();
            ctx.fillStyle = zTick === 0 ? pal.axis : pal.labelMuted;
            ctx.fillText(zTick === 0 ? '0' : `${zTick > 0 ? '+' : ''}${zTick}σ`, pad.left - 6, py);
        }

        const slotW = pw / 18;
        const barW = Math.max(4, slotW - 4);
        const yZero = yOf(0);
        for (let i = 0; i < 18; i++) {
            const zi = zVals[i];
            const x = pad.left + i * slotW + (slotW - barW) / 2;
            const yVal = yOf(zi);
            ctx.fillStyle = Math.abs(zi) > 2 ? pal.amber : (zi >= 0 ? pal.blue : pal.crimson);
            ctx.fillRect(x, Math.min(yZero, yVal), barW, Math.max(1.5, Math.abs(yVal - yZero)));
            app.angleBarRects.push({
                x: pad.left + i * slotW, w: slotW, idx: i,
                count: ab[i], diff: ab[i] - expected, z: zi, pct: (ab[i] / total) * 100,
            });
        }

        ctx.fillStyle = pal.labelMuted;
        ctx.textAlign = 'center';
        ctx.textBaseline = 'top';
        for (const deg of [0, 30, 60, 90, 120, 150, 180]) {
            ctx.fillText(`${deg}°`, pad.left + (deg / 180) * pw, pad.top + ph + 7);
        }
    }

    els.angleCanvas.addEventListener('mousemove', (e) => {
        if (!app.angleBarRects.length) return;
        const rect = els.angleCanvas.getBoundingClientRect();
        const mx = e.clientX - rect.left;
        const hit = app.angleBarRects.find((b) => mx >= b.x && mx <= b.x + b.w);
        if (hit) {
            const sign = hit.diff >= 0 ? '+' : '';
            els.angleTooltip.style.display = 'block';
            els.angleTooltip.innerHTML =
                `${L('Dilim', 'Bin')}: ${hit.idx * 10}°–${(hit.idx + 1) * 10}°<br>` +
                `${L('Atış', 'Throws')}: ${fmtInt(hit.count)} (${app.lang === 'en' ? hit.pct.toFixed(4) + '%' : '%' + hit.pct.toFixed(4).replace('.', ',')})<br>` +
                `${L('Fark', 'Diff')}: ${sign}${fmtInt(Math.round(hit.diff))} (${hit.z >= 0 ? '+' : ''}${hit.z.toFixed(2)}σ)`;
            const tipW = els.angleTooltip.offsetWidth || 170;
            els.angleTooltip.style.left = Math.min(rect.width - tipW - 8, Math.max(8, mx + 10)) + 'px';
            els.angleTooltip.style.top = '10px';
        } else {
            els.angleTooltip.style.display = 'none';
        }
    });
    els.angleCanvas.addEventListener('mouseleave', () => { els.angleTooltip.style.display = 'none'; });

    function updateTelemetry(data) {
        app.lastApiData = data;
        const alive = Boolean(data.alive);
        els.liveText.textContent = alive ? L('Çalışıyor', 'Running') : L('Bekleniyor', 'Waiting');
        els.liveText.className = 'status-word' + (alive ? '' : ' offline');

        const eng = data.engine || {};
        const st = data.stats || {};
        if (data.board) app.board = data.board;

        els.headerSpeed.textContent = `${fmtInt(eng.throws_per_sec || 0)}${L('/sn', '/s')}`;
        els.headerUptime.textContent = fmtDuration(eng.uptime_sec);
        els.footerHeartbeat.textContent = L(
            `Son güncelleme: ${Number(data.heartbeat_age_ms || 0)} ms önce`,
            `Last update: ${Number(data.heartbeat_age_ms || 0)} ms ago`
        );

        const piVal = Number(st.pi_estimate || 0);
        const totalN = Number(st.total_throws || 0);
        const hitsK = Number(st.crossing_hits || 0);
        // Dinamik genişleyen sonsuz-hassasiyetli π gösterimi (eşleşen basamak + 6 basamak daha açılır)
        let colored = { html: '<span class="d-tail">0.0000000000</span>', matchedDigits: 0 };
        if (totalN > 0 && hitsK > 0) {
            const fullPiStr = bigIntPiString(BigInt(totalN), BigInt(hitsK), 60);
            const probe = renderColoredPiStr(fullPiStr);
            const showDec = Math.min(60, Math.max(10, probe.matchedDigits + 6));
            const dynamicStr = bigIntPiString(BigInt(totalN), BigInt(hitsK), showDec);
            colored = renderColoredPiStr(dynamicStr);
            if (els.piReferenceLine) {
                const refSlice = REAL_PI_STR.slice(0, 2 + showDec);
                els.piReferenceLine.textContent = `${L('Referans değer', 'Reference value')}: π = ${refSlice}...`;
            }
        }
        els.piDisplay.innerHTML = colored.html;
        els.matchedDigitsBadge.textContent = app.lang === 'en'
            ? `${colored.matchedDigits} significant digits matched`
            : `${colored.matchedDigits} anlamlı basamak eşleşti`;

        els.formulaN.textContent = fmtInt(totalN);
        els.formulaK.textContent = fmtInt(hitsK);
        els.formulaResult.textContent = piVal > 0 ? piVal.toFixed(8) : '—';

        els.statTotal.textContent = fmtInt(totalN);
        els.statBatchInfo.textContent = L(
            `Son tur: +${fmtInt(st.last_batch_throws || 0)} atış (${fmtInt(st.last_batch_hits || 0)} değen)`,
            `Last batch: +${fmtInt(st.last_batch_throws || 0)} throws (${fmtInt(st.last_batch_hits || 0)} hits)`
        );

        els.statHits.textContent = fmtInt(hitsK);
        const ratioPct = app.lang === 'en'
            ? `${(Number(st.hit_ratio || 0) * 100).toFixed(4)}%`
            : `%${(Number(st.hit_ratio || 0) * 100).toFixed(4).replace('.', ',')}`;
        els.statHitRatio.textContent = L(
            `Oran: ${ratioPct} (Teorik 2/π = %63,6620)`,
            `Ratio: ${ratioPct} (Theoretical 2/π = 63.6620%)`
        );

        const err = Number(st.pi_error || 0);
        const errPct = Number(st.pi_error_pct || 0);
        els.statError.textContent = totalN > 0 ? err.toFixed(8) : '—';
        els.statBest.textContent = st.best_at_throws > 0 && st.best_pi
            ? L(
                `Hata: %${errPct.toFixed(5)} · En yakın: ${Number(st.best_pi).toFixed(7)}`,
                `Error: ${errPct.toFixed(5)}% · Closest: ${Number(st.best_pi).toFixed(7)}`
            )
            : L(`Yüzdelik hata: %${errPct.toFixed(5)}`, `Percent error: ${errPct.toFixed(5)}%`);

        const stdErr = Number(st.theoretical_std_error || 0);
        els.piStdInfo.textContent = stdErr > 0
            ? `${L('Teorik ±1σ', 'Theoretical ±1σ')}: ±${stdErr.toFixed(6)}`
            : `${L('Teorik ±1σ', 'Theoretical ±1σ')}: —`;

        const gpuN = Number(st.gpu_contrib_throws || 0);
        const gpuCnt = Number(st.gpu_contrib_count || 0);
        els.statGpuContrib.textContent = gpuN > 0 ? `+${fmtInt(gpuN)}` : '0';
        els.statGpuContribSub.textContent = gpuCnt > 0
            ? L(`${fmtInt(gpuCnt)} kriptografik doğrulamalı topluluk gönderimi`, `${fmtInt(gpuCnt)} cryptographically verified community submissions`)
            : L('Kriptografik denetimden geçen topluluk atışları', 'Cryptographically verified community throws');

        els.histLiveN.textContent = fmtInt(totalN);
        els.histLivePi.textContent = piVal > 0 ? piVal.toFixed(6) : '—';
        els.histLiveErr.textContent = totalN > 0 ? err.toFixed(6) : '—';

        updateDiagnostics(st, data.diagnostics);

        if (totalN < app.lastStickId) {
            app.lastStickId = 0;
            app.liveSticks = [];
            app.pendingQueue = [];
        }

        if (Array.isArray(data.recent_sticks) && data.recent_sticks.length > 0) {
            for (const s of data.recent_sticks) {
                const sid = Number(s.id || 0);
                if (sid > app.lastStickId) {
                    app.lastStickId = sid;
                    app.pendingQueue.push({ ...s, alpha: 0.0, drop: 1.0 });
                }
            }
            if (app.pendingQueue.length > 100) {
                const overflow = app.pendingQueue.splice(0, app.pendingQueue.length - 50);
                for (const s of overflow) { s.alpha = 1.0; s.drop = 0.0; app.liveSticks.push(s); }
                trimLiveSticks();
            }
        }

        if (Array.isArray(data.history)) {
            const dedup = [];
            let lastN = -1;
            for (const pt of data.history) {
                if (pt.n > lastN && pt.pi > 0) { dedup.push(pt); lastN = pt.n; }
            }
            app.history = dedup;
            drawChart();
        }
        if (Array.isArray(data.milestones)) {
            app.milestones = data.milestones;
            renderMilestones();
        }
    }

    function trimLiveSticks() {
        if (app.liveSticks.length > app.maxVisibleSticks) {
            app.liveSticks.splice(0, app.liveSticks.length - app.maxVisibleSticks);
        }
    }

    function renderMilestones() {
        const list = app.milestones;
        els.milestoneCount.textContent = L(`${list.length} kayıt`, `${list.length} records`);
        if (!list || list.length === 0) {
            els.milestonesBody.innerHTML = `<tr><td colspan="4" class="prose-td" style="text-align:center;">${L('Henüz kayıt yok.', 'No records yet.')}</td></tr>`;
            return;
        }
        els.milestonesBody.innerHTML = list.slice().reverse().map((m) => {
            const err = Math.abs(m.err ?? (m.pi - REAL_PI));
            const colored = renderColoredPi(Number(m.pi), 8);
            return `<tr><td>${fmtInt(m.n)}</td><td class="num-col">${fmtInt(m.k)}</td><td class="num-col">${colored.html}</td><td class="num-col">${err.toFixed(6)}</td></tr>`;
        }).join('');
    }

    function drawBoard() {
        const { ctx, w, h } = resizeCanvas(els.boardCanvas);
        const pal = getCanvasPalette();
        const bw = app.board.width || 10;
        const bh = app.board.height || 6;
        const sx = w / bw, sy = h / bh;

        ctx.fillStyle = pal.bg;
        ctx.fillRect(0, 0, w, h);

        const lines = app.board.lines || [1, 2, 3, 4, 5];
        for (const ly of lines) {
            const py = ly * sy;
            ctx.strokeStyle = pal.boardLine;
            ctx.lineWidth = 1.1;
            ctx.beginPath(); ctx.moveTo(0, py); ctx.lineTo(w, py); ctx.stroke();
            ctx.fillStyle = pal.boardLineText;
            ctx.font = '500 9px ui-monospace, monospace';
            ctx.fillText(`y=${ly}`, 5, py - 3);
        }

        ctx.save();
        const mx = w - 24;
        ctx.strokeStyle = pal.scaleInk;
        ctx.fillStyle = pal.scaleInk;
        ctx.lineWidth = 1;
        ctx.beginPath();
        ctx.moveTo(mx, 1 * sy + 3); ctx.lineTo(mx, 2 * sy - 3);
        ctx.moveTo(mx - 3, 1 * sy + 3); ctx.lineTo(mx + 3, 1 * sy + 3);
        ctx.moveTo(mx - 3, 2 * sy - 3); ctx.lineTo(mx + 3, 2 * sy - 3);
        ctx.stroke();
        ctx.font = '600 9px ui-monospace, monospace';
        ctx.textAlign = 'right';
        ctx.fillText('d=L', mx - 5, 1.5 * sy + 3);
        ctx.restore();

        if (app.mode === 'live' && app.animEnabled && app.pendingQueue.length > 0) {
            const take = Math.max(1, Math.min(4, Math.ceil(app.pendingQueue.length / 8)));
            for (let i = 0; i < take; i++) {
                const st = app.pendingQueue.shift();
                if (st) app.liveSticks.push(st);
            }
            trimLiveSticks();
        }

        const sticks = app.mode === 'live' ? app.liveSticks : app.sandbox.sticks;
        const totalVis = sticks.length;

        for (let i = 0; i < totalVis; i++) {
            const st = sticks[i];
            if (st.alpha === undefined) st.alpha = 1;
            if (st.drop === undefined) st.drop = 0;
            if (app.animEnabled) {
                if (st.alpha < 1) st.alpha = Math.min(1, st.alpha + 0.18);
                if (st.drop > 0) st.drop = Math.max(0, st.drop - 0.16);
            }
            const ageFactor = totalVis > 25 ? (0.28 + 0.72 * (i / (totalVis - 1))) : 1.0;
            const alpha = st.alpha * ageFactor;
            const dropY = st.drop * 6;
            const x1 = st.x1 * sx, y1 = st.y1 * sy - dropY;
            const x2 = st.x2 * sx, y2 = st.y2 * sy - dropY;
            const isCrossed = Boolean(st.c);

            ctx.lineCap = 'round';
            ctx.strokeStyle = isCrossed ? pal.woodCross(alpha) : pal.woodMiss(alpha);
            ctx.lineWidth = isCrossed ? 2.2 : 1.6;
            ctx.beginPath(); ctx.moveTo(x1, y1); ctx.lineTo(x2, y2); ctx.stroke();

            ctx.fillStyle = isCrossed ? pal.tipCross(alpha) : pal.tipMiss(alpha);
            ctx.beginPath(); ctx.arc(x2, y2, isCrossed ? 2.4 : 1.8, 0, Math.PI * 2); ctx.fill();

            if (isCrossed && app.showSparks && st.ix !== undefined && st.iy !== undefined && st.drop < 0.25) {
                ctx.fillStyle = pal.spark(alpha);
                ctx.beginPath(); ctx.arc(st.ix * sx, st.iy * sy, 2.3, 0, Math.PI * 2); ctx.fill();
            }
        }
    }

    function getDefaultFreeBounds(rawPts) {
        const filtered = rawPts.filter((p) => p.n >= 100);
        const pts = filtered.length >= 2 ? filtered : rawPts;
        const logMin = Math.log10(Math.max(10, pts[0].n));
        const logMax = Math.max(logMin + 0.3, Math.log10(Math.max(10, pts[pts.length - 1].n)));
        const stable = pts.filter((p) => p.n >= 1000);
        const ref = stable.length >= 3 ? stable : pts;
        const devs = ref.map((p) => Math.abs(p.pi - REAL_PI)).sort((a, b) => a - b);
        const p90 = devs[Math.min(devs.length - 1, Math.floor(devs.length * 0.92))] || 0.02;
        const span = Math.min(0.18, Math.max(0.008, p90 * 1.6));
        return { logMin, logMax, yMin: REAL_PI - span, yMax: REAL_PI + span };
    }

    function drawChart() {
        const { ctx, w, h } = resizeCanvas(els.chartCanvas);
        const pal = getCanvasPalette();
        const pad = { top: 20, right: 20, bottom: 40, left: 68 };
        const pw = Math.max(40, w - pad.left - pad.right);
        const ph = Math.max(40, h - pad.top - pad.bottom);

        ctx.fillStyle = pal.bg;
        ctx.fillRect(0, 0, w, h);

        app.chartPointsScreen = [];
        const rawPts = app.history;
        if (!rawPts || rawPts.length < 2) {
            ctx.fillStyle = pal.labelMuted;
            ctx.font = '13px sans-serif';
            ctx.textAlign = 'center';
            ctx.fillText(L('Yakınsama verisi toplanıyor...', 'Collecting convergence data...'), w / 2, h / 2);
            return;
        }

        if (app.chartMode === 'error') {
            drawLogLogErrorChart(ctx, w, h, pad, pw, ph, rawPts, pal);
            return;
        }

        let pts, isLogX, nMin, nMax, logMin, logMax, yMin, yMax;

        if (app.chartMode === 'free') {
            if (!app.freeView) app.freeView = getDefaultFreeBounds(rawPts);
            isLogX = true;
            logMin = app.freeView.logMin;
            logMax = app.freeView.logMax;
            yMin = app.freeView.yMin;
            yMax = app.freeView.yMax;
            nMin = Math.pow(10, logMin);
            nMax = Math.pow(10, logMax);
            pts = rawPts;
        } else if (app.chartMode === 'recent') {
            isLogX = false;
            const takeCount = Math.min(rawPts.length, Math.max(20, Math.floor(rawPts.length * 0.45)));
            pts = rawPts.slice(rawPts.length - takeCount);
            nMin = pts[0].n;
            nMax = Math.max(pts[pts.length - 1].n, nMin + 1);
            // Gerçek veri aralığına göre sıkı ölçek (ekranın yarısı boş kalmaz!)
            let dMin = Infinity, dMax = -Infinity;
            for (const p of pts) {
                if (p.pi < dMin) dMin = p.pi;
                if (p.pi > dMax) dMax = p.pi;
            }
            const lo = Math.min(dMin, REAL_PI);
            const hi = Math.max(dMax, REAL_PI);
            const padY = Math.max(0.00012, (hi - lo) * 0.22);
            yMin = lo - padY;
            yMax = hi + padY;
        } else {
            // Logaritmik görünüm (N >= 100)
            isLogX = true;
            const filtered = rawPts.filter((p) => p.n >= 100);
            pts = filtered.length >= 2 ? filtered : rawPts;
            nMin = pts[0].n;
            nMax = Math.max(pts[pts.length - 1].n, nMin + 1);
            logMin = Math.log10(Math.max(10, nMin));
            logMax = Math.max(logMin + 0.25, Math.log10(Math.max(10, nMax)));
            // 92. yüzdelik sapma ile dengeli Y ölçeği (ilk tekil uçlar tüm grafiği düzleştirmez!)
            const stable = pts.filter((p) => p.n >= 1000);
            const ref = stable.length >= 4 ? stable : pts;
            const devs = ref.map((p) => Math.abs(p.pi - REAL_PI)).sort((a, b) => a - b);
            const p92 = devs[Math.min(devs.length - 1, Math.floor(devs.length * 0.92))] || 0.015;
            const span = Math.min(0.14, Math.max(0.006, p92 * 1.55));
            yMin = REAL_PI - span;
            yMax = REAL_PI + span;
        }

        const xOf = (n) => isLogX
            ? pad.left + ((Math.log10(Math.max(1, n)) - logMin) / (logMax - logMin)) * pw
            : pad.left + ((n - nMin) / (nMax - nMin)) * pw;
        const yOf = (pi) => pad.top + ((yMax - pi) / (yMax - yMin)) * ph;

        // Yatay kılavuzlar ve Y etiketleri
        const ySpan = yMax - yMin;
        const dec = ySpan < 0.002 ? 6 : (ySpan < 0.015 ? 5 : (ySpan < 0.12 ? 4 : 3));
        ctx.font = '500 10px ui-monospace, monospace';
        ctx.textAlign = 'right';
        ctx.textBaseline = 'middle';
        for (let i = 0; i <= 5; i++) {
            const val = yMin + (i / 5) * ySpan;
            const py = yOf(val);
            ctx.strokeStyle = pal.grid;
            ctx.lineWidth = 1;
            ctx.beginPath(); ctx.moveTo(pad.left, py); ctx.lineTo(pad.left + pw, py); ctx.stroke();
            ctx.fillStyle = pal.label;
            ctx.fillText(val.toFixed(dec), pad.left - 8, py);
        }

        // Dikey kılavuzlar ve X etiketleri
        ctx.textAlign = 'center';
        ctx.textBaseline = 'top';
        if (isLogX) {
            const pStart = Math.ceil(logMin);
            const pEnd = Math.floor(logMax);
            const tickCount = pEnd - pStart + 1;
            if (tickCount >= 2 && tickCount <= 10) {
                for (let p = pStart; p <= pEnd; p++) {
                    const px = xOf(Math.pow(10, p));
                    ctx.strokeStyle = pal.gridSub;
                    ctx.lineWidth = 1;
                    ctx.beginPath(); ctx.moveTo(px, pad.top); ctx.lineTo(px, pad.top + ph); ctx.stroke();
                    ctx.fillStyle = pal.label;
                    ctx.fillText(`10^${p}`, px, pad.top + ph + 8);
                }
            } else {
                // Yakınlaştırılmış serbest modda 5 eşit logaritmik etiket
                for (let i = 0; i <= 4; i++) {
                    const lv = logMin + (i / 4) * (logMax - logMin);
                    const nv = Math.pow(10, lv);
                    const px = xOf(nv);
                    ctx.strokeStyle = pal.gridSub;
                    ctx.lineWidth = 1;
                    ctx.beginPath(); ctx.moveTo(px, pad.top); ctx.lineTo(px, pad.top + ph); ctx.stroke();
                    ctx.fillStyle = pal.label;
                    ctx.fillText(fmtCompact(nv), px, pad.top + ph + 8);
                }
            }
        } else {
            for (let i = 0; i <= 4; i++) {
                const nVal = Math.round(nMin + (i / 4) * (nMax - nMin));
                const px = xOf(nVal);
                ctx.strokeStyle = pal.gridSub;
                ctx.lineWidth = 1;
                ctx.beginPath(); ctx.moveTo(px, pad.top); ctx.lineTo(px, pad.top + ph); ctx.stroke();
                ctx.fillStyle = pal.label;
                ctx.fillText(fmtCompact(nVal), px, pad.top + ph + 8);
            }
        }

        // ÇİZİM ALANI KIRPMA (taşma kesinlikle sıfır!)
        ctx.save();
        ctx.beginPath();
        ctx.rect(pad.left, pad.top, pw, ph);
        ctx.clip();

        // Teorik ±2σ ve ±1σ güven hunisi
        const envSteps = 100;
        for (const mult of [2, 1]) {
            ctx.beginPath();
            for (let i = 0; i <= envSteps; i++) {
                const frac = i / envSteps;
                const nVal = isLogX ? Math.pow(10, logMin + frac * (logMax - logMin)) : nMin + frac * (nMax - nMin);
                const sig = mult * REAL_PI * Math.sqrt((REAL_PI - 2) / (2 * Math.max(1, nVal)));
                const px = xOf(nVal), py = yOf(REAL_PI + sig);
                if (i === 0) ctx.moveTo(px, py); else ctx.lineTo(px, py);
            }
            for (let i = envSteps; i >= 0; i--) {
                const frac = i / envSteps;
                const nVal = isLogX ? Math.pow(10, logMin + frac * (logMax - logMin)) : nMin + frac * (nMax - nMin);
                const sig = mult * REAL_PI * Math.sqrt((REAL_PI - 2) / (2 * Math.max(1, nVal)));
                ctx.lineTo(xOf(nVal), yOf(REAL_PI - sig));
            }
            ctx.closePath();
            ctx.fillStyle = mult === 2 ? pal.envOuter : pal.envInner;
            ctx.fill();
        }

        // Gerçek π referans doğrusu
        const piY = yOf(REAL_PI);
        if (piY >= pad.top - 5 && piY <= pad.top + ph + 5) {
            ctx.save();
            ctx.setLineDash([5, 4]);
            ctx.strokeStyle = pal.green;
            ctx.lineWidth = 1.35;
            ctx.beginPath(); ctx.moveTo(pad.left, piY); ctx.lineTo(pad.left + pw, piY); ctx.stroke();
            ctx.restore();

            ctx.fillStyle = pal.green;
            ctx.font = '600 10px ui-monospace, monospace';
            ctx.textAlign = 'left';
            ctx.textBaseline = 'bottom';
            ctx.fillText('π = 3.14159265', pad.left + 6, Math.max(pad.top + 12, piY - 3));
        }

        // Deneysel π̂ eğrisi
        ctx.strokeStyle = pal.blue;
        ctx.lineWidth = 1.85;
        ctx.lineJoin = 'round';
        ctx.beginPath();
        let started = false;
        for (let i = 0; i < pts.length; i++) {
            const p = pts[i];
            const px = xOf(p.n), py = yOf(p.pi);
            if (px >= pad.left - 2 && px <= pad.left + pw + 2) {
                app.chartPointsScreen.push({ px, py, p });
            }
            if (!started) { ctx.moveTo(px, py); started = true; }
            else { ctx.lineTo(px, py); }
        }
        ctx.stroke();

        // Son canlı nokta
        const lastPt = pts[pts.length - 1];
        if (lastPt) {
            const lx = xOf(lastPt.n), ly = yOf(lastPt.pi);
            ctx.fillStyle = pal.blue;
            ctx.beginPath(); ctx.arc(lx, ly, 3.4, 0, Math.PI * 2); ctx.fill();
        }
        ctx.restore();

        // Eksen çerçevesi
        ctx.strokeStyle = pal.axis;
        ctx.lineWidth = 1;
        ctx.beginPath();
        ctx.moveTo(pad.left, pad.top);
        ctx.lineTo(pad.left, pad.top + ph);
        ctx.lineTo(pad.left + pw, pad.top + ph);
        ctx.stroke();

        ctx.fillStyle = pal.labelMuted;
        ctx.font = '500 10px sans-serif';
        ctx.textAlign = 'center';
        ctx.textBaseline = 'bottom';
        const xTitle = app.chartMode === 'free'
            ? L('Serbest İnceleme — N (log₁₀) ve π̂ eksenleri', 'Free Explore — N (log₁₀) and π̂ axes')
            : (isLogX
                ? L('Atılan Kibrit Sayısı N (log₁₀ ölçeği)', 'Throws N (log₁₀ scale)')
                : L('Atılan Kibrit Sayısı N (son dönem yakın görünüm)', 'Throws N (recent linear close-up)'));
        ctx.fillText(xTitle, pad.left + pw / 2, h - 3);

        els.chartRangeInfo.textContent = `${fmtCompact(nMin)} → ${fmtCompact(nMax)}`;
    }

    function drawLogLogErrorChart(ctx, w, h, pad, pw, ph, rawPts, pal) {
        const pts = rawPts.filter((p) => p.n >= 50 && Math.abs(p.pi - REAL_PI) > 1e-10);
        if (pts.length < 2) return;

        const logXMin = Math.log10(pts[0].n);
        const logXMax = Math.max(logXMin + 0.25, Math.log10(pts[pts.length - 1].n));
        const errs = pts.map((p) => Math.log10(Math.abs(p.pi - REAL_PI)));
        const logYMin = Math.floor(Math.min(...errs, -4.5));
        const logYMax = Math.ceil(Math.max(...errs, -0.5));

        const xOf = (n) => pad.left + ((Math.log10(n) - logXMin) / (logXMax - logXMin)) * pw;
        const yOf = (e) => pad.top + ((logYMax - Math.log10(e)) / (logYMax - logYMin)) * ph;

        ctx.font = '500 10px ui-monospace, monospace';
        ctx.textAlign = 'right';
        ctx.textBaseline = 'middle';
        for (let p = logYMin; p <= logYMax; p++) {
            const py = yOf(Math.pow(10, p));
            ctx.strokeStyle = pal.grid;
            ctx.lineWidth = 1;
            ctx.beginPath(); ctx.moveTo(pad.left, py); ctx.lineTo(pad.left + pw, py); ctx.stroke();
            ctx.fillStyle = pal.label;
            ctx.fillText(`10^${p}`, pad.left - 8, py);
        }

        ctx.textAlign = 'center';
        ctx.textBaseline = 'top';
        for (let p = Math.ceil(logXMin); p <= Math.floor(logXMax); p++) {
            const px = xOf(Math.pow(10, p));
            ctx.strokeStyle = pal.gridSub;
            ctx.lineWidth = 1;
            ctx.beginPath(); ctx.moveTo(px, pad.top); ctx.lineTo(px, pad.top + ph); ctx.stroke();
            ctx.fillStyle = pal.label;
            ctx.fillText(`10^${p}`, px, pad.top + ph + 8);
        }

        ctx.save();
        ctx.beginPath();
        ctx.rect(pad.left, pad.top, pw, ph);
        ctx.clip();

        const nA = Math.pow(10, logXMin), nB = Math.pow(10, logXMax);
        const sigA = REAL_PI * Math.sqrt((REAL_PI - 2) / (2 * nA));
        const sigB = REAL_PI * Math.sqrt((REAL_PI - 2) / (2 * nB));
        ctx.save();
        ctx.setLineDash([5, 4]);
        ctx.strokeStyle = pal.green;
        ctx.lineWidth = 1.4;
        ctx.beginPath(); ctx.moveTo(xOf(nA), yOf(sigA)); ctx.lineTo(xOf(nB), yOf(sigB)); ctx.stroke();
        ctx.restore();

        ctx.fillStyle = pal.green;
        ctx.font = '600 10px ui-monospace, monospace';
        ctx.textAlign = 'right';
        ctx.textBaseline = 'bottom';
        ctx.fillText(L('Teorik σ ~ N^(-1/2)', 'Theoretical σ ~ N^(-1/2)'), pad.left + pw - 6, Math.max(pad.top + 14, yOf(sigB) - 6));

        ctx.strokeStyle = pal.crimson;
        ctx.lineWidth = 1.6;
        ctx.beginPath();
        for (let i = 0; i < pts.length; i++) {
            const p = pts[i];
            const px = xOf(p.n), py = yOf(Math.abs(p.pi - REAL_PI));
            app.chartPointsScreen.push({ px, py, p });
            if (i === 0) ctx.moveTo(px, py); else ctx.lineTo(px, py);
        }
        ctx.stroke();
        ctx.restore();

        ctx.strokeStyle = pal.axis;
        ctx.lineWidth = 1;
        ctx.beginPath();
        ctx.moveTo(pad.left, pad.top);
        ctx.lineTo(pad.left, pad.top + ph);
        ctx.lineTo(pad.left + pw, pad.top + ph);
        ctx.stroke();

        ctx.fillStyle = pal.labelMuted;
        ctx.font = '500 10px sans-serif';
        ctx.textAlign = 'center';
        ctx.textBaseline = 'bottom';
        ctx.fillText(L('Atılan Kibrit Sayısı N (log₁₀) — Mutlak Hata |π̂ − π| (log₁₀)', 'Throws N (log₁₀) — Absolute Error |π̂ − π| (log₁₀)'), pad.left + pw / 2, h - 3);
        els.chartRangeInfo.textContent = `log-log: ${fmtCompact(pts[0].n)} → ${fmtCompact(pts[pts.length - 1].n)}`;
    }

    // Serbest Mod Etkileşimi (Tekerlek Zoom + Sürükle Gez + Çift Tık Sıfırla)
    function zoomFreeView(factor, anchorFracX = 0.5, anchorFracY = 0.5) {
        if (app.chartMode !== 'free' || !app.history.length) return;
        if (!app.freeView) app.freeView = getDefaultFreeBounds(app.history);
        const fv = app.freeView;
        const xSpan = fv.logMax - fv.logMin;
        const ySpan = fv.yMax - fv.yMin;
        const newXSpan = Math.max(0.05, Math.min(12, xSpan * factor));
        const newYSpan = Math.max(0.00004, Math.min(1.8, ySpan * factor));
        const cx = fv.logMin + anchorFracX * xSpan;
        const cy = fv.yMax - anchorFracY * ySpan;
        fv.logMin = cx - anchorFracX * newXSpan;
        fv.logMax = fv.logMin + newXSpan;
        fv.yMax = cy + anchorFracY * newYSpan;
        fv.yMin = fv.yMax - newYSpan;
        drawChart();
    }

    els.chartCanvas.addEventListener('wheel', (e) => {
        if (app.chartMode !== 'free') return;
        e.preventDefault();
        const rect = els.chartCanvas.getBoundingClientRect();
        const pad = { top: 20, right: 20, bottom: 40, left: 68 };
        const pw = Math.max(40, rect.width - pad.left - pad.right);
        const ph = Math.max(40, rect.height - pad.top - pad.bottom);
        const fx = Math.max(0, Math.min(1, (e.clientX - rect.left - pad.left) / pw));
        const fy = Math.max(0, Math.min(1, (e.clientY - rect.top - pad.top) / ph));
        const factor = e.deltaY < 0 ? 0.8 : 1.25;
        zoomFreeView(factor, fx, fy);
    }, { passive: false });

    els.chartCanvas.addEventListener('mousedown', (e) => {
        if (app.chartMode !== 'free' || !app.history.length) return;
        if (!app.freeView) app.freeView = getDefaultFreeBounds(app.history);
        app.freeDrag = {
            startX: e.clientX,
            startY: e.clientY,
            snap: { ...app.freeView },
        };
        els.chartCanvas.classList.add('dragging');
    });

    window.addEventListener('mousemove', (e) => {
        if (!app.freeDrag) return;
        const rect = els.chartCanvas.getBoundingClientRect();
        const pw = Math.max(40, rect.width - 88);
        const ph = Math.max(40, rect.height - 60);
        const dx = e.clientX - app.freeDrag.startX;
        const dy = e.clientY - app.freeDrag.startY;
        const snap = app.freeDrag.snap;
        const xShift = -(dx / pw) * (snap.logMax - snap.logMin);
        const yShift = (dy / ph) * (snap.yMax - snap.yMin);
        app.freeView = {
            logMin: snap.logMin + xShift,
            logMax: snap.logMax + xShift,
            yMin: snap.yMin + yShift,
            yMax: snap.yMax + yShift,
        };
        drawChart();
    });

    window.addEventListener('mouseup', () => {
        if (app.freeDrag) {
            app.freeDrag = null;
            els.chartCanvas.classList.remove('dragging');
        }
    });

    els.chartCanvas.addEventListener('dblclick', () => {
        if (app.chartMode !== 'free' || !app.history.length) return;
        app.freeView = getDefaultFreeBounds(app.history);
        drawChart();
    });

    els.btnFreeZoomIn.addEventListener('click', () => zoomFreeView(0.7));
    els.btnFreeZoomOut.addEventListener('click', () => zoomFreeView(1.4));
    els.btnFreeReset.addEventListener('click', () => {
        if (!app.history.length) return;
        app.freeView = getDefaultFreeBounds(app.history);
        drawChart();
    });

    els.chartCanvas.addEventListener('mousemove', (e) => {
        if (app.freeDrag || !app.chartPointsScreen.length) return;
        const rect = els.chartCanvas.getBoundingClientRect();
        const mx = e.clientX - rect.left;
        let nearest = null, bestDist = Infinity;
        for (const item of app.chartPointsScreen) {
            const d = Math.abs(item.px - mx);
            if (d < bestDist) { bestDist = d; nearest = item; }
        }
        if (nearest && bestDist < 32) {
            const err = Math.abs(nearest.p.pi - REAL_PI);
            els.chartTooltip.style.display = 'block';
            els.chartTooltip.innerHTML =
                `N = ${fmtInt(nearest.p.n)}<br>` +
                `K = ${fmtInt(nearest.p.k)}<br>` +
                `π̂ = ${nearest.p.pi.toFixed(8)}<br>` +
                `|π̂ − π| = ${err.toFixed(7)}`;
            const tipW = els.chartTooltip.offsetWidth || 160;
            els.chartTooltip.style.left = Math.min(rect.width - tipW - 8, Math.max(8, nearest.px + 10)) + 'px';
            els.chartTooltip.style.top = Math.max(8, Math.min(rect.height - 76, nearest.py - 30)) + 'px';
        } else {
            els.chartTooltip.style.display = 'none';
        }
    });
    els.chartCanvas.addEventListener('mouseleave', () => { els.chartTooltip.style.display = 'none'; });

    function setChartMode(mode) {
        app.chartMode = mode;
        els.chartModeLog.classList.toggle('active', mode === 'log');
        els.chartModeRecent.classList.toggle('active', mode === 'recent');
        els.chartModeError.classList.toggle('active', mode === 'error');
        els.chartModeFree.classList.toggle('active', mode === 'free');
        els.freeControls.classList.toggle('show', mode === 'free');
        els.chartCanvas.classList.toggle('free-mode', mode === 'free');
        if (mode === 'free' && !app.freeView && app.history.length >= 2) {
            app.freeView = getDefaultFreeBounds(app.history);
        }
        if (mode === 'log') {
            els.chartCaption.innerHTML = L(
                '<strong>Şekil 2.</strong> Atış sayısı logaritmik eksende büyüdükçe π̂ eğrisinin gerçek π doğrusuna ve daralan teorik ±1σ / ±2σ güven hunisine yakınsaması.',
                '<strong>Figure 2.</strong> Convergence of π̂ toward true π and the narrowing theoretical ±1σ / ±2σ confidence funnel as throws N grow on a logarithmic scale.'
            );
        } else if (mode === 'recent') {
            els.chartCaption.innerHTML = L(
                '<strong>Şekil 2.</strong> En güncel dönemdeki doğrusal yakın görünüm; son ondalık basamaklardaki anlık hareketi gösterir.',
                '<strong>Figure 2.</strong> Linear close-up of the most recent window, showing live fluctuations in the trailing decimal digits.'
            );
        } else if (mode === 'error') {
            els.chartCaption.innerHTML = L(
                '<strong>Şekil 2.</strong> Log-log mutlak hata grafiği. Kırmızı deneysel hata eğrisinin yeşil teorik σ ∝ N⁻¹/² eğimini izlemesi yakınsama yasasını doğrular.',
                '<strong>Figure 2.</strong> Log-log absolute error plot. The empirical error curve tracking the green theoretical σ ∝ N⁻¹/² slope confirms the Monte Carlo convergence law.'
            );
        } else {
            els.chartCaption.innerHTML = L(
                '<strong>Şekil 2 (Serbest Mod).</strong> Fare tekerleğiyle yakınlaştırabilir, sürükleyerek herhangi bir ölçek aralığını ayrıntılı inceleyebilirsiniz.',
                '<strong>Figure 2 (Free Explore).</strong> Scroll to zoom and drag to pan across any scale range of the experiment.'
            );
        }
        drawChart();
    }

    els.chartModeLog.addEventListener('click', () => setChartMode('log'));
    els.chartModeRecent.addEventListener('click', () => setChartMode('recent'));
    els.chartModeError.addEventListener('click', () => setChartMode('error'));
    els.chartModeFree.addEventListener('click', () => setChartMode('free'));

    class FastBrowserDualRng {
        constructor() { this.buf = new Uint32Array(16384); this.idx = this.buf.length; }
        next01() {
            if (this.idx >= this.buf.length) {
                if (window.crypto && window.crypto.getRandomValues) window.crypto.getRandomValues(this.buf);
                else for (let i = 0; i < this.buf.length; i++) this.buf[i] = (Math.random() * 0x100000000) >>> 0;
                this.idx = 0;
            }
            return ((this.buf[this.idx++] ^ ((Math.random() * 0x100000000) >>> 0)) >>> 0) / 0x100000000;
        }
    }
    const sandboxRng = new FastBrowserDualRng();

    function setManualDisabled(disabled) {
        document.querySelectorAll('[data-drop]').forEach((b) => { b.disabled = disabled; });
        els.btnDrop1M.disabled = disabled;
        els.btnSandboxReset.disabled = disabled;
    }

    function updateSandboxStats() {
        const { n, k } = app.sandbox;
        els.sbN.textContent = fmtInt(n);
        els.sbK.textContent = fmtInt(k);
        if (k > 0) {
            const pi = (2 * n) / k;
            els.sbPi.innerHTML = renderColoredPi(pi, 7).html;
            els.sbErr.textContent = Math.abs(pi - REAL_PI).toFixed(6);
        } else {
            els.sbPi.textContent = '—';
            els.sbErr.textContent = '—';
        }
    }

    function runSandboxChunk(count, clickPoint, visBudget) {
        const bw = app.board.width || 10, bh = app.board.height || 6;
        const visStart = Math.max(0, count - visBudget);
        let hits = 0;
        for (let i = 0; i < count; i++) {
            let u, v, r2;
            do { u = sandboxRng.next01() * 2 - 1; v = sandboxRng.next01() * 2 - 1; r2 = u * u + v * v; } while (r2 > 1 || r2 < 1e-12);
            const invR = 1 / Math.sqrt(r2), dx = u * invR, dy = v * invR;
            const yc = clickPoint ? Math.max(0.5, Math.min(bh - 0.5, clickPoint.y)) : 0.5 + sandboxRng.next01() * (bh - 1.0);
            const nl = Math.floor(yc + 0.5);
            const crossed = Math.abs(yc - nl) <= 0.5 * Math.abs(dy);
            if (crossed) hits++;
            if (i >= visStart) {
                const xc = clickPoint ? Math.max(0.6, Math.min(bw - 0.6, clickPoint.x)) : 0.6 + sandboxRng.next01() * (bw - 1.2);
                const st = { x1: xc - 0.5 * dx, y1: yc - 0.5 * dy, x2: xc + 0.5 * dx, y2: yc + 0.5 * dy, c: crossed ? 1 : 0, alpha: 0.3, drop: count === 1 ? 1.0 : 0.4 };
                if (crossed && Math.abs(dy) > 1e-12) { st.iy = nl; st.ix = xc + (nl - yc) * (dx / dy); }
                app.sandbox.sticks.push(st);
            }
        }
        app.sandbox.n += count;
        app.sandbox.k += hits;
        if (app.sandbox.sticks.length > app.maxVisibleSticks) app.sandbox.sticks.splice(0, app.sandbox.sticks.length - app.maxVisibleSticks);
        updateSandboxStats();
        if (!app.animEnabled) drawBoard();
    }

    function dropSandboxSticks(totalCount, clickPoint = null) {
        if (app.sandbox.busy) return;
        if (totalCount <= 10000) { runSandboxChunk(totalCount, clickPoint, Math.min(totalCount, 120)); return; }
        app.sandbox.busy = true;
        setManualDisabled(true);
        els.sandboxProgressWrap.classList.add('show');
        const chunkSize = totalCount >= 1000000 ? 50000 : 25000;
        let done = 0;
        function step() {
            const take = Math.min(chunkSize, totalCount - done);
            runSandboxChunk(take, null, Math.max(12, Math.round((take / totalCount) * 160)));
            done += take;
            const pct = Math.min(100, Math.round((done / totalCount) * 100));
            els.sandboxProgressText.textContent = `${L('Manuel atış', 'Manual throws')}: ${fmtInt(done)} / ${fmtInt(totalCount)}`;
            els.sandboxProgressPct.textContent = app.lang === 'en' ? `${pct}%` : `%${pct}`;
            els.sandboxProgressFill.style.width = `${pct}%`;
            if (done < totalCount) setTimeout(step, 0);
            else {
                app.sandbox.busy = false;
                setManualDisabled(false);
                setTimeout(() => { if (!app.sandbox.busy) els.sandboxProgressWrap.classList.remove('show'); }, 600);
            }
        }
        step();
    }

    function render1MLockState() {
        if (app.sandbox.unlocked1M) {
            els.btnDrop1M.className = 'btn primary';
            els.btnDrop1M.textContent = '+1.000.000';
            els.btnRelock1M.style.display = 'inline-block';
        } else {
            els.btnDrop1M.className = 'btn danger';
            els.btnDrop1M.textContent = L('1.000.000 (Kilitli)', '1,000,000 (Locked)');
            els.btnRelock1M.style.display = 'none';
        }
    }

    els.unlockCheckbox.addEventListener('change', () => { els.btnConfirmUnlock.disabled = !els.unlockCheckbox.checked; });
    els.btnCancelUnlock.addEventListener('click', () => els.unlockModal.classList.remove('show'));
    els.unlockModal.addEventListener('click', (e) => { if (e.target === els.unlockModal) els.unlockModal.classList.remove('show'); });
    els.btnConfirmUnlock.addEventListener('click', () => {
        if (!els.unlockCheckbox.checked) return;
        app.sandbox.unlocked1M = true;
        render1MLockState();
        els.unlockModal.classList.remove('show');
    });
    els.btnDrop1M.addEventListener('click', () => {
        if (app.sandbox.busy) return;
        if (!app.sandbox.unlocked1M) {
            els.unlockCheckbox.checked = false;
            els.btnConfirmUnlock.disabled = true;
            els.unlockModal.classList.add('show');
        } else {
            dropSandboxSticks(1000000);
        }
    });
    els.btnRelock1M.addEventListener('click', () => { if (!app.sandbox.busy) { app.sandbox.unlocked1M = false; render1MLockState(); } });
    els.boardCanvas.addEventListener('click', (e) => {
        if (app.mode !== 'sandbox' || app.sandbox.busy) return;
        const rect = els.boardCanvas.getBoundingClientRect();
        dropSandboxSticks(1, { x: ((e.clientX - rect.left) / rect.width) * (app.board.width || 10), y: ((e.clientY - rect.top) / rect.height) * (app.board.height || 6) });
    });
    document.querySelectorAll('[data-drop]').forEach((b) => b.addEventListener('click', () => dropSandboxSticks(Number(b.dataset.drop || 1))));
    els.btnSandboxReset.addEventListener('click', () => {
        if (app.sandbox.busy) return;
        app.sandbox.n = 0; app.sandbox.k = 0; app.sandbox.sticks = [];
        updateSandboxStats();
        drawBoard();
    });

    async function sha256Uint32Array(u32Arr) {
        const bytes = new Uint8Array(u32Arr.buffer, u32Arr.byteOffset, u32Arr.byteLength);
        if (window.crypto && window.crypto.subtle) {
            const digest = await window.crypto.subtle.digest('SHA-256', bytes);
            return Array.from(new Uint8Array(digest)).map((b) => b.toString(16).padStart(2, '0')).join('');
        }
        // Düz HTTP ortamı için saf JS SHA-256 yedeği
        const K = [
            0x428a2f98,0x71374491,0xb5c0fbcf,0xe9b5dba5,0x3956c25b,0x59f111f1,0x923f82a4,0xab1c5ed5,
            0xd807aa98,0x12835b01,0x243185be,0x550c7dc3,0x72be5d74,0x80deb1fe,0x9bdc06a7,0xc19bf174,
            0xe49b69c1,0xefbe4786,0x0fc19dc6,0x240ca1cc,0x2de92c6f,0x4a7484aa,0x5cb0a9dc,0x76f988da,
            0x983e5152,0xa831c66d,0xb00327c8,0xbf597fc7,0xc6e00bf3,0xd5a79147,0x06ca6351,0x14292967,
            0x27b70a85,0x2e1b2138,0x4d2c6dfc,0x53380d13,0x650a7354,0x766a0abb,0x81c2c92e,0x92722c85,
            0xa2bfe8a1,0xa81a664b,0xc24b8b70,0xc76c51a3,0xd192e819,0xd6990624,0xf40e3585,0x106aa070,
            0x19a4c116,0x1e376c08,0x2748774c,0x34b0bcb5,0x391c0cb3,0x4ed8aa4a,0x5b9cca4f,0x682e6ff3,
            0x748f82ee,0x78a5636f,0x84c87814,0x8cc70208,0x90befffa,0xa4506ceb,0xbef9a3f7,0xc67178f2
        ];
        const H = [0x6a09e667,0xbb67ae85,0x3c6ef372,0xa54ff53a,0x510e527f,0x9b05688c,0x1f83d9ab,0x5be0cd19];
        const bitLen = bytes.length * 8;
        const padLen = ((bytes.length + 9 + 63) & ~63);
        const msg = new Uint8Array(padLen);
        msg.set(bytes);
        msg[bytes.length] = 0x80;
        const dv = new DataView(msg.buffer);
        dv.setUint32(padLen - 8, Math.floor(bitLen / 0x100000000), false);
        dv.setUint32(padLen - 4, bitLen >>> 0, false);
        const W = new Uint32Array(64);
        const rotr = (x, n) => (x >>> n) | (x << (32 - n));
        for (let off = 0; off < padLen; off += 64) {
            for (let i = 0; i < 16; i++) W[i] = dv.getUint32(off + i * 4, false);
            for (let i = 16; i < 64; i++) {
                const s0 = rotr(W[i - 15], 7) ^ rotr(W[i - 15], 18) ^ (W[i - 15] >>> 3);
                const s1 = rotr(W[i - 2], 17) ^ rotr(W[i - 2], 19) ^ (W[i - 2] >>> 10);
                W[i] = (W[i - 16] + s0 + W[i - 7] + s1) >>> 0;
            }
            let [a, b, c, d, e, f, g, h] = H;
            for (let i = 0; i < 64; i++) {
                const S1 = rotr(e, 6) ^ rotr(e, 11) ^ rotr(e, 25);
                const ch = (e & f) ^ (~e & g);
                const t1 = (h + S1 + ch + K[i] + W[i]) >>> 0;
                const S0 = rotr(a, 2) ^ rotr(a, 13) ^ rotr(a, 22);
                const maj = (a & b) ^ (a & c) ^ (b & c);
                const t2 = (S0 + maj) >>> 0;
                h = g; g = f; f = e; e = (d + t1) >>> 0;
                d = c; c = b; b = a; a = (t1 + t2) >>> 0;
            }
            H[0] = (H[0] + a) >>> 0; H[1] = (H[1] + b) >>> 0; H[2] = (H[2] + c) >>> 0; H[3] = (H[3] + d) >>> 0;
            H[4] = (H[4] + e) >>> 0; H[5] = (H[5] + f) >>> 0; H[6] = (H[6] + g) >>> 0; H[7] = (H[7] + h) >>> 0;
        }
        return H.map((x) => x.toString(16).padStart(8, '0')).join('');
    }

    function derivePassSeeds(master, passIdx) {
        const p = (passIdx + 1) >>> 0;
        return new Uint32Array([
            ((master[0] >>> 0) ^ Math.imul(p, 0x9e3779b9)) >>> 0,
            ((master[1] >>> 0) ^ Math.imul(p, 0x85ebca6b)) >>> 0,
            ((master[2] >>> 0) ^ Math.imul(p, 0xc2b2ae35)) >>> 0,
            ((master[3] >>> 0) ^ Math.imul(p, 0x27d4eb2d)) >>> 0,
        ]);
    }

    class FastGpuBuffonEngine {
        constructor() {
            this.backend = 'init';
            this.adapterName = '';
            this.readyPromise = null;
            this.wgWorkgroups = 1024;
            this.wgSize = 256;
            this.gpuDevice = null;
            this.fastPipeline = null;
            this.exactPipeline = null;
            this.slots = [];
            this.gl = null;
            this.glFastProg = null;
            this.glExactProg = null;
            this.glFbo = null;
            this.glVao = null;
            this.glW = 256;
            this.glH = 256;
            this.glReadBuf = null;
        }

        getWorkgroupCount() {
            return this.backend === 'webgpu' ? this.wgWorkgroups : this.glH;
        }

        async init() {
            if (this.readyPromise) return this.readyPromise;
            this.readyPromise = this._detectAndInit();
            return this.readyPromise;
        }

        async _detectAndInit() {
            if (navigator.gpu) {
                try { if (await this._initWebGPU()) return this.backend; } catch (_e) { this.gpuDevice = null; }
            }
            try { if (this._initWebGL2()) return this.backend; } catch (_e) { this.gl = null; }
            this.backend = 'cpu';
            this.adapterName = 'GPU bulunamadı (CPU yedek)';
            return this.backend;
        }

        async _initWebGPU() {
            const adapter = await navigator.gpu.requestAdapter({ powerPreference: 'high-performance' });
            if (!adapter) return false;
            const device = await adapter.requestDevice();
            if (!device) return false;

            const info = adapter.info || {};
            this.adapterName = info.description || info.device || info.architecture || info.vendor || 'WebGPU Cihazı';
            const maxWg = (device.limits && device.limits.maxComputeWorkgroupsPerDimension) || 65535;
            this.wgWorkgroups = Math.min(2048, maxWg);

            const wgslCommon = `
struct Params {
    seed0: u32, seed1: u32, seed2: u32, seed3: u32,
    iters: u32, remainder: u32, pad0: u32, pad1: u32,
};
struct Rng { s0: u32, s1: u32, s2: u32, s3: u32, ctr: u32, smix: u32 };
@group(0) @binding(0) var<uniform> params: Params;
@group(0) @binding(1) var<storage, read_write> out_results: array<u32>;
var<workgroup> wg_hits: array<u32, 256>;
var<workgroup> wg_throws: array<u32, 256>;

fn pcg_hash(inp: u32) -> u32 {
    let state = inp * 747796405u + 2891336453u;
    let word = ((state >> ((state >> 28u) + 4u)) ^ state) * 277803737u;
    return (word >> 22u) ^ word;
}
fn rotl32(x: u32, k: u32) -> u32 { return (x << k) | (x >> (32u - k)); }
fn init_rng(tid: u32) -> Rng {
    var s0 = pcg_hash(tid ^ params.seed0);
    let s1 = pcg_hash(s0 ^ params.seed1 ^ 0x9e3779b9u);
    let s2 = pcg_hash(s1 ^ params.seed2 ^ 0x85ebca6bu);
    let s3 = pcg_hash(s2 ^ params.seed3 ^ 0xc2b2ae35u);
    if ((s0 | s1 | s2 | s3) == 0u) { s0 = 0x6d2b79f5u; }
    let ctr = pcg_hash((tid * 0x9e3779b9u) ^ params.seed2) ^ params.seed3;
    return Rng(s0, s1, s2, s3, ctr, params.seed1);
}
fn next_dual(st: ptr<function, Rng>) -> u32 {
    let s0 = (*st).s0; let s1 = (*st).s1; let s2 = (*st).s2; let s3 = (*st).s3;
    let r1 = rotl32(s0 + s3, 7u) + s0;
    let t = s1 << 9u;
    let ns2 = s2 ^ s0; let ns3 = s3 ^ s1;
    (*st).s1 = s1 ^ ns2; (*st).s0 = s0 ^ ns3;
    (*st).s2 = ns2 ^ t; (*st).s3 = rotl32(ns3, 11u);
    (*st).ctr = (*st).ctr + 0x9e3779b9u;
    return r1 ^ pcg_hash((*st).ctr ^ (*st).smix);
}
fn reduce_and_store(lidx: u32, wg_x: u32, hits: u32, throws_done: u32) {
    wg_hits[lidx] = hits; wg_throws[lidx] = throws_done;
    workgroupBarrier();
    var stride: u32 = 128u;
    while (stride > 0u) {
        if (lidx < stride) {
            wg_hits[lidx] = wg_hits[lidx] + wg_hits[lidx + stride];
            wg_throws[lidx] = wg_throws[lidx] + wg_throws[lidx + stride];
        }
        workgroupBarrier();
        stride = stride >> 1u;
    }
    if (lidx == 0u) {
        let base_out = wg_x * 2u;
        out_results[base_out] = wg_hits[0];
        out_results[base_out + 1u] = wg_throws[0];
    }
}
@compute @workgroup_size(256)
fn main_fast(@builtin(global_invocation_id) gid: vec3<u32>, @builtin(local_invocation_id) lid: vec3<u32>, @builtin(workgroup_id) wgid: vec3<u32>) {
    var rng = init_rng(gid.x);
    let groups4 = params.iters;
    var hits: u32 = 0u; var throws_done: u32 = 0u;
    let scale2 = 2.0 / 16777216.0;
    let scale1 = 1.0 / 16777216.0;
    for (var i: u32 = 0u; i < groups4; i = i + 1u) {
        // 4x açık açılım + d2 = 2*d optimizasyonu (kök/bölme/sin/cos/pi ve ekstra 4* çarpması yok)
        var u = (f32(next_dual(&rng) >> 8u) + 0.5) * scale2 - 1.0;
        var v = (f32(next_dual(&rng) >> 8u) + 0.5) * scale2 - 1.0;
        var d2 = (f32(next_dual(&rng) >> 8u) + 0.5) * scale1;
        var r2 = u * u + v * v;
        var ok = (r2 <= 1.0) && (r2 > 1e-12);
        throws_done = throws_done + select(0u, 1u, ok);
        hits = hits + select(0u, 1u, ok && (d2 * d2 * r2 <= v * v));

        u = (f32(next_dual(&rng) >> 8u) + 0.5) * scale2 - 1.0;
        v = (f32(next_dual(&rng) >> 8u) + 0.5) * scale2 - 1.0;
        d2 = (f32(next_dual(&rng) >> 8u) + 0.5) * scale1;
        r2 = u * u + v * v;
        ok = (r2 <= 1.0) && (r2 > 1e-12);
        throws_done = throws_done + select(0u, 1u, ok);
        hits = hits + select(0u, 1u, ok && (d2 * d2 * r2 <= v * v));

        u = (f32(next_dual(&rng) >> 8u) + 0.5) * scale2 - 1.0;
        v = (f32(next_dual(&rng) >> 8u) + 0.5) * scale2 - 1.0;
        d2 = (f32(next_dual(&rng) >> 8u) + 0.5) * scale1;
        r2 = u * u + v * v;
        ok = (r2 <= 1.0) && (r2 > 1e-12);
        throws_done = throws_done + select(0u, 1u, ok);
        hits = hits + select(0u, 1u, ok && (d2 * d2 * r2 <= v * v));

        u = (f32(next_dual(&rng) >> 8u) + 0.5) * scale2 - 1.0;
        v = (f32(next_dual(&rng) >> 8u) + 0.5) * scale2 - 1.0;
        d2 = (f32(next_dual(&rng) >> 8u) + 0.5) * scale1;
        r2 = u * u + v * v;
        ok = (r2 <= 1.0) && (r2 > 1e-12);
        throws_done = throws_done + select(0u, 1u, ok);
        hits = hits + select(0u, 1u, ok && (d2 * d2 * r2 <= v * v));
    }
    reduce_and_store(lid.x, wgid.x, hits, throws_done);
}
@compute @workgroup_size(256)
fn main_exact(@builtin(global_invocation_id) gid: vec3<u32>, @builtin(local_invocation_id) lid: vec3<u32>, @builtin(workgroup_id) wgid: vec3<u32>) {
    let tid = gid.x;
    let my_iters = params.iters + select(0u, 1u, tid < params.remainder);
    var rng = init_rng(tid);
    var hits: u32 = 0u; var throws_done: u32 = 0u;
    for (var i: u32 = 0u; i < my_iters; i = i + 1u) {
        var u: f32 = 1.0; var v: f32 = 1.0; var r2: f32 = 2.0;
        for (var tries: u32 = 0u; tries < 24u; tries = tries + 1u) {
            u = (f32(next_dual(&rng) >> 8u) + 0.5) * (2.0 / 16777216.0) - 1.0;
            v = (f32(next_dual(&rng) >> 8u) + 0.5) * (2.0 / 16777216.0) - 1.0;
            r2 = u * u + v * v;
            if (r2 <= 1.0 && r2 > 1e-12) { break; }
        }
        if (r2 <= 1.0 && r2 > 1e-12) {
            let d = (f32(next_dual(&rng) >> 8u) + 0.5) * (0.5 / 16777216.0);
            throws_done = throws_done + 1u;
            hits = hits + select(0u, 1u, 4.0 * d * d * r2 <= v * v);
        }
    }
    reduce_and_store(lid.x, wgid.x, hits, throws_done);
}`;
            const module = device.createShaderModule({ code: wgslCommon });
            const bgl = device.createBindGroupLayout({
                entries: [
                    { binding: 0, visibility: GPUShaderStage.COMPUTE, buffer: { type: 'uniform' } },
                    { binding: 1, visibility: GPUShaderStage.COMPUTE, buffer: { type: 'storage' } },
                ],
            });
            const pl = device.createPipelineLayout({ bindGroupLayouts: [bgl] });
            const [fastPipeline, exactPipeline] = await Promise.all([
                device.createComputePipelineAsync({ layout: pl, compute: { module, entryPoint: 'main_fast' } }),
                device.createComputePipelineAsync({ layout: pl, compute: { module, entryPoint: 'main_exact' } }),
            ]);
            const outBytes = this.wgWorkgroups * 2 * 4;
            const slots = [];
            for (let s = 0; s < 2; s++) {
                const uniformBuf = device.createBuffer({ size: 32, usage: GPUBufferUsage.UNIFORM | GPUBufferUsage.COPY_DST });
                const storageBuf = device.createBuffer({ size: outBytes, usage: GPUBufferUsage.STORAGE | GPUBufferUsage.COPY_SRC });
                const stagingBuf = device.createBuffer({ size: outBytes, usage: GPUBufferUsage.MAP_READ | GPUBufferUsage.COPY_DST });
                const bindGroup = device.createBindGroup({
                    layout: bgl,
                    entries: [{ binding: 0, resource: { buffer: uniformBuf } }, { binding: 1, resource: { buffer: storageBuf } }],
                });
                slots.push({ uniformBuf, storageBuf, stagingBuf, bindGroup });
            }
            this.gpuDevice = device;
            this.fastPipeline = fastPipeline;
            this.exactPipeline = exactPipeline;
            this.slots = slots;

            this._submitWebGPU(0, 'exact', 0, 4096, new Uint32Array([11, 22, 33, 44]));
            const probe = await this._readWebGPU(0, false);
            if (probe.throws !== 4096) return false;
            this.backend = 'webgpu';
            return true;
        }

        _submitWebGPU(slotIdx, kind, iters, remainder, seeds) {
            const slot = this.slots[slotIdx];
            const paramsData = new Uint32Array([seeds[0], seeds[1], seeds[2], seeds[3], iters >>> 0, remainder >>> 0, 0, 0]);
            this.gpuDevice.queue.writeBuffer(slot.uniformBuf, 0, paramsData);
            const outBytes = this.wgWorkgroups * 2 * 4;
            const encoder = this.gpuDevice.createCommandEncoder();
            const pass = encoder.beginComputePass();
            pass.setPipeline(kind === 'fast' ? this.fastPipeline : this.exactPipeline);
            pass.setBindGroup(0, slot.bindGroup);
            pass.dispatchWorkgroups(this.wgWorkgroups);
            pass.end();
            encoder.copyBufferToBuffer(slot.storageBuf, 0, slot.stagingBuf, 0, outBytes);
            this.gpuDevice.queue.submit([encoder.finish()]);
        }

        async _readWebGPU(slotIdx, captureWg) {
            const slot = this.slots[slotIdx];
            await slot.stagingBuf.mapAsync(GPUMapMode.READ);
            const view = new Uint32Array(slot.stagingBuf.getMappedRange());
            let hits = 0, throwsDone = 0;
            for (let i = 0; i < this.wgWorkgroups; i++) {
                hits += view[i * 2];
                throwsDone += view[i * 2 + 1];
            }
            const wgCopy = captureWg ? new Uint32Array(view) : null;
            slot.stagingBuf.unmap();
            return { hits, throws: throwsDone, wgArray: wgCopy };
        }

        _initWebGL2() {
            const c = document.createElement('canvas');
            c.width = this.glW; c.height = this.glH;
            const gl = c.getContext('webgl2', { antialias: false, depth: false, stencil: false, powerPreference: 'high-performance' });
            if (!gl) return false;
            const dbg = gl.getExtension('WEBGL_debug_renderer_info');
            this.adapterName = dbg ? String(gl.getParameter(dbg.UNMASKED_RENDERER_WEBGL) || 'WebGL2 GPU') : String(gl.getParameter(gl.RENDERER) || 'WebGL2 GPU');

            const vsSrc = `#version 300 es
void main() { vec2 pos = vec2((gl_VertexID == 1) ? 3.0 : -1.0, (gl_VertexID == 2) ? 3.0 : -1.0); gl_Position = vec4(pos, 0.0, 1.0); }`;
            const fsHeader = `#version 300 es
precision highp float; precision highp int;
uniform uvec4 uSeeds; uniform uint uIters; uniform uint uRemainder; uniform uint uWidth;
out uvec4 outColor;
uint pcg_hash(uint inp) { uint state = inp * 747796405u + 2891336453u; uint word = ((state >> ((state >> 28u) + 4u)) ^ state) * 277803737u; return (word >> 22u) ^ word; }
uint rotl32(uint x, uint k) { return (x << k) | (x >> (32u - k)); }
uvec4 st; uint ctr;
uint next_dual() {
    uint r1 = rotl32(st.x + st.w, 7u) + st.x; uint t = st.y << 9u;
    st.z ^= st.x; st.w ^= st.y; st.y ^= st.z; st.x ^= st.w; st.z ^= t; st.w = rotl32(st.w, 11u);
    ctr += 0x9e3779b9u; return r1 ^ pcg_hash(ctr ^ uSeeds.y);
}
void init_state(uint tid) {
    uint s0 = pcg_hash(tid ^ uSeeds.x); uint s1 = pcg_hash(s0 ^ uSeeds.y ^ 0x9e3779b9u);
    uint s2 = pcg_hash(s1 ^ uSeeds.z ^ 0x85ebca6bu); uint s3 = pcg_hash(s2 ^ uSeeds.w ^ 0xc2b2ae35u);
    if ((s0 | s1 | s2 | s3) == 0u) s0 = 0x6d2b79f5u;
    st = uvec4(s0, s1, s2, s3); ctr = pcg_hash((tid * 0x9e3779b9u) ^ uSeeds.z) ^ uSeeds.w;
}`;
            const fsFast = fsHeader + `
void main() {
    uint tid = uint(gl_FragCoord.y) * uWidth + uint(gl_FragCoord.x);
    init_state(tid); uint hits = 0u; uint throwsDone = 0u;
    for (uint i = 0u; i < uIters; i++) {
        for (int k = 0; k < 4; k++) {
            float u = (float(next_dual() >> 8u) + 0.5) * (2.0 / 16777216.0) - 1.0;
            float v = (float(next_dual() >> 8u) + 0.5) * (2.0 / 16777216.0) - 1.0;
            float d = (float(next_dual() >> 8u) + 0.5) * (0.5 / 16777216.0);
            float r2 = u * u + v * v;
            bool ok = (r2 <= 1.0) && (r2 > 1e-12);
            throwsDone += ok ? 1u : 0u;
            hits += (ok && (4.0 * d * d * r2 <= v * v)) ? 1u : 0u;
        }
    }
    outColor = uvec4(hits, throwsDone, 0u, 0u);
}`;
            const fsExact = fsHeader + `
void main() {
    uint tid = uint(gl_FragCoord.y) * uWidth + uint(gl_FragCoord.x);
    uint myIters = uIters + (tid < uRemainder ? 1u : 0u);
    init_state(tid); uint hits = 0u; uint throwsDone = 0u;
    for (uint i = 0u; i < myIters; i++) {
        float u = 1.0, v = 1.0, r2 = 2.0;
        for (int tries = 0; tries < 24; tries++) {
            u = (float(next_dual() >> 8u) + 0.5) * (2.0 / 16777216.0) - 1.0;
            v = (float(next_dual() >> 8u) + 0.5) * (2.0 / 16777216.0) - 1.0;
            r2 = u * u + v * v;
            if (r2 <= 1.0 && r2 > 1e-12) break;
        }
        if (r2 <= 1.0 && r2 > 1e-12) {
            float d = (float(next_dual() >> 8u) + 0.5) * (0.5 / 16777216.0);
            throwsDone++; if (4.0 * d * d * r2 <= v * v) hits++;
        }
    }
    outColor = uvec4(hits, throwsDone, 0u, 0u);
}`;
            const buildProg = (fs) => {
                const comp = (t, src) => {
                    const sh = gl.createShader(t); gl.shaderSource(sh, src); gl.compileShader(sh);
                    if (!gl.getShaderParameter(sh, gl.COMPILE_STATUS)) throw new Error('GLSL');
                    return sh;
                };
                const p = gl.createProgram();
                gl.attachShader(p, comp(gl.VERTEX_SHADER, vsSrc));
                gl.attachShader(p, comp(gl.FRAGMENT_SHADER, fs));
                gl.linkProgram(p);
                if (!gl.getProgramParameter(p, gl.LINK_STATUS)) throw new Error('GL link');
                return { p, uSeeds: gl.getUniformLocation(p, 'uSeeds'), uIters: gl.getUniformLocation(p, 'uIters'), uRemainder: gl.getUniformLocation(p, 'uRemainder'), uWidth: gl.getUniformLocation(p, 'uWidth') };
            };
            this.glFastProg = buildProg(fsFast);
            this.glExactProg = buildProg(fsExact);
            const tex = gl.createTexture();
            gl.bindTexture(gl.TEXTURE_2D, tex);
            gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MIN_FILTER, gl.NEAREST);
            gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MAG_FILTER, gl.NEAREST);
            gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_S, gl.CLAMP_TO_EDGE);
            gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_T, gl.CLAMP_TO_EDGE);
            gl.texStorage2D(gl.TEXTURE_2D, 1, gl.RGBA32UI, this.glW, this.glH);
            const fbo = gl.createFramebuffer();
            gl.bindFramebuffer(gl.FRAMEBUFFER, fbo);
            gl.framebufferTexture2D(gl.FRAMEBUFFER, gl.COLOR_ATTACHMENT0, gl.TEXTURE_2D, tex, 0);
            if (gl.checkFramebufferStatus(gl.FRAMEBUFFER) !== gl.FRAMEBUFFER_COMPLETE) return false;
            this.gl = gl; this.glFbo = fbo; this.glVao = gl.createVertexArray();
            this.glReadBuf = new Uint32Array(this.glW * this.glH * 4);
            const probe = this._runWebGL2('exact', 0, 2048, new Uint32Array([11, 22, 33, 44]), false);
            if (probe.throws !== 2048) return false;
            this.backend = 'webgl2';
            return true;
        }

        _runWebGL2(kind, iters, remainder, seeds, captureWg) {
            const gl = this.gl;
            const prog = kind === 'fast' ? this.glFastProg : this.glExactProg;
            gl.bindFramebuffer(gl.FRAMEBUFFER, this.glFbo);
            gl.viewport(0, 0, this.glW, this.glH);
            gl.useProgram(prog.p);
            gl.bindVertexArray(this.glVao);
            gl.uniform4uiv(prog.uSeeds, seeds);
            gl.uniform1ui(prog.uIters, iters >>> 0);
            gl.uniform1ui(prog.uRemainder, remainder >>> 0);
            gl.uniform1ui(prog.uWidth, this.glW);
            gl.drawArrays(gl.TRIANGLES, 0, 3);
            gl.readPixels(0, 0, this.glW, this.glH, gl.RGBA_INTEGER, gl.UNSIGNED_INT, this.glReadBuf);
            const wgArray = captureWg ? new Uint32Array(this.glH * 2) : null;
            let hits = 0, throwsDone = 0;
            const buf = this.glReadBuf;
            for (let row = 0; row < this.glH; row++) {
                let rH = 0, rT = 0;
                const rowBase = row * this.glW * 4;
                for (let col = 0; col < this.glW; col++) {
                    rH += buf[rowBase + col * 4];
                    rT += buf[rowBase + col * 4 + 1];
                }
                if (wgArray) { wgArray[row * 2] = rH; wgArray[row * 2 + 1] = rT; }
                hits += rH;
                throwsDone += rT;
            }
            return { hits, throws: throwsDone, wgArray };
        }
    }

    const gpuEngine = new FastGpuBuffonEngine();

    function updateGpuResultUi(speedPerSec = null, elapsedSec = null) {
        const n = app.gpu.totalN, k = app.gpu.totalK;
        els.gpuResN.textContent = fmtBigIntTr(n);
        els.gpuResK.textContent = fmtBigIntTr(k);
        if (k > 0n) {
            const fullStr = bigIntPiString(n, k, 60);
            const probe = renderColoredPiStr(fullStr);
            const showDec = Math.min(60, Math.max(12, probe.matchedDigits + 6));
            const piStr = bigIntPiString(n, k, showDec);
            els.gpuResPi.innerHTML = renderColoredPiStr(piStr).html;
            const err = Math.abs(Number(piStr) - REAL_PI);
            const nNum = Number(n), kNum = Number(k);
            const ci = Number.isFinite(nNum) ? wilsonCi95(nNum, kNum) : null;
            els.gpuResErr.textContent = ci
                ? `${err.toFixed(7)} [${ci[0].toFixed(5)}, ${ci[1].toFixed(5)}]`
                : err.toFixed(8);
        } else {
            els.gpuResPi.textContent = '—';
            els.gpuResErr.textContent = '—';
        }
        if (speedPerSec !== null) els.gpuResSpeed.textContent = formatSpeedTr(speedPerSec);
        if (elapsedSec !== null) {
            const lbl = gpuEngine.backend === 'webgpu' ? 'WebGPU WGSL' : (gpuEngine.backend === 'webgl2' ? 'WebGL2 GPGPU' : 'CPU Yedek');
            els.gpuResTime.textContent = `${elapsedSec.toFixed(2).replace('.', ',')} sn · ${lbl}`;
        }
    }

    function setGpuSubmitUi(msg, cls = '') {
        els.gpuSubmitStatus.textContent = msg;
        els.gpuSubmitStatus.className = 'gpu-submit-status' + (cls ? ' ' + cls : '');
    }

    async function postSecureApi(action, payload) {
        const res = await fetch(`api.php?action=${action}`, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-Requested-With': 'KibritClient',
                'X-Kibrit-Token': PAGE_TOKEN,
            },
            body: JSON.stringify(payload),
        });
        const data = await res.json();
        return { ok: res.ok && data && data.ok, status: res.status, data };
    }

    async function setGpuSectionOpen(open) {
        app.gpu.open = open;
        els.gpuSection.hidden = !open;
        els.btnToggleGpu.setAttribute('aria-expanded', String(open));
        els.gpuToggleState.textContent = open ? 'Açık' : 'Kapalı';
        if (open) {
            els.gpuStatusLine.textContent = 'Donanım denetleniyor...';
            const b = await gpuEngine.init();
            if (b === 'webgpu') {
                els.gpuStatusLine.textContent = `WebGPU Aktif (${gpuEngine.wgWorkgroups * gpuEngine.wgSize} paralel iş parçacığı · ${gpuEngine.adapterName})`;
            } else if (b === 'webgl2') {
                els.gpuStatusLine.textContent = `WebGL2 GPGPU Aktif (65.536 paralel piksel · ${gpuEngine.adapterName})`;
            } else {
                els.gpuStatusLine.textContent = 'GPU hızlandırma desteklenmiyor — tarayıcı CPU yedek motoru kullanılacak.';
            }
        }
    }

    els.btnToggleGpu.addEventListener('click', () => setGpuSectionOpen(!app.gpu.open));
    els.btnCloseGpu.addEventListener('click', () => setGpuSectionOpen(false));
    document.querySelectorAll('[data-gpu-preset]').forEach((b) => {
        b.addEventListener('click', () => {
            if (!app.gpu.busy) els.gpuCustomCount.value = fmtBigIntTr(BigInt(b.dataset.gpuPreset));
        });
    });
    els.btnGpuReset.addEventListener('click', () => {
        if (app.gpu.busy) return;
        app.gpu.totalN = 0n; app.gpu.totalK = 0n;
        els.gpuResSpeed.textContent = '—';
        els.gpuResTime.textContent = '—';
        setGpuSubmitUi(
            ALLOW_EXTERNAL_GPU
                ? L(
                    'Kutucuk kapalıyken hesaplamalar yalnızca cihazınızda kalır; açıldığında hesaplanır hesaplanmaz doğrulamalı olarak canlı deneye aktarılır.',
                    'When unchecked, computations stay local on your device; when checked, verified results are streamed to the live experiment as soon as computed.'
                )
                : L(
                    'Dışarıdan sunucu katkısı yapılandırmada (config.json) kapalıdır. GPU hesaplamaları yalnızca yerel cihazınızda çalışır.',
                    'External server contributions are disabled in config.json. GPU computations run locally on your device only.'
                )
        );
        updateGpuResultUi();
    });
    els.btnGpuStop.addEventListener('click', () => { app.gpu.abort = true; });

    // Tek bir doğrulama penceresini sunucuya Commit -> Audit -> Verify akışıyla anında gönderir
    async function flushVerifiedWindow(win) {
        if (!win || !win.ticket || win.passes.length === 0) return { accepted: false, throwsAdded: 0 };
        const r1 = await postSecureApi('gpu_commit', {
            job_id: win.ticket.job_id,
            sig: win.ticket.sig,
            passes: win.passes,
        });
        if (!r1.ok || !Array.isArray(r1.data.audits)) {
            throw new Error((r1.data && r1.data.error) || 'Taahhüt reddedildi.');
        }
        const reveals = {};
        for (const aud of r1.data.audits) {
            const key = String(aud.pass);
            const arr = win.wgMap[key];
            if (!arr) throw new Error('Denetim verisi bulunamadı.');
            reveals[key] = Array.from(arr);
        }
        const r2 = await postSecureApi('gpu_verify_submit', {
            job_id: win.ticket.job_id,
            sig: win.ticket.sig,
            reveals,
        });
        if (!r2.ok) {
            throw new Error((r2.data && r2.data.error) || 'Doğrulama reddedildi.');
        }
        return {
            accepted: true,
            throwsAdded: Number(r2.data.throws_added || 0),
            audited: Number(r2.data.audited_workgroups || 0),
        };
    }

    async function requestNewWindowTicket() {
        const ch = await postSecureApi('gpu_challenge', { wg_count: gpuEngine.getWorkgroupCount() });
        if (!ch.ok || !Array.isArray(ch.data.seeds) || ch.data.seeds.length !== 4) {
            throw new Error((ch.data && ch.data.error) || 'Sunucu iş bileti alınamadı.');
        }
        return {
            ticket: ch.data,
            masterSeeds: new Uint32Array(ch.data.seeds.map((v) => v >>> 0)),
            passes: [],
            wgMap: {},
            passCounter: 0,
            throwsInWindow: 0,
        };
    }

    async function runDedicatedGpu(targetBig) {
        if (app.gpu.busy || targetBig <= 0n) return;
        await gpuEngine.init();

        const autoSubmit = ALLOW_EXTERNAL_GPU
            && Boolean(els.chkGpuAutoSubmit && els.chkGpuAutoSubmit.checked)
            && (gpuEngine.backend === 'webgpu' || gpuEngine.backend === 'webgl2')
            && targetBig >= 1000n;

        app.gpu.busy = true;
        app.gpu.abort = false;
        els.btnGpuRun.disabled = true;
        els.btnGpuReset.disabled = true;
        els.gpuCustomCount.disabled = true;
        els.chkGpuAutoSubmit.disabled = true;
        els.btnGpuStop.style.display = 'inline-block';
        els.gpuProgressBox.classList.add('show');

        // Adaptif gönderim aralığı: büyük sayılarda sunucuyu boğmaz.
        // Toplam tahmini süre T = hedef / hız; her ~T/10 (en az 4 sn, en çok 30 sn) veya
        // pencere bellek limiti (240 tur) dolduğunda tek seferde doğrulamalı gönderir.
        const MAX_PASSES_PER_WINDOW = 240;
        let curWin = null;
        let localSeeds = new Uint32Array(4);
        if (window.crypto && window.crypto.getRandomValues) window.crypto.getRandomValues(localSeeds);
        else for (let i = 0; i < 4; i++) localSeeds[i] = (Math.random() * 0x100000000) >>> 0;
        let localPassCounter = 0;

        let verifiedTotalBig = 0n;
        let verifiedWindows = 0;
        let verifyErrorMsg = '';
        let doneBig = 0n;
        const tStart = performance.now();
        let lastWindowFlushMs = tStart;
        let currentSendIntervalSec = 5.0;

        const computeAdaptiveIntervalSec = () => {
            const elapsedSec = Math.max(0.05, (performance.now() - tStart) / 1000);
            const speed = Number(doneBig) / elapsedSec;
            if (!Number.isFinite(speed) || speed <= 0) return 5.0;
            // Toplam tahmini süre (hedef / hız) 10 dilime bölünür; alt sınır 4 sn, üst sınır 30 sn
            const estTotalSec = Number(targetBig) / speed;
            return Math.max(4.0, Math.min(30.0, estTotalSec / 10.0));
        };

        const shouldFlushWindowNow = () => {
            if (!curWin || curWin.passes.length === 0) return false;
            if (curWin.passes.length >= MAX_PASSES_PER_WINDOW) return true;
            currentSendIntervalSec = computeAdaptiveIntervalSec();
            const sinceLastSec = (performance.now() - lastWindowFlushMs) / 1000;
            return sinceLastSec >= currentSendIntervalSec;
        };

        if (autoSubmit) {
            setGpuSubmitUi('Sunucudan tek kullanımlık kriptografik iş bileti alınıyor...');
            try {
                curWin = await requestNewWindowTicket();
                setGpuSubmitUi('Canlı hesaplama aktif — adaptif zaman aralığıyla doğrulamalı olarak sunucuya aktarılacak...');
            } catch (e) {
                verifyErrorMsg = e.message || String(e);
                curWin = null;
                setGpuSubmitUi(`Otomatik gönderim başlatılamadı (${verifyErrorMsg}); yalnızca yerel hesaplanıyor.`, 'err');
            }
        } else if (els.chkGpuAutoSubmit.checked && targetBig < 1000n) {
            setGpuSubmitUi('Otomatik sunucu katkısı için en az 1.000 atış gerekir; yerel olarak hesaplandı.');
        } else {
            setGpuSubmitUi('Yerel hesaplama modu aktif (sunucuya gönderilmiyor).');
        }

        const getNextPassSeeds = () => {
            if (curWin) {
                const idx = curWin.passCounter++;
                return { passIdx: idx, seeds: derivePassSeeds(curWin.masterSeeds, idx), winRef: curWin };
            }
            const idx = localPassCounter++;
            return { passIdx: idx, seeds: derivePassSeeds(localSeeds, idx), winRef: null };
        };

        const flushWindowIfNeeded = async (force) => {
            if (!curWin || curWin.passes.length === 0) return;
            if (!force && !shouldFlushWindowNow()) return;

            // Sunucu tarafı minimum 3 sn bekleme kuralına uyum (çok kısa son pencerede bekle)
            if (verifiedWindows > 0) {
                const sincePrev = (performance.now() - lastWindowFlushMs) / 1000;
                if (sincePrev < 3.15) {
                    await new Promise((r) => setTimeout(r, Math.ceil((3.15 - sincePrev) * 1000)));
                }
            }

            const winToSend = curWin;
            curWin = null;
            currentSendIntervalSec = computeAdaptiveIntervalSec();
            setGpuSubmitUi(
                `Pencere #${verifiedWindows + 1} (${fmtInt(winToSend.throwsInWindow)} atış, ${winToSend.passes.length} tur) sunucuda doğrulanıyor...`
            );
            try {
                const res = await flushVerifiedWindow(winToSend);
                lastWindowFlushMs = performance.now();
                if (res.accepted) {
                    verifiedWindows++;
                    verifiedTotalBig += BigInt(res.throwsAdded);
                    setGpuSubmitUi(
                        `Doğrulandı ve eklendi: +${fmtBigIntTr(verifiedTotalBig)} atış (${verifiedWindows} gönderim · aralık ~${currentSendIntervalSec.toFixed(1).replace('.', ',')} sn)`,
                        'ok'
                    );
                    pollApi();
                }
            } catch (err) {
                verifyErrorMsg = err.message || String(err);
                setGpuSubmitUi(`Doğrulama reddedildi: ${verifyErrorMsg}`, 'err');
                return;
            }
            if (!force && !app.gpu.abort && doneBig < targetBig && !verifyErrorMsg) {
                try {
                    curWin = await requestNewWindowTicket();
                } catch (err) {
                    verifyErrorMsg = err.message || String(err);
                    setGpuSubmitUi(`Yeni bilet alınamadı: ${verifyErrorMsg}`, 'err');
                }
            }
        };

        const recordWindowPass = async (winRef, passIdx, kind, iters, remainder, res) => {
            if (!winRef || !res.wgArray) return;
            const wgHash = await sha256Uint32Array(res.wgArray);
            winRef.passes.push({
                pass: passIdx, kind, iters, remainder,
                hits: res.hits, throws: res.throws, wg_hash: wgHash,
            });
            winRef.wgMap[String(passIdx)] = res.wgArray;
            winRef.throwsInWindow += res.throws;
        };

        const updateProgress = () => {
            const elapsedSec = Math.max(0.001, (performance.now() - tStart) / 1000);
            const doneNum = Number(doneBig), targetNum = Number(targetBig);
            const pct = targetNum > 0 ? Math.min(100, (doneNum / targetNum) * 100) : 0;
            els.gpuProgressText.textContent = `İşlenen: ${fmtBigIntTr(doneBig)} / ${fmtBigIntTr(targetBig)}`;
            els.gpuProgressPct.textContent = `%${pct.toFixed(1).replace('.', ',')}`;
            els.gpuProgressFill.style.width = `${pct.toFixed(2)}%`;
            updateGpuResultUi(doneNum / elapsedSec, elapsedSec);
        };

        try {
            if (gpuEngine.backend === 'webgpu') {
                const threads = BigInt(gpuEngine.wgWorkgroups * gpuEngine.wgSize);
                let groups4 = 64;
                const maxGroups4 = 512, minGroups4 = 8;

                const planFastGroups = (remBig) => {
                    const safeTarget = (remBig * 96n) / 100n;
                    const maxForRem = Number(safeTarget / (threads * 32n / 10n));
                    return Math.max(0, Math.min(groups4, Math.floor(maxForRem)));
                };

                let curSlot = 0;
                let inFlight = null;

                const canQueueMoreInWindow = () => !curWin || (!shouldFlushWindowNow() && curWin.passCounter < MAX_PASSES_PER_WINDOW);

                const firstG4 = planFastGroups(targetBig - doneBig);
                if (firstG4 >= 1) {
                    const meta = getNextPassSeeds();
                    gpuEngine._submitWebGPU(curSlot, 'fast', firstG4, 0, meta.seeds);
                    inFlight = { slot: curSlot, t0: performance.now(), g4: firstG4, passIdx: meta.passIdx, winRef: meta.winRef };
                    curSlot = 1 - curSlot;
                }

                while (inFlight !== null) {
                    let nextInFlight = null;
                    const estWillRemain = (targetBig - doneBig) - BigInt(inFlight.g4) * threads * 32n / 10n;
                    if (!app.gpu.abort && canQueueMoreInWindow()) {
                        const nextG4 = planFastGroups(estWillRemain);
                        if (nextG4 >= 1) {
                            const meta = getNextPassSeeds();
                            gpuEngine._submitWebGPU(curSlot, 'fast', nextG4, 0, meta.seeds);
                            nextInFlight = { slot: curSlot, t0: performance.now(), g4: nextG4, passIdx: meta.passIdx, winRef: meta.winRef };
                            curSlot = 1 - curSlot;
                        }
                    }

                    const res = await gpuEngine._readWebGPU(inFlight.slot, Boolean(inFlight.winRef));
                    const passMs = Math.max(0.2, performance.now() - inFlight.t0);
                    await recordWindowPass(inFlight.winRef, inFlight.passIdx, 'fast', inFlight.g4, 0, res);

                    doneBig += BigInt(res.throws);
                    app.gpu.totalN += BigInt(res.throws);
                    app.gpu.totalK += BigInt(res.hits);
                    updateProgress();

                    if (passMs < 24 && groups4 < maxGroups4) groups4 = Math.min(maxGroups4, groups4 * 2);
                    else if (passMs > 120 && groups4 > minGroups4) groups4 = Math.max(minGroups4, Math.floor(groups4 / 2));

                    // Chrome 4ms setTimeout kıskacından kaçın: yalnızca ~90ms'de bir UI boyaması için nefes ver
                    if (!app.gpu._lastYield || (performance.now() - app.gpu._lastYield) >= 90) {
                        app.gpu._lastYield = performance.now();
                        await new Promise((r) => requestAnimationFrame(r));
                    }

                    if (nextInFlight !== null) {
                        inFlight = nextInFlight;
                    } else {
                        // Adaptif süre veya tur sınırı dolduysa pencereyi doğrula ve gönder!
                        if (shouldFlushWindowNow()) {
                            await flushWindowIfNeeded(false);
                        }
                        if (!app.gpu.abort && doneBig < targetBig) {
                            const g4Again = planFastGroups(targetBig - doneBig);
                            if (g4Again >= 1) {
                                const meta = getNextPassSeeds();
                                gpuEngine._submitWebGPU(curSlot, 'fast', g4Again, 0, meta.seeds);
                                inFlight = { slot: curSlot, t0: performance.now(), g4: g4Again, passIdx: meta.passIdx, winRef: meta.winRef };
                                curSlot = 1 - curSlot;
                            } else {
                                inFlight = null;
                            }
                        } else {
                            inFlight = null;
                        }
                    }
                }

                // Kalan son küçük kuyruğu kesin tam sayı ile tamamla
                while (!app.gpu.abort && doneBig < targetBig) {
                    if (shouldFlushWindowNow()) {
                        await flushWindowIfNeeded(false);
                    }
                    const rem = targetBig - doneBig;
                    const takeNum = Number(rem > 8_000_000n ? 8_000_000n : rem);
                    const baseIters = Math.floor(takeNum / Number(threads));
                    const remainder = takeNum % Number(threads);
                    const meta = getNextPassSeeds();
                    gpuEngine._submitWebGPU(0, 'exact', baseIters, remainder, meta.seeds);
                    const res = await gpuEngine._readWebGPU(0, Boolean(meta.winRef));
                    await recordWindowPass(meta.winRef, meta.passIdx, 'exact', baseIters, remainder, res);
                    doneBig += BigInt(res.throws);
                    app.gpu.totalN += BigInt(res.throws);
                    app.gpu.totalK += BigInt(res.hits);
                    updateProgress();
                    await new Promise((r) => setTimeout(r, 0));
                }
            } else if (gpuEngine.backend === 'webgl2') {
                const pixels = BigInt(gpuEngine.glW * gpuEngine.glH);
                let groups4 = 64;
                const maxGroups4 = 512, minGroups4 = 8;

                while (!app.gpu.abort && doneBig < targetBig) {
                    if (shouldFlushWindowNow()) {
                        await flushWindowIfNeeded(false);
                    }
                    const rem = targetBig - doneBig;
                    const safeTarget = (rem * 95n) / 100n;
                    const useG4 = Math.min(groups4, Math.floor(Number(safeTarget / (pixels * 32n / 10n))));
                    const meta = getNextPassSeeds();
                    const t0 = performance.now();
                    let res;
                    if (useG4 >= 1) {
                        res = gpuEngine._runWebGL2('fast', useG4, 0, meta.seeds, Boolean(meta.winRef));
                        await recordWindowPass(meta.winRef, meta.passIdx, 'fast', useG4, 0, res);
                        const ms = Math.max(0.2, performance.now() - t0);
                        if (ms < 22 && groups4 < maxGroups4) groups4 = Math.min(maxGroups4, groups4 * 2);
                        else if (ms > 110 && groups4 > minGroups4) groups4 = Math.max(minGroups4, Math.floor(groups4 / 2));
                    } else {
                        const takeNum = Number(rem > 4_000_000n ? 4_000_000n : rem);
                        const bi = Math.floor(takeNum / Number(pixels));
                        const rm = takeNum % Number(pixels);
                        res = gpuEngine._runWebGL2('exact', bi, rm, meta.seeds, Boolean(meta.winRef));
                        await recordWindowPass(meta.winRef, meta.passIdx, 'exact', bi, rm, res);
                    }
                    doneBig += BigInt(res.throws);
                    app.gpu.totalN += BigInt(res.throws);
                    app.gpu.totalK += BigInt(res.hits);
                    updateProgress();
                    await new Promise((r) => requestAnimationFrame(r));
                }
            } else {
                while (!app.gpu.abort && doneBig < targetBig) {
                    const rem = targetBig - doneBig;
                    const take = Number(rem > 100000n ? 100000n : rem);
                    let hits = 0;
                    for (let i = 0; i < take; i++) {
                        let u, v, r2;
                        do { u = sandboxRng.next01() * 2 - 1; v = sandboxRng.next01() * 2 - 1; r2 = u * u + v * v; } while (r2 > 1 || r2 < 1e-12);
                        const d = sandboxRng.next01() * 0.5;
                        if (4 * d * d * r2 <= v * v) hits++;
                    }
                    doneBig += BigInt(take);
                    app.gpu.totalN += BigInt(take);
                    app.gpu.totalK += BigInt(hits);
                    updateProgress();
                    await new Promise((r) => setTimeout(r, 0));
                }
            }

            // Kalan son pencereyi hemen doğrula ve sunucuya gönder!
            if (curWin && curWin.passes.length > 0 && curWin.throwsInWindow >= 1000) {
                await flushWindowIfNeeded(true);
            }
        } catch (err) {
            els.gpuProgressText.textContent = `GPU hesaplama hatası: ${err.message || err}`;
        } finally {
            const elapsedSec = Math.max(0.001, (performance.now() - tStart) / 1000);
            updateGpuResultUi(Number(doneBig) / elapsedSec, elapsedSec);
            els.gpuProgressText.textContent = app.gpu.abort
                ? `Durduruldu — ${fmtBigIntTr(doneBig)} atış eklendi`
                : `Tamamlandı — ${fmtBigIntTr(doneBig)} atış (${elapsedSec.toFixed(2).replace('.', ',')} sn)`;

            if (autoSubmit && verifiedTotalBig > 0n && !verifyErrorMsg) {
                setGpuSubmitUi(
                    `Tamamlandı ve canlı deneye eklendi: +${fmtBigIntTr(verifiedTotalBig)} atış (${verifiedWindows} doğrulamalı pencere)`,
                    'ok'
                );
            }
            app.gpu.busy = false;
            els.btnGpuRun.disabled = false;
            els.btnGpuReset.disabled = false;
            els.gpuCustomCount.disabled = false;
            els.chkGpuAutoSubmit.disabled = false;
            els.btnGpuStop.style.display = 'none';
        }
    }

    els.btnGpuRun.addEventListener('click', () => {
        if (app.gpu.busy) return;
        const countBig = parseBigIntCount(els.gpuCustomCount.value);
        if (countBig <= 0n) { els.gpuCustomCount.focus(); return; }
        els.gpuCustomCount.value = fmtBigIntTr(countBig);
        runDedicatedGpu(countBig);
    });
    els.gpuCustomCount.addEventListener('keydown', (e) => { if (e.key === 'Enter' && !app.gpu.busy) els.btnGpuRun.click(); });

    els.tabLive.addEventListener('click', () => {
        app.mode = 'live';
        els.tabLive.classList.add('active');
        els.tabSandbox.classList.remove('active');
        els.sandboxBar.classList.remove('show');
        drawBoard();
    });
    els.tabSandbox.addEventListener('click', () => {
        app.mode = 'sandbox';
        els.tabSandbox.classList.add('active');
        els.tabLive.classList.remove('active');
        els.sandboxBar.classList.add('show');
        drawBoard();
    });
    els.btnAnimToggle.addEventListener('click', () => {
        app.animEnabled = !app.animEnabled;
        els.btnAnimToggle.textContent = app.animEnabled
            ? L('Animasyonu Kapat', 'Disable Animation')
            : L('Animasyonu Aç', 'Enable Animation');
        els.btnAnimToggle.classList.toggle('active', !app.animEnabled);
        if (app.animEnabled) drawBoard();
    });
    els.btnSparks.addEventListener('click', () => {
        app.showSparks = !app.showSparks;
        els.btnSparks.classList.toggle('active', app.showSparks);
        drawBoard();
    });
    els.densitySelect.addEventListener('change', () => {
        app.maxVisibleSticks = Number(els.densitySelect.value || 300);
        trimLiveSticks();
        drawBoard();
    });

    async function pollApi() {
        if (app.pollInFlight) return;
        app.pollInFlight = true;
        try {
            const url = app.lastStickId > 0 ? `api.php?since_stick=${app.lastStickId}` : 'api.php';
            const res = await fetch(url, { cache: 'no-store' });
            if (!res.ok) throw new Error('HTTP ' + res.status);
            const data = await res.json();
            if (data && data.ok) {
                updateTelemetry(data);
            } else {
                els.liveText.textContent = 'Bekleniyor';
                els.liveText.className = 'status-word offline';
            }
        } catch (_err) {
            els.liveText.textContent = 'Bağlantı yenileniyor';
            els.liveText.className = 'status-word offline';
        } finally {
            app.pollInFlight = false;
        }
    }

    function animate() {
        if (app.animEnabled) drawBoard();
        requestAnimationFrame(animate);
    }

    window.addEventListener('resize', () => {
        drawBoard();
        drawChart();
        drawAngleResiduals();
    });

    const I18N_EN = {
        kicker: 'Experimental Mathematics Report · Live Monte Carlo Simulation',
        h1: "Estimating π via Buffon's Matchstick Experiment",
        abstract: 'Continuous experimental convergence and statistical verification of π on a plane where parallel line spacing equals matchstick length (<span class="term" tabindex="0" data-term="d = L Koşulu" data-desc="Paralel çizgiler arası mesafe (d) tam olarak bir kibrit boyuna (L) eşit tutulduğunda kesişim olasılığı sadeleşerek P = 2/π olur; böylece 2N / K oranı doğrudan π sayısına yakınsar." data-term-en="d = L Condition" data-desc-en="When the spacing between parallel lines (d) equals the matchstick length (L), the crossing probability simplifies to P = 2/π, so 2N / K converges directly to π.">d = L</span>), driven by two independent random number sources (<span class="term" tabindex="0" data-term="Çift Rastgelelik (Dual-RNG XOR)" data-desc="Aynı anda iki bağımsız rastgele sayı kaynağının (PCG64DXSM ve işletim sistemi çekirdek CSPRNG) bit düzeyinde XOR ile birleştirilmesidir. XOR lemması gereği tekdüze dağılımı bozmadan rastgelelik kalitesini güvenceye alır." data-term-en="Dual Randomness (Dual-RNG XOR)" data-desc-en="Bitwise XOR combination of two independent random sources (PCG64DXSM and the OS kernel CSPRNG). By the XOR lemma, this preserves uniformity while ensuring high-grade randomness.">PCG64DXSM ⊕ CSPRNG</span>).',
        meta_status: 'Status:',
        meta_speed: 'Rate:',
        meta_rng: 'Generator:',
        meta_uptime: 'Uptime:',
        theme_system: 'System',
        theme_light: 'Light',
        theme_dark: 'Dark',
        gpu_module_label: 'GPU Compute Module',
        gpu_title: 'Optional GPU Compute Module',
        gpu_checking: 'Checking hardware...',
        gpu_input_placeholder: 'Enter any integer (e.g. 500000000, 100,000,000,000, 1 trillion)',
        gpu_quick_fill: 'Quick fill:',
        preset_10m: '10 Million',
        preset_100m: '100 Million',
        preset_1b: '1 Billion',
        preset_10b: '10 Billion',
        preset_100b: '100 Billion',
        preset_1t: '1 Trillion',
        gpu_preparing: 'Preparing...',
        gpu_res_n: 'Total GPU Throws (N)',
        gpu_res_k: 'Line Crossings (K)',
        gpu_res_pi: 'Computed π̂ (12 Digits)',
        gpu_res_err: 'Abs. Error & 95% CI',
        gpu_res_speed: 'Measured Speed',
        gpu_res_time: 'Elapsed & Kernel',
        gpu_auto_submit_label: 'Automatically submit verified results to the live experiment as soon as computed (cryptographic proof, unlimited)',
        gpu_submit_idle: 'When unchecked, computations stay local on your device; when checked, verified results are streamed to the live experiment as soon as computed.',
        gpu_submit_disabled: 'External server contributions are disabled in config.json. GPU computations run locally on your device only.',
        gpu_note: 'Enter arbitrarily large integers with dots/commas (100,000,000,000), plain digits (100000000000), or suffixes (500m, 50b, 1 trillion). Forged submissions and tampering are blocked via session signatures, SHA-256 commitments, and bit-exact server-side recomputation.',
        sec1_title: 'Live Numerical Estimate',
        sec1_note: 'Real-time measurement from the continuously running experiment',
        pi_kicker: 'Experimental π Estimate',
        calculating: 'Calculating...',
        kv_total_n: 'Total Matchsticks Thrown (N)',
        kv_total_k: 'Matchsticks Crossing a Line (K)',
        kv_abs_err: 'Absolute Error |π̂ − π|',
        kv_wilson: '95% Wilson Confidence Interval',
        kv_gpu_contrib: 'Verified GPU Contributions',
        sec2_title: 'Geometric Observation and Convergence Curve',
        sec2_note: 'Figure 1 shows the live plane; Figure 2 shows scale-dependent convergence and free exploration',
        opt_180: '180 matchsticks',
        opt_300: '300 matchsticks',
        opt_500: '500 matchsticks',
        btn_relock: 'Lock',
        btn_reset: 'Reset',
        sb_n: 'Thrown (N)',
        sb_k: 'Crossings (K)',
        sb_pi: 'Estimated π̂',
        sb_err: 'Absolute Error',
        fig1_caption: '<strong>Figure 1.</strong> Parallel plane with line spacing equal to matchstick length (d = L). Dark red-tipped sticks cross a line (counted); faded sticks do not; green dots mark exact intersection points.',
        free_hint: 'Scroll to zoom, drag to pan; double-click to reset view.',
        sec3_title: 'Statistical Health and Deviation Analysis',
        sec3_note: 'Hover or tap any underlined term to read its definition and statistical purpose',
        tbl1_title: 'Table 1. Statistical Consistency Summary',
        measuring: 'Measuring',
        tbl1_desc: 'Agreement with the theoretical Buffon distribution. The first two rows are derived directly from observed throws without using true π.',
        tbl1_c1: 'Metric',
        tbl1_c2: 'Observed Value',
        tbl1_c3: 'Theoretical Expectation',
        tbl1_c4: 'Difference / Status',
        tbl1_r1: '95% Wilson Confidence Interval [π_low, π_high]',
        tbl1_r2: 'Mean Vertical Projection E[|sin θ|]',
        tbl1_r3: 'Observed Crossing Rate (K / N)',
        tbl1_r4: 'Standard Score (Z-Score)',
        fig3_title: 'Figure 3. Parallel Line Residuals (y = 1..5)',
        fig3_desc: '<span class="term" tabindex="0" data-term="Standartlaştırılmış Sapma z = (O − E) / √E" data-desc="Milyonlarca atışta ham yüzdeler hep %20,00 gibi göründüğü için her çizginin beklenen sayıdan farkı kendi standart hatasına bölünür. Böylece küçük dalgalanmalar her ölçekte açıkça seçilir." data-term-en="Standardized Residual z = (O − E) / √E" data-desc-en="At millions of throws, raw percentages all look like 20.00%. Dividing each line\'s count difference by its standard error reveals fine-grained fluctuations at every scale.">Standardized residual z = (O − E)/√E</span> from the expected equal share (20%). Bars left of zero are below average, right are above; dashed lines mark ±2σ.',
        fig3_axis: 'Diff (sticks) · z',
        fig4_title: 'Figure 4. Angular Uniformity Residuals (0°–180°, 18 Bins)',
        fig4_desc: 'Standardized z-residual of each 10° angular bin from the expected N/18 count. Bars fluctuating within ±2σ confirm unbiased directional sampling. Hover any bar for details.',
        sec4_title: 'Scale Records and Mathematical Method',
        sec4_note: 'Scale-based convergence milestones and the underlying probability theory',
        tbl2_title: 'Table 2. Scale-Based Milestones',
        tbl2_desc: 'Instantaneous π̂ snapshots recorded when specific throw thresholds are reached.',
        tbl2_c1: 'Throws (N)',
        tbl2_c2: 'Crossings (K)',
        tbl2_c3: 'Estimate π̂',
        tbl2_c4: 'Absolute Error',
        loading: 'Loading...',
        methods_title: 'Mathematical Method and Convergence',
        methods_p1: '<strong>Geometric Probability:</strong> When a matchstick of length <em>L = d</em> is dropped uniformly at random onto parallel lines spaced <em>d</em> apart, its center distance to the nearest line <em>y ∈ [0, d/2]</em> and angle <em>θ ∈ [0, π)</em> are uniform. A crossing occurs iff <em>y ≤ (L/2) sin(θ)</em>:',
        methods_math: 'P(crossing) = (1/π) ∫₀^π sin(θ) dθ = 2/π ≈ 0.63661977  ⇒  π̂ = 2N / K',
        methods_p2: '<strong><span class="term" tabindex="0" data-term="Birim Daire Reddetme Örneklemesi" data-desc="π sayısını bulmaya çalışırken rastgele açı için π veya sin/cos kullanmak döngüsel olur. Bunun yerine [-1, 1]² karesinden seçilen (u, v) noktalarının yalnızca u² + v² ≤ 1 koşulunu sağlayanları alınır; elde edilen yön vektörü tam tekdüze açıya sahiptir." data-term-en="Unit-Disk Rejection Sampling" data-desc-en="Using π, sin, or cos to sample random angles while estimating π would be circular. Instead, (u, v) points from [-1, 1]² with u² + v² ≤ 1 yield an exact uniform direction vector.">Avoiding Circularity (Unit-Disk Rejection):</span></strong> Neither <code>π</code>, <code>sin</code>, nor <code>cos</code> is ever used to generate directions. Points <em>(u, v)</em> sampled inside the unit square via dual randomness are accepted when inside the unit disk, and crossings are tested directly with <code>4 d² (u² + v²) ≤ v²</code>.',
        methods_p3: '<strong><span class="term" tabindex="0" data-term="100 Kat Kuralı (1 / √N Yasası)" data-desc="Binom varyansı gereği hata atış sayısının kareköküyle ters orantılı küçülür. Hatayı 10 kat azaltıp π\'de +1 kesin basamak daha kazanmak için atış sayısını 10² = 100 kat artırmak gerekir." data-term-en="100× Rule (1 / √N Law)" data-desc-en="By binomial variance, error decreases inversely with √N. Reducing error by 10× to gain +1 reliable digit of π requires 10² = 100× more throws.">Convergence Rate (100× Rule):</span></strong> By the delta method, the standard error shrinks as <code>σ(π̂) = π √((π − 2) / (2N)) ≈ 2.374 / √N</code>. Gaining each additional reliable decimal digit of π therefore requires roughly 100× more throws.',
        sec5_title: 'History and Scientific Significance',
        sec5_note: 'From 1733 geometric probability to modern Monte Carlo simulations',
        hist_title: 'Three Centuries of Development',
        hist_intro: "Buffon's needle (matchstick) problem is widely recognized as the founding problem of <strong>geometric probability</strong> and the earliest precursor to modern <strong>Monte Carlo methods</strong>. This unexpected bridge between a randomly dropped straight rod and the circle constant <strong>π</strong> moved probability theory beyond games of chance into continuous geometry and integral calculus.",
        tl1_t: 'Comte de Buffon and the First Presentation',
        tl1_p: 'French naturalist and mathematician Georges-Louis Leclerc, Comte de Buffon, presented a memoir to the Royal Academy of Sciences in Paris on the <em>franc-carreau</em> coin-tossing game on tiled floors — the first systematic treatment of probability over continuous geometric spaces.',
        tl2_t: "The Needle Problem in Essai d'arithmétique morale",
        tl2_p: 'In a supplement to his <em>Histoire Naturelle</em>, Buffon published the famous needle problem and proved via integral calculus that a needle of length <em>L</em> dropped onto parallel lines spaced <em>d</em> apart crosses a line with probability <code>2L / (πd)</code>.',
        tl3_t: "Pierre-Simon Laplace's Inversion Idea",
        tl3_p: 'In his landmark <em>Théorie analytique des probabilités</em>, Laplace generalized the problem to a rectangular grid (the Buffon–Laplace problem) and was the first to explicitly propose inverting the experiment to <strong>estimate π empirically</strong> from many throws.',
        tl4_t: 'Early Physical Trials: Wolf, Smith, and Captain Fox',
        tl4_p: 'Swiss astronomer Rudolf Wolf (1850) obtained 3.1596 in 5,000 throws; Ambrose Smith (1855) obtained 3.1553 in 3,204 throws; and Captain O. C. Fox (1864), while recovering from a Civil War wound, reached 3.1595 in 1,030 throws.',
        tl5_t: 'Joseph-Émile Barbier and "Buffon\'s Noodle"',
        tl5_p: 'Barbier proved elegantly using linearity of expectation — without calculus — that the needle need not be straight: any bent, curved, or even closed curve of length <em>L</em> has the exact same expected number of crossings <code>2L / (πd)</code>.',
        tl6_t: 'The Mario Lazzarini Case and Stopping Bias',
        tl6_p: 'Italian mathematician Mario Lazzarini reported 1,808 crossings in 3,408 throws, yielding <code>3.1415929</code> (6 correct digits). Statisticians later noted the extreme improbability of achieving such accuracy at 3,408 throws and its exact match to <code>355/113</code>, making it a classic textbook case of <em>stopping bias</em>.',
        tl7_yr: '1940s–Present',
        tl7_t: 'Forerunner of Modern Monte Carlo Methods',
        tl7_p: "In the 1940s, Stanislaw Ulam, John von Neumann, and Nicholas Metropolis brought Buffon's principle of computing deterministic constants and integrals via random sampling into the computer age. Today Monte Carlo methods power particle physics, ray tracing, and financial risk modeling.",
        tbl3_title: 'Table 3. Comparison of Historical Experiments',
        tbl3_desc: 'Scale comparison between historical physical trials and this live numerical simulation.',
        tbl3_c1: 'Experimenter / Year',
        tbl3_c2: 'Throws (N)',
        tbl3_c3: 'Estimated π̂',
        tbl3_c4: 'Error',
        hist_fox: 'Captain O. C. Fox (1864)',
        hist_live_sim: 'This Live Simulation',
        tbl3_footnote: "* Lazzarini's 1901 result is widely cited in modern statistics literature as a likely example of stopping bias.",
        footer_brand: "Buffon's Matchstick Experiment · Live Numerical Simulation Platform",
        disc_intro: 'Before using this experimental platform, please read and accept the following terms:',
        disc_1: '<strong>Educational &amp; Demonstration Purpose:</strong> This site is provided "as-is" strictly for educational visualization of probability theory and Monte Carlo methods. Numerical estimates must not be used for commercial, engineering, or safety-critical decisions.',
        disc_2: '<strong>Local Hardware (GPU / CPU) Responsibility:</strong> The optional GPU Compute Module and high-count manual browser simulations run locally on your own device (GPU, CPU, memory) at your discretion. The site owner and developer bear no liability for temporary slowdowns, heat, battery drain, browser crashes, or any hardware issues.',
        disc_3: '<strong>No Uptime or Data Guarantee:</strong> No guarantee is provided against interruptions, resets, or data changes due to maintenance or connectivity issues.',
        disc_4: '<strong>Verified Contributions &amp; Security:</strong> Optional GPU contributions submitted to the server are subject to cryptographic verification and rate limits; tampering attempts are rejected automatically.',
        disc_check: 'I have read and understood the disclaimer above and accept full responsibility for using this platform.',
        unlock_title: 'Unlock 1,000,000 Manual Throws',
        unlock_body: 'This option computes 1,000,000 random matchsticks at once on your browser CPU. It is locked by default to prevent accidental triggers on low-power devices. For larger counts, open the dedicated GPU Compute Module from the top bar.',
        unlock_check: 'I confirm unlocking the 1,000,000 manual matchsticks option.',
        unlock_cancel: 'Cancel',
        unlock_confirm: 'Confirm and Unlock',
        btnGpuRun: 'Compute on GPU',
        btnGpuStop: 'Stop',
        btnGpuReset: 'Reset Counter',
        btnCloseGpu: 'Close Module',
        tabLive: 'Live Stream',
        tabSandbox: 'Manual Test',
        btnSparks: 'Intersection Points',
        chartModeLog: 'Logarithmic',
        chartModeRecent: 'Recent',
        chartModeError: 'Error (log-log)',
        chartModeFree: 'Free Explore',
        btnFreeZoomIn: 'Zoom In',
        btnFreeZoomOut: 'Zoom Out',
        btnFreeReset: 'Reset View',
        btnOpenDisclaimer: 'Disclaimer',
        disclaimerTitle: 'Disclaimer and Terms of Use',
        btnAcceptDisclaimer: 'I Accept and Enter',
    };

    const I18N_TR_IDS = {
        btnGpuRun: 'GPU ile Hesapla',
        btnGpuStop: 'Durdur',
        btnGpuReset: 'Sayacı Sıfırla',
        btnCloseGpu: 'Modülü Kapat',
        tabLive: 'Canlı Akış',
        tabSandbox: 'Manuel Deney',
        btnSparks: 'Kesişim Noktası',
        chartModeLog: 'Logaritmik',
        chartModeRecent: 'Son Dönem',
        chartModeError: 'Hata (log-log)',
        chartModeFree: 'Serbest Mod',
        btnFreeZoomIn: 'Yakınlaştır',
        btnFreeZoomOut: 'Uzaklaştır',
        btnFreeReset: 'Görünümü Sıfırla',
        btnOpenDisclaimer: 'Sorumluluk Reddi',
        disclaimerTitle: 'Sorumluluk Reddi ve Kullanım Koşulları',
        btnAcceptDisclaimer: 'Kabul Ediyorum ve Deneye Gir',
    };

    function detectInitialLang() {
        try {
            const saved = localStorage.getItem('kibrit_lang');
            if (saved === 'tr' || saved === 'en') return saved;
        } catch (_e) {}
        const navLang = (navigator.language || (navigator.languages && navigator.languages[0]) || 'tr').toLowerCase();
        return navLang.startsWith('tr') ? 'tr' : 'en';
    }

    function applyLanguage(lang) {
        app.lang = lang === 'en' ? 'en' : 'tr';
        document.documentElement.lang = app.lang;
        els.btnLangTr.classList.toggle('active', app.lang === 'tr');
        els.btnLangEn.classList.toggle('active', app.lang === 'en');
        try { localStorage.setItem('kibrit_lang', app.lang); } catch (_e) {}

        const isEn = app.lang === 'en';
        document.querySelectorAll('[data-i18n]').forEach((el) => {
            if (el.dataset.trOrig === undefined) el.dataset.trOrig = el.textContent;
            const k = el.getAttribute('data-i18n');
            el.textContent = isEn && I18N_EN[k] ? I18N_EN[k] : el.dataset.trOrig;
        });
        document.querySelectorAll('[data-i18n-html]').forEach((el) => {
            if (el.dataset.trOrigHtml === undefined) el.dataset.trOrigHtml = el.innerHTML;
            const k = el.getAttribute('data-i18n-html');
            el.innerHTML = isEn && I18N_EN[k] ? I18N_EN[k] : el.dataset.trOrigHtml;
        });
        document.querySelectorAll('[data-i18n-placeholder]').forEach((el) => {
            if (el.dataset.trOrigPh === undefined) el.dataset.trOrigPh = el.getAttribute('placeholder') || '';
            const k = el.getAttribute('data-i18n-placeholder');
            el.setAttribute('placeholder', isEn && I18N_EN[k] ? I18N_EN[k] : el.dataset.trOrigPh);
        });
        bindTermPopovers(document);

        for (const id of Object.keys(I18N_TR_IDS)) {
            const el = document.getElementById(id);
            if (el) el.textContent = isEn ? I18N_EN[id] : I18N_TR_IDS[id];
        }
        els.gpuToggleState.textContent = app.gpu.open ? L('Açık', 'Open') : L('Kapalı', 'Closed');
        els.btnAnimToggle.textContent = app.animEnabled
            ? L('Animasyonu Kapat', 'Disable Animation')
            : L('Animasyonu Aç', 'Enable Animation');
        document.title = isEn
            ? "Buffon's Matchstick Experiment — Live Monte Carlo Simulation"
            : "Buffon'un Kibrit Deneyi — Canlı Sayısal Simülasyon";

        for (let i = 0; i < lineRowEls.length; i++) {
            if (lineRowEls[i].lbl) lineRowEls[i].lbl.textContent = L(`Çizgi ${i + 1}`, `Line ${i + 1}`);
        }
        render1MLockState();
        setChartMode(app.chartMode);
        drawAngleResiduals();
        if (app.lastApiData) updateTelemetry(app.lastApiData);
    }

    els.btnLangTr.addEventListener('click', () => applyLanguage('tr'));
    els.btnLangEn.addEventListener('click', () => applyLanguage('en'));

    // Başlangıç dil ve tema durumu
    applyLanguage(detectInitialLang());
    try {
        if (localStorage.getItem(DISCLAIMER_KEY) !== '1') {
            openDisclaimer(true);
        }
    } catch (_e) {
        openDisclaimer(true);
    }
    try {
        applyThemePref(localStorage.getItem('kibrit_theme') || 'system');
    } catch (_e) {
        applyThemePref('system');
    }

    pollApi();
    setInterval(pollApi, 450);
    requestAnimationFrame(animate);
})();
</script>
</body>
</html>
