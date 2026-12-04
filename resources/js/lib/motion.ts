import type { Transition, Variants } from 'motion/react';

/**
 * Zenister motion presets. Every animation in the app uses these values
 * so movement feels consistent. See the design notes section 6.
 */
export const spring: Transition = {
    type: 'spring',
    stiffness: 380,
    damping: 32,
};

export const ease: Transition = {
    duration: 0.24,
    ease: [0.2, 0.8, 0.2, 1],
};

/** Page enter: fade and rise slightly. */
export const page: Variants = {
    hidden: { opacity: 0, y: 10 },
    show: { opacity: 1, y: 0, transition: ease },
    exit: { opacity: 0, y: -6, transition: { duration: 0.12 } },
};

/** Container that staggers its children in. */
export const stagger: Variants = {
    hidden: {},
    show: { transition: { staggerChildren: 0.045, delayChildren: 0.05 } },
};

/** A child of a `stagger` container. */
export const fadeUp: Variants = {
    hidden: { opacity: 0, y: 14 },
    show: { opacity: 1, y: 0, transition: spring },
};

/** A `stagger` child that also staggers its own children in (a panel holding form rows). */
export const fadeUpStagger: Variants = {
    hidden: { opacity: 0, y: 14 },
    show: {
        opacity: 1,
        y: 0,
        transition: { ...spring, staggerChildren: 0.045, delayChildren: 0.1 },
    },
};

/** A pressable card or tile. */
export const lift = {
    whileHover: { y: -4, scale: 1.01 },
    whileTap: { scale: 0.98 },
    transition: spring,
};
