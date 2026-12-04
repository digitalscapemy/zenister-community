import type { ImgHTMLAttributes } from 'react';

/**
 * The Zenister mark: the orange horned mascot (`public/logo.webp`, 128px,
 * transparent). Single source of truth for the logo in the app; the
 * favicons and `public/app-icon-1024.png` are rendered from the same image.
 */
export default function AppLogoIcon(
    props: ImgHTMLAttributes<HTMLImageElement>,
) {
    return (
        <img
            src="/logo.webp"
            alt=""
            aria-hidden="true"
            width={128}
            height={128}
            draggable={false}
            {...props}
        />
    );
}
