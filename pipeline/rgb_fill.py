"""Ghép ảnh màu thật từ nhiều cảnh mà không trộn: cảnh ít bị che nhất làm nền, chỗ bị che điền dần từ cảnh kế tiếp."""
import numpy as np


def fill_by_rank(bands, clear, dates):
    """bands: (băng, t, y, x); clear: (t, y, x) bool (True = pixel dùng được); dates: nhãn của t cảnh.

    Không lấy trung vị: trung vị trộn các cảnh lệch nhau dưới 1 pixel nên mép nhòe, và số cảnh hợp lệ đổi theo từng mảng
    đa giác (vùng chồng quỹ đạo, vùng mây) nên màu nước vỡ thành mảng vuông.
    Trả (ảnh băng×y×x float32, ngày các cảnh đã dùng theo thứ tự ưu tiên); pixel không cảnh nào dùng được là NaN.
    """
    order = np.argsort((~clear).mean(axis=(1, 2)), kind="stable")
    out = np.full((bands.shape[0],) + clear.shape[1:], np.nan, dtype="float32")
    done = np.zeros(clear.shape[1:], dtype=bool)
    used = []
    for t in order:
        take = clear[t] & ~done
        if not take.any():
            continue
        out[:, take] = bands[:, t][:, take]
        done |= take
        used.append(dates[t])
        if done.all():
            break
    return out, used
