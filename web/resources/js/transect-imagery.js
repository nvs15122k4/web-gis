/**
 * Ảnh vệ tinh theo năm trong thẻ "Chi tiết transect": ảnh màu giả Sentinel-2 cắt quanh transect
 * (pipeline/s10_chips.py → public/img/transect/<năm>/<mã>.jpg). Năm lấy theo năm người dùng vừa bật ở thanh thời gian,
 * hoặc chọn trực tiếp trong hàng nút năm của thẻ; năm chưa có dữ liệu thì không có ảnh.
 */
export const IMAGERY_BASE = '/img/transect';

export const chipUrl = (year, code) => `${IMAGERY_BASE}/${year}/${encodeURIComponent(code)}.jpg`;

/** Năm hiển thị mặc định: năm mới nhất đang bật (nếu có ảnh), không thì năm mới nhất có ảnh. */
export function defaultYear(available, checked = []) {
    const have = new Set(available);
    const on = checked.filter((y) => have.has(y));
    const pool = on.length ? on : [...have];
    return pool.length ? Math.max(...pool) : null;
}

let code = null;
let year = null;

const els = () => ({
    select: document.getElementById('imagery-year'),  // nhóm nút năm
    img: document.getElementById('imagery-img'),
    empty: document.getElementById('imagery-empty'),
    cap: document.getElementById('imagery-caption'),
});

function render() {
    const { select, img, empty, cap } = els();
    if (!select || !img) return;
    const ok = code !== null && year !== null;
    img.hidden = !ok;
    if (empty) empty.hidden = ok;
    if (!ok) return;
    select.querySelectorAll('button').forEach((b) => b.setAttribute('aria-pressed', String(b.value === String(year))));
    img.alt = `Ảnh vệ tinh Sentinel-2 năm ${year} quanh transect ${code}`;
    img.onerror = () => { img.hidden = true; if (empty) empty.hidden = false; };
    img.onload = () => { img.hidden = false; if (empty) empty.hidden = true; };
    img.src = chipUrl(year, code);
    if (cap) cap.textContent = `Sentinel-2 mùa khô ${year}, màu giả (SWIR–NIR–xanh lục); đường cam là transect ${code}.`;
}

/** Gắn ô chọn năm và theo dõi hộp kiểm năm ở thanh bên. Gọi một lần khi khởi tạo thẻ. */
export function initTransectImagery() {
    const { select } = els();
    const years = window.WEBGIS?.years;
    if (!select || !years?.available?.length) return null;
    select.innerHTML = years.available.map((y) => `<button type="button" class="year-pill" value="${y}" aria-pressed="false">${y}</button>`).join('');
    const checkedYears = () => years.available.filter((y) => document.getElementById(`year-${y}`)?.checked);
    year = defaultYear(years.available, checkedYears());
    render();
    select.addEventListener('click', (e) => {
        const b = e.target.closest?.('button[value]');
        if (b) { year = Number(b.value); render(); }
    });
    document.getElementById('year-list')?.addEventListener('change', (e) => {
        const m = /^year-(\d{4})$/.exec(e.target?.id ?? '');
        if (m && e.target.checked && years.available.includes(Number(m[1]))) { year = Number(m[1]); render(); }
    });
    return { checkedYears };
}

/** Đổi transect đang xem (mã dạng T0001) và vẽ lại ảnh của năm hiện chọn. */
export function setTransectImagery(transectCode) {
    code = transectCode || null;
    render();
}
