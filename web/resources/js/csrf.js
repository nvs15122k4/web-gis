/** Sanctum stateful: CSRF token nằm trong cookie XSRF-TOKEN (đã mã hoá URL), gửi lại qua header. */
const readCookie = (name) => {
    const m = document.cookie.match(new RegExp(`(?:^|; )${name}=([^;]*)`));
    return m ? decodeURIComponent(m[1]) : null;
};

/** Header cho yêu cầu ghi bằng phiên; chưa có cookie thì không gửi X-XSRF-TOKEN. */
export function sessionHeaders() {
    const xsrf = readCookie('XSRF-TOKEN');
    return {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        ...(xsrf ? { 'X-XSRF-TOKEN': xsrf } : {}),
    };
}
