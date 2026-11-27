#!/usr/bin/env python3
"""
Cryptographic GPU Computation Verifier (Spot-Audit Re-Executor).

Re-executes the browser WebGPU (WGSL) / WebGL2 (GLSL ES 3.00)
Xoshiro128++ XOR PCG-RXS-M-XS Dual-RNG + Buffon 4*d^2*r2 <= v^2 kernel
at exact 32-bit uint32 / float32 precision for randomly selected workgroups.
"""

from __future__ import annotations

import json
import sys
from typing import Any

import numpy as np

U32_C1 = np.uint32(747796405)
U32_C2 = np.uint32(2891336453)
U32_C3 = np.uint32(277803737)
U32_WEYL = np.uint32(0x9E3779B9)
U32_M1 = np.uint32(0x85EBCA6B)
U32_M2 = np.uint32(0xC2B2AE35)
U32_M3 = np.uint32(0x27D4EB2D)
U32_FALLBACK = np.uint32(0x6D2B79F5)

F32_TWO_OVER_24 = np.float32(2.0 / 16777216.0)
F32_HALF_OVER_24 = np.float32(0.5 / 16777216.0)
F32_HALF = np.float32(0.5)
F32_ONE = np.float32(1.0)
F32_FOUR = np.float32(4.0)
F32_EPS = np.float32(1e-12)


def derive_pass_seeds(master: list[int], pass_idx: int) -> tuple[np.uint32, np.uint32, np.uint32, np.uint32]:
    with np.errstate(over="ignore"):
        p = np.uint32((pass_idx + 1) & 0xFFFFFFFF)
        s0 = np.uint32(master[0] & 0xFFFFFFFF) ^ (p * U32_WEYL)
        s1 = np.uint32(master[1] & 0xFFFFFFFF) ^ (p * U32_M1)
        s2 = np.uint32(master[2] & 0xFFFFFFFF) ^ (p * U32_M2)
        s3 = np.uint32(master[3] & 0xFFFFFFFF) ^ (p * U32_M3)
    return s0, s1, s2, s3


def pcg_hash_u32(inp: np.ndarray) -> np.ndarray:
    with np.errstate(over="ignore"):
        state = inp * U32_C1 + U32_C2
        shift = (state >> np.uint32(28)) + np.uint32(4)
        word = ((state >> shift) ^ state) * U32_C3
        return (word >> np.uint32(22)) ^ word


def rotl32(x: np.ndarray, k: int) -> np.ndarray:
    ku = np.uint32(k)
    rk = np.uint32(32 - k)
    return (x << ku) | (x >> rk)


def verify_workgroup(
    master_seeds: list[int],
    pass_idx: int,
    kind: str,
    iters: int,
    remainder: int,
    wg_id: int,
    wg_size: int = 256,
) -> tuple[int, int]:
    """
    Re-executes the GPU kernel for a single workgroup (wg_size=256 parallel threads)
    and returns (hits, throws_done).
    """
    seed0, seed1, seed2, seed3 = derive_pass_seeds(master_seeds, pass_idx)
    tid = np.arange(wg_id * wg_size, (wg_id + 1) * wg_size, dtype=np.uint32)

    with np.errstate(over="ignore"):
        s0 = pcg_hash_u32(tid ^ seed0)
        s1 = pcg_hash_u32(s0 ^ seed1 ^ U32_WEYL)
        s2 = pcg_hash_u32(s1 ^ seed2 ^ U32_M1)
        s3 = pcg_hash_u32(s2 ^ seed3 ^ U32_M2)
        zero_mask = (s0 | s1 | s2 | s3) == np.uint32(0)
        s0 = np.where(zero_mask, U32_FALLBACK, s0)
        ctr = pcg_hash_u32((tid * U32_WEYL) ^ seed2) ^ seed3

        def next_dual() -> np.ndarray:
            nonlocal s0, s1, s2, s3, ctr
            r1 = rotl32(s0 + s3, 7) + s0
            t = s1 << np.uint32(9)
            ns2 = s2 ^ s0
            ns3 = s3 ^ s1
            s1 = s1 ^ ns2
            s0 = s0 ^ ns3
            s2 = ns2 ^ t
            s3 = rotl32(ns3, 11)
            ctr = ctr + U32_WEYL
            return r1 ^ pcg_hash_u32(ctr ^ seed1)

        total_hits = 0
        total_throws = 0

        if kind == "fast":
            # main_fast: iters * 4 branchless trials
            steps = int(iters) * 4
            for _ in range(steps):
                u = ((next_dual() >> np.uint32(8)).astype(np.float32) + F32_HALF) * F32_TWO_OVER_24 - F32_ONE
                v = ((next_dual() >> np.uint32(8)).astype(np.float32) + F32_HALF) * F32_TWO_OVER_24 - F32_ONE
                d = ((next_dual() >> np.uint32(8)).astype(np.float32) + F32_HALF) * F32_HALF_OVER_24
                r2 = u * u + v * v
                ok = (r2 <= F32_ONE) & (r2 > F32_EPS)
                crossed = ok & ((F32_FOUR * d * d * r2) <= (v * v))
                total_throws += int(np.count_nonzero(ok))
                total_hits += int(np.count_nonzero(crossed))
        else:
            # main_exact: her thread my_iters = iters + (tid < remainder ? 1 : 0)
            my_iters = np.full(wg_size, int(iters), dtype=np.int64)
            my_iters += (tid.astype(np.int64) < int(remainder)).astype(np.int64)
            max_i = int(np.max(my_iters)) if wg_size > 0 else 0
            for step_i in range(max_i):
                active = step_i < my_iters
                if not np.any(active):
                    break
                # Thread-level rejection loop (only active threads not yet accepted)
                u_acc = np.ones(wg_size, dtype=np.float32)
                v_acc = np.ones(wg_size, dtype=np.float32)
                r2_acc = np.full(wg_size, 2.0, dtype=np.float32)
                need = active.copy()
                for _tries in range(24):
                    if not np.any(need):
                        break
                    # Advance RNG state only for threads still needing a sample
                    u_new = ((next_dual_masked(s0, s1, s2, s3, ctr, seed1, need) >> np.uint32(8)).astype(np.float32) + F32_HALF) * F32_TWO_OVER_24 - F32_ONE
                    v_new = ((next_dual_masked(s0, s1, s2, s3, ctr, seed1, need) >> np.uint32(8)).astype(np.float32) + F32_HALF) * F32_TWO_OVER_24 - F32_ONE
                    r2_new = u_new * u_new + v_new * v_new
                    accepted = need & (r2_new <= F32_ONE) & (r2_new > F32_EPS)
                    u_acc = np.where(accepted, u_new, u_acc)
                    v_acc = np.where(accepted, v_new, v_acc)
                    r2_acc = np.where(accepted, r2_new, r2_acc)
                    need = need & (~accepted)

                valid = active & (r2_acc <= F32_ONE) & (r2_acc > F32_EPS)
                if np.any(valid):
                    d_raw = next_dual_masked(s0, s1, s2, s3, ctr, seed1, valid)
                    d_val = ((d_raw >> np.uint32(8)).astype(np.float32) + F32_HALF) * F32_HALF_OVER_24
                    crossed = valid & ((F32_FOUR * d_val * d_val * r2_acc) <= (v_acc * v_acc))
                    total_throws += int(np.count_nonzero(valid))
                    total_hits += int(np.count_nonzero(crossed))

    return total_hits, total_throws


def next_dual_masked(
    s0: np.ndarray,
    s1: np.ndarray,
    s2: np.ndarray,
    s3: np.ndarray,
    ctr: np.ndarray,
    seed1: np.uint32,
    mask: np.ndarray,
) -> np.ndarray:
    """In-place masked RNG step: advances state only for threads where mask==True."""
    with np.errstate(over="ignore"):
        r1 = rotl32(s0 + s3, 7) + s0
        t = s1 << np.uint32(9)
        ns2 = s2 ^ s0
        ns3 = s3 ^ s1
        ns1 = s1 ^ ns2
        ns0 = s0 ^ ns3
        ns2_t = ns2 ^ t
        ns3_r = rotl32(ns3, 11)
        nctr = ctr + U32_WEYL
        out = r1 ^ pcg_hash_u32(nctr ^ seed1)

        s0[:] = np.where(mask, ns0, s0)
        s1[:] = np.where(mask, ns1, s1)
        s2[:] = np.where(mask, ns2_t, s2)
        s3[:] = np.where(mask, ns3_r, s3)
        ctr[:] = np.where(mask, nctr, ctr)
        return out


def main() -> None:
    try:
        req: dict[str, Any] = json.loads(sys.stdin.read())
    except Exception as exc:
        print(json.dumps({"ok": False, "error": f"Invalid JSON: {exc}"}))
        sys.exit(1)

    master_seeds = req.get("master_seeds")
    checks = req.get("checks", [])
    if not isinstance(master_seeds, list) or len(master_seeds) != 4 or not checks:
        print(json.dumps({"ok": False, "error": "Missing verification parameters"}))
        sys.exit(1)

    results = []
    all_ok = True
    for chk in checks:
        pass_idx = int(chk["pass"])
        kind = str(chk["kind"])
        iters = int(chk["iters"])
        remainder = int(chk.get("remainder", 0))
        wg_id = int(chk["wg_id"])
        wg_size = int(chk.get("wg_size", 256))
        claimed_hits = int(chk["claimed_hits"])
        claimed_throws = int(chk["claimed_throws"])

        if iters > 2048 or wg_size != 256 or wg_id < 0 or wg_id >= 4096:
            all_ok = False
            results.append({"wg_id": wg_id, "ok": False, "reason": "Out-of-range parameter"})
            continue

        exp_hits, exp_throws = verify_workgroup(
            master_seeds, pass_idx, kind, iters, remainder, wg_id, wg_size
        )
        # Hardware FMA 1-ULP boundary rounding tolerance (~1e-5, minimum +-2)
        tol = max(2, int(exp_throws * 1e-5) + 1)
        dh = abs(exp_hits - claimed_hits)
        dt = abs(exp_throws - claimed_throws)
        matched = (dh <= tol) and (dt <= tol)
        if not matched:
            all_ok = False
        results.append(
            {
                "pass": pass_idx,
                "wg_id": wg_id,
                "ok": matched,
                "expected_hits": exp_hits,
                "expected_throws": exp_throws,
                "claimed_hits": claimed_hits,
                "claimed_throws": claimed_throws,
                "diff_hits": dh,
                "diff_throws": dt,
                "tol": tol,
            }
        )

    print(json.dumps({"ok": all_ok, "checks": results}))


if __name__ == "__main__":
    main()
