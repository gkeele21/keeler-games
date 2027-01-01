/** How a dominoes game works through its doubles, one per round. */
export type DoublesOrder = 'down' | 'up' | 'pick';

/** The biggest domino set we support. */
export const HIGHEST_DOUBLE = 15;

/** Every double in the set, highest first. */
export const allDoubles = (highest: number): number[] =>
    Array.from({ length: highest + 1 }, (_, i) => highest - i);

export const unusedDoubles = (
    highest: number,
    rounds: Array<{ starting_double: number | null }>,
): number[] => {
    const used = new Set(rounds.map((r) => r.starting_double));
    return allDoubles(highest).filter((d) => !used.has(d));
};

/** The order alone, for before the set has been chosen. */
export const doublesOrderRule = (order: DoublesOrder | null): string => {
    if (order === 'pick') return 'doubles in any order';
    return order === 'up' ? 'doubles count up from 0' : 'doubles count down to 0';
};

/** Short rule text, e.g. "double 12 down to 0". */
export const doublesRule = (
    highest: number,
    order: DoublesOrder | null,
): string => {
    if (highest === 0) return 'double 0 only';
    if (order === 'pick') return `doubles 0 to ${highest}, any order`;
    return order === 'up'
        ? `double 0 up to ${highest}`
        : `double ${highest} down to 0`;
};
