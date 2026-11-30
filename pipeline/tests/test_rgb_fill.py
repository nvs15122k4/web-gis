import numpy as np

from rgb_fill import fill_by_rank


def _scenes():
    bands = np.zeros((3, 3, 2, 2), dtype="float32")
    for t, v in enumerate((0.1, 0.2, 0.3)):
        bands[:, t] = v
    clear = np.ones((3, 2, 2), dtype=bool)
    return bands, clear, ["a", "b", "c"]


def test_cleanest_scene_is_base():
    bands, clear, dates = _scenes()
    clear[0, 0, 0] = False          # cảnh a bị che 1 pixel; b, c sạch hoàn toàn
    clear[1, :, :] = True
    out, used = fill_by_rank(bands, clear, dates)
    assert used[0] == "b"           # cảnh đầu tiên sạch nhất (stable: b trước c)
    assert np.allclose(out[:, 0, 1], 0.2) and np.allclose(out[:, 1, 1], 0.2)


def test_masked_pixel_filled_from_next_scene_not_blended():
    bands, clear, dates = _scenes()
    clear[1, 0, 0] = False          # b bị che 1 pixel -> điền từ a (ít che hơn c? cả hai sạch: a sạch trước)
    out, used = fill_by_rank(bands, clear, dates)
    assert out[0, 0, 0] == np.float32(0.1)
    assert set(np.unique(out[:, :, :])) <= {np.float32(0.1), np.float32(0.2), np.float32(0.3)}


def test_pixel_clear_in_no_scene_is_nan():
    bands, clear, dates = _scenes()
    clear[:, 1, 1] = False
    out, _ = fill_by_rank(bands, clear, dates)
    assert np.isnan(out[:, 1, 1]).all() and not np.isnan(out[:, 0, 0]).any()
