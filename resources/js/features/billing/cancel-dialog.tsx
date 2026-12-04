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
import { Label } from '@/components/ui/label';
import { fieldClass } from '@/components/zen/form';
import { day } from '@/features/billing/format';
import type { BillingSubscription } from '@/features/billing/types';
import { cn } from '@/lib/utils';
import { cancel } from '@/routes/billing';

type Props = {
    open: boolean;
    /** The slug of the workspace. */
    workspace: string;
    subscription: BillingSubscription;
    onClose: () => void;
};

/** Asks once before a plan is cancelled, and says exactly when it ends. */
export function CancelDialog({
    open,
    workspace,
    subscription,
    onClose,
}: Props) {
    const [reason, setReason] = useState('');
    const [processing, setProcessing] = useState(false);

    const plan = subscription.plan?.name ?? 'your plan';
    // A trial and an unpaid plan have nothing paid left to run out.
    const atOnce = subscription.state !== 'active';

    const submit = () => {
        router.post(
            cancel(workspace).url,
            { reason: reason.trim() || null },
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
                onSuccess: onClose,
            },
        );
    };

    return (
        <Dialog open={open} onOpenChange={(next) => !next && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>
                        {subscription.state === 'trialing'
                            ? `End the ${plan} trial?`
                            : `Cancel ${plan}?`}
                    </DialogTitle>
                    <DialogDescription>
                        {atOnce
                            ? 'This workspace moves to the free plan right away.'
                            : `You keep ${plan} until ${day(subscription.current_period_end)}, and can resume it any time before then. After that this workspace moves to the free plan.`}{' '}
                        Nothing is deleted: whatever goes beyond the free
                        plan&apos;s limits is paused.
                    </DialogDescription>
                </DialogHeader>

                <div className="grid gap-2">
                    <Label
                        htmlFor="billing-cancel-reason"
                        className="text-[15px]"
                    >
                        What made you decide? (optional)
                    </Label>
                    <textarea
                        id="billing-cancel-reason"
                        data-test="billing-cancel-reason"
                        value={reason}
                        onChange={(event) => setReason(event.target.value)}
                        maxLength={500}
                        rows={3}
                        className={cn(
                            fieldClass,
                            'h-auto w-full resize-none border py-3 outline-none',
                        )}
                    />
                </div>

                <DialogFooter>
                    <DialogClose asChild>
                        <Button variant="secondary">Keep {plan}</Button>
                    </DialogClose>
                    <Button
                        variant="destructive"
                        data-test="billing-cancel-confirm"
                        disabled={processing}
                        onClick={submit}
                    >
                        {subscription.state === 'trialing'
                            ? 'End trial'
                            : 'Cancel plan'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
