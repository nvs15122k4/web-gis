import { useState } from 'react';
import { AnimatePresence, motion, useReducedMotion } from 'motion/react';

const SPRING = { type: 'spring', stiffness: 400, damping: 34 };

/**
 * Chú giải bản đồ: mở/đóng bằng chiều cao + độ mờ, mũi tên quay kiểu lò xo.
 * Nội dung tĩnh do Blade dựng sẵn (truyền vào qua `html`), React chỉ lo chuyển động.
 */
export default function Legend({ html, defaultOpen }) {
    const [open, setOpen] = useState(defaultOpen);
    const reduce = useReducedMotion();
    const t = reduce ? { duration: 0 } : SPRING;
    return (
        <>
            <button
                type="button"
                className="legend-toggle"
                aria-expanded={open}
                aria-controls="legend-body"
                onClick={() => setOpen((v) => !v)}
            >
                Chú giải
                <motion.span
                    className="legend-chevron"
                    aria-hidden="true"
                    animate={{ rotate: open ? -135 : 45 }}
                    transition={t}
                />
            </button>
            <AnimatePresence initial={false}>
                {open && (
                    <motion.div
                        key="body"
                        id="legend-body"
                        className="legend-body"
                        style={{ overflow: 'hidden' }}
                        initial={{ height: 0, opacity: 0 }}
                        animate={{ height: 'auto', opacity: 1 }}
                        exit={{ height: 0, opacity: 0 }}
                        transition={t}
                        dangerouslySetInnerHTML={{ __html: html }}
                    />
                )}
            </AnimatePresence>
        </>
    );
}
