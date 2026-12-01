"""Giải đoán ảnh bằng QGIS (PyQGIS + Processing) để lấy đường bờ chính của pipeline.

Chạy bằng Python HỆ THỐNG có PyQGIS:  python3 qgis_interpret.py [năm ...]
Với từng ảnh data/composite/<năm>.tif, QGIS tự làm lại toàn bộ chuỗi giải đoán:
  1. native:buffer + gdal:cliprasterbymasklayer  — cắt ảnh theo ranh giới xã đệm 1 km (cùng vùng phân tích với bước 2)
  2. gdal:rastercalculator                       — MNDWI = (Green − SWIR1)/(Green + SWIR1)
  3. Otsu trên histogram do QgsRasterDataProvider.histogram() của QGIS trả về (QGIS không có sẵn thuật toán Otsu)
  4. gdal:rastercalculator + gdal:sieve          — mặt nạ nước, lọc đốm/lỗ nhỏ (thay cho mở hình thái học của Python)
  4b. gdal:fillnodata lấp cụm no-data nhỏ; cụm ≥ 25 pixel: đoạn bờ trong 2 pixel quanh nó bị cắt (native:difference)
  5. gdal:polygonize → giữ vùng nước lớn nhất → native:polygonstolines → native:clip theo ranh giới xã (đệm 100 m)
Đầu ra: data/qgis/shoreline/<năm>.json (đường bờ), output/qgis_interpret.json (ngưỡng Otsu, diện tích nước, chiều dài đường bờ).
"""
import json
import sys
from pathlib import Path

import numpy as np

import os

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")

from qgis.core import (  # noqa: E402
    QgsApplication, QgsCoordinateReferenceSystem, QgsGeometry, QgsPointXY, QgsProcessingFeedback, QgsRasterBandStats,
    QgsRasterLayer, QgsVectorLayer, QgsFeatureRequest,
)

ROOT = Path(__file__).parent
DATA, OUTPUT = ROOT / "data", ROOT / "output"
OUT = DATA / "qgis"
YEARS = list(range(2018, 2027))
COMMUNE = DATA / "ref" / "binhmy_osm.json"
CRS = "EPSG:32648"
ANALYSIS_BUFFER, BANK_ZONE = 1000, 100       # m — khớp s2_water.ANALYSIS_BUFFER và s3_shoreline.BANK_ZONE
SIEVE_PX = 500                               # pixel (5 ha) — khớp MIN_HOLE của s3_shoreline
OPEN_M = 50                                  # m — bán kính mở hình thái học (5 px)
MIN_HOLE_M2 = 50_000                         # m² — lấp lỗ < 5 ha như MIN_HOLE
MIN_GAP_PX = 25                              # pixel (10 m) — cụm no-data từ 0,25 ha coi là vùng thiếu dữ liệu thật (s3_shoreline.MIN_GAP)
MIN_PIECE = 200                              # m — như s3_shoreline.MIN_PIECE

_proc = None


def run(alg, params):
    """Chạy một thuật toán Processing và trả về kết quả; lỗi thì dừng chương trình."""
    import processing
    return processing.run(alg, params, feedback=QgsProcessingFeedback())


def otsu(values, counts):
    """Otsu 1988 trên histogram (giá trị đầu mỗi bin, số đếm)."""
    w = counts.astype(float)
    total = w.sum()
    cw = np.cumsum(w)
    cm = np.cumsum(w * values)
    mt = cm[-1]
    w0, w1 = cw, total - cw
    with np.errstate(divide="ignore", invalid="ignore"):
        m0, m1 = cm / w0, (mt - cm) / w1
        var = w0 * w1 * (m0 - m1) ** 2
    return float(values[np.nanargmax(var)])


def big_gaps(composite, work, year):
    """Polygon (đã đệm 2 pixel) của các cụm no-data từ MIN_GAP_PX pixel trở lên trong ảnh composite gốc; None nếu không có."""
    from osgeo import gdal
    src = gdal.Open(str(composite))
    arr = src.GetRasterBand(1).ReadAsArray().astype(float)
    nod = (~np.isfinite(arr)).astype(np.uint8)
    if not nod.any():
        return None
    res = abs(src.GetGeoTransform()[1])
    mask = work / f"{year}_gap.tif"
    out = gdal.GetDriverByName("GTiff").Create(str(mask), src.RasterXSize, src.RasterYSize, 1, gdal.GDT_Byte)
    out.SetGeoTransform(src.GetGeoTransform()); out.SetProjection(src.GetProjection())
    out.GetRasterBand(1).WriteArray(nod); out.GetRasterBand(1).SetNoDataValue(255); out.FlushCache(); out = None
    sieved = work / f"{year}_gap_sieve.tif"
    min_px = max(1, round(MIN_GAP_PX / (res / 10) ** 2))       # như s3_shoreline: 25 px ở 10 m, quy theo diện tích pixel
    run("gdal:sieve", {"INPUT": str(mask), "THRESHOLD": min_px, "EIGHT_CONNECTEDNESS": False, "NO_MASK": False, "OUTPUT": str(sieved)})
    poly = run("gdal:polygonize", {"INPUT": str(sieved), "BAND": 1, "FIELD": "DN", "EIGHT_CONNECTEDNESS": False,
                                   "OUTPUT": "TEMPORARY_OUTPUT"})["OUTPUT"]
    poly = QgsVectorLayer(poly, "gap", "ogr") if isinstance(poly, str) else poly
    poly.selectByExpression('"DN" = 1')
    if not poly.selectedFeatureCount():
        return None
    sel = run("native:saveselectedfeatures", {"INPUT": poly, "OUTPUT": "TEMPORARY_OUTPUT"})["OUTPUT"]
    return run("native:buffer", {"INPUT": sel, "DISTANCE": 2 * res, "DISSOLVE": True, "OUTPUT": "TEMPORARY_OUTPUT"})["OUTPUT"]


def _feat(f, g):
    f.setGeometry(g)
    return f


def interpret_year(year, zone_buf, zone_bank):
    """Giải đoán một năm bằng QGIS; trả về (đường bờ QgsGeometry, ngưỡng Otsu, diện tích nước km², đường dẫn đường bờ)."""
    work = OUT / "work"
    work.mkdir(parents=True, exist_ok=True)
    clip = work / f"{year}_clip.tif"
    run("gdal:cliprasterbymasklayer", {
        "INPUT": str(DATA / "composite" / f"{year}.tif"), "MASK": zone_buf, "SOURCE_CRS": CRS, "TARGET_CRS": CRS,
        "NODATA": -9999, "CROP_TO_CUTLINE": True, "KEEP_RESOLUTION": True, "DATA_TYPE": 6, "OUTPUT": str(clip)})
    mndwi = work / f"{year}_mndwi.tif"
    run("gdal:rastercalculator", {
        "INPUT_A": str(clip), "BAND_A": 1, "INPUT_B": str(clip), "BAND_B": 3,
        "FORMULA": "(A-B)/(A+B)", "NO_DATA": -9999, "RTYPE": 5, "OUTPUT": str(mndwi)})
    lyr = QgsRasterLayer(str(mndwi), f"mndwi_{year}")
    prov = lyr.dataProvider()
    st = prov.bandStatistics(1, QgsRasterBandStats.All)
    nb = 1024
    h = prov.histogram(1, nb, st.minimumValue, st.maximumValue)
    step = (st.maximumValue - st.minimumValue) / nb
    centers = st.minimumValue + step * (np.arange(nb) + 0.5)
    thr = otsu(centers, np.array(h.histogramVector))
    # Cụm no-data nhỏ (mây/bão hoà sót vài pixel) lấp bằng giá trị hợp lệ gần nhất, như s3_shoreline.fill_small_gaps; cụm lớn xử lý ở cuối
    filled = work / f"{year}_mndwi_fill.tif"
    run("gdal:fillnodata", {"INPUT": str(mndwi), "BAND": 1, "DISTANCE": 10, "ITERATIONS": 0, "NO_MASK": False,
                            "OUTPUT": str(filled)})
    water = work / f"{year}_water.tif"
    run("gdal:rastercalculator", {
        "INPUT_A": str(filled), "BAND_A": 1, "FORMULA": f"(A>{thr:.6f})*1", "NO_DATA": 255, "RTYPE": 1, "OUTPUT": str(water)})
    sieved = work / f"{year}_sieve.tif"
    run("gdal:sieve", {"INPUT": str(water), "THRESHOLD": SIEVE_PX, "EIGHT_CONNECTEDNESS": False, "NO_MASK": False,
                       "OUTPUT": str(sieved)})
    poly = run("gdal:polygonize", {"INPUT": str(sieved), "BAND": 1, "FIELD": "DN", "EIGHT_CONNECTEDNESS": False,
                                   "OUTPUT": "TEMPORARY_OUTPUT"})["OUTPUT"]
    wl = QgsVectorLayer(poly, "poly", "ogr") if isinstance(poly, str) else poly
    wl.selectByExpression('"DN" = 1')
    feats = sorted(wl.selectedFeatures(), key=lambda f: -f.geometry().area())
    if not feats:
        raise SystemExit(f"{year}: QGIS không tìm thấy vùng nước")
    # Mở hình thái học dạng vector (buffer −50 m rồi +50 m, như OPEN_RADIUS = 5 px của Python) để bỏ kênh rạch hẹp
    from qgis.core import QgsFeature
    body = QgsVectorLayer(f"Polygon?crs={CRS}", "water", "memory")
    big = [f.geometry() for f in feats if f.geometry().area() >= 1e6]
    body.dataProvider().addFeatures([_feat(QgsFeature(body.fields()), g) for g in big])
    opened = run("native:buffer", {"INPUT": run("native:buffer", {"INPUT": body, "DISTANCE": -OPEN_M, "SEGMENTS": 8,
                 "DISSOLVE": False, "OUTPUT": "TEMPORARY_OUTPUT"})["OUTPUT"], "DISTANCE": OPEN_M, "SEGMENTS": 8,
                 "DISSOLVE": False, "OUTPUT": "TEMPORARY_OUTPUT"})["OUTPUT"]
    # Sau phép mở, polygon sông có thể tách thành sông + ao/vũng nước phía đất rồi gộp lại trong cùng một feature đa phần
    # (nối nhau bằng cổ hẹp < 100 m): tách thành từng phần đơn rồi chỉ giữ phần liên thông lớn nhất, như s3_shoreline.clean_water.
    singles = run("native:multiparttosingleparts", {"INPUT": opened, "OUTPUT": "TEMPORARY_OUTPUT"})["OUTPUT"]
    parts = sorted(singles.getFeatures(), key=lambda f: -f.geometry().area())
    area_km2 = parts[0].geometry().area() / 1e6          # vùng nước liên thông lớn nhất (sông Hậu + Vàm Nao)
    mem = QgsVectorLayer(f"Polygon?crs={CRS}", "water1", "memory")
    mem.dataProvider().addFeatures([_feat(QgsFeature(mem.fields()), parts[0].geometry())])
    mem = run("native:deleteholes", {"INPUT": mem, "MIN_AREA": MIN_HOLE_M2, "OUTPUT": "TEMPORARY_OUTPUT"})["OUTPUT"]
    lines = run("native:polygonstolines", {"INPUT": mem, "OUTPUT": "TEMPORARY_OUTPUT"})["OUTPUT"]
    clipped = run("native:clip", {"INPUT": lines, "OVERLAY": zone_bank, "OUTPUT": "TEMPORARY_OUTPUT"})["OUTPUT"]
    gaps = big_gaps(DATA / "composite" / f"{year}.tif", work, year)
    if gaps is not None:   # đoạn bờ chạy dọc rìa vùng không dữ liệu lớn là biên giả -> cắt bỏ (như s3_shoreline.vectorize)
        clipped = run("native:difference", {"INPUT": clipped, "OVERLAY": gaps, "OUTPUT": "TEMPORARY_OUTPUT"})["OUTPUT"]
    parts = []
    for f in clipped.getFeatures():
        g = f.geometry()
        for part in (g.asGeometryCollection() if g.isMultipart() else [g]):
            if part.length() >= MIN_PIECE:
                parts.append(part)
    merged = QgsGeometry.unaryUnion(parts).mergeLines() if parts else QgsGeometry()
    return merged, thr, area_km2


def main(years):
    app = QgsApplication([], False)
    QgsApplication.setPrefixPath("/usr", True)
    app.initQgis()
    sys.path.append("/usr/share/qgis/python/plugins")
    import processing
    from processing.core.Processing import Processing
    Processing.initialize()
    from qgis.analysis import QgsNativeAlgorithms
    QgsApplication.processingRegistry().addProvider(QgsNativeAlgorithms())

    OUT.mkdir(parents=True, exist_ok=True)
    (OUT / "shoreline").mkdir(exist_ok=True)
    commune = QgsVectorLayer(str(COMMUNE), "commune", "ogr")
    commune.setCrs(QgsCoordinateReferenceSystem("EPSG:4326")) if not commune.crs().isValid() else None
    reproj = run("native:reprojectlayer", {"INPUT": commune, "TARGET_CRS": CRS, "OUTPUT": "TEMPORARY_OUTPUT"})["OUTPUT"]
    zone_buf = run("native:buffer", {"INPUT": reproj, "DISTANCE": ANALYSIS_BUFFER, "DISSOLVE": True, "OUTPUT": "TEMPORARY_OUTPUT"})["OUTPUT"]
    zone_bank = run("native:buffer", {"INPUT": reproj, "DISTANCE": BANK_ZONE, "DISSOLVE": True, "OUTPUT": "TEMPORARY_OUTPUT"})["OUTPUT"]

    per_year = {}
    for y in years:
        if not (DATA / "composite" / f"{y}.tif").exists():
            print(f"{y}: bỏ qua (không có ảnh composite)")
            continue
        qline, thr, area = interpret_year(y, zone_buf, zone_bank)
        per_year[str(y)] = {"otsu_qgis": round(thr, 4), "water_area_km2_qgis": round(area, 2),
                            "length_km_qgis": round(qline.length() / 1000, 2)}
        out = QgsVectorLayer(f"MultiLineString?crs={CRS}&field=year:integer&field=source:string", "o", "memory")
        from qgis.core import QgsFeature, QgsVectorFileWriter
        ft = QgsFeature(out.fields()); ft.setGeometry(qline); ft.setAttributes([y, "qgis"])
        out.dataProvider().addFeature(ft)
        QgsVectorFileWriter.writeAsVectorFormat(out, str(OUT / "shoreline" / f"{y}.geojson"), "utf-8", out.crs(), "GeoJSON")
        os.replace(OUT / "shoreline" / f"{y}.geojson", OUT / "shoreline" / f"{y}.json")
        print(f"{y}: Otsu QGIS {thr:.4f} · diện tích nước {area:.2f} km² · đường bờ {qline.length() / 1000:.2f} km")

    (OUTPUT / "qgis_interpret.json").write_text(json.dumps({
        "method": "QGIS %s: MNDWI (gdal:rastercalculator) → Otsu (histogram QGIS) → sieve %d px → polygonize → đường bờ" %
                  (__import__("qgis.core", fromlist=["Qgis"]).Qgis.version().split("-")[0], SIEVE_PX),
        "per_year": per_year,
    }, ensure_ascii=False, indent=1))
    print("Đã ghi", OUTPUT / "qgis_interpret.json")
    sys.stdout.flush()
    os._exit(0)   # exitQgis() làm PyQGIS 3.40 báo segfault khi dọn lớp tạm; mọi tệp đã ghi xong


if __name__ == "__main__":
    main([int(a) for a in sys.argv[1:]] or YEARS)
