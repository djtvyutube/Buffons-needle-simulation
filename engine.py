#!/usr/bin/env python3
"""
Buffon's Needle Experiment — High-Throughput Background Simulation Engine.

Features:
  - Parallel line spacing d = 1.0, needle length L = 1.0 (P = 2 / pi).
  - Dual-RNG XOR: NumPy PCG64DXSM XOR Linux kernel os.urandom
    (64-bit bitwise XOR -> 53-bit IEEE-754 uniform floats).
  - Never uses math.pi, sin, or cos in the simulation decision.
  - Default throughput: 100,000 throws / 0.20s (~500,000 throws/s).
  - Atomically ingests cryptographically verified community GPU contributions.
  - Hybrid logarithmic + recent history selection preserves all scales (10^2 -> 10^10+).
"""

from __future__ import annotations

import argparse
import fcntl
import hashlib
import hmac
import json
import math
import os
import random
import secrets
import signal
import sqlite3
import sys
import time
from pathlib import Path
from typing import Any

try:
    import numpy as np

    HAS_NUMPY = True
except ImportError:
    np = None
    HAS_NUMPY = False

try:
    from verify_gpu import verify_workgroup as gpu_verify_workgroup
except ImportError:
    gpu_verify_workgroup = None

BASE_DIR = Path(__file__).resolve().parent
CONFIG_PATH = BASE_DIR / "config.json"
DATA_DIR = BASE_DIR / "data"
DB_PATH = DATA_DIR / "kibrit.db"
STATE_PATH = DATA_DIR / "state.json"
PID_PATH = DATA_DIR / "engine.pid"
LOCK_PATH = DATA_DIR / "engine.lock"
# Secrets and verification queue live outside the webroot (/tmp, unreachable over HTTP)
SECURE_DIR = Path(os.environ.get("KIBRIT_SECURE_DIR", "/tmp/kibritdeneyi_secure"))
SECRET_PATH = SECURE_DIR / ".hmac_secret"
GPU_QUEUE_DIR = SECURE_DIR / "gpu_queue"
GPU_APPLIED_DIR = GPU_QUEUE_DIR / "applied"

BOARD_WIDTH = 10.0
BOARD_HEIGHT = 6.0
STICK_LENGTH = 1.0
LINE_SPACING = 1.0
NUM_LINES = 5
NUM_ANGLE_BINS = 18
MAX_RECENT_STICKS = 180
MAX_JSON_HISTORY = 220
INV_2_53 = 1.0 / float(1 << 53)
Z_95 = 1.959963984540054

MILESTONE_TARGETS = [
    100,
    1_000,
    10_000,
    50_000,
    100_000,
    500_000,
    1_000_000,
    5_000_000,
    10_000_000,
    50_000_000,
    100_000_000,
    500_000_000,
    1_000_000_000,
    5_000_000_000,
    10_000_000_000,
    50_000_000_000,
    100_000_000_000,
]

EARLY_HISTORY_POINTS = [
    10, 25, 50, 100, 200, 500, 1_000, 2_000, 5_000,
    10_000, 25_000, 50_000, 100_000,
]

REAL_PI_REF = math.pi
THEORETICAL_P = 2.0 / REAL_PI_REF


def ensure_dirs() -> None:
    DATA_DIR.mkdir(parents=True, exist_ok=True)
    try:
        os.chmod(DATA_DIR, 0o775)
    except OSError:
        pass
    for d in (SECURE_DIR, GPU_QUEUE_DIR, GPU_APPLIED_DIR):
        d.mkdir(parents=True, exist_ok=True)
        try:
            os.chmod(d, 0o770)
        except OSError:
            pass


def load_config() -> dict[str, Any]:
    defaults: dict[str, Any] = {
        "allow_external_gpu_contributions": True,
        "engine_batch_size": 100000,
        "engine_tick_interval": 0.20,
    }
    if CONFIG_PATH.exists():
        try:
            loaded = json.loads(CONFIG_PATH.read_text(encoding="utf-8"))
            if isinstance(loaded, dict):
                defaults.update(loaded)
        except Exception:
            pass
    return defaults


def read_hmac_secret() -> bytes | None:
    if not SECRET_PATH.exists():
        return None
    try:
        return SECRET_PATH.read_text(encoding="utf-8").strip().encode("utf-8")
    except OSError:
        return None


def init_db() -> sqlite3.Connection:
    conn = sqlite3.connect(str(DB_PATH), timeout=10.0)
    conn.execute("PRAGMA journal_mode=DELETE;")
    conn.execute("PRAGMA synchronous=NORMAL;")
    conn.execute(
        """
        CREATE TABLE IF NOT EXISTS meta (
            key TEXT PRIMARY KEY,
            value TEXT NOT NULL
        )
        """
    )
    conn.execute(
        """
        CREATE TABLE IF NOT EXISTS history (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            n INTEGER NOT NULL,
            k INTEGER NOT NULL,
            pi REAL NOT NULL,
            ts REAL NOT NULL
        )
        """
    )
    conn.execute(
        """
        CREATE TABLE IF NOT EXISTS milestones (
            target INTEGER PRIMARY KEY,
            n INTEGER NOT NULL,
            k INTEGER NOT NULL,
            pi REAL NOT NULL,
            err REAL NOT NULL,
            ts REAL NOT NULL
        )
        """
    )
    conn.execute("CREATE INDEX IF NOT EXISTS idx_history_n ON history(n)")
    conn.commit()
    try:
        os.chmod(DB_PATH, 0o664)
    except OSError:
        pass
    return conn


def load_meta(conn: sqlite3.Connection) -> dict[str, str]:
    rows = conn.execute("SELECT key, value FROM meta").fetchall()
    return {k: v for k, v in rows}


def save_meta(conn: sqlite3.Connection, mapping: dict[str, Any]) -> None:
    conn.executemany(
        "INSERT OR REPLACE INTO meta (key, value) VALUES (?, ?)",
        [(k, str(v)) for k, v in mapping.items()],
    )


def fetch_milestones(conn: sqlite3.Connection) -> list[dict[str, Any]]:
    rows = conn.execute(
        "SELECT target, n, k, pi, err, ts FROM milestones ORDER BY target ASC"
    ).fetchall()
    return [
        {
            "target": int(r[0]),
            "n": int(r[1]),
            "k": int(r[2]),
            "pi": float(r[3]),
            "err": float(r[4]),
            "t": float(r[5]),
        }
        for r in rows
    ]


def fetch_decimated_history(
    conn: sqlite3.Connection, max_points: int = MAX_JSON_HISTORY
) -> list[dict[str, Any]]:
    """
    Hybrid history selection providing uniform logarithmic coverage (10^2 -> 10^10+)
    plus high resolution over the latest 70 points.
    """
    all_rows = conn.execute(
        "SELECT n, k, pi, ts FROM history ORDER BY n ASC, id ASC"
    ).fetchall()
    if not all_rows:
        return []

    # Deduplicate identical N values
    dedup = []
    last_n = -1
    for r in all_rows:
        rn = int(r[0])
        if rn > last_n and float(r[2]) > 0.0:
            dedup.append(r)
            last_n = rn

    if len(dedup) <= max_points:
        picked = dedup
    else:
        tail_keep = min(70, max_points // 3)
        head = dedup[:-tail_keep]
        tail = dedup[-tail_keep:]
        budget = max_points - len(tail)

        # Sample head uniformly in log10(N) space for gapless log charts
        log_min = math.log10(max(10, int(head[0][0])))
        log_max = math.log10(max(10, int(head[-1][0])))
        picked_indices: set[int] = {0, len(head) - 1}

        if log_max > log_min and budget > 2:
            lo_ptr = 0
            for i in range(1, budget - 1):
                target_log = log_min + (i / (budget - 1)) * (log_max - log_min)
                target_n = 10.0 ** target_log
                while lo_ptr + 1 < len(head) and int(head[lo_ptr][0]) < target_n:
                    lo_ptr += 1
                picked_indices.add(lo_ptr)

        # Fill remaining budget linearly
        if len(picked_indices) < budget:
            step = (len(head) - 1) / max(1, budget - 1)
            for i in range(budget):
                picked_indices.add(int(round(i * step)))

        picked_head = [head[idx] for idx in sorted(picked_indices)]
        picked = picked_head + tail

    return [
        {"n": int(r[0]), "k": int(r[1]), "pi": float(r[2]), "t": float(r[3])}
        for r in picked
    ]


def atomic_write_json(path: Path, payload: dict[str, Any]) -> None:
    tmp_path = path.with_suffix(".json.tmp")
    raw = json.dumps(payload, separators=(",", ":"), ensure_ascii=False)
    with open(tmp_path, "w", encoding="utf-8") as fh:
        fh.write(raw)
    try:
        os.chmod(tmp_path, 0o644)
    except OSError:
        pass
    os.replace(tmp_path, path)


def wilson_pi_ci95(n: int, k: int) -> tuple[float | None, float | None]:
    if n <= 0 or k <= 0:
        return None, None
    p_hat = k / n
    z2 = Z_95 * Z_95
    denom = 1.0 + z2 / n
    center = (p_hat + z2 / (2.0 * n)) / denom
    margin = (
        Z_95 * math.sqrt((p_hat * (1.0 - p_hat)) / n + z2 / (4.0 * n * n))
    ) / denom
    p_low = max(1e-12, center - margin)
    p_high = min(1.0, center + margin)
    return (2.0 / p_high, 2.0 / p_low)


def chi_square_uniform(counts: list[int]) -> float | None:
    total = sum(counts)
    m = len(counts)
    if total < m * 5 or m <= 1:
        return None
    expected = total / m
    return sum(((c - expected) ** 2) / expected for c in counts)


class DualRandomSource:
    """
    Combines two independent random number generators via 64-bit XOR:
      1) NumPy PCG64DXSM (64-bit istatistiksel PRNG)
      2) os.urandom (Linux kernel cryptographic CSPRNG)
    """

    def __init__(self) -> None:
        self.has_numpy = HAS_NUMPY
        if HAS_NUMPY:
            seed_int = int.from_bytes(os.urandom(32), "little")
            self.bitgen1 = np.random.PCG64DXSM(seed_int)
            self.sources = [
                "PCG64DXSM (NumPy PRNG)",
                "os.urandom (Linux Kernel CSPRNG)",
            ]
            self.combiner = "64-bit XOR -> 53-bit IEEE-754 uniform"
        else:
            self.py_rng1 = random.Random(int.from_bytes(os.urandom(32), "little"))
            self.py_rng2 = secrets.SystemRandom()
            self.sources = [
                "MersenneTwister (random.Random)",
                "SystemRandom (os.urandom CSPRNG)",
            ]
            self.combiner = "53-bit XOR -> IEEE-754 uniform"

    def uniform_array(self, n: int, low: float = 0.0, high: float = 1.0) -> Any:
        a = self.bitgen1.random_raw(size=n)
        b = np.frombuffer(os.urandom(n * 8), dtype=np.uint64)
        u01 = ((a ^ b) >> np.uint64(11)).astype(np.float64) * INV_2_53
        if low == 0.0 and high == 1.0:
            return u01
        return low + u01 * (high - low)

    def uniform_scalar(self, low: float = 0.0, high: float = 1.0) -> float:
        a = self.py_rng1.getrandbits(53)
        b = self.py_rng2.getrandbits(53)
        u01 = (a ^ b) * INV_2_53
        return low + u01 * (high - low)


def simulate_batch_numpy(
    dual_rng: DualRandomSource, batch_size: int, sample_count: int
) -> tuple[Any, list[dict[str, Any]], list[int], list[int], float]:
    ux_parts = []
    uy_parts = []
    need = batch_size
    while need > 0:
        m = int(need * 1.32) + 64
        u = dual_rng.uniform_array(m, -1.0, 1.0)
        v = dual_rng.uniform_array(m, -1.0, 1.0)
        r2 = u * u + v * v
        mask = (r2 <= 1.0) & (r2 > 1e-18)
        u_ok = u[mask]
        v_ok = v[mask]
        inv_r = 1.0 / np.sqrt(r2[mask])
        take = min(need, len(u_ok))
        ux_parts.append(u_ok[:take] * inv_r[:take])
        uy_parts.append(v_ok[:take] * inv_r[:take])
        need -= take

    if len(ux_parts) == 1:
        dx = ux_parts[0]
        dy = uy_parts[0]
    else:
        dx = np.concatenate(ux_parts)
        dy = np.concatenate(uy_parts)

    yc = dual_rng.uniform_array(batch_size, 0.5, BOARD_HEIGHT - 0.5)
    nearest_line = np.floor(yc + 0.5)
    abs_dy = np.abs(dy)
    dist = np.abs(yc - nearest_line)
    crossed = dist <= (0.5 * abs_dy)

    line_counts_arr = np.bincount(
        nearest_line[crossed].astype(np.int64), minlength=NUM_LINES + 1
    )[1 : NUM_LINES + 1]
    line_counts = [int(v) for v in line_counts_arr]

    # float32 arctan2 for fast 10-degree diagnostic binning (does not affect simulation)
    angles_deg = (
        np.degrees(np.arctan2(dy.astype(np.float32), dx.astype(np.float32))) % 180.0
    )
    angle_idx = np.clip((angles_deg * 0.1).astype(np.int64), 0, NUM_ANGLE_BINS - 1)
    angle_counts = [
        int(v) for v in np.bincount(angle_idx, minlength=NUM_ANGLE_BINS)
    ]
    sum_abs_dy = float(np.sum(abs_dy))

    take_vis = min(sample_count, batch_size)
    start_idx = batch_size - take_vis
    xc_vis = dual_rng.uniform_array(take_vis, 0.6, BOARD_WIDTH - 0.6)
    yc_vis = yc[start_idx:]
    dx_vis = dx[start_idx:]
    dy_vis = dy[start_idx:]
    c_vis = crossed[start_idx:]
    line_vis = nearest_line[start_idx:]

    sticks: list[dict[str, Any]] = []
    for i in range(take_vis):
        x = float(xc_vis[i])
        y = float(yc_vis[i])
        vx = float(dx_vis[i])
        vy = float(dy_vis[i])
        is_c = bool(c_vis[i])
        item: dict[str, Any] = {
            "x1": round(x - 0.5 * vx, 4),
            "y1": round(y - 0.5 * vy, 4),
            "x2": round(x + 0.5 * vx, 4),
            "y2": round(y + 0.5 * vy, 4),
            "c": 1 if is_c else 0,
        }
        if is_c and abs(vy) > 1e-12:
            iy = float(line_vis[i])
            ix = x + (iy - y) * (vx / vy)
            item["ix"] = round(ix, 4)
            item["iy"] = round(iy, 4)
        sticks.append(item)

    return crossed, sticks, line_counts, angle_counts, sum_abs_dy


def simulate_batch_pure(
    dual_rng: DualRandomSource, batch_size: int, sample_count: int
) -> tuple[list[int], list[dict[str, Any]], list[int], list[int], float]:
    crossed: list[int] = [0] * batch_size
    sticks: list[dict[str, Any]] = []
    line_counts = [0] * NUM_LINES
    angle_counts = [0] * NUM_ANGLE_BINS
    sum_abs_dy = 0.0
    vis_start = max(0, batch_size - sample_count)

    for i in range(batch_size):
        while True:
            u = dual_rng.uniform_scalar(-1.0, 1.0)
            v = dual_rng.uniform_scalar(-1.0, 1.0)
            r2 = u * u + v * v
            if 1e-18 < r2 <= 1.0:
                break
        inv_r = 1.0 / math.sqrt(r2)
        dx = u * inv_r
        dy = v * inv_r
        abs_dy = abs(dy)
        sum_abs_dy += abs_dy

        yc = dual_rng.uniform_scalar(0.5, BOARD_HEIGHT - 0.5)
        nearest_line = math.floor(yc + 0.5)
        is_c = abs(yc - nearest_line) <= 0.5 * abs_dy
        if is_c:
            crossed[i] = 1
            if 1 <= nearest_line <= NUM_LINES:
                line_counts[nearest_line - 1] += 1

        deg = math.degrees(math.atan2(dy, dx)) % 180.0
        b_idx = min(NUM_ANGLE_BINS - 1, max(0, int(deg / 10.0)))
        angle_counts[b_idx] += 1

        if i >= vis_start:
            xc = dual_rng.uniform_scalar(0.6, BOARD_WIDTH - 0.6)
            item: dict[str, Any] = {
                "x1": round(xc - 0.5 * dx, 4),
                "y1": round(yc - 0.5 * dy, 4),
                "x2": round(xc + 0.5 * dx, 4),
                "y2": round(yc + 0.5 * dy, 4),
                "c": 1 if is_c else 0,
            }
            if is_c and abs_dy > 1e-12:
                iy = float(nearest_line)
                ix = xc + (iy - yc) * (dx / dy)
                item["ix"] = round(ix, 4)
                item["iy"] = round(iy, 4)
            sticks.append(item)

    return crossed, sticks, line_counts, angle_counts, sum_abs_dy


class BuffonEngine:
    def __init__(self, batch_size: int, tick_interval: float, vis_per_tick: int):
        self.batch_size = max(100, int(batch_size))
        self.tick_interval = max(0.05, float(tick_interval))
        self.vis_per_tick = max(10, min(80, int(vis_per_tick)))
        self.running = True
        self.lock_fh = None

        ensure_dirs()
        self.acquire_lock()

        self.conn = init_db()
        meta = load_meta(self.conn)

        self.total_throws = int(meta.get("total_throws", "0"))
        self.crossing_hits = int(meta.get("crossing_hits", "0"))
        self.best_pi = float(meta.get("best_pi", "0.0"))
        self.best_error = float(meta.get("best_error", "999.0"))
        self.best_at_throws = int(meta.get("best_at_throws", "0"))
        self.total_runtime_prev = float(meta.get("total_runtime_sec", "0.0"))
        self.seq = int(meta.get("seq", "0"))
        self.sum_abs_dy = float(meta.get("sum_abs_dy", "0.0"))
        self.engine_only_throws = int(
            meta.get("engine_only_throws", str(self.total_throws))
        )
        self.gpu_contrib_throws = int(meta.get("gpu_contrib_throws", "0"))
        self.gpu_contrib_hits = int(meta.get("gpu_contrib_hits", "0"))
        self.gpu_contrib_count = int(meta.get("gpu_contrib_count", "0"))

        try:
            loaded_lines = json.loads(meta.get("line_hits", "[]"))
            self.line_hits = (
                [int(x) for x in loaded_lines]
                if len(loaded_lines) == NUM_LINES
                else [0] * NUM_LINES
            )
        except Exception:
            self.line_hits = [0] * NUM_LINES

        try:
            loaded_angles = json.loads(meta.get("angle_bins", "[]"))
            self.angle_bins = (
                [int(x) for x in loaded_angles]
                if len(loaded_angles) == NUM_ANGLE_BINS
                else [0] * NUM_ANGLE_BINS
            )
        except Exception:
            self.angle_bins = [0] * NUM_ANGLE_BINS

        self.started_at = time.time()
        self.session_throws = 0
        self.ticks = 0
        self.last_db_commit = time.time()
        self.last_history_ts = 0.0
        self.recent_sticks: list[dict[str, Any]] = []
        self.recorded_milestones = {
            m["target"] for m in fetch_milestones(self.conn)
        }
        self.history_cache = fetch_decimated_history(self.conn)
        self.milestones_cache = fetch_milestones(self.conn)
        self.dual_rng = DualRandomSource()

        if STATE_PATH.exists():
            try:
                old = json.loads(STATE_PATH.read_text(encoding="utf-8"))
                old_sticks = old.get("recent_sticks", [])
                if isinstance(old_sticks, list):
                    self.recent_sticks = old_sticks[-MAX_RECENT_STICKS:]
            except Exception:
                pass

    def acquire_lock(self) -> None:
        self.lock_fh = open(LOCK_PATH, "w", encoding="utf-8")
        try:
            fcntl.flock(self.lock_fh.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            sys.stderr.write("ERROR: Simulation engine is already running.\n")
            sys.exit(1)
        PID_PATH.write_text(str(os.getpid()), encoding="utf-8")
        try:
            os.chmod(PID_PATH, 0o644)
        except OSError:
            pass

    def handle_signal(self, signum: int, _frame: Any) -> None:
        self.running = False

    def history_interval(self) -> float:
        if self.ticks < 30:
            return 0.5
        if self.ticks < 180:
            return 2.0
        if self.ticks < 900:
            return 6.0
        return 15.0

    def ingest_verified_gpu_contributions(self, now: float) -> bool:
        """
        Verifies pending_<job_id>.json GPU contribution requests from api.php
        via bit-exact verify_gpu.verify_workgroup recomputation, writes
        result_<job_id>.json, and atomically applies accepted throws.
        """
        if not bool(load_config().get("allow_external_gpu_contributions", True)):
            return False
        secret = read_hmac_secret()
        if not secret or not GPU_QUEUE_DIR.exists():
            return False

        applied_any = False

        # Process pending cryptographic verification requests
        for path in sorted(GPU_QUEUE_DIR.glob("pending_*.json")):
            job_id = ""
            try:
                pkt = json.loads(path.read_text(encoding="utf-8"))
                job_id = str(pkt["job_id"])
                n_add = int(pkt["throws"])
                k_add = int(pkt["hits"])
                master_seeds = pkt["master_seeds"]
                checks = pkt["checks"]
                sig = str(pkt["pending_sig"])

                expected = hmac.new(
                    secret,
                    f"pending|{job_id}|{n_add}|{k_add}|{len(checks)}".encode("utf-8"),
                    hashlib.sha256,
                ).hexdigest()
                if not hmac.compare_digest(sig, expected):
                    path.unlink(missing_ok=True)
                    continue

                res_path = GPU_QUEUE_DIR / f"result_{job_id}.json"
                if gpu_verify_workgroup is None or not HAS_NUMPY:
                    atomic_write_json(
                        res_path,
                        {"ok": False, "error": "Server verification module unavailable."},
                    )
                    path.unlink(missing_ok=True)
                    continue

                if n_add <= 0 or k_add <= 0 or k_add > n_add or not checks:
                    atomic_write_json(
                        res_path,
                        {"ok": False, "error": "Invalid contribution parameters."},
                    )
                    path.unlink(missing_ok=True)
                    continue

                all_ok = True
                for chk in checks:
                    p_idx = int(chk["pass"])
                    kind = str(chk["kind"])
                    iters = int(chk["iters"])
                    rem = int(chk.get("remainder", 0))
                    wg_id = int(chk["wg_id"])
                    wg_size = int(chk.get("wg_size", 256))
                    c_hits = int(chk["claimed_hits"])
                    c_throws = int(chk["claimed_throws"])
                    if iters > 512 or wg_size != 256 or wg_id < 0 or wg_id >= 4096:
                        all_ok = False
                        break
                    e_hits, e_throws = gpu_verify_workgroup(
                        master_seeds, p_idx, kind, iters, rem, wg_id, wg_size
                    )
                    tol = max(2, int(e_throws * 1e-5) + 1)
                    if abs(e_hits - c_hits) > tol or abs(e_throws - c_throws) > tol:
                        all_ok = False
                        break

                if not all_ok:
                    atomic_write_json(
                        res_path,
                        {
                            "ok": False,
                            "error": "Cryptographic recomputation audit failed — submission rejected.",
                        },
                    )
                    path.unlink(missing_ok=True)
                    continue

                # Verification passed: apply to live experiment
                prev_n = self.total_throws
                self.total_throws += n_add
                self.crossing_hits += k_add
                self.gpu_contrib_throws += n_add
                self.gpu_contrib_hits += k_add
                self.gpu_contrib_count += 1

                pi_now = 2.0 * self.total_throws / self.crossing_hits
                err_now = abs(pi_now - REAL_PI_REF)
                for target in MILESTONE_TARGETS:
                    if (
                        target not in self.recorded_milestones
                        and prev_n < target <= self.total_throws
                    ):
                        self.conn.execute(
                            "INSERT OR REPLACE INTO milestones (target, n, k, pi, err, ts) "
                            "VALUES (?, ?, ?, ?, ?, ?)",
                            (target, self.total_throws, self.crossing_hits, pi_now, err_now, now),
                        )
                        self.recorded_milestones.add(target)

                self.conn.execute(
                    "INSERT INTO history (n, k, pi, ts) VALUES (?, ?, ?, ?)",
                    (self.total_throws, self.crossing_hits, pi_now, now),
                )

                dest = GPU_APPLIED_DIR / f"applied_{job_id}.json"
                atomic_write_json(
                    dest,
                    {
                        "job_id": job_id,
                        "throws": n_add,
                        "hits": k_add,
                        "audited_workgroups": len(checks),
                        "applied_at": round(now, 3),
                    },
                )
                atomic_write_json(
                    res_path,
                    {
                        "ok": True,
                        "accepted": True,
                        "throws_added": n_add,
                        "hits_added": k_add,
                        "audited_workgroups": len(checks),
                    },
                )
                path.unlink(missing_ok=True)
                applied_any = True
                print(
                    f"[BuffonEngine] Verified GPU contribution applied: job={job_id[:10]} +{n_add:,} throws ({len(checks)} workgroups verified)",
                    flush=True,
                )
            except Exception as exc:
                sys.stderr.write(f"[BuffonEngine] GPU verification error ({path.name}): {exc}\n")
                if job_id:
                    try:
                        atomic_write_json(
                            GPU_QUEUE_DIR / f"result_{job_id}.json",
                            {"ok": False, "error": "Server error during verification."},
                        )
                    except Exception:
                        pass
                path.unlink(missing_ok=True)

        # Clean up stale result_*.json files (>60s)
        for old_res in GPU_QUEUE_DIR.glob("result_*.json"):
            try:
                if (now - old_res.stat().st_mtime) > 60.0:
                    old_res.unlink(missing_ok=True)
            except OSError:
                pass

        return applied_any

    def persist_db(self, now: float) -> None:
        elapsed_total = self.total_runtime_prev + (now - self.started_at)
        save_meta(
            self.conn,
            {
                "total_throws": self.total_throws,
                "crossing_hits": self.crossing_hits,
                "engine_only_throws": self.engine_only_throws,
                "gpu_contrib_throws": self.gpu_contrib_throws,
                "gpu_contrib_hits": self.gpu_contrib_hits,
                "gpu_contrib_count": self.gpu_contrib_count,
                "best_pi": f"{self.best_pi:.15f}",
                "best_error": f"{self.best_error:.15f}",
                "best_at_throws": self.best_at_throws,
                "total_runtime_sec": f"{elapsed_total:.3f}",
                "seq": self.seq,
                "sum_abs_dy": f"{self.sum_abs_dy:.12f}",
                "line_hits": json.dumps(self.line_hits),
                "angle_bins": json.dumps(self.angle_bins),
                "updated_at": f"{now:.3f}",
            },
        )
        self.conn.commit()
        self.last_db_commit = now

    def write_state(
        self,
        now: float,
        last_batch_throws: int,
        last_batch_hits: int,
        status: str = "running",
    ) -> None:
        uptime_session = max(0.001, now - self.started_at)
        throws_per_sec = self.session_throws / uptime_session
        n = self.total_throws
        k = self.crossing_hits

        pi_est = (2.0 * n / k) if k > 0 else 0.0
        pi_err = abs(pi_est - REAL_PI_REF) if k > 0 else 0.0
        pi_err_pct = (pi_err / REAL_PI_REF * 100.0) if k > 0 else 0.0
        hit_ratio = (k / n) if n > 0 else 0.0
        # Mean |sin theta| is tracked strictly over server throws
        mean_abs_sin = (
            (self.sum_abs_dy / self.engine_only_throws)
            if self.engine_only_throws > 0
            else 0.0
        )

        ci_low, ci_high = wilson_pi_ci95(n, k)
        z_score = (
            (k - n * THEORETICAL_P)
            / math.sqrt(n * THEORETICAL_P * (1.0 - THEORETICAL_P))
            if n > 0
            else 0.0
        )
        chi2_lines = chi_square_uniform(self.line_hits)
        chi2_angles = chi_square_uniform(self.angle_bins)

        payload = {
            "version": 3,
            "seq": self.seq,
            "engine": {
                "pid": os.getpid(),
                "status": status,
                "method": (
                    "dual_rng_xor_numpy_unit_disk"
                    if HAS_NUMPY
                    else "dual_rng_xor_python_unit_disk"
                ),
                "rng_sources": self.dual_rng.sources,
                "rng_combiner": self.dual_rng.combiner,
                "started_at": round(self.started_at, 3),
                "updated_at": round(now, 3),
                "uptime_sec": round(self.total_runtime_prev + uptime_session, 2),
                "session_uptime_sec": round(uptime_session, 2),
                "batch_size": self.batch_size,
                "tick_interval": self.tick_interval,
                "throws_per_sec": round(throws_per_sec, 1),
                "ticks": self.ticks,
            },
            "board": {
                "width": BOARD_WIDTH,
                "height": BOARD_HEIGHT,
                "line_spacing": LINE_SPACING,
                "stick_length": STICK_LENGTH,
                "lines": [1, 2, 3, 4, 5],
            },
            "stats": {
                "total_throws": n,
                "crossing_hits": k,
                "non_crossing": n - k,
                "hit_ratio": round(hit_ratio, 8),
                "mean_abs_sin": round(mean_abs_sin, 8),
                "pi_estimate": pi_est,
                "pi_error": pi_err,
                "pi_error_pct": pi_err_pct,
                "pi_ci95_low": round(ci_low, 8) if ci_low is not None else None,
                "pi_ci95_high": round(ci_high, 8) if ci_high is not None else None,
                "z_score": round(z_score, 4),
                "best_pi": self.best_pi,
                "best_error": self.best_error if self.best_at_throws > 0 else None,
                "best_at_throws": self.best_at_throws,
                "last_batch_throws": last_batch_throws,
                "last_batch_hits": last_batch_hits,
                "gpu_contrib_throws": self.gpu_contrib_throws,
                "gpu_contrib_hits": self.gpu_contrib_hits,
                "gpu_contrib_count": self.gpu_contrib_count,
            },
            "diagnostics": {
                "line_hits": self.line_hits,
                "chi2_lines": round(chi2_lines, 3) if chi2_lines is not None else None,
                "chi2_lines_df": NUM_LINES - 1,
                "chi2_lines_crit95": 9.488,
                "angle_bins": self.angle_bins,
                "chi2_angles": round(chi2_angles, 3) if chi2_angles is not None else None,
                "chi2_angles_df": NUM_ANGLE_BINS - 1,
                "chi2_angles_crit95": 27.587,
            },
            "recent_sticks": self.recent_sticks,
            "history": self.history_cache,
            "milestones": self.milestones_cache,
        }
        atomic_write_json(STATE_PATH, payload)

    def run(self) -> None:
        signal.signal(signal.SIGTERM, self.handle_signal)
        signal.signal(signal.SIGINT, self.handle_signal)

        print(
            f"[BuffonEngine] Started PID={os.getpid()} "
            f"motor={' ⊕ '.join(self.dual_rng.sources)} "
            f"batch={self.batch_size:,} interval={self.tick_interval}s "
            f"total_throws={self.total_throws:,}",
            flush=True,
        )

        try:
            while self.running:
                t0 = time.monotonic()
                now = time.time()

                gpu_merged = self.ingest_verified_gpu_contributions(now)

                prev_n = self.total_throws
                prev_k = self.crossing_hits

                if HAS_NUMPY:
                    crossed, new_sticks, b_lines, b_angles, b_sum_dy = (
                        simulate_batch_numpy(
                            self.dual_rng, self.batch_size, self.vis_per_tick
                        )
                    )
                    batch_hits = int(np.count_nonzero(crossed))
                else:
                    crossed, new_sticks, b_lines, b_angles, b_sum_dy = (
                        simulate_batch_pure(
                            self.dual_rng, self.batch_size, self.vis_per_tick
                        )
                    )
                    batch_hits = sum(crossed)

                new_n = prev_n + self.batch_size
                new_k = prev_k + batch_hits

                for idx in range(NUM_LINES):
                    self.line_hits[idx] += b_lines[idx]
                for idx in range(NUM_ANGLE_BINS):
                    self.angle_bins[idx] += b_angles[idx]
                self.sum_abs_dy += b_sum_dy
                self.engine_only_throws += self.batch_size

                history_dirty = gpu_merged
                milestones_dirty = gpu_merged
                cumsum = None

                def get_cumsum():
                    nonlocal cumsum
                    if cumsum is None:
                        if HAS_NUMPY:
                            cumsum = np.cumsum(crossed, dtype=np.int64)
                        else:
                            acc = 0
                            arr = []
                            for val in crossed:
                                acc += val
                                arr.append(acc)
                            cumsum = arr
                    return cumsum

                if prev_n < EARLY_HISTORY_POINTS[-1]:
                    for pt in EARLY_HISTORY_POINTS:
                        if prev_n < pt <= new_n:
                            idx = pt - prev_n - 1
                            k_pt = prev_k + int(get_cumsum()[idx])
                            if k_pt > 0:
                                pi_pt = 2.0 * pt / k_pt
                                self.conn.execute(
                                    "INSERT INTO history (n, k, pi, ts) VALUES (?, ?, ?, ?)",
                                    (pt, k_pt, pi_pt, now),
                                )
                                history_dirty = True

                for target in MILESTONE_TARGETS:
                    if target in self.recorded_milestones:
                        continue
                    if prev_n < target <= new_n:
                        idx = target - prev_n - 1
                        k_m = prev_k + int(get_cumsum()[idx])
                        if k_m > 0:
                            pi_m = 2.0 * target / k_m
                            err_m = abs(pi_m - REAL_PI_REF)
                            self.conn.execute(
                                "INSERT OR REPLACE INTO milestones (target, n, k, pi, err, ts) "
                                "VALUES (?, ?, ?, ?, ?, ?)",
                                (target, target, k_m, pi_m, err_m, now),
                            )
                            self.recorded_milestones.add(target)
                            milestones_dirty = True

                self.total_throws = new_n
                self.crossing_hits = new_k
                self.session_throws += self.batch_size
                self.ticks += 1
                self.seq += 1

                if self.total_throws >= 1_000 and self.crossing_hits > 0:
                    pi_now = 2.0 * self.total_throws / self.crossing_hits
                    err_now = abs(pi_now - REAL_PI_REF)
                    if err_now < self.best_error:
                        self.best_error = err_now
                        self.best_pi = pi_now
                        self.best_at_throws = self.total_throws

                base_stick_id = self.total_throws - len(new_sticks) + 1
                for offset, st in enumerate(new_sticks):
                    st["id"] = base_stick_id + offset
                self.recent_sticks.extend(new_sticks)
                if len(self.recent_sticks) > MAX_RECENT_STICKS:
                    self.recent_sticks = self.recent_sticks[-MAX_RECENT_STICKS:]

                if (
                    self.crossing_hits > 0
                    and (now - self.last_history_ts) >= self.history_interval()
                ):
                    pi_now = 2.0 * self.total_throws / self.crossing_hits
                    self.conn.execute(
                        "INSERT INTO history (n, k, pi, ts) VALUES (?, ?, ?, ?)",
                        (self.total_throws, self.crossing_hits, pi_now, now),
                    )
                    self.last_history_ts = now
                    history_dirty = True

                if milestones_dirty or history_dirty or (now - self.last_db_commit) >= 2.0:
                    self.persist_db(now)
                    if history_dirty:
                        self.history_cache = fetch_decimated_history(self.conn)
                    if milestones_dirty:
                        self.milestones_cache = fetch_milestones(self.conn)

                self.write_state(now, self.batch_size, batch_hits, status="running")

                spent = time.monotonic() - t0
                sleep_for = self.tick_interval - spent
                if sleep_for > 0 and self.running:
                    time.sleep(sleep_for)

        finally:
            now = time.time()
            self.persist_db(now)
            self.history_cache = fetch_decimated_history(self.conn)
            self.milestones_cache = fetch_milestones(self.conn)
            self.write_state(now, 0, 0, status="stopped")
            self.conn.close()
            try:
                if PID_PATH.exists():
                    PID_PATH.unlink()
            except OSError:
                pass
            if self.lock_fh:
                try:
                    fcntl.flock(self.lock_fh.fileno(), fcntl.LOCK_UN)
                    self.lock_fh.close()
                except OSError:
                    pass
            print(
                f"[BuffonEngine] Stopped gracefully. Total throws={self.total_throws:,}",
                flush=True,
            )


def main() -> None:
    parser = argparse.ArgumentParser(
        description="Buffon's needle high-throughput background Monte Carlo engine"
    )
    parser.add_argument(
        "--batch-size",
        type=int,
        default=100000,
        help="Throws per tick (default: 100000)",
    )
    parser.add_argument(
        "--interval",
        type=float,
        default=0.20,
        help="Turlar arası süre saniye cinsinden (varsayılan: 0.20)",
    )
    parser.add_argument(
        "--vis-per-tick",
        type=int,
        default=28,
        help="Her turda canlı tahtaya gönderilecek örnek kibrit sayısı (varsayılan: 28)",
    )
    args = parser.parse_args()

    engine = BuffonEngine(
        batch_size=args.batch_size,
        tick_interval=args.interval,
        vis_per_tick=args.vis_per_tick,
    )
    engine.run()


if __name__ == "__main__":
    main()
