#!/usr/bin/env python3
"""
Локализация спутниковой подложки для закрытого контура (Минцифры) — MVP/демо.

Скачивает тайлы Esri World_Imagery для bbox вокруг карьера и кладёт их локально
в public/tiles/{z}/{y}/{x}.jpg, чтобы Leaflet грузил подложку оффлайн.

Покрытие: ±0.05° (~11км) вокруг карьера, zoom 12-16 (~781 тайл, ~17МБ).
Карта — демонстрация; координаты в системе НЕ обязательны (расстояния вводятся
вручную). На этапе внедрения заменяется интеграцией с GEOMIX-подобными сервисами.

Resumable: пропускает уже скачанные валидные тайлы.Retry 3x. ThreadPool 4.
"""
import math
import os
import urllib.request
from concurrent.futures import ThreadPoolExecutor, as_completed

# --- параметры покрытия ---
CENTER_LAT = 51.280247
CENTER_LON = 37.633032
DELTA = 0.05          # ±0.05° ≈ ±5.5км → ~11км×11км
ZOOM_MIN = 12
ZOOM_MAX = 16

TILE_URL = ("https://server.arcgisonline.com/ArcGIS/rest/services/"
            "World_Imagery/MapServer/tile/{z}/{y}/{x}")
OUT_ROOT = "/home/z/my-project/ontrack/public/tiles"
UA = ("Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 "
      "(KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36")
MAX_WORKERS = 4
RETRIES = 3


def lonlat_to_tile(lon, lat, z):
    n = 2 ** z
    x = (lon + 180) / 360 * n
    lat_r = math.radians(lat)
    y = (1 - math.log(math.tan(lat_r) + 1 / math.cos(lat_r)) / math.pi) / 2 * n
    return x, y


def tile_range(lat_min, lat_max, lon_min, lon_max, z):
    """Возвращает (x_min, x_max, y_min, y_max) — индексы тайлов, покрывающие bbox."""
    x_min_f, y_min_f = lonlat_to_tile(lon_min, lat_max, z)   # lat_max → y_min (инверсия)
    x_max_f, y_max_f = lonlat_to_tile(lon_max, lat_min, z)
    return (int(math.floor(x_min_f)), int(math.floor(x_max_f)),
            int(math.floor(y_min_f)), int(math.floor(y_max_f)))


def is_valid_jpeg(path):
    try:
        with open(path, "rb") as f:
            return f.read(2) == b"\xff\xd8"
    except OSError:
        return False


def download_tile(z, y, x):
    out_dir = os.path.join(OUT_ROOT, str(z), str(y))
    out_path = os.path.join(out_dir, f"{x}.jpg")
    if os.path.exists(out_path) and is_valid_jpeg(out_path):
        return ("skip", z, y, x, os.path.getsize(out_path))

    os.makedirs(out_dir, exist_ok=True)
    url = TILE_URL.format(z=z, y=y, x=x)
    for attempt in range(1, RETRIES + 1):
        try:
            req = urllib.request.Request(url, headers={"User-Agent": UA})
            with urllib.request.urlopen(req, timeout=30) as r:
                data = r.read()
            if data[:2] != b"\xff\xd8":
                raise ValueError(f"не JPEG (первые байты: {data[:2]!r})")
            with open(out_path, "wb") as f:
                f.write(data)
            return ("ok", z, y, x, len(data))
        except Exception as e:
            if attempt == RETRIES:
                return ("fail", z, y, x, str(e))
    return ("fail", z, y, x, "exhausted")


def main():
    lat_min, lat_max = CENTER_LAT - DELTA, CENTER_LAT + DELTA
    lon_min, lon_max = CENTER_LON - DELTA, CENTER_LON + DELTA
    print(f"Центр: ({CENTER_LAT}, {CENTER_LON}), ±{DELTA}°")
    print(f"Bbox: lat [{lat_min}, {lat_max}], lon [{lon_min}, {lon_max}]")
    print(f"Zoom: {ZOOM_MIN}-{ZOOM_MAX}, потоки: {MAX_WORKERS}\n")

    # собираем все задания
    jobs = []
    per_zoom = {}
    for z in range(ZOOM_MIN, ZOOM_MAX + 1):
        x_min, x_max, y_min, y_max = tile_range(
            lat_min, lat_max, lon_min, lon_max, z)
        nx = x_max - x_min + 1
        ny = y_max - y_min + 1
        n = nx * ny
        per_zoom[z] = (nx, ny, n)
        print(f"  z={z}: {nx}×{ny} = {n} тайлов")
        for y in range(y_min, y_max + 1):
            for x in range(x_min, x_max + 1):
                jobs.append((z, y, x))
    total = len(jobs)
    print(f"\nИтого заданий: {total}\n")

    ok = skip = fail = 0
    fail_list = []
    bytes_total = 0
    done = 0
    with ThreadPoolExecutor(max_workers=MAX_WORKERS) as ex:
        futs = {ex.submit(download_tile, *j): j for j in jobs}
        for fut in as_completed(futs):
            status, z, y, x, info = fut.result()
            done += 1
            if status == "ok":
                ok += 1
                bytes_total += info
            elif status == "skip":
                skip += 1
                bytes_total += info
            else:
                fail += 1
                fail_list.append((z, y, x, info))
            if done % 100 == 0 or done == total:
                print(f"  прогресс: {done}/{total} (ok={ok}, skip={skip}, fail={fail})")

    print(f"\n=== ИТОГ ===")
    print(f"  скачано: {ok}, пропущено (уже было): {skip}, ошибок: {fail}")
    print(f"  общий размер: {bytes_total} байт ({bytes_total/1024/1024:.1f} МБ)")
    if fail_list:
        print(f"  ошибки (первые 10):")
        for z, y, x, e in fail_list[:10]:
            print(f"    z={z} y={y} x={x}: {e}")


if __name__ == "__main__":
    main()
