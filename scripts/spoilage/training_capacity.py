"""Read host capacity without importing the scientific stack or requiring psutil."""
import json
import os
from pathlib import Path


def available_memory():
    if os.name == "nt":
        import ctypes

        class MemoryStatus(ctypes.Structure):
            _fields_ = [
                ("length", ctypes.c_uint32),
                ("load", ctypes.c_uint32),
                ("total", ctypes.c_uint64),
                ("available", ctypes.c_uint64),
                ("remaining", ctypes.c_uint64 * 5),
            ]

        status = MemoryStatus()
        status.length = ctypes.sizeof(status)
        if not ctypes.windll.kernel32.GlobalMemoryStatusEx(ctypes.byref(status)):
            return 0
        return status.available

    for line in Path("/proc/meminfo").read_text().splitlines():
        if line.startswith("MemAvailable:"):
            available = int(line.split()[1]) * 1024
            limit = Path("/sys/fs/cgroup/memory.max")
            if limit.exists() and (maximum := limit.read_text().strip()).isdigit():
                usage = int(limit.with_name("memory.current").read_text())
                available = min(available, int(maximum) - usage)
            return max(0, available)
    return 0


def processors():
    count = getattr(os, "process_cpu_count", os.cpu_count)() or 1
    if hasattr(os, "sched_getaffinity"):
        count = min(count, len(os.sched_getaffinity(0)))
    limit = Path("/sys/fs/cgroup/cpu.max")
    if os.name != "nt" and limit.exists():
        quota, period = limit.read_text().split()
        if quota.isdigit():
            count = min(count, int(quota) // int(period))
    return max(1, count)


if __name__ == "__main__":
    try:
        print(json.dumps({"cpu": processors(), "memory": available_memory()}))
    except (OSError, ValueError, AttributeError):
        print(json.dumps({"cpu": 1, "memory": 0}))
