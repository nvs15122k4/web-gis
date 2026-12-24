import { readFileSync } from 'node:fs';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { IMPORT_LAYERS, IMPORTED_EVENT, MAX_TOTAL_BYTES, initImport } from '../../resources/js/import-data';

const KEYS = IMPORT_LAYERS.map((l) => l.key);
const DOM = `
<form id="import-form"><fieldset id="import-fields">
${KEYS.map((k) => `<input type="file" id="import-${k}" name="${k}"><p id="import-${k}-error" hidden></p>`).join('')}
</fieldset>
<p id="import-error" role="alert"></p>
<div id="import-status" role="status"><p id="import-status-text"></p><dl id="import-counts"></dl></div>
<button type="submit" id="import-check">Kiểm tra</button>
<button type="button" id="import-run" disabled>Nhập</button>
<button type="reset" id="import-clear">Bỏ chọn file</button></form>`;

const $ = (id) => document.getElementById(id);
const text = (id) => $(id).textContent;
const flush = () => new Promise((r) => setTimeout(r, 0));
const reply = (status, body) => ({ ok: status >= 200 && status < 300, status, json: async () => body });
const counts = (over = {}) => ({ baseline: 0, shorelines: 0, transects: 0, hotspots: 0, reference: 0, ...over });

/** jsdom không cho gán files từ mã: thay files và value bằng bản giả có cùng hành vi (value = '' là bỏ chọn). */
const pick = (key, name = `${key}.geojson`, size = null) => {
    const el = $(`import-${key}`);
    const file = new File(['{}'], name);
    if (size !== null) Object.defineProperty(file, 'size', { value: size });
    let files = [file];
    Object.defineProperty(el, 'files', { configurable: true, get: () => files });
    Object.defineProperty(el, 'value', { configurable: true, get: () => files[0]?.name ?? '', set: () => { files = []; } });
    el.dispatchEvent(new Event('change'));
    return file;
};
const check = async () => { $('import-check').click(); await flush(); };
const run = async () => { $('import-run').click(); await flush(); };

describe('nhập dữ liệu GeoJSON', () => {
    let confirm;
    beforeEach(() => {
        document.body.innerHTML = DOM;
        document.cookie = 'XSRF-TOKEN=abc%3D%3D; path=/';
        confirm = vi.spyOn(window, 'confirm').mockReturnValue(true);
        globalThis.fetch = vi.fn();
        initImport();
    });
    afterEach(() => {
        delete globalThis.fetch;
        document.cookie = 'XSRF-TOKEN=; path=/; expires=Thu, 01 Jan 1970 00:00:00 GMT';
    });

    it('trang không có form nhập thì bỏ qua', () => {
        document.body.innerHTML = '';
        expect(() => initImport()).not.toThrow();
    });

    it('trang quản trị có đủ phần tử mà module cần', () => {
        const blade = readFileSync('resources/views/admin/index.blade.php', 'utf8');
        for (const id of ['import-form', 'import-fields', 'import-check', 'import-run', 'import-clear', 'import-status-text', 'import-counts', 'import-error']) expect(blade).toContain(`id="${id}"`);
        for (const k of KEYS) expect(blade).toContain(`['${k}', `);
    });

    it('chưa chọn file: báo lỗi, không gửi yêu cầu', async () => {
        await check();
        expect(text('import-error')).toBe('Chọn ít nhất một file GeoJSON.');
        expect(fetch).not.toHaveBeenCalled();
        expect($('import-run').disabled).toBe(true);
    });

    it('tổng dung lượng đúng 4 MB thì gửi, hơn 1 byte thì chặn', async () => {
        fetch.mockResolvedValue(reply(200, { dry_run: true, counts: counts() }));
        pick('shorelines', 's.json', MAX_TOTAL_BYTES - 10);
        pick('transects', 't.json', 11);
        await check();
        expect(fetch).not.toHaveBeenCalled();
        expect(text('import-error')).toContain('vượt giới hạn 4 MB');
        pick('transects', 't.json', 10);
        expect(text('import-error')).toBe('');
        await check();
        expect(fetch).toHaveBeenCalledTimes(1);
    });

    it('Kiểm tra gửi FormData dry_run=1 kèm CSRF, không đặt Content-Type, rồi mới mở nút Nhập', async () => {
        fetch.mockResolvedValue(reply(200, { dry_run: true, counts: counts({ transects: 270 }) }));
        const file = pick('transects');
        await check();

        const [url, opts] = fetch.mock.calls[0];
        expect(url).toBe('/api/admin/import');
        expect(opts.method).toBe('POST');
        expect(opts.credentials).toBe('same-origin');
        expect(opts.headers['X-XSRF-TOKEN']).toBe('abc==');
        expect(Object.keys(opts.headers).map((h) => h.toLowerCase())).not.toContain('content-type');
        expect(opts.body).toBeInstanceOf(FormData);
        expect([...opts.body.keys()]).toEqual(['transects', 'dry_run']);
        expect(opts.body.get('transects').name).toBe(file.name);
        expect(opts.body.get('dry_run')).toBe('1');
        expect(text('import-status-text')).toContain('chưa ghi gì');
        expect(text('import-counts')).toBe('Transect270'); // chỉ liệt kê lớp đã chọn
        expect($('import-run').disabled).toBe(false);
    });

    it('đổi file hoặc bỏ chọn sau khi kiểm tra thì khoá lại nút Nhập', async () => {
        fetch.mockResolvedValue(reply(200, { counts: counts({ transects: 1 }) }));
        pick('transects');
        await check();
        pick('baseline');
        expect($('import-run').disabled).toBe(true);
        expect(text('import-counts')).toBe('');

        await check();
        expect($('import-run').disabled).toBe(false);
        $('import-clear').click();
        expect($('import-run').disabled).toBe(true);
    });

    it('Nhập gửi dry_run=0 không hỏi lại khi chỉ có lớp cập nhật theo khoá; xong thì báo cache, bỏ chọn file, phát sự kiện', async () => {
        fetch.mockResolvedValue(reply(200, { counts: counts({ shorelines: 9 }) }));
        const imported = vi.fn();
        document.addEventListener(IMPORTED_EVENT, imported, { once: true });
        pick('shorelines');
        await check();
        expect(imported).not.toHaveBeenCalled();
        await run();

        expect(confirm).not.toHaveBeenCalled();
        expect(fetch.mock.calls[1][1].body.get('dry_run')).toBe('0');
        expect(text('import-status-text')).toContain('vài phút');
        expect(text('import-counts')).toBe('Đường bờ9');
        expect(imported).toHaveBeenCalledTimes(1);
        expect($('import-shorelines').files).toHaveLength(0);
        expect($('import-run').disabled).toBe(true);
    });

    it('có hotspot hoặc tham chiếu: hỏi xác nhận nêu tên lớp; từ chối thì không gửi', async () => {
        fetch.mockResolvedValue(reply(200, { counts: counts({ hotspots: 1, reference: 2 }) }));
        pick('hotspots');
        pick('reference');
        pick('transects');
        await check();
        confirm.mockReturnValue(false);
        await run();
        expect(confirm.mock.calls[0][0]).toContain('Hotspot và Sạt lở tham chiếu');
        expect(confirm.mock.calls[0][0]).not.toContain('Transect');
        expect(fetch).toHaveBeenCalledTimes(1);
        expect($('import-run').disabled).toBe(false);

        confirm.mockReturnValue(true);
        await run();
        expect(fetch).toHaveBeenCalledTimes(2);
    });

    it('đang gửi thì khoá mọi nút và ô file, bấm thêm không gửi lần hai', async () => {
        let done;
        fetch.mockReturnValue(new Promise((r) => { done = r; }));
        pick('transects');
        await check();
        expect(text('import-status-text')).toBe('Đang kiểm tra file…');
        for (const id of ['import-check', 'import-run', 'import-clear', 'import-fields']) expect($(id).disabled).toBe(true);
        $('import-form').dispatchEvent(new Event('submit', { cancelable: true }));
        expect(fetch).toHaveBeenCalledTimes(1);

        done(reply(200, { counts: counts() }));
        await flush();
        for (const id of ['import-check', 'import-run', 'import-clear', 'import-fields']) expect($(id).disabled).toBe(false);
    });

    it('422: lỗi nằm dưới đúng file, là chữ thuần, không dựng HTML từ nội dung file', async () => {
        const evil = 'Mã "<img src=x onerror=alert(1)>" không hợp lệ';
        fetch.mockResolvedValue(reply(422, { message: 'File không hợp lệ.', errors: { transects: [evil, 'Dòng 2'], files: ['Thiếu baseline <b>x</b>'] } }));
        pick('transects');
        await check();
        expect($('import-transects-error').hidden).toBe(false);
        expect(text('import-transects-error')).toBe(`${evil}\nDòng 2`);
        expect($('import-transects').getAttribute('aria-invalid')).toBe('true');
        expect($('import-baseline-error').hidden).toBe(true);
        expect(text('import-error')).toBe('File không hợp lệ.\nThiếu baseline <b>x</b>\nFile có lỗi: Transect.');
        expect(document.querySelector('img, b')).toBeNull();
        expect($('import-run').disabled).toBe(true);

        pick('transects');
        expect($('import-transects-error').hidden).toBe(true);
        expect($('import-transects').hasAttribute('aria-invalid')).toBe(false);
    });

    it.each([
        [401, { message: 'Unauthenticated.' }, 'Không đủ quyền'],
        [403, {}, 'Không đủ quyền'],
        [413, { message: 'Quá 4 MB.' }, 'Quá 4 MB.'],
        [419, { message: 'CSRF token mismatch.' }, 'hết hạn'],
        [500, { message: 'Đã rollback.' }, 'Đã rollback.'],
        [500, {}, 'Nhập dữ liệu thất bại.'],
        [200, {}, 'không đúng định dạng'],
    ])('HTTP %i %j báo "%s"', async (status, body, expected) => {
        fetch.mockResolvedValue(reply(status, body));
        pick('baseline');
        await check();
        expect(text('import-error')).toContain(expected);
        expect(text('import-status-text')).toBe('');
        expect($('import-run').disabled).toBe(true);
    });

    it('413 của Vercel không phải JSON vẫn có câu báo lỗi', async () => {
        fetch.mockResolvedValue({ ok: false, status: 413, json: async () => { throw new SyntaxError('x'); } });
        pick('baseline');
        await check();
        expect(text('import-error')).toContain('vượt quá 4 MB');
    });

    it('file transect thiếu năm: nêu số khoảng cách sẽ xoá và hỏi xác nhận trước khi nhập', async () => {
        fetch.mockResolvedValue(reply(200, { counts: counts({ transects: 1 }), distances_removed: 8 }));
        pick('transects');
        await check();
        expect(text('import-status-text')).toContain('XOÁ 8 khoảng cách cũ');
        confirm.mockReturnValue(false);
        await run();
        expect(confirm.mock.calls[0][0]).toContain('8 khoảng cách cũ');
        expect(fetch).toHaveBeenCalledTimes(1);
    });

    it('máy chủ lỗi 5xx khi đang ghi: không khẳng định là chưa ghi gì', async () => {
        fetch.mockResolvedValueOnce(reply(200, { counts: counts() })).mockResolvedValueOnce(reply(500, { message: 'không có thay đổi nào được ghi.' }));
        pick('baseline');
        await check();
        await run();
        expect(text('import-error')).toContain('chưa rõ dữ liệu đã ghi hay chưa');
        expect(text('import-error')).not.toContain('không có thay đổi');
    });

    it('mất mạng khi đang ghi: nói rõ chưa biết kết quả, giữ file và bắt kiểm tra lại', async () => {
        fetch.mockResolvedValueOnce(reply(200, { counts: counts() })).mockRejectedValueOnce(new TypeError('Failed to fetch'));
        pick('baseline');
        await check();
        await run();
        expect(text('import-error')).toContain('chưa rõ dữ liệu đã ghi hay chưa');
        expect($('import-baseline').files).toHaveLength(1);
        expect($('import-run').disabled).toBe(true);
        expect($('import-check').disabled).toBe(false);
    });
});
