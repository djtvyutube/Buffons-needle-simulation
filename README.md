# Buffon's Needle (Matchstick) Experiment — Live Monte Carlo Simulation

[Türkçe / Turkish](README.tr.md)

A live scientific web platform that continuously simulates Georges-Louis Leclerc, Comte de Buffon's 1777 needle problem in the background, visualizes statistical convergence in real time, and provides an optional cryptographically verified WebGPU/WebGL2 GPU compute module.

## Mathematical Foundation

When a matchstick of length $L$ is dropped at random onto a plane ruled with parallel lines spaced at distance $d = L$, the probability that it crosses a line is:

$$P = \frac{2L}{\pi d} = \frac{2}{\pi} \approx 0.63661977$$

Given $N$ total throws and $K$ crossings, $\pi$ is estimated experimentally as:

$$\hat{\pi} = \frac{2N}{K}$$

### Core Simulation Principles

- **No circular use of $\pi$:** Random orientations are never generated using `math.pi`, `sin`, or `cos`. Points $(u, v)$ sampled uniformly on $[-1, 1]^2$ are filtered through unit-disk rejection sampling ($u^2 + v^2 \le 1$).
- **Dual-RNG XOR:**
  - Server engine (`engine.py`): Combines `NumPy PCG64DXSM` with the Linux kernel CSPRNG (`os.urandom`) via 64-bit bitwise XOR (`a ^ b`) mapped to exact 53-bit IEEE-754 uniform floats.
  - Browser GPU kernel (`index.php`): Combines 128-bit `Xoshiro128++` with a Weyl-counter `PCG-RXS-M-XS` hash via 32-bit XOR, testing crossings without `sqrt`, division, or trigonometry using $d_2^2 (u^2 + v^2) \le v^2$.
- **Live statistical diagnostics:** 95% Wilson confidence interval (computed without knowing true $\pi$), empirical vertical projection $\mathbb{E}[|\sin\theta|]$, binomial Z-score, standardized residual analysis ($z_i = (O_i - E)/\sqrt{E}$) for the 5 parallel lines and 18 angular bins ($10^\circ$ each), and $\chi^2$ goodness-of-fit tests.

## Configuration (`config.json`)

Server administrators can control whether external visitors are allowed to submit verified GPU computations to the shared experiment directly in `config.json`:

```json
{
  "allow_external_gpu_contributions": true,
  "gpu_min_submit_cooldown_sec": 3.0,
  "gpu_min_window_throws": 1000,
  "gpu_max_passes_per_window": 256,
  "engine_batch_size": 100000,
  "engine_tick_interval": 0.20,
  "default_language": "auto"
}
```

Set `"allow_external_gpu_contributions": false` to disable all external GPU submissions server-side (API endpoints return HTTP 403 and the UI automatically hides the submission checkbox, while local browser GPU computation remains available).

## Cryptographically Verified GPU Contribution Protocol

When `allow_external_gpu_contributions` is enabled and a user opts in, unlimited GPU jobs stream in adaptive time-paced windows ($\Delta t = \max(4\text{s}, \min(30\text{s}, T/10))$). Each window passes through a zero-trust verification pipeline:

1. **Same-Origin & Session Binding:** Every page render issues an IP-bound HMAC-SHA256 `X-Kibrit-Token`, enforced alongside `Sec-Fetch-Site`, `Origin`, `Referer`, and `X-Requested-With`.
2. **One-Time Server Challenge (`gpu_challenge`):** Server issues 4 CSPRNG 32-bit master seeds and an HMAC-signed single-use ticket (max 1 active ticket per IP; cherry-picking abandoned tickets is rate-limited).
3. **SHA-256 Commitment (`gpu_commit`):** Client commits per-pass `SHA-256` hashes of all workgroup results before knowing which passes/workgroups will be audited. Server verifies exact/binomial acceptance counts per pass and randomly selects passes and workgroup IDs.
4. **Bit-Level Server Re-Execution (`gpu_verify_submit`):** Client reveals only the audited passes. The background engine (`engine.py` + `verify_gpu.py`) re-executes the exact 32-bit `Xoshiro128++ ⊕ PCG` shader algorithm in NumPy on the selected workgroups and rejects any mismatch (4 failed attempts trigger a 15-minute IP ban).

All HMAC secrets, tickets, rate limits, and IPC queues are stored outside the webroot (`/tmp/kibritdeneyi_secure`, mode `0770`) so they are never reachable over HTTP.

## Project Structure

```
kibritdeneyi/
├── config.json       # Server configuration (external GPU toggle, speeds, limits)
├── engine.py         # Background Python + NumPy simulation daemon (~500k throws/s)
├── verify_gpu.py     # Exact 32-bit GPU workgroup spot-audit re-executor
├── api.php           # Live JSON API & cryptographic GPU verification endpoints
├── index.php         # Scientific paper UI (auto TR/EN, auto theme, WebGPU/WebGL2)
├── manage.sh         # Daemon control script (start/stop/restart/status/reset)
├── requirements.txt  # Python dependencies
├── README.md         # English documentation
├── README.tr.md      # Turkish documentation
├── LICENSE           # MIT License
└── data/             # Runtime state & SQLite history (ignored by git)
```

## Installation & Usage

```bash
pip install -r requirements.txt
chmod +x engine.py verify_gpu.py manage.sh

mkdir -p data
chgrp -R www data
chmod -R 775 data

./manage.sh start     # Start background engine
./manage.sh status    # Show live throughput, throws, and Pi estimate
./manage.sh restart   # Restart preserving data
./manage.sh stop      # Graceful shutdown
./manage.sh reset     # Reset experiment to zero
```

## License

MIT License — see [LICENSE](LICENSE). Provided "as-is" for educational and scientific visualization purposes.
