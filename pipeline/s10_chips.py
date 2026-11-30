"""Bước 10 — Cắt ảnh vệ tinh nhỏ quanh mỗi transect, mỗi năm một ảnh, cho thẻ "Chi tiết transect" của web.

Đầu vào: data/transects_web.json (270 transect của DB: ogr2ogr từ bảng transects, EPSG:32648) và composite từng năm:
- màu thật (mặc định): data/composite_rgb/<năm>.tif (s1b_rgb.py; B04, B03, B02) -> R=B04, G=B03, B=B02, kéo giãn phân vị + gamma;
- màu giả: data/composite/<năm>.tif (4 kênh B03, B08, B11, B12) -> R=B11 SWIR, G=B08 NIR, B=B03: nước tối, thực vật xanh lục, đất trống hồng/nâu.
Kéo giãn tương phản theo phân vị 2–98 của TOÀN cảnh từng năm (không theo từng ảnh nhỏ) để các transect cùng năm so sánh được.
Đầu ra: <out>/<năm>/<mã>.jpg là màu thật, <out>/falsecolor/<năm>/<mã>.jpg là màu giả (out mặc định web/public/img/transect), cùng khung vuông tâm tại điểm giữa transect.
"""
import json
import sys
from pathlib import Path

import numpy as np
from osgeo import gdal
from PIL import Image, ImageDraw

import config as C

gdal.UseExceptions()

CHIP_M = 720          # m, cạnh khung vuông (transect dài 600 m + lề)
SCALE = 3             # phóng 3x (10 m/pixel -> 72 px -> 216 px) để hiển thị rõ
FALSE_COLOR = (2, 1, 0)   # chỉ số kênh trong tệp composite: B11, B08, B03 (BANDS = B03, B08, B11, B12)
TRUE_COLOR = (0, 1, 2)    # chỉ số kênh trong composite_rgb: B04, B03, B02
GAMMA_TRUE = 0.8          # < 1 làm sáng vùng tối (nước, bóng) của ảnh màu thật
MODES = {  # chế độ -> (thư mục composite, chỉ số kênh, gamma, thư mục con của đầu ra)
    "true": ("composite_rgb", TRUE_COLOR, GAMMA_TRUE, ""),
    "false": ("composite", FALSE_COLOR, 1.0, "falsecolor"),
}
OUT = C.ROOT.parent / "web" / "public" / "img" / "transect"
LINE_RGB = (255, 82, 36)


def chip_window(center, size_m, origin, pixel):
    """Cửa sổ pixel (x0, y0, n) của khung vuông cạnh size_m tâm `center`; origin = góc trên-trái, pixel = kích thước pixel (m)."""
    n = round(size_m / pixel)
    x0 = round((center[0] - origin[0]) / pixel - n / 2)
    y0 = round((origin[1] - center[1]) / pixel - n / 2)
    return x0, y0, n


def stretch_limits(band):
    """Phân vị 2–98 của các pixel hợp lệ; cảnh rỗng trả (0, 1)."""
    ok = band[np.isfinite(band)]
    if ok.size == 0:
        return 0.0, 1.0
    lo, hi = np.percentile(ok, [2, 98])
    return (float(lo), float(hi)) if hi > lo else (float(lo), float(lo) + 1.0)


def to_uint8(band, lo, hi, gamma=1.0):
    v = np.clip(np.nan_to_num((band - lo) / (hi - lo), nan=0.0), 0, 1)
    return (v ** gamma * 255).astype("uint8") if gamma != 1.0 else (v * 255).astype("uint8")


def read_window(ds, x0, y0, n, bands=FALSE_COLOR):
    """Đọc cửa sổ n×n, phần ngoài ảnh để NaN (transect sát mép vùng tải)."""
    out = np.full((3, n, n), np.nan, dtype="float32")
    cx0, cy0 = max(x0, 0), max(y0, 0)
    cx1, cy1 = min(x0 + n, ds.RasterXSize), min(y0 + n, ds.RasterYSize)
    if cx1 <= cx0 or cy1 <= cy0:
        return out
    for i, b in enumerate(bands):
        arr = ds.GetRasterBand(b + 1).ReadAsArray(cx0, cy0, cx1 - cx0, cy1 - cy0).astype("float32")
        nd = ds.GetRasterBand(b + 1).GetNoDataValue()
        if nd is not None:
            arr[arr == nd] = np.nan
        out[i, cy0 - y0:cy1 - y0, cx0 - x0:cx1 - x0] = arr
    return out


def render_chip(window, limits, line_px, gamma=1.0):
    """RGB uint8 phóng SCALE lần, kẻ đoạn transect (line_px: hai đầu mút theo pixel của khung)."""
    rgb = np.stack([to_uint8(window[i], *limits[i], gamma) for i in range(3)], axis=-1)
    n = rgb.shape[0]
    img = Image.fromarray(rgb).resize((n * SCALE, n * SCALE), Image.BICUBIC)
    ImageDraw.Draw(img).line([(x * SCALE, y * SCALE) for x, y in line_px], fill=LINE_RGB, width=1)
    return img


def main(out=OUT, years=None, modes=("true", "false")):
    fc = json.loads((C.DATA / "transects_web.json").read_text(encoding="utf-8"))
    count = 0
    for mode in modes:
        src, bands, gamma, sub = MODES[mode]
        for y in years or C.YEARS:
            path = C.DATA / src / f"{y}.tif"
            if not path.exists():
                print(f"{mode} {y}: không có {src}/{y}.tif, bỏ qua")
                continue
            ds = gdal.Open(str(path))
            gt = ds.GetGeoTransform()
            limits = [stretch_limits(ds.GetRasterBand(b + 1).ReadAsArray().astype("float32")) for b in bands]
            folder = Path(out) / sub / str(y)
            folder.mkdir(parents=True, exist_ok=True)
            for f in fc["features"]:
                pts = f["geometry"]["coordinates"]
                mid = ((pts[0][0] + pts[-1][0]) / 2, (pts[0][1] + pts[-1][1]) / 2)
                x0, y0, n = chip_window(mid, CHIP_M, (gt[0], gt[3]), gt[1])
                line = [((x - gt[0]) / gt[1] - x0, (gt[3] - yy) / gt[1] - y0) for x, yy in (pts[0], pts[-1])]
                img = render_chip(read_window(ds, x0, y0, n, bands), limits, line, gamma)
                img.save(folder / f"{f['properties']['transect_code']}.jpg", quality=80, optimize=True)
                count += 1
            print(f"{mode} {y}: {len(fc['features'])} ảnh -> {folder}")
    print(f"Xong {count} ảnh.")


if __name__ == "__main__":
    args = sys.argv[1:]
    modes = tuple(m for m in ("true", "false") if m in args) or ("true", "false")
    main(years=[int(a) for a in args if a.isdigit()] or None, modes=modes)
