type Widget = {
    render: (
        container: HTMLElement,
        options: Record<string, unknown>,
    ) => string;
    execute: (widget: string) => void;
    remove: (widget: string) => void;
};

let scriptLoad: Promise<Widget> | undefined;

export async function challenge(
    siteKey: string | null,
    action: string,
    anchor: HTMLDivElement | null,
): Promise<string | null> {
    if (!siteKey) return null;
    if (!anchor) throw new Error('Pemeriksaan keamanan tidak tersedia.');
    scriptLoad ??= new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src =
            'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
        script.async = true;
        script.onload = () => {
            const widget = (window as Window & { turnstile?: Widget })
                .turnstile;
            if (widget) resolve(widget);
            else reject(new Error('Pemeriksaan keamanan tidak tersedia.'));
        };
        script.onerror = () =>
            reject(new Error('Pemeriksaan keamanan tidak tersedia.'));
        document.head.append(script);
    });

    const turnstile = await scriptLoad.catch((error: unknown) => {
        scriptLoad = undefined;
        throw error;
    });

    const box = document.createElement('div');
    anchor.append(box);

    return new Promise((resolve, reject) => {
        let widget: string;
        const cleanup = () => {
            window.clearTimeout(timer);
            if (widget) turnstile.remove(widget);
            box.remove();
        };
        const fail = () => {
            cleanup();
            reject(
                new Error('Pemeriksaan keamanan belum berhasil. Coba lagi.'),
            );
        };
        const timer = window.setTimeout(fail, 25_000);
        try {
            widget = turnstile.render(box, {
                sitekey: siteKey,
                action,
                language: 'id',
                execution: 'execute',
                appearance: 'interaction-only',
                size: box.clientWidth < 300 ? 'compact' : 'normal',
                'before-interactive-callback': () => {
                    window.requestAnimationFrame(() =>
                        box.scrollIntoView({ block: 'nearest' }),
                    );
                },
                callback: (token: string) => {
                    cleanup();
                    resolve(token);
                },
                'error-callback': fail,
                'expired-callback': fail,
            });
            turnstile.execute(widget);
        } catch {
            fail();
        }
    });
}

export async function request<T>(
    path: string,
    method = 'GET',
    body?: object | FormData,
): Promise<T> {
    const multipart = body instanceof FormData;
    const response = await fetch(`/daftar/${path}`, {
        method,
        cache: 'no-store',
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'X-CSRF-TOKEN':
                document.querySelector<HTMLMetaElement>(
                    'meta[name="csrf-token"]',
                )?.content ?? '',
            ...(body && !multipart
                ? { 'Content-Type': 'application/json' }
                : {}),
        },
        body: multipart ? body : body ? JSON.stringify(body) : undefined,
    });
    const result = await response.json().catch(() => ({}));
    if (!response.ok) {
        const details = Object.values(result.errors ?? {})
            .flat()
            .filter((item): item is string => typeof item === 'string');
        const fallback =
            response.status === 419
                ? 'Sesi berakhir. Muat ulang halaman untuk melanjutkan.'
                : 'Permintaan belum berhasil. Coba kembali.';
        throw new Error(
            details.join(' ') ||
                (typeof result.message === 'string' &&
                !/^(CSRF|SQLSTATE|Unauthenticated|The )/.test(result.message)
                    ? result.message
                    : fallback),
        );
    }
    return result as T;
}
