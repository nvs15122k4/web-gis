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
