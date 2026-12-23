import { showToast } from './toast.js';

/** Nút ★ trong panel transect: lưu / bỏ lưu yêu thích của tài khoản đang đăng nhập (khách thì dẫn tới đăng nhập). */
export function initBookmark() {
    const flash = document.getElementById('flash-status');
    if (flash) showToast(flash.dataset.text, { kind: 'ok' });
    const btn = document.getElementById('bookmark-toggle');
    if (!btn) return;
    let code = null;
    let codes = null; // null = chưa đăng nhập
    let token = '';

    const paint = () => {
        const on = Boolean(code && codes?.has(code));
        btn.setAttribute('aria-pressed', String(on));
        btn.classList.toggle('is-on', on);
        const label = on ? 'Bỏ khỏi yêu thích' : 'Lưu vào yêu thích';
        btn.setAttribute('aria-label', label);
        btn.title = label;
    };

    fetch('/yeu-thich/ma', { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
        .then((r) => (r.ok ? r.json() : null))
        .then((d) => {
            if (d?.codes) {
                codes = new Set(d.codes);
                token = d.token;
                paint();
            }
        })
        .catch(() => {});

    document.addEventListener('transect:shown', (e) => {
        code = e.detail.code;
        paint();
    });

    btn.addEventListener('click', async () => {
        if (!code) return;
        if (!codes) {
            showToast('Đăng nhập để lưu yêu thích.', { kind: 'ok' });
            setTimeout(() => (location.href = '/dang-nhap'), 900);
            return;
        }
        const on = codes.has(code);
        const headers = { Accept: 'application/json', 'X-CSRF-TOKEN': token, 'Content-Type': 'application/json' };
        try {
            const r = on
                ? await fetch(`/yeu-thich/ma/${encodeURIComponent(code)}`, { method: 'DELETE', headers, credentials: 'same-origin' })
                : await fetch('/yeu-thich', { method: 'POST', headers, credentials: 'same-origin', body: JSON.stringify({ transect_code: code }) });
            if (!r.ok) throw new Error(String(r.status));
            on ? codes.delete(code) : codes.add(code);
            paint();
            showToast(on ? `Đã bỏ ${code} khỏi yêu thích.` : `Đã lưu ${code} vào yêu thích.`, { kind: 'ok' });
        } catch {
            showToast('Chưa lưu được. Tải lại trang rồi thử lại.', { kind: 'error' });
        }
    });
}
