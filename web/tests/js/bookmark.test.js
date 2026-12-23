import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { initBookmark } from '../../resources/js/bookmark.js';

const flush = () => new Promise((r) => setTimeout(r, 0));
const reply = (body) => ({ ok: true, json: async () => body });
const show = (code) => document.dispatchEvent(new CustomEvent('transect:shown', { detail: { code } }));

describe('nút ★ yêu thích', () => {
    let btn;
    beforeEach(() => {
        document.body.innerHTML = '<button id="bookmark-toggle"></button>';
        btn = document.getElementById('bookmark-toggle');
    });
    afterEach(() => { document.body.innerHTML = ''; vi.unstubAllGlobals(); vi.useRealTimers(); });

    it('khách (codes = null): không tô sao, bấm thì nhắc đăng nhập và không gửi yêu cầu ghi', async () => {
        const fetch = vi.fn().mockResolvedValue(reply({ codes: null, token: null }));
        vi.stubGlobal('fetch', fetch);
        initBookmark();
        await flush();
        show('T01');
        expect(btn.getAttribute('aria-pressed')).toBe('false');
        vi.useFakeTimers(); // không để hẹn giờ chuyển trang chạy trong jsdom
        btn.click();
        expect(document.querySelector('.toast').textContent).toContain('Đăng nhập');
        expect(fetch).toHaveBeenCalledTimes(1);
    });

    it('đã đăng nhập: tô sao mã đã lưu, bấm thì xoá kèm CSRF token', async () => {
        const fetch = vi.fn().mockResolvedValueOnce(reply({ codes: ['T01'], token: 'tok' })).mockResolvedValue(reply({ saved: false }));
        vi.stubGlobal('fetch', fetch);
        initBookmark();
        await flush();
        show('T01');
        expect(btn.getAttribute('aria-pressed')).toBe('true');
        btn.click();
        await flush();
        const [url, opts] = fetch.mock.calls[1];
        expect(url).toBe('/yeu-thich/ma/T01');
        expect(opts).toMatchObject({ method: 'DELETE', headers: { 'X-CSRF-TOKEN': 'tok' } });
        expect(btn.getAttribute('aria-pressed')).toBe('false');
    });
});
