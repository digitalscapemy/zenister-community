import { router } from '@inertiajs/react';
import { useState } from 'react';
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
import type { ApiKey } from '@/features/api-keys/types';
import { destroy } from '@/routes/api-keys';

type Props = {
    /** The slug of the workspace the key belongs to. */
    workspace: string;
    /** The key to revoke; `null` keeps the dialog closed. */
    apiKey: ApiKey | null;
    onClose: () => void;
};

/** Asks once before a key stops working for good. */
export function RevokeKeyDialog({ workspace, apiKey, onClose }: Props) {
    const [processing, setProcessing] = useState(false);

    const revoke = () => {
        if (!apiKey) {
            return;
        }

        router.visit(destroy({ team: workspace, apiKey: apiKey.id }), {
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onFinish: () => setProcessing(false),
            onSuccess: onClose,
        });
    };

    return (
        <Dialog
            open={apiKey !== null}
            onOpenChange={(next) => !next && onClose()}
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Revoke this key?</DialogTitle>
                    <DialogDescription>
                        <strong className="text-foreground">
                            {apiKey?.name}
                        </strong>{' '}
                        stops working at once, and anything that still uses it
                        is refused. This cannot be undone.
                    </DialogDescription>
                </DialogHeader>

                <DialogFooter>
                    <DialogClose asChild>
                        <Button variant="secondary">Keep it</Button>
                    </DialogClose>

                    <Button
                        variant="destructive"
                        data-test="api-key-revoke-confirm"
                        disabled={processing}
                        onClick={revoke}
                    >
                        Revoke key
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
