/**
 * Ảnh vệ tinh theo năm trong thẻ "Chi tiết transect": ảnh Sentinel-2 cắt quanh transect (pipeline/s10_chips.py),
 * màu thật (mặc định) tại public/img/transect/<năm>/<mã>.jpg, màu giả tại public/img/transect/falsecolor/<năm>/<mã>.jpg. Năm lấy theo năm người dùng vừa bật ở thanh thời gian,
 * hoặc chọn trực tiếp trong hàng nút năm của thẻ; năm chưa có dữ liệu thì không có ảnh.
 */
export const IMAGERY_BASE = '/img/transect';

export const MODES = {
    true: { dir: '', caption: 'màu thật (đỏ–lục–lam)', legend: [['#2f5a6b', 'Nước'], ['#4f8a3a', 'Thực vật'], ['#b8a083', 'Đất trống'], ['#ff5224', 'Transect']] },
    false: { dir: 'falsecolor/', caption: 'màu giả (SWIR–NIR–xanh lục)', legend: [['#0a0a8c', 'Nước'], ['#7fc241', 'Thực vật'], ['#e060c8', 'Đất trống'], ['#ff5224', 'Transect']] },
};

export const chipUrl = (year, code, mode = 'true') => `${IMAGERY_BASE}/${MODES[mode]?.dir ?? ''}${year}/${encodeURIComponent(code)}.jpg`;

/** Năm hiển thị mặc định: năm mới nhất đang bật (nếu có ảnh), không thì năm mới nhất có ảnh. */
export function defaultYear(available, checked = []) {
    const have = new Set(available);
    const on = checked.filter((y) => have.has(y));
    const pool = on.length ? on : [...have];
    return pool.length ? Math.max(...pool) : null;
}

let code = null;
let year = null;
let mode = 'true';

const els = () => ({
    select: document.getElementById('imagery-year'),  // nhóm nút năm
    img: document.getElementById('imagery-img'),
    empty: document.getElementById('imagery-empty'),
    cap: document.getElementById('imagery-caption'),
    modes: document.getElementById('imagery-mode'),
    legend: document.getElementById('imagery-legend'),
});

function render() {
    const { select, img, empty, cap, modes, legend } = els();
    if (!select || !img) return;
    modes?.querySelectorAll('button').forEach((b) => b.setAttribute('aria-pressed', String(b.value === mode)));
    if (legend) {
        legend.setAttribute('aria-label', `Chú giải ${MODES[mode].caption}`);
        legend.innerHTML = MODES[mode].legend.map(([c, t]) => `<li><i style="background:${c}"></i>${t}</li>`).join('');
    }
    const ok = code !== null && year !== null;
    img.hidden = !ok;
    if (empty) empty.hidden = ok;
    if (!ok) return;
    select.querySelectorAll('button').forEach((b) => b.setAttribute('aria-pressed', String(b.value === String(year))));
    img.alt = `Ảnh vệ tinh Sentinel-2 ${MODES[mode].caption} năm ${year} quanh transect ${code}`;
    img.onerror = () => { img.hidden = true; if (empty) empty.hidden = false; };
    img.onload = () => { img.hidden = false; if (empty) empty.hidden = true; };
    img.src = chipUrl(year, code, mode);
    const source = mode === 'true' ? 'ảnh ít mây nhất' : 'ảnh ghép trung vị';
    if (cap) cap.textContent = `Sentinel-2 mùa khô ${year} (${source}), ${MODES[mode].caption}; đường cam là transect ${code}.`;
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
    els().modes?.addEventListener('click', (e) => {
        const b = e.target.closest?.('button[value]');
        if (b && MODES[b.value]) { mode = b.value; render(); }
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
