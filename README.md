# Buffon's Needle Experiment

English | [Türkçe](README.tr.md)

A continuous Monte Carlo simulation of Buffon's needle problem (1777). A background Python daemon drops needles around the clock, tracks convergence toward $\pi$, runs live statistical checks, and optionally accepts cryptographically verified GPU contributions from visitors via WebGPU or WebGL2.

**Live Demo:** https://gokayhub.xyz/kibritdeneyi/

---

## How the Experiment Works

Parallel lines are spaced at distance $d = 1$ on a flat plane, and a needle of length $L = 1$ is dropped at a random position and orientation. The probability that the needle crosses a line is:

$$P = \frac{2L}{\pi d} = \frac{2}{\pi} \approx 0.63661977$$

After $N$ throws with $K$ crossings, $\pi$ is estimated as:

$$\hat{\pi} = \frac{2N}{K}$$

### Avoiding Circularity

Generating a random angle with `math.pi`, `sin`, or `cos` would smuggle $\pi$ into an experiment meant to estimate it. Instead, both the server and GPU engines sample $(u, v)$ uniformly on $[-1, 1]^2$ and reject points outside the unit disk ($u^2 + v^2 > 1$ or $(0, 0)$). The accepted vector $(u, v)$ gives a uniform random orientation without trigonometry.

### Dual-RNG XOR

To avoid relying on a single pseudorandom generator, every draw combines two independent sources with bitwise XOR:

- **Server (`engine.py`):** 64-bit `NumPy PCG64DXSM` XORed with the Linux kernel CSPRNG (`os.urandom`), mapped to 53-bit IEEE-754 uniform floats.
- **Browser GPU (`index.php`):** 32-bit `Xoshiro128++` XORed with a Weyl-counter `PCG-RXS-M-XS` hash. Line crossings are tested without `sqrt`, division, or trigonometry using $4 d^2 (u^2 + v^2) \le v^2$, where $d$ is the distance from the needle center to the nearest line.

### Live Diagnostics & History

Alongside $\hat{\pi}$, the engine computes:

- **95% Wilson confidence interval** (derived solely from $N$ and $K$, without referencing true $\pi$).
- **Empirical vertical projection** $\mathbb{E}[|\sin\theta|]$ and **binomial Z-score**.
- **Standardized residuals** $z_i = (O_i - E) / \sqrt{E}$ and **$\chi^2$ goodness-of-fit tests** across the 5 parallel lines and 18 angular bins ($10^\circ$ each).
- **Hybrid history:** combines logarithmic milestone snapshots (from $10^2$ to $10^{11}$) with recent ticks so convergence plots stay readable at any scale.

---

## Architecture

```
engine.py (Python + NumPy daemon, ~500k throws/s)
   ├── writes live snapshot ──▶ data/state.json
   ├── writes history       ──▶ data/kibrit.db (SQLite)
   └── audits GPU queue     ──▶ /tmp/kibritdeneyi_secure/gpu_queue/
                                      ▲
api.php (JSON API & GPU verification) ┘
   ▲
index.php (Web UI, live charts, WebGPU/WebGL2 runner)
```

Secrets (`.hmac_secret`), active GPU tickets, rate-limit state, and the verification queue are stored outside the webroot in `/tmp/kibritdeneyi_secure` (`0770`, overridable via `KIBRIT_SECURE_DIR`) so they are never accessible over HTTP.

---

## Verified GPU Contributions

Visitors can run the simulation locally on their GPU at any time. When `allow_external_gpu_contributions` is enabled in `config.json`, they can also opt in to submit verified batches to the shared total.

Jobs stream in adaptive windows ($\Delta t = \max(4\text{s}, \min(30\text{s}, T/10))$). Each window goes through a four-step verification flow:

1. **Session & Origin Binding:** Each page render issues an IP-bound HMAC-SHA256 `X-Kibrit-Token`, checked alongside `Sec-Fetch-Site`, `Origin`, `Referer`, and `X-Requested-With: KibritClient`.
2. **Challenge (`gpu_challenge`):** The server issues 4 CSPRNG 32-bit master seeds and an HMAC-signed single-use ticket (at most 1 active ticket per IP to prevent cherry-picking).
3. **Commitment (`gpu_commit`):** Before knowing which workgroups will be audited, the browser submits `SHA-256` hashes of all workgroup results per pass. The server validates the binomial acceptance counts and randomly selects passes and workgroup IDs to audit.
4. **Bit-Level Re-Execution (`gpu_verify_submit`):** The browser reveals only the audited passes. `engine.py` and `verify_gpu.py` re-execute the exact 32-bit `Xoshiro128++ ⊕ PCG` shader logic in NumPy on the selected workgroups. Any mismatch rejects the batch; 4 failed attempts trigger a 15-minute IP ban.

---

## Configuration (`config.json`)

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

| Key | Default | Description |
| --- | --- | --- |
| `allow_external_gpu_contributions` | `true` | Enables or disables external GPU submissions. When `false`, GPU API endpoints return HTTP 403 and the UI hides the submit toggle (local GPU mode still works). |
| `gpu_min_submit_cooldown_sec` | `3.0` | Minimum cooldown in seconds between GPU submissions from the same IP. |
| `gpu_min_window_throws` | `1000` | Minimum number of throws required per submitted GPU window. |
| `gpu_max_passes_per_window` | `256` | Maximum shader passes allowed in a single GPU window (clamped to `16–512`). |
| `engine_batch_size` | `100000` | Number of throws simulated by `engine.py` per tick. |
| `engine_tick_interval` | `0.20` | Seconds between engine ticks (`100000 / 0.20s` ≈ 500,000 throws/s). |
| `default_language` | `"auto"` | UI language: `"auto"` (browser preference), `"en"`, or `"tr"`. |

---

## Installation & Setup

### Requirements

- Linux server
- Python 3.10+ with `numpy>=1.26.0`
- PHP 8.1+ (with `sqlite3`, `json`, `hash`)
- Apache (with `AllowOverride All`) or Nginx

### 1. Place the Files & Install Dependencies

```bash
git clone <repository-url> kibritdeneyi
cd kibritdeneyi
pip install -r requirements.txt
chmod +x engine.py verify_gpu.py manage.sh
```

### 2. Set Directory Permissions

The web server user (typically `www` or `www-data`) needs read/write access to `data/` and the secure queue directory:

```bash
mkdir -p data
chgrp -R www data        # replace 'www' with 'www-data' on Debian/Ubuntu
chmod -R 775 data
```

> If your web server runs under a group other than `www`, update the `chgrp www` line in `manage.sh` accordingly.

### 3. Web Server Configuration

- **Apache:** The included `.htaccess` disables directory listing and blocks HTTP access to `.py`, `.sh`, `.db`, `.log`, `.pid`, `.lock`, `.tmp`, `.md`, `.txt`, and dotfiles.
- **Nginx:** Add a rule to block direct access to internal files:

```nginx
location ~* (^/\.|\.(py|sh|db|log|pid|lock|tmp|md|txt)$) {
    deny all;
}
```

### 4. Start & Manage the Engine

```bash
./manage.sh start     # Start the background simulation daemon
./manage.sh status    # Show PID, total throws, live pi estimate, and throughput
./manage.sh restart   # Restart the daemon while keeping existing data
./manage.sh stop      # Graceful shutdown
./manage.sh reset     # Wipe all experiment data and start from zero
```

You can override throughput on startup without editing `config.json`:

```bash
BATCH_SIZE=200000 INTERVAL=0.20 ./manage.sh restart
```

---

## Project Structure

```
kibritdeneyi/
├── config.json       # Engine speed, language, and GPU contribution settings
├── engine.py         # Background Python + NumPy simulation daemon
├── verify_gpu.py     # Exact 32-bit GPU workgroup spot-audit re-executor
├── api.php           # Live JSON API and cryptographic GPU verification endpoints
├── index.php         # Web UI (auto TR/EN, auto theme, WebGPU/WebGL2)
├── manage.sh         # Daemon control script (start/stop/restart/status/reset)
├── requirements.txt  # Python dependencies
├── .htaccess         # Apache access restrictions for internal files
├── README.md         # English documentation
├── README.tr.md      # Turkish documentation
├── LICENSE           # MIT License
└── data/             # Runtime state, SQLite history, PID, and logs (gitignored)
```

---

## License

MIT License — see [LICENSE](LICENSE).
