const ENTITIES = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };

/** Chữ lấy từ GeoJSON (mã transect, ghi chú, mô tả, nguồn) do file nhập vào quyết định: luôn thoát trước khi ghép vào HTML. */
export const escapeHtml = (v) => String(v).replace(/[&<>"']/g, (c) => ENTITIES[c]);
