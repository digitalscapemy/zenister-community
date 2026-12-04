import { RefreshCw } from 'lucide-react';
import { useEffect, useState } from 'react';
import { createPortal } from 'react-dom';
import { Button } from '@/components/ui/button';
import { useIsMobile } from '@/hooks/use-mobile';
import { cn } from '@/lib/utils';

/** Where the phone's top bar takes extra icons, left of the bell (layouts/app/app-rail-layout). */
export const TOP_BAR_SLOT = 'top-bar-actions';

type Props = {
    onClick: () => void;
    busy: boolean;
    /** The words on the wide button; on phones they become the icon's name. */
    label: string;
    'data-test'?: string;
};

/**
 * A screen's refresh: a labelled button in the title row on wide screens,
 * just the icon in the top bar next to the bell on phones.
 */
export function RefreshButton({ onClick, busy, label, ...rest }: Props) {
    const isMobile = useIsMobile();
    const [slot, setSlot] = useState<HTMLElement | null>(null);

    useEffect(() => {
        setSlot(isMobile ? document.getElementById(TOP_BAR_SLOT) : null);
    }, [isMobile]);

    const icon = (
        <RefreshCw className={cn('size-5', busy && 'animate-spin')} />
    );

    if (isMobile) {
        return slot
            ? createPortal(
                  <button
                      type="button"
                      onClick={onClick}
                      disabled={busy}
                      aria-label={label}
                      data-test={rest['data-test']}
                      className="grid size-10 shrink-0 place-items-center rounded-xl text-muted-foreground transition-colors outline-none hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground disabled:opacity-60"
                  >
                      {icon}
                  </button>,
                  slot,
              )
            : null;
    }

    return (
        <Button
            type="button"
            size="lg"
            variant="secondary"
            onClick={onClick}
            disabled={busy}
            data-test={rest['data-test']}
        >
            {icon}
            {label}
        </Button>
    );
}
