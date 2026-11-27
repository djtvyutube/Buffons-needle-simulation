#!/usr/bin/env bash
set -euo pipefail

DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
DATA_DIR="$DIR/data"
SECURE_DIR="${KIBRIT_SECURE_DIR:-/tmp/kibritdeneyi_secure}"
QUEUE_DIR="$SECURE_DIR/gpu_queue"
APPLIED_DIR="$QUEUE_DIR/applied"
PID_FILE="$DATA_DIR/engine.pid"
LOG_FILE="$DATA_DIR/engine.log"
STATE_FILE="$DATA_DIR/state.json"
DB_FILE="$DATA_DIR/kibrit.db"
ENGINE="$DIR/engine.py"

# Default throughput: ~500,000 throws/s (100,000 / 0.20s)
BATCH_SIZE="${BATCH_SIZE:-100000}"
INTERVAL="${INTERVAL:-0.20}"
VIS_PER_TICK="${VIS_PER_TICK:-28}"

mkdir -p "$DATA_DIR" "$SECURE_DIR" "$QUEUE_DIR" "$APPLIED_DIR"
chmod 775 "$DATA_DIR" 2>/dev/null || true
chmod 770 "$SECURE_DIR" "$QUEUE_DIR" "$APPLIED_DIR" 2>/dev/null || true
chgrp www "$DATA_DIR" "$SECURE_DIR" "$QUEUE_DIR" "$APPLIED_DIR" 2>/dev/null || true

is_running() {
    if [[ -f "$PID_FILE" ]]; then
        local pid
        pid="$(cat "$PID_FILE" 2>/dev/null || true)"
        if [[ -n "$pid" ]] && kill -0 "$pid" 2>/dev/null; then
            if ps -p "$pid" -o args= 2>/dev/null | grep -q "engine.py"; then
                echo "$pid"
                return 0
            fi
        fi
    fi
    return 1
}

start_engine() {
    local pid
    if pid="$(is_running)"; then
        echo "Engine is already running (PID: $pid)."
        return 0
    fi
    setsid nohup python3 "$ENGINE" \
        --batch-size "$BATCH_SIZE" \
        --interval "$INTERVAL" \
        --vis-per-tick "$VIS_PER_TICK" \
        >>"$LOG_FILE" 2>&1 < /dev/null &
    sleep 0.7
    if pid="$(is_running)"; then
        echo "Buffon's needle Python engine started (PID: $pid, batch=$BATCH_SIZE, interval=${INTERVAL}s)."
    else
        echo "Failed to start engine. Recent logs:"
        tail -n 20 "$LOG_FILE" 2>/dev/null || true
        return 1
    fi
}

stop_engine() {
    local pid
    if ! pid="$(is_running)"; then
        echo "Engine is not running."
        return 0
    fi
    kill -TERM "$pid" 2>/dev/null || true
    for _ in $(seq 1 30); do
        if ! kill -0 "$pid" 2>/dev/null; then
            echo "Engine stopped gracefully (PID: $pid)."
            return 0
        fi
        sleep 0.1
    done
    kill -KILL "$pid" 2>/dev/null || true
    rm -f "$PID_FILE"
    echo "Engine force-stopped (PID: $pid)."
}

status_engine() {
    local pid
    if pid="$(is_running)"; then
        echo "Status : RUNNING (PID: $pid)"
    else
        echo "Status : STOPPED"
    fi
    if [[ -f "$STATE_FILE" ]]; then
        python3 - "$STATE_FILE" <<'PY'
import json, sys
data = json.load(open(sys.argv[1], encoding="utf-8"))
st = data.get("stats", {})
en = data.get("engine", {})
print(f"Total Throws   : {st.get('total_throws', 0):,}")
print(f"Line Crossings : {st.get('crossing_hits', 0):,}")
print(f"Live Pi        : {st.get('pi_estimate', 0):.10f}")
print(f"Abs. Error     : {st.get('pi_error', 0):.10f} ({st.get('pi_error_pct', 0):.6f}%)")
print(f"Throughput     : {en.get('throws_per_sec', 0):,.1f} throws/s")
print(f"GPU Contribs   : {st.get('gpu_contrib_count', 0)} verified submissions (+{st.get('gpu_contrib_throws', 0):,})")
if en.get("rng_sources"):
    print(f"Dual-RNG       : {' ⊕ '.join(en['rng_sources'])}")
PY
    else
        echo "State file not created yet."
    fi
}

reset_engine() {
    stop_engine
    rm -f "$DB_FILE" "$DB_FILE-wal" "$DB_FILE-shm" "$STATE_FILE" "$STATE_FILE.tmp" "$LOG_FILE"
    rm -rf "$QUEUE_DIR"/ticket_*.json "$QUEUE_DIR"/verified_*.json "$APPLIED_DIR"/*.json
    echo "All experiment data reset. Starting fresh..."
    start_engine
}

case "${1:-status}" in
    start)   start_engine ;;
    stop)    stop_engine ;;
    restart) stop_engine; start_engine ;;
    status)  status_engine ;;
    reset)   reset_engine ;;
    *)
        echo "Usage: $0 {start|stop|restart|status|reset}"
        echo "Throughput override example: BATCH_SIZE=200000 INTERVAL=0.20 $0 restart"
        exit 1
        ;;
esac
