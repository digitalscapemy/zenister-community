import { Check } from 'lucide-react';
import { motion } from 'motion/react';
import { useRef } from 'react';
import type { ReactNode } from 'react';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { FieldError, ZenInput } from '@/components/zen/form';
import { Panel } from '@/components/zen/panel';
import { PlatformIcon } from '@/components/zen/platform-icon';
import type { FlowChannel } from '@/features/flows/types';
import { spring } from '@/lib/motion';
import { cn } from '@/lib/utils';

export const textareaClass =
    'w-full resize-y rounded-2xl border border-white/10 bg-panel-2 px-4 py-3 text-base leading-relaxed outline-none placeholder:text-muted-foreground/70 focus-visible:border-foreground focus-visible:ring-2 focus-visible:ring-foreground/80 disabled:opacity-60 aria-invalid:border-bad';

/** The validation errors of the last save, by the key the server names them with. */
export type Errors = Partial<Record<string, string>>;

/** One of the three blocks of the builder: When, Only if, Then. */
export function StepCard({
    step,
    title,
    hint,
    children,
    test,
}: {
    step: string;
    title: string;
    hint?: string;
    children: ReactNode;
    test: string;
}) {
    return (
        <Panel
            data-test={test}
            className="grid gap-5 rounded-[24px] p-5 sm:p-7"
        >
            <div className="flex flex-wrap items-baseline gap-x-4 gap-y-1">
                <span className="rounded-full bg-(--c) px-3.5 py-1 font-display text-[15px] font-extrabold tracking-[-0.01em] text-[#111]">
                    {step}
                </span>
                <h2 className="font-display text-2xl leading-tight font-extrabold tracking-[-0.02em]">
                    {title}
                </h2>
                {hint && (
                    <p className="basis-full text-[15px] text-muted-foreground">
                        {hint}
                    </p>
                )}
            </div>
            {children}
        </Panel>
    );
}

export function FieldBlock({
    label,
    hint,
    error,
    htmlFor,
    children,
}: {
    label: string;
    hint?: string;
    error?: string;
    htmlFor?: string;
    children: ReactNode;
}) {
    return (
        <div className="grid gap-2">
            <label htmlFor={htmlFor} className="text-[15px] font-medium">
                {label}
            </label>
            {children}
            {hint && !error && (
                <p className="text-sm text-muted-foreground">{hint}</p>
            )}
            <FieldError message={error} />
        </div>
    );
}

type Option<T extends string> = { value: T; label: string; hint?: string };

/** A row of pills where exactly one is chosen. */
export function Segmented<T extends string>({
    label,
    value,
    options,
    onChange,
    test,
}: {
    label: string;
    value: T;
    options: Option<T>[];
    onChange: (value: T) => void;
    test?: string;
}) {
    return (
        <div
            role="radiogroup"
            aria-label={label}
            data-test={test}
            className="flex flex-wrap gap-1.5"
        >
            {options.map((option) => (
                <button
                    key={option.value}
                    type="button"
                    role="radio"
                    aria-checked={value === option.value}
                    data-value={option.value}
                    onClick={() => onChange(option.value)}
                    className={cn(
                        'h-11 rounded-full border px-4 text-[15px] font-semibold transition-colors outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                        value === option.value
                            ? 'border-foreground bg-foreground text-background'
                            : 'border-white/10 bg-panel-2 text-muted-foreground hover:text-foreground',
                    )}
                >
                    {option.label}
                </button>
            ))}
        </div>
    );
}

/** Pills where any number can be chosen. */
export function MultiPills<T extends string | number>({
    label,
    values,
    options,
    onChange,
    test,
}: {
    label: string;
    values: T[];
    options: { value: T; label: string }[];
    onChange: (values: T[]) => void;
    test?: string;
}) {
    return (
        <div
            role="group"
            aria-label={label}
            data-test={test}
            className="flex flex-wrap gap-1.5"
        >
            {options.map((option) => {
                const checked = values.includes(option.value);

                return (
                    <button
                        key={option.value}
                        type="button"
                        role="checkbox"
                        aria-checked={checked}
                        data-value={option.value}
                        onClick={() =>
                            onChange(
                                checked
                                    ? values.filter(
                                          (value) => value !== option.value,
                                      )
                                    : [...values, option.value],
                            )
                        }
                        className={cn(
                            'inline-flex h-11 items-center gap-2 rounded-full border px-4 text-[15px] font-semibold transition-colors outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                            checked
                                ? 'border-foreground/70 bg-white/10 text-foreground'
                                : 'border-white/10 bg-panel-2 text-muted-foreground hover:text-foreground',
                        )}
                    >
                        {checked && <Check className="size-4" />}
                        {option.label}
                    </button>
                );
            })}
        </div>
    );
}

/** Pick channels. With `anyLabel`, picking none means every channel. */
export function ChannelPicker({
    channels,
    values,
    onChange,
    anyLabel,
    test,
}: {
    channels: FlowChannel[];
    values: string[];
    onChange: (values: string[]) => void;
    anyLabel?: string;
    test?: string;
}) {
    if (channels.length === 0) {
        return (
            <p className="rounded-2xl border border-white/10 bg-panel-2 px-4 py-3 text-[15px] text-muted-foreground">
                No channels are connected yet. Connect one on the Channels
                screen first.
            </p>
        );
    }

    return (
        <div
            role="group"
            aria-label="Channels"
            data-test={test}
            className="flex flex-wrap gap-2"
        >
            {anyLabel && (
                <button
                    type="button"
                    role="checkbox"
                    aria-checked={values.length === 0}
                    data-value="any"
                    onClick={() => onChange([])}
                    className={cn(
                        'h-12 rounded-full border px-5 text-[15px] font-semibold transition-colors outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                        values.length === 0
                            ? 'border-foreground bg-foreground text-background'
                            : 'border-white/10 bg-panel-2 text-muted-foreground hover:text-foreground',
                    )}
                >
                    {anyLabel}
                </button>
            )}
            {channels.map((channel) => {
                const checked = values.includes(channel.id);

                return (
                    <motion.button
                        key={channel.id}
                        type="button"
                        role="checkbox"
                        aria-checked={checked}
                        data-value={channel.id}
                        whileTap={{ scale: 0.97 }}
                        transition={spring}
                        onClick={() =>
                            onChange(
                                checked
                                    ? values.filter((id) => id !== channel.id)
                                    : [...values, channel.id],
                            )
                        }
                        className={cn(
                            'inline-flex h-12 items-center gap-2.5 rounded-full border py-1 pr-4 pl-1.5 text-[15px] font-semibold transition-colors outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                            checked
                                ? 'border-(--c) bg-(--c)/15 text-foreground'
                                : 'border-white/10 bg-panel-2 text-muted-foreground hover:text-foreground',
                        )}
                    >
                        <PlatformIcon
                            platform={channel.platform}
                            size="sm"
                            className="rounded-[7px]"
                        />
                        <span className="max-w-48 truncate">
                            {channel.name}
                        </span>
                        {checked && <Check className="size-4 text-(--c)" />}
                    </motion.button>
                );
            })}
        </div>
    );
}

/** A dropdown with one choice. */
export function Choice({
    id,
    value,
    options,
    onChange,
    placeholder,
    invalid,
    test,
    className,
}: {
    id?: string;
    value: string | null;
    options: { value: string; label: string }[];
    onChange: (value: string) => void;
    placeholder?: string;
    invalid?: boolean;
    test?: string;
    className?: string;
}) {
    return (
        <Select value={value ?? undefined} onValueChange={onChange}>
            <SelectTrigger
                id={id}
                data-test={test}
                aria-invalid={invalid}
                className={cn(
                    'h-12 w-full rounded-2xl border-white/10 bg-panel-2 px-4 text-base shadow-none',
                    className,
                )}
            >
                <SelectValue placeholder={placeholder} />
            </SelectTrigger>
            <SelectContent className="rounded-2xl border-white/10">
                {options.map((option) => (
                    <SelectItem
                        key={option.value}
                        value={option.value}
                        className="rounded-xl py-2.5 text-[15px]"
                    >
                        {option.label}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}

/** Text with variables: the chips below put a variable where the cursor is. */
export function TemplateField({
    id,
    value,
    onChange,
    variables,
    rows = 4,
    placeholder,
    invalid,
    test,
}: {
    id: string;
    value: string;
    onChange: (value: string) => void;
    variables: { name: string; description: string }[];
    rows?: number;
    placeholder?: string;
    invalid?: boolean;
    test?: string;
}) {
    const field = useRef<HTMLTextAreaElement>(null);

    const insert = (name: string) => {
        const token = `{{${name}}}`;
        const element = field.current;
        const start = element?.selectionStart ?? value.length;
        const end = element?.selectionEnd ?? value.length;

        onChange(value.slice(0, start) + token + value.slice(end));

        // Put the cursor back, right after what was added.
        requestAnimationFrame(() => {
            element?.focus();
            element?.setSelectionRange(
                start + token.length,
                start + token.length,
            );
        });
    };

    return (
        <div className="grid gap-2.5">
            <textarea
                ref={field}
                id={id}
                data-test={test}
                rows={rows}
                value={value}
                placeholder={placeholder}
                aria-invalid={invalid}
                onChange={(event) => onChange(event.target.value)}
                className={textareaClass}
            />
            {variables.length > 0 && (
                <div className="flex flex-wrap items-center gap-1.5">
                    <span className="text-sm text-muted-foreground">Add:</span>
                    {variables.map((variable) => (
                        <button
                            key={variable.name}
                            type="button"
                            title={variable.description}
                            data-test="flow-variable"
                            data-variable={variable.name}
                            onClick={() => insert(variable.name)}
                            className="rounded-full border border-white/10 bg-panel-2 px-3 py-1.5 font-mono text-[13px] font-medium text-muted-foreground transition-colors outline-none hover:border-(--c) hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground"
                        >
                            {variable.name}
                        </button>
                    ))}
                </div>
            )}
        </div>
    );
}

/** A whole number with its unit said next to it. */
export function NumberField({
    id,
    value,
    onChange,
    min,
    max,
    unit,
    invalid,
    test,
}: {
    id: string;
    value: number;
    onChange: (value: number) => void;
    min: number;
    max: number;
    unit: string;
    invalid?: boolean;
    test?: string;
}) {
    return (
        <div className="flex items-center gap-3">
            <ZenInput
                id={id}
                data-test={test}
                type="number"
                inputMode="numeric"
                min={min}
                max={max}
                value={Number.isFinite(value) ? value : ''}
                aria-invalid={invalid}
                onChange={(event) =>
                    onChange(
                        event.target.value === ''
                            ? Number.NaN
                            : Number(event.target.value),
                    )
                }
                className="w-32"
            />
            <span className="text-[15px] text-muted-foreground">{unit}</span>
        </div>
    );
}
