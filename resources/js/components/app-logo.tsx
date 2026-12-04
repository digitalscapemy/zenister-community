import AppLogoIcon from '@/components/app-logo-icon';
import { cn } from '@/lib/utils';

type Props = {
    className?: string;
    /** Tailwind size class for the mark. */
    markClassName?: string;
};

/** Zenister mark + wordmark. */
export default function AppLogo({ className, markClassName }: Props) {
    return (
        <span className={cn('inline-flex items-center gap-2.5', className)}>
            <AppLogoIcon className={cn('size-8 shrink-0', markClassName)} />
            <span className="font-display text-[1.35em] leading-none font-extrabold tracking-[-0.035em]">
                Zenister
            </span>
        </span>
    );
}
