// Token CSRF utk permintaan fetch ke laluan web: tag <meta name="csrf-token"> jika ada, jika tidak cookie XSRF-TOKEN Laravel (dihantar semula
// sbg header X-XSRF-TOKEN - layout app.blade.php tiada tag meta csrf).
export function csrfHeaders(): Record<string, string> {
    const meta = (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement | null)?.content;

    if (meta) {
        return { 'X-CSRF-TOKEN': meta };
    }

    const cookie = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);

    return cookie ? { 'X-XSRF-TOKEN': decodeURIComponent(cookie[1]) } : {};
}
