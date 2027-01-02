"""Measure one already running local server. Requires psutil and the compiled bot driver."""
import argparse
import json
import subprocess
import threading
import time
from pathlib import Path

import psutil


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("pid", type=int, help="Local server process ID")
    parser.add_argument("driver", type=Path)
    parser.add_argument("args", nargs=argparse.REMAINDER)
    args = parser.parse_args()
    server = psutil.Process(args.pid)
    started = time.monotonic()
    with subprocess.Popen([str(args.driver.resolve()), *args.args], stdout=subprocess.PIPE,
                          text=True) as client:
        try:
            first = client.stdout.readline().strip()
            if first != "READY":
                raise SystemExit(first or "Bot driver exited before READY")
            start = time.monotonic()
            cpu = server.cpu_times()
            peak = server.memory_info().rss
            marker = []
            reader = threading.Thread(target=lambda: marker.append(client.stdout.readline().strip()))
            reader.start()
            while not marker and client.poll() is None:
                peak = max(peak, server.memory_info().rss)
                time.sleep(0.2)
            elapsed = time.monotonic() - start
            end = server.cpu_times()
            reader.join()
            if marker != ["DONE"]:
                raise SystemExit("Bot driver exited before DONE")
            result = json.loads(client.stdout.readline())
            result.update(join_s=round(start - started, 3), wall_s=round(elapsed, 3),
                          cpu_s=round(end.user + end.system - cpu.user - cpu.system, 3),
                          peak_MiB=peak // 1048576)
            print(json.dumps(result))
            return client.wait(timeout=10)
        finally:
            if client.poll() is None:
                client.kill()


if __name__ == "__main__":
    raise SystemExit(main())
