import numpy as np
import pytest

pytest.importorskip("osgeo")
import s10_chips as S  # noqa: E402


def test_chip_window_tam_o_giua_khung():
    x0, y0, n = S.chip_window((1000.0, 2000.0), 720, (0.0, 3000.0), 10.0)
    assert n == 72
    assert (x0, y0) == (64, 64)  # tâm = pixel (100, 100) -> góc trên-trái lùi n/2


def test_stretch_limits_bo_nan_va_canh_rong():
    band = np.array([np.nan, 0.0, 0.5, 1.0], dtype="float32")
    lo, hi = S.stretch_limits(band)
    assert 0.0 <= lo < hi <= 1.0
    assert S.stretch_limits(np.full(4, np.nan, dtype="float32")) == (0.0, 1.0)
    lo, hi = S.stretch_limits(np.full(4, 0.3, dtype="float32"))
    assert hi > lo


def test_to_uint8_nan_la_den_va_cat_ngoai_khoang():
    out = S.to_uint8(np.array([np.nan, -1.0, 0.5, 2.0], dtype="float32"), 0.0, 1.0)
    assert out.tolist() == [0, 0, 127, 255]


def test_render_chip_kich_thuoc_phong_to():
    win = np.zeros((3, 8, 8), dtype="float32")
    img = S.render_chip(win, [(0, 1)] * 3, [(0, 0), (7, 7)])
    assert img.size == (8 * S.SCALE, 8 * S.SCALE)


def test_to_uint8_gamma_lam_sang_vung_toi():
    v = np.array([0.25], dtype="float32")
    assert S.to_uint8(v, 0.0, 1.0, 0.8)[0] > S.to_uint8(v, 0.0, 1.0)[0]


def test_che_do_mau_that_dung_kenh_va_thu_muc():
    src, bands, gamma, sub = S.MODES["true"]
    assert (src, bands, sub) == ("composite_rgb", (0, 1, 2), "") and gamma < 1
    src, bands, _, sub = S.MODES["false"]
    assert (src, bands, sub) == ("composite", (2, 1, 0), "falsecolor")


def test_read_window_theo_kenh_chi_dinh(tmp_path):
    from osgeo import gdal
    p = tmp_path / "t.tif"
    d = gdal.GetDriverByName("GTiff").Create(str(p), 4, 4, 3, gdal.GDT_Float32)
    for b in range(3):
        d.GetRasterBand(b + 1).WriteArray(np.full((4, 4), b + 1, dtype="float32"))
    d = None
    ds = gdal.Open(str(p))
    assert S.read_window(ds, 0, 0, 2, (0, 1, 2))[:, 0, 0].tolist() == [1, 2, 3]
    assert S.read_window(ds, 0, 0, 2, (2, 1, 0))[:, 0, 0].tolist() == [3, 2, 1]
