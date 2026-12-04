import { useEffect, useRef } from 'react';

type TurnstileApi = {
    render: (element: HTMLElement, options: Record<string, unknown>) => string;
    reset: (widgetId?: string) => void;
    remove: (widgetId: string) => void;
};

declare global {
    interface Window {
        turnstile?: TurnstileApi;
    }
}

const SCRIPT =
    'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';

let script: Promise<void> | null = null;

function loadScript(): Promise<void> {
    script ??= new Promise((resolve, reject) => {
        const element = document.createElement('script');

        element.src = SCRIPT;
        element.async = true;
        element.onload = () => resolve();
        element.onerror = () => {
            script = null;
            reject(new Error('Turnstile could not be loaded.'));
        };

        document.head.appendChild(element);
    });

    return script;
}

type Props = {
    /** Null or missing: the check is switched off and nothing is drawn. */
    siteKey?: string | null;
    /** The form is being sent. A token works once, so a new one is fetched when a post comes back. */
    busy?: boolean;
};

/**
 * The Cloudflare Turnstile check of a form anybody can post (register,
 * forgot password). Put it inside the form: the widget adds the hidden
 * `cf-turnstile-response` field that the server verifies.
 */
export default function Turnstile({ siteKey, busy = false }: Props) {
    const container = useRef<HTMLDivElement>(null);
    const widget = useRef<string | null>(null);

    useEffect(() => {
        if (!siteKey) {
            return;
        }

        let cancelled = false;

        loadScript()
            .then(() => {
                if (cancelled || !container.current || !window.turnstile) {
                    return;
                }

                widget.current = window.turnstile.render(container.current, {
                    sitekey: siteKey,
                    theme: 'dark',
                });
            })
            .catch(() => {
                // The server refuses the post and says so on the form.
            });

        return () => {
            cancelled = true;

            if (widget.current && window.turnstile) {
                window.turnstile.remove(widget.current);
            }

            widget.current = null;
        };
    }, [siteKey]);

    useEffect(() => {
        if (!busy && widget.current && window.turnstile) {
            window.turnstile.reset(widget.current);
        }
    }, [busy]);

    if (!siteKey) {
        return null;
    }

    return <div ref={container} className="min-h-[65px]" />;
}
