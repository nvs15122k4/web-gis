import { beforeEach, describe, expect, it, vi } from 'vitest';
import { initFirstHint } from '../../resources/js/first-hint';
import { initTabTips, TIPS, TIPS_KEY } from '../../resources/js/tab-tips';

const html = `<div class="rail">${TIPS.map(([id]) => `<button id="tab-${id}"></button>`).join('')}</div>
    <div id="tab-tip" hidden><p id="tab-tip-text"></p><button id="tab-tip-close"></button></div>`;
const box = () => document.getElementById('tab-tip');
const text = () => document.getElementById('tab-tip-text').textContent;
const close = () => document.getElementById('tab-tip-close').click();

describe('initTabTips', () => {
    beforeEach(() => {
        localStorage.clear();
        document.body.innerHTML = html;
    });

    it('hiện từng mục một, hết mục thì đóng hẳn', () => {
        initTabTips();
        TIPS.forEach(([id, tip]) => {
            expect(box().hidden).toBe(false);
            expect(text()).toBe(tip);
            expect([...document.querySelectorAll('.has-tip')].map((t) => t.id)).toEqual([`tab-${id}`]);
            close();
        });
        expect(box().hidden).toBe(true);
        expect(document.querySelector('.has-tip')).toBeNull();
    });

    it('tải lại giữa chừng thì hiện tiếp mục chưa xem', () => {
        localStorage.setItem(TIPS_KEY, '2');
        initTabTips();
        expect(text()).toBe(TIPS[2][1]);
    });

    it('đã xem hết thì không hiện lại', () => {
        localStorage.setItem(TIPS_KEY, String(TIPS.length));
        initTabTips();
        expect(box().hidden).toBe(true);
    });

    it('chỉ bắt đầu sau khi đóng gợi ý lần đầu trên bản đồ', () => {
        document.body.innerHTML = '<aside id="first-hint" hidden><button id="first-hint-close"></button></aside>';
        const onDone = vi.fn();
        initFirstHint(document, onDone);
        expect(onDone).not.toHaveBeenCalled();
        document.getElementById('first-hint-close').click();
        expect(onDone).toHaveBeenCalledOnce();
    });
});
