import { CircleAlert, CircleCheck } from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import type { ComponentProps, ReactNode } from 'react';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ease, fadeUp } from '@/lib/motion';
import { cn } from '@/lib/utils';

/** Large input on a panel: 48px tall, 2px light focus ring, red border when invalid. */
export const fieldClass =
    'h-12 rounded-2xl border-white/10 bg-panel-2 px-4 text-base shadow-none placeholder:text-muted-foreground/70 focus-visible:border-foreground focus-visible:ring-2 focus-visible:ring-foreground/80 aria-invalid:border-bad aria-invalid:ring-bad/30 md:text-base';

/** Focus ring for links and small buttons. */
export const focusRing =
    'rounded-sm outline-none focus-visible:ring-2 focus-visible:ring-foreground focus-visible:ring-offset-2 focus-visible:ring-offset-panel';

export function ZenInput({
    className,
    ...props
}: ComponentProps<typeof Input>) {
    return <Input className={cn(fieldClass, className)} {...props} />;
}

export function ZenPasswordInput({
    className,
    ...props
}: ComponentProps<typeof PasswordInput>) {
    return (
        <PasswordInput
            className={cn(fieldClass, 'pr-12', className)}
            {...props}
        />
    );
}

/** Animated error line under a field: what went wrong, always with an icon and text. */
export function FieldError({
    message,
    className,
}: {
    message?: string;
    className?: string;
}) {
    return (
        <AnimatePresence initial={false}>
            {message && (
                <motion.p
                    role="alert"
                    initial={{ opacity: 0, y: -4 }}
                    animate={{ opacity: 1, y: 0 }}
                    exit={{ opacity: 0 }}
                    transition={ease}
                    className={cn(
                        'flex items-start gap-1.5 text-sm font-medium text-bad',
                        className,
                    )}
                >
                    <CircleAlert className="mt-0.5 size-4 shrink-0" />
                    <span>{message}</span>
                </motion.p>
            )}
        </AnimatePresence>
    );
}

type FieldProps = {
    label: string;
    htmlFor: string;
    error?: string;
    /** Shown on the right of the label (for example a "Forgot password?" link). */
    aside?: ReactNode;
    children: ReactNode;
};

/** One form row: label, control, error. Enters as a child of a staggering panel. */
export function Field({ label, htmlFor, error, aside, children }: FieldProps) {
    return (
        <motion.div variants={fadeUp} className="grid gap-2">
            <div className="flex items-center justify-between gap-3">
                <Label htmlFor={htmlFor} className="text-[15px]">
                    {label}
                </Label>
                {aside}
            </div>
            {children}
            <FieldError message={error} />
        </motion.div>
    );
}

/** Primary action: a full-width orange pill. */
export function PillButton({
    className,
    ...props
}: ComponentProps<typeof Button>) {
    return (
        <Button
            className={cn(
                'h-12 w-full rounded-full px-6 text-base font-semibold shadow-none transition-[transform,background-color,box-shadow] hover:scale-[1.015] hover:bg-primary focus-visible:ring-2 focus-visible:ring-foreground focus-visible:ring-offset-2 focus-visible:ring-offset-panel active:scale-[0.98]',
                className,
            )}
            {...props}
        />
    );
}

/** Success note (for example "reset link sent"). */
export function StatusNote({ children }: { children: ReactNode }) {
    return (
        <motion.div
            role="status"
            variants={fadeUp}
            className="flex items-start gap-2.5 rounded-2xl border border-ok/30 bg-ok/10 px-4 py-3 text-sm font-medium text-ok"
        >
            <CircleCheck className="mt-0.5 size-4 shrink-0" />
            <span>{children}</span>
        </motion.div>
    );
}
