import {
    ArrowRight,
    BellRing,
    MessageCircleReply,
    MessageSquarePlus,
    Rss,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { motion } from 'motion/react';
import { triggerSentence } from '@/features/flows/summary';
import type { CatalogAction, FlowRecipe } from '@/features/flows/types';
import { fadeUp, lift } from '@/lib/motion';
import { cn } from '@/lib/utils';

const ICONS: Record<string, LucideIcon> = {
    rss_to_queue: Rss,
    failed_notify: BellRing,
    published_first_comment: MessageSquarePlus,
    keyword_reply: MessageCircleReply,
};

type Props = {
    recipes: FlowRecipe[];
    actions: CatalogAction[];
    onPick: (recipe: FlowRecipe) => void;
};

/** Ready-made flows. Picking one opens the builder with everything but the blanks filled in. */
export function RecipeGallery({ recipes, actions, onPick }: Props) {
    return (
        <motion.section
            variants={fadeUp}
            aria-labelledby="flow-recipes"
            className="grid gap-4"
        >
            <div>
                <h2
                    id="flow-recipes"
                    className="font-display text-2xl leading-tight font-extrabold tracking-[-0.02em]"
                >
                    Start from a recipe
                </h2>
                <p className="mt-1 text-[15px] text-muted-foreground">
                    Each one opens ready to save. You fill in what is yours.
                </p>
            </div>

            <ul className="grid gap-3 sm:grid-cols-2">
                {recipes.map((recipe) => {
                    const Icon = ICONS[recipe.key] ?? Rss;
                    const then = recipe.actions
                        .map(
                            (action) =>
                                actions.find(
                                    (item) => item.type === action.type,
                                )?.label ?? action.type,
                        )
                        .join(', then ');

                    return (
                        <li key={recipe.key}>
                            <motion.button
                                type="button"
                                {...lift}
                                data-test="flow-recipe"
                                data-recipe={recipe.key}
                                onClick={() => onPick(recipe)}
                                className={cn(
                                    'group relative flex h-full w-full flex-col gap-3 overflow-hidden rounded-[22px] border border-white/10 bg-panel/85 p-6 text-left outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                                )}
                            >
                                <span
                                    aria-hidden
                                    className="pointer-events-none absolute -top-16 -right-16 size-44 rounded-full bg-(--c)/25 blur-3xl transition-opacity group-hover:opacity-100 sm:opacity-60"
                                />
                                <span className="relative grid size-12 place-items-center rounded-2xl bg-linear-to-br from-(--c) to-[#ff4d9d] text-[#111]">
                                    <Icon className="size-6" />
                                </span>
                                <span className="relative flex flex-wrap items-center gap-2 font-display text-[22px] leading-tight font-extrabold tracking-[-0.02em]">
                                    {recipe.name}
                                    {!recipe.available && (
                                        <span className="rounded-full border border-warn/40 px-2 py-0.5 font-sans text-[11px] font-semibold tracking-wide text-warn uppercase">
                                            Needs Inbox
                                        </span>
                                    )}
                                </span>
                                <span className="relative text-[15px] text-muted-foreground">
                                    {recipe.description}
                                </span>
                                <span className="relative mt-auto grid gap-1 pt-2 text-sm">
                                    <span>
                                        <span className="font-semibold text-(--c)">
                                            When
                                        </span>{' '}
                                        {triggerSentence(recipe.trigger, {
                                            sources: [],
                                            channels: [],
                                        })}
                                    </span>
                                    <span>
                                        <span className="font-semibold text-(--c)">
                                            Then
                                        </span>{' '}
                                        {then.toLowerCase()}
                                    </span>
                                </span>
                                <span className="relative flex items-center gap-1.5 text-[15px] font-semibold">
                                    {recipe.fill.length > 0
                                        ? `You add: ${recipe.fill.join(', ').toLowerCase()}`
                                        : 'Nothing to fill in'}
                                    <ArrowRight className="size-4 transition-transform group-hover:translate-x-1" />
                                </span>
                            </motion.button>
                        </li>
                    );
                })}
            </ul>
        </motion.section>
    );
}
