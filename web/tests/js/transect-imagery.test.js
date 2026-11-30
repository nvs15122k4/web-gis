import { beforeEach, describe, expect, it } from 'vitest';
import { chipUrl, defaultYear, initTransectImagery, setTransectImagery } from '../../resources/js/transect-imagery';

const markup = (years) => `
<div id="imagery-mode"><button value="true"></button><button value="false"></button></div><div id="imagery-year"></div><ul id="imagery-legend"></ul>
<img id="imagery-img" hidden alt=""><p id="imagery-empty"></p><p id="imagery-caption"></p>
<div id="year-list">${years.map((y) => `<input type="checkbox" id="year-${y}">`).join('')}</div>`;

describe('chipUrl / defaultYear', () => {
    it('ghép đường dẫn ảnh theo năm và mã transect', () => {
        expect(chipUrl(2021, 'T0042')).toBe('/img/transect/2021/T0042.jpg');
        expect(chipUrl(2021, 'T0042', 'false')).toBe('/img/transect/falsecolor/2021/T0042.jpg');
    });
    it('ưu tiên năm mới nhất đang bật, không có thì năm mới nhất có ảnh', () => {
        expect(defaultYear([2018, 2019, 2020], [2018, 2019])).toBe(2019);
        expect(defaultYear([2018, 2019, 2020], [])).toBe(2020);
        expect(defaultYear([2018, 2019], [2030])).toBe(2019);
        expect(defaultYear([], [])).toBeNull();
    });
});

describe('ảnh vệ tinh theo năm trong thẻ chi tiết', () => {
    beforeEach(() => {
        window.WEBGIS = { years: { all: [2018, 2019, 2020], available: [2018, 2020] } };
        document.body.innerHTML = markup([2018, 2019, 2020]);
    });

    it('an toàn khi thiếu phần tử', () => {
        document.body.innerHTML = '';
        expect(initTransectImagery()).toBeNull();
        expect(() => setTransectImagery('T0001')).not.toThrow();
    });

    it('chỉ liệt kê năm có ảnh và hiện ảnh của năm mặc định', () => {
        initTransectImagery();
        expect([...document.querySelectorAll('#imagery-year button')].map((o) => o.value)).toEqual(['2018', '2020']);
        setTransectImagery('T0007');
        const img = document.getElementById('imagery-img');
        expect(img.getAttribute('src')).toBe('/img/transect/2020/T0007.jpg');
        expect(img.hidden).toBe(false);
        expect(document.getElementById('imagery-empty').hidden).toBe(true);
    });

    it('chọn năm 2018 trong ô chọn thì đổi ảnh', () => {
        initTransectImagery();
        setTransectImagery('T0007');
        document.querySelector('#imagery-year button[value="2018"]').click();
        expect(document.getElementById('imagery-img').getAttribute('src')).toBe('/img/transect/2018/T0007.jpg');
    });

    it('bật năm ở thanh thời gian thì ảnh theo năm đó; năm không có ảnh bị bỏ qua', () => {
        initTransectImagery();
        setTransectImagery('T0007');
        for (const [y, expected] of [[2018, '2018'], [2019, '2018']]) {
            const box = document.getElementById(`year-${y}`);
            box.checked = true;
            box.dispatchEvent(new Event('change', { bubbles: true }));
            expect(document.getElementById('imagery-img').getAttribute('src')).toBe(`/img/transect/${expected}/T0007.jpg`);
        }
    });

    it('ảnh lỗi thì ẩn ảnh và hiện thông báo thay thế', () => {
        initTransectImagery();
        setTransectImagery('T0001');
        document.getElementById('imagery-img').onerror();
        expect(document.getElementById('imagery-img').hidden).toBe(true);
        expect(document.getElementById('imagery-empty').hidden).toBe(false);
    });

    it('mặc định màu thật; nút Màu giả đổi ảnh, caption và chú giải, rồi quay lại', () => {
        initTransectImagery();
        setTransectImagery('T0007');
        const img = document.getElementById('imagery-img');
        const cap = document.getElementById('imagery-caption');
        expect(cap.textContent).toContain('màu thật');
        document.querySelector('#imagery-mode button[value="false"]').click();
        expect(img.getAttribute('src')).toBe('/img/transect/falsecolor/2020/T0007.jpg');
        expect(cap.textContent).toContain('màu giả');
        expect(document.getElementById('imagery-legend').textContent).toContain('Đất trống');
        expect(document.querySelector('#imagery-mode button[value="false"]').getAttribute('aria-pressed')).toBe('true');
        document.querySelector('#imagery-mode button[value="true"]').click();
        expect(img.getAttribute('src')).toBe('/img/transect/2020/T0007.jpg');
    });
});
