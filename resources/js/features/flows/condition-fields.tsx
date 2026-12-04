import { Plus, Trash2 } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { FieldError, ZenInput } from '@/components/zen/form';
import { PLATFORMS } from '@/components/zen/platform-icon';
import {
    ChannelPicker,
    MultiPills,
    Segmented,
} from '@/features/flows/builder-fields';
import type { Errors } from '@/features/flows/builder-fields';
import {
    ITEM_FIELDS,
    OPERATOR_LABELS,
    WEEKDAYS,
} from '@/features/flows/summary';
import type {
    CatalogCondition,
    FlowChannel,
    FlowCondition,
    TimeWindow,
} from '@/features/flows/types';

type Props = {
    index: number;
    condition: FlowCondition;
    definition: CatalogCondition | undefined;
    channels: FlowChannel[];
    timezone: string;
    errors: Errors;
    onChange: (condition: FlowCondition) => void;
    onRemove: () => void;
};

/** One "Only if" row: what is checked, how, and against what. */
export function ConditionFields({
    index,
    condition,
    definition,
    channels,
    timezone,
    errors,
    onChange,
    onRemove,
}: Props) {
    const key = `conditions.${index}`;
    const error =
        errors[`${key}.value`] ??
        errors[`${key}.type`] ??
        errors[`${key}.field`];
    const operators = definition?.operators ?? [condition.operator];
    const used = new Set(channels.map((channel) => channel.platform));

    return (
        <div
            data-test="flow-condition"
            data-type={condition.type}
            className="grid gap-3 rounded-2xl border border-white/10 bg-panel-2/60 p-4"
        >
            <div className="flex flex-wrap items-center gap-2">
                <span className="mr-auto text-[15px] font-semibold">
                    {definition?.label ?? condition.type}
                </span>
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    aria-label="Remove this condition"
                    data-test="flow-condition-remove"
                    onClick={onRemove}
                >
                    <Trash2 />
                </Button>
            </div>

            {condition.type === 'item_field' && (
                <Segmented
                    label="Field"
                    value={condition.field ?? 'title'}
                    options={ITEM_FIELDS}
                    onChange={(field) => onChange({ ...condition, field })}
                />
            )}

            {operators.length > 1 && (
                <Segmented
                    label="How"
                    test="flow-condition-operator"
                    value={condition.operator}
                    options={operators.map((operator) => ({
                        value: operator,
                        label: OPERATOR_LABELS[operator] ?? operator,
                    }))}
                    onChange={(operator) =>
                        onChange({ ...condition, operator })
                    }
                />
            )}

            {condition.type === 'channel' && (
                <ChannelPicker
                    channels={channels}
                    values={condition.value as string[]}
                    onChange={(value) => onChange({ ...condition, value })}
                />
            )}

            {condition.type === 'platform' && (
                <MultiPills
                    label="Platforms"
                    values={condition.value as string[]}
                    options={Object.entries(PLATFORMS)
                        .filter(([platform]) => used.has(platform))
                        .map(([value, platform]) => ({
                            value,
                            label: platform.name,
                        }))}
                    onChange={(value) => onChange({ ...condition, value })}
                />
            )}

            {(condition.type === 'text' || condition.type === 'item_field') && (
                <ZenInput
                    data-test="flow-condition-text"
                    aria-label="Text to look for"
                    aria-invalid={Boolean(error)}
                    value={
                        typeof condition.value === 'string'
                            ? condition.value
                            : ''
                    }
                    maxLength={200}
                    placeholder="Text to look for"
                    onChange={(event) =>
                        onChange({ ...condition, value: event.target.value })
                    }
                />
            )}

            {condition.type === 'has_image' && (
                <Segmented
                    label="Item has an image"
                    value={condition.value ? 'yes' : 'no'}
                    options={[
                        { value: 'yes', label: 'Has an image' },
                        { value: 'no', label: 'Has no image' },
                    ]}
                    onChange={(value) =>
                        onChange({ ...condition, value: value === 'yes' })
                    }
                />
            )}

            {condition.type === 'time' && (
                <TimeWindowFields
                    window={condition.value as TimeWindow}
                    timezone={timezone}
                    onChange={(value) => onChange({ ...condition, value })}
                />
            )}

            <FieldError message={error} />
        </div>
    );
}

function TimeWindowFields({
    window,
    timezone,
    onChange,
}: {
    window: TimeWindow;
    timezone: string;
    onChange: (window: TimeWindow) => void;
}) {
    return (
        <div className="grid gap-3">
            <MultiPills
                label="Days"
                values={window.days}
                options={WEEKDAYS}
                onChange={(days) =>
                    onChange({
                        ...window,
                        days: [...days].sort((a, b) => a - b),
                    })
                }
            />
            <div className="flex flex-wrap items-center gap-3 text-[15px] text-muted-foreground">
                <span>From</span>
                <ZenInput
                    type="time"
                    aria-label="From"
                    value={window.from}
                    onChange={(event) =>
                        onChange({ ...window, from: event.target.value })
                    }
                    className="w-36"
                />
                <span>to</span>
                <ZenInput
                    type="time"
                    aria-label="To"
                    value={window.to}
                    onChange={(event) =>
                        onChange({ ...window, to: event.target.value })
                    }
                    className="w-36"
                />
                <span>{timezone.replaceAll('_', ' ')} time</span>
            </div>
        </div>
    );
}

/** The pills that add a condition. */
export function AddCondition({
    options,
    onAdd,
}: {
    options: CatalogCondition[];
    onAdd: (definition: CatalogCondition) => void;
}) {
    return (
        <div className="flex flex-wrap gap-1.5">
            {options.map((option) => (
                <Button
                    key={option.type}
                    type="button"
                    variant="outline"
                    size="sm"
                    data-test="flow-condition-add"
                    data-type={option.type}
                    onClick={() => onAdd(option)}
                >
                    <Plus /> {option.label}
                </Button>
            ))}
        </div>
    );
}
