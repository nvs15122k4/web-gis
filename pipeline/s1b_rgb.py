"""Bước 1b — Composite MÀU THẬT (B04 đỏ, B03 lục, B02 lam) cho ảnh minh hoạ ở thẻ "Chi tiết transect".

Dùng đúng vùng tải, CRS, độ phân giải, mùa khô, lọc cảnh và mặt nạ mây SCL như s1_composite.py, nhưng chỉ để vẽ ảnh;
KHÔNG tham gia phân tích đường bờ (composite 4 kênh B03/B08/B11/B12 giữ nguyên).
Khác composite phân tích: KHÔNG lấy trung vị (gây mảng vuông và mép nhòe) mà lấy cảnh ít mây nhất làm nền, điền chỗ bị che từ
cảnh kế tiếp (rgb_fill.py).
Đầu ra: data/composite_rgb/<năm>.tif (3 kênh B04,B03,B02 phản xạ 0–1, float32) và scenes_rgb.json (ngày các cảnh đã dùng).
"""
import json
import sys

import numpy as np
import planetary_computer as pc
import pystac_client
import rioxarray  # noqa: F401  (đăng ký accessor .rio)
from odc.stac import load

import config as C
from rgb_fill import fill_by_rank

OUT = C.DATA / "composite_rgb"
RGB_BANDS = ["B04", "B03", "B02"]


def harmonize(ds, items):
    """Trừ offset 1000 của processing baseline >= 04.00 (như s1_composite.harmonize) để các năm so sánh được."""
    offset = np.array([1000 if float(i.properties["s2:processing_baseline"]) >= 4.0 else 0 for i in items])
    for b in RGB_BANDS:
        v = ds[b].astype("float32")
        v = v.where(v > 0)
        ds[b] = (v - offset[:, None, None]) / 10000.0
    return ds


def composite_year(cat, year):
    items = list(cat.search(
        collections=[C.COLLECTION], bbox=C.BBOX,
        datetime=f"{year}-{C.SEASON[0]}/{year}-{C.SEASON[1]}",
    ).items())
    items = [i for i in items if i.properties["eo:cloud_cover"] < C.PREFILTER_CLOUD]
    if not items:
        return None
    items.sort(key=lambda i: i.datetime)
    ds = load(items, bands=RGB_BANDS + ["SCL"], bbox=C.BBOX, crs=C.CRS, resolution=C.RESOLUTION,
              groupby="solar_day", chunks={}, resampling={"SCL": "nearest", "*": "bilinear"}).compute()
    by_day = {}
    for i in items:
        by_day.setdefault(i.datetime.date(), i)
    day_items = [by_day[np.datetime64(t, "D").astype(object)] for t in ds.time.values]
    keep = ds.SCL.isin(C.SCL_MASK).mean(dim=("x", "y")).values <= C.MAX_MASKED_AOI
    if not keep.any():
        return None
    ds = ds.isel(time=np.where(keep)[0])
    ds = harmonize(ds, [it for it, k in zip(day_items, keep) if k])
    clear = ~ds.SCL.isin(C.SCL_MASK)
    img, dates = fill_by_rank(ds[RGB_BANDS].to_array("band").values, clear.values,
                              [str(t)[:10] for t in ds.time.values])
    med = ds[RGB_BANDS].isel(time=0).to_array("band").copy(data=img)
    return med.rio.write_crs(C.CRS), dates


def main(years):
    OUT.mkdir(parents=True, exist_ok=True)
    cat = pystac_client.Client.open(C.STAC_URL, modifier=pc.sign_inplace)
    log = {}
    for y in years:
        res = composite_year(cat, y)
        if res is None:
            print(f"{y}: KHÔNG có composite màu thật hợp lệ")
            continue
        med, used = res
        med.rio.to_raster(OUT / f"{y}.tif", compress="deflate")
        log[str(y)] = used
        print(f"{y}: ảnh RGB từ {len(used)} cảnh (nền {used[0]}) -> {OUT / f'{y}.tif'}")
    (OUT / "scenes_rgb.json").write_text(json.dumps(log, indent=1, ensure_ascii=False), encoding="utf-8")


if __name__ == "__main__":
    main([int(a) for a in sys.argv[1:]] or C.YEARS)
