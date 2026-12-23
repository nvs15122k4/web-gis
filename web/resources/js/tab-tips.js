export const TIPS_KEY = 'webgis_tab_tips';

/** Mỗi mục bên trái một câu, hiện lần lượt theo thứ tự này. */
export const TIPS = [
    ['overview', 'Số liệu chung: bao nhiêu phần bờ đang lùi, đang bồi.'],
    ['layers', 'Bật tắt lớp bản đồ, chọn năm và so sánh hai năm.'],
    ['hotspots', 'Các đoạn bờ lùi mạnh. Bấm một đoạn để phóng tới.'],
    ['share', 'Sao chép liên kết khung nhìn và tải dữ liệu.'],
];

/** Popup nhỏ dưới từng tab: bấm "Đã hiểu" thì sang tab kế; nhớ số mục đã xem nên tải lại trang không hiện lại từ đầu. */
export function initTabTips(root = document) {
    const box = root.querySelector('#tab-tip');
    if (!box) return null;
    const text = box.querySelector('#tab-tip-text');
    let done = 0;
    try {
        done = Number(localStorage.getItem(TIPS_KEY)) || 0;
    } catch {
        /* storage bị chặn: coi như chưa xem */
    }
    let tab = null;

    const place = () => {
        const rail = tab?.closest('.rail');
        if (!rail?.offsetWidth) return;
        const x = tab.offsetLeft - rail.scrollLeft;
        const left = Math.max(8, Math.min(x, rail.offsetWidth - box.offsetWidth - 8));
        box.style.left = `${left}px`;
        box.style.setProperty('--tip-arrow', `${x - left + tab.offsetWidth / 2}px`);
    };
    const show = () => {
        tab?.classList.remove('has-tip');
        const tip = TIPS[done];
        box.hidden = !tip;
        if (!tip) return;
        tab = root.querySelector(`#tab-${tip[0]}`);
        tab?.classList.add('has-tip');
        text.textContent = tip[1];
        place();
    };

    box.querySelector('#tab-tip-close').addEventListener('click', () => {
        done += 1;
        try {
            localStorage.setItem(TIPS_KEY, String(done));
        } catch {
            /* bỏ qua */
        }
        show();
        if (box.hidden) tab?.focus({ preventScroll: true });
    });
    show();
    // Bảng điều khiển trên điện thoại lúc đầu đang đóng: đặt lại vị trí khi nó mở ra hoặc đổi cỡ.
    const rail = root.querySelector('.rail');
    if (rail && 'ResizeObserver' in window) new ResizeObserver(place).observe(rail);
    return box;
}
