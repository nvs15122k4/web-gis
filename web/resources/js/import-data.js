import { sessionHeaders } from './csrf';

/** Năm lớp nhập được, đúng tên trường của POST /api/admin/import. replaces: nhập là thay toàn bộ lớp. */
export const IMPORT_LAYERS = [
    { key: 'baseline', label: 'Baseline' },
    { key: 'shorelines', label: 'Đường bờ' },
    { key: 'transects', label: 'Transect' },
    { key: 'hotspots', label: 'Hotspot', replaces: true },
    { key: 'reference', label: 'Sạt lở tham chiếu', replaces: true },
];

/** Tổng dung lượng một lần gửi (khớp giới hạn của máy chủ). */
export const MAX_TOTAL_BYTES = 4 * 1024 * 1024;

/** Sự kiện phát trên document sau khi ghi xong, để bản đồ và bảng thuộc tính của trang quản trị tải lại. */
export const IMPORTED_EVENT = 'data:imported';

const TOO_LARGE = 'Các file vượt quá 4 MB. Hãy nhập từng phần, mỗi lần một vài file.';
const UNKNOWN_RESULT = 'chưa rõ dữ liệu đã ghi hay chưa. Xem mục "Dữ liệu trong hệ thống" rồi kiểm tra lại.';
const megabytes = (bytes) => (bytes / 1024 / 1024).toFixed(2).replace('.', ',');

/** Câu báo lỗi chung theo mã HTTP; 413 của Vercel không phải JSON nên không trông vào body. */
function failureText(status, body) {
    if (status === 401 || status === 403) return 'Không đủ quyền nhập dữ liệu (cần tài khoản admin). Hãy đăng nhập lại.';
    if (status === 419) return 'Phiên làm việc đã hết hạn. Hãy tải lại trang rồi thử lại.';
    if (status === 413) return body.message || TOO_LARGE;
    return body.message || 'Nhập dữ liệu thất bại.';
}

/**
 * Nhập GeoJSON theo hai bước: "Kiểm tra" (dry_run=1) rồi mới mở nút "Nhập" (dry_run=0).
 * Mọi chữ từ máy chủ có thể chứa nội dung file nên chỉ ghi bằng textContent.
 */
export function initImport() {
    const form = document.getElementById('import-form');
    if (!form) return;
    const fields = document.getElementById('import-fields');
    const checkBtn = document.getElementById('import-check');
    const runBtn = document.getElementById('import-run');
    const clearBtn = document.getElementById('import-clear');
    const statusText = document.getElementById('import-status-text');
    const counts = document.getElementById('import-counts');
    const alertBox = document.getElementById('import-error');
    const inputOf = (key) => document.getElementById(`import-${key}`);
    const errorOf = (key) => document.getElementById(`import-${key}-error`);
    let checked = false; // các file đang chọn đã qua bước kiểm tra
    let busy = false;
    let removed = 0; // số khoảng cách cũ sẽ bị xoá, theo lần kiểm tra gần nhất

    const selected = () => IMPORT_LAYERS
        .map((layer) => ({ ...layer, file: inputOf(layer.key).files[0] }))
        .filter((layer) => layer.file);

    const paintButtons = () => {
        fields.disabled = busy;
        checkBtn.disabled = busy;
        clearBtn.disabled = busy;
        runBtn.disabled = busy || !checked;
    };

    const setFieldError = (key, text) => {
        errorOf(key).textContent = text;
        errorOf(key).hidden = !text;
        if (text) inputOf(key).setAttribute('aria-invalid', 'true');
        else inputOf(key).removeAttribute('aria-invalid');
    };

    const clearMessages = () => {
        statusText.textContent = '';
        statusText.className = '';
        counts.replaceChildren();
        alertBox.textContent = '';
        IMPORT_LAYERS.forEach(({ key }) => setFieldError(key, ''));
    };

    /** Kết quả kiểm tra chỉ đúng cho lần chọn file đó: đổi hay bỏ file nào cũng phải kiểm tra lại. */
    const invalidate = () => {
        checked = false;
        clearMessages();
        paintButtons();
    };

    const showCounts = (layers, values) => counts.replaceChildren(...layers.flatMap(({ key, label }) => {
        const dt = document.createElement('dt');
        const dd = document.createElement('dd');
        dt.textContent = label;
        dd.textContent = String(values[key] ?? 0);
        return [dt, dd];
    }));

    /** Lỗi của từng file nằm dưới ô chọn file đó; phần còn lại (files, khoá lạ) gộp vào ô cảnh báo chung. */
    const showErrors = (summary, errors = {}) => {
        const general = [summary];
        const named = [];
        for (const [key, list] of Object.entries(errors ?? {})) {
            const text = [list].flat().join('\n');
            const layer = IMPORT_LAYERS.find((l) => l.key === key);
            if (layer) {
                setFieldError(key, text);
                named.push(layer.label);
            } else if (text !== summary) general.push(text);
        }
        if (named.length) general.push(`File có lỗi: ${named.join(', ')}.`);
        alertBox.textContent = general.join('\n');
    };

    const send = async (dryRun) => {
        if (busy) return;
        const layers = selected();
        clearMessages();
        if (!layers.length) {
            checked = false;
            paintButtons();
            showErrors('Chọn ít nhất một file GeoJSON.');
            return;
        }
        const total = layers.reduce((sum, { file }) => sum + file.size, 0);
        if (total > MAX_TOTAL_BYTES) {
            checked = false;
            paintButtons();
            showErrors(`Tổng dung lượng ${megabytes(total)} MB vượt giới hạn 4 MB. Hãy nhập từng phần, mỗi lần một vài file.`);
            return;
        }

        const data = new FormData();
        layers.forEach(({ key, file }) => data.append(key, file, file.name));
        data.append('dry_run', dryRun ? '1' : '0');

        const trigger = dryRun ? checkBtn : runBtn;
        busy = true;
        checked = false;
        paintButtons();
        statusText.textContent = dryRun ? 'Đang kiểm tra file…' : 'Đang nhập dữ liệu, đừng đóng trang…';

        let ok = false;
        try {
            // Không đặt Content-Type: trình duyệt tự ghi multipart/form-data kèm boundary.
            const res = await fetch('/api/admin/import', { method: 'POST', credentials: 'same-origin', headers: sessionHeaders(), body: data });
            const body = (await res.json().catch(() => null)) ?? {};
            clearMessages();
            if (res.ok && body.counts) {
                ok = true;
                removed = Number(body.distances_removed) || 0;
                statusText.className = 'msg-ok';
                statusText.textContent = dryRun
                    ? `Kiểm tra đạt, chưa ghi gì.${removed ? ` Sẽ XOÁ ${removed} khoảng cách cũ vì file transect không có số liệu của các năm đó.` : ''} Số đối tượng sẽ nhập:`
                    : 'Đã nhập xong. Bản đồ công khai có thể mất vài phút mới hiện dữ liệu mới (bộ nhớ đệm CDN). Số đối tượng đã nhập:';
                showCounts(layers, body.counts);
            } else if (res.ok) {
                showErrors('Máy chủ trả lời không đúng định dạng. Hãy thử lại.');
            } else if (!dryRun && res.status >= 500) {
                // Máy chủ có thể lỗi hoặc hết giờ sau khi CSDL đã nhận lệnh ghi.
                showErrors(`Máy chủ gặp lỗi khi đang nhập nên ${UNKNOWN_RESULT}`);
            } else {
                showErrors(failureText(res.status, body), res.status === 422 ? body.errors : {});
            }
        } catch {
            clearMessages();
            showErrors(dryRun
                ? 'Không gửi được file. Kiểm tra kết nối mạng; nếu vừa sửa file trên máy thì chọn lại file.'
                : `Mất kết nối khi đang nhập nên ${UNKNOWN_RESULT}`);
        }

        busy = false;
        checked = ok && dryRun;
        if (ok && !dryRun) IMPORT_LAYERS.forEach(({ key }) => { inputOf(key).value = ''; });
        paintButtons();
        // Khoá nút lúc gửi làm mất tiêu điểm bàn phím: trả về nút vừa bấm, hoặc "Kiểm tra" khi "Nhập" đã khoá lại.
        if (document.activeElement === document.body) (trigger.disabled ? checkBtn : trigger).focus({ preventScroll: true });
        if (ok && !dryRun) document.dispatchEvent(new CustomEvent(IMPORTED_EVENT));
    };

    IMPORT_LAYERS.forEach(({ key }) => inputOf(key).addEventListener('change', invalidate));
    form.addEventListener('reset', invalidate);
    form.addEventListener('submit', (e) => {
        e.preventDefault();
        send(true);
    });
    runBtn.addEventListener('click', () => {
        if (busy || !checked) return;
        const replaced = selected().filter((l) => l.replaces).map((l) => l.label);
        const warnings = [];
        if (replaced.length) warnings.push(`Toàn bộ dữ liệu hiện có của lớp ${replaced.join(' và ')} sẽ bị xoá và thay bằng file mới.`);
        if (removed) warnings.push(`${removed} khoảng cách cũ của các transect trong file sẽ bị xoá vì file không có số liệu của các năm đó.`);
        if (warnings.length && !window.confirm(`${warnings.join('\n')} Tiếp tục nhập?`)) return;
        send(false);
    });
    paintButtons();
}
