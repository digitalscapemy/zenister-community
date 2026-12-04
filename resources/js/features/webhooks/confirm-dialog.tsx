import type { ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';

type Props = {
    open: boolean;
    title: string;
    children: ReactNode;
    /** The words on the button that goes ahead. */
    confirm: string;
    /** The words on the button that backs out. */
    cancel: string;
    /** `danger` for something that cannot be undone. */
    tone?: 'default' | 'danger';
    busy: boolean;
    onConfirm: () => void;
    onClose: () => void;
};

/** Asks once before something that deletes or replaces. */
export function ConfirmDialog({
    open,
    title,
    children,
    confirm,
    cancel,
    tone = 'default',
    busy,
    onConfirm,
    onClose,
}: Props) {
    return (
        <Dialog open={open} onOpenChange={(next) => !next && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription>{children}</DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <DialogClose asChild>
                        <Button type="button" variant="secondary">
                            {cancel}
                        </Button>
                    </DialogClose>
                    <Button
                        type="button"
                        variant={tone === 'danger' ? 'destructive' : 'default'}
                        data-test="webhook-confirm"
                        disabled={busy}
                        onClick={onConfirm}
                    >
                        {confirm}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
