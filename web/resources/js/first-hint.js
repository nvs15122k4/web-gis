export const HINT_KEY = 'webgis_hint_seen';

/** Gợi ý lần đầu: hiện một lần, bấm "Đã hiểu" thì nhớ trong localStorage (không có storage thì hiện mỗi lần).
 *  `onDone` chạy khi gợi ý đã đóng (hoặc đã xem từ trước). */
export function initFirstHint(root = document, onDone = () => {}) {
    const box = root.getElementById ? root.getElementById('first-hint') : root.querySelector('#first-hint');
    if (!box) return null;
    let seen = false;
    try {
        seen = localStorage.getItem(HINT_KEY) === '1';
    } catch {
        /* storage bị chặn: coi như chưa xem */
    }
    if (seen) {
        onDone();
        return box;
    }
    box.hidden = false;
    box.querySelector('#first-hint-close')?.addEventListener('click', () => {
        box.hidden = true;
        try {
            localStorage.setItem(HINT_KEY, '1');
        } catch {
            /* bỏ qua */
        }
        onDone();
    });
    return box;
}
