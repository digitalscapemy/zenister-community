import { Plus, X } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { ZenInput } from '@/components/zen/form';
import {
    ChannelPicker,
    Choice,
    FieldBlock,
    MultiPills,
    Segmented,
} from '@/features/flows/builder-fields';
import type { Errors } from '@/features/flows/builder-fields';
import type {
    FlowChannel,
    FlowSource,
    FlowTrigger,
} from '@/features/flows/types';

type Props = {
    trigger: FlowTrigger;
    sources: FlowSource[];
    channels: FlowChannel[];
    errors: Errors;
    onChange: (trigger: FlowTrigger) => void;
    /** Leave the builder for the feeds, to add one. */
    onManageFeeds: () => void;
};

/** The settings of the chosen trigger: its feed, its channels, its keywords. */
export function TriggerFields({
    trigger,
    sources,
    channels,
    errors,
    onChange,
    onManageFeeds,
}: Props) {
    const set = (config: Partial<FlowTrigger['config']>) =>
        onChange({ ...trigger, config: { ...trigger.config, ...config } });

    if (trigger.type === 'source_item_found') {
        return (
            <FieldBlock
                label="Which feed"
                htmlFor="flow-source"
                hint="Only items published after the feed was added set the flow off."
                error={errors['trigger.source_id']}
            >
                {sources.length === 0 ? (
                    <div className="flex flex-wrap items-center gap-3 rounded-2xl border border-white/10 bg-panel-2 px-4 py-3">
                        <p className="text-[15px] text-muted-foreground">
                            You are not following a feed yet.
                        </p>
                        <Button
                            type="button"
                            variant="secondary"
                            size="sm"
                            data-test="flow-add-feed"
                            onClick={onManageFeeds}
                        >
                            <Plus /> Add a feed
                        </Button>
                    </div>
                ) : (
                    <Choice
                        id="flow-source"
                        test="flow-source"
                        value={trigger.config.source_id ?? null}
                        placeholder="Choose a feed"
                        invalid={Boolean(errors['trigger.source_id'])}
                        options={sources.map((source) => ({
                            value: source.id,
                            label: source.title,
                        }))}
                        onChange={(source_id) => set({ source_id })}
                    />
                )}
            </FieldBlock>
        );
    }

    return (
        <div className="grid gap-5">
            {trigger.type === 'message_keyword_matched' && (
                <>
                    <FieldBlock
                        label="Keywords"
                        htmlFor="flow-keyword"
                        hint="Upper and lower case do not matter. A keyword can be a few words."
                        error={errors['trigger.keywords']}
                    >
                        <KeywordInput
                            keywords={trigger.config.keywords ?? []}
                            onChange={(keywords) => set({ keywords })}
                        />
                    </FieldBlock>

                    {(trigger.config.keywords ?? []).length > 1 && (
                        <FieldBlock label="Match">
                            <Segmented
                                label="Match"
                                test="flow-keyword-match"
                                value={trigger.config.match ?? 'any'}
                                options={[
                                    { value: 'any', label: 'Any keyword' },
                                    { value: 'all', label: 'All keywords' },
                                ]}
                                onChange={(match) => set({ match })}
                            />
                        </FieldBlock>
                    )}

                    <FieldBlock label="In" error={errors['trigger.kinds']}>
                        <MultiPills
                            label="Where the keyword is written"
                            test="flow-keyword-kinds"
                            values={trigger.config.kinds ?? []}
                            options={[
                                { value: 'comment', label: 'Comments' },
                                { value: 'dm', label: 'Direct messages' },
                            ]}
                            onChange={(kinds) => set({ kinds })}
                        />
                    </FieldBlock>
                </>
            )}

            <FieldBlock
                label="On which channels"
                error={errors['trigger.channel_ids']}
            >
                <ChannelPicker
                    test="flow-trigger-channels"
                    channels={channels}
                    values={trigger.config.channel_ids ?? []}
                    anyLabel="Any channel"
                    onChange={(channel_ids) => set({ channel_ids })}
                />
            </FieldBlock>
        </div>
    );
}

function KeywordInput({
    keywords,
    onChange,
}: {
    keywords: string[];
    onChange: (keywords: string[]) => void;
}) {
    const [text, setText] = useState('');

    const add = () => {
        const keyword = text.trim();

        if (
            keyword !== '' &&
            !keywords.some(
                (item) => item.toLowerCase() === keyword.toLowerCase(),
            )
        ) {
            onChange([...keywords, keyword]);
        }

        setText('');
    };

    return (
        <div className="grid gap-2.5">
            <div className="flex gap-2">
                <ZenInput
                    id="flow-keyword"
                    data-test="flow-keyword"
                    value={text}
                    maxLength={80}
                    placeholder="price"
                    onChange={(event) => setText(event.target.value)}
                    onBlur={add}
                    onKeyDown={(event) => {
                        if (event.key === 'Enter' || event.key === ',') {
                            event.preventDefault();
                            add();
                        }
                    }}
                />
                <Button
                    type="button"
                    variant="secondary"
                    size="lg"
                    data-test="flow-keyword-add"
                    onClick={add}
                >
                    Add
                </Button>
            </div>
            {keywords.length > 0 && (
                <ul className="flex flex-wrap gap-1.5">
                    {keywords.map((keyword) => (
                        <li
                            key={keyword}
                            className="inline-flex h-9 items-center gap-1 rounded-full border border-(--c)/60 bg-(--c)/15 pr-1 pl-3.5 text-[15px] font-semibold"
                        >
                            {keyword}
                            <button
                                type="button"
                                aria-label={`Remove ${keyword}`}
                                onClick={() =>
                                    onChange(
                                        keywords.filter(
                                            (item) => item !== keyword,
                                        ),
                                    )
                                }
                                className="grid size-7 place-items-center rounded-full text-muted-foreground outline-none hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground"
                            >
                                <X className="size-4" />
                            </button>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}
