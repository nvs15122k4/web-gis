import { createRoot } from 'react-dom/client';
import Legend from './Legend';

/** Gắn các "đảo" React vào chỗ Blade đã chừa sẵn; trang không có thì bỏ qua. */
export function mountIslands() {
    const host = document.getElementById('legend');
    const tpl = host?.querySelector('template');
    if (!host || !tpl) return;
    const mobile = window.matchMedia?.('(max-width: 720px)').matches ?? false;
    createRoot(host).render(<Legend html={tpl.innerHTML} defaultOpen={!mobile} />);
}
