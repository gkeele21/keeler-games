<script setup lang="ts">
import AddPlayerControl from '@/Components/Scorekeeper/AddPlayerControl.vue';
import InvitePlayerControl, {
    type PendingInvite,
} from '@/Components/Scorekeeper/InvitePlayerControl.vue';
import ScorekeeperLayout from '@/Layouts/ScorekeeperLayout.vue';
import DoublesPicker from '@/Components/Scorekeeper/DoublesPicker.vue';
import RoundDouble from '@/Components/Scorekeeper/RoundDouble.vue';
import DangerButton from '@/Components/Scorekeeper/DangerButton.vue';
import InputLabel from '@/Components/Scorekeeper/InputLabel.vue';
import PrimaryButton from '@/Components/Scorekeeper/PrimaryButton.vue';
import RoundScoreList from '@/Components/Scorekeeper/RoundScoreList.vue';
import SecondaryButton from '@/Components/Scorekeeper/SecondaryButton.vue';
import TextInput from '@/Components/Scorekeeper/TextInput.vue';
import { usePointerReorder } from '@/composables/usePointerReorder';
import { doublesRule, unusedDoubles, type DoublesOrder } from '@/dominoes';
import { playerColorAt } from '@/scorekeeperColors';
import { ListBulletIcon } from '@heroicons/vue/24/outline';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, onMounted, onUnmounted, reactive, ref, watch } from 'vue';

interface ScoreField {
    key: string;
    label: string;
    counts_toward_total: boolean;
    color?: string | null;
}
interface Competitor {
    id: number;
    name: string;
    display_order: number;
    members: Array<{
        id: number;
        name: string;
        has_account: boolean;
        invite: PendingInvite | null;
    }>;
}
interface Round {
    id: number;
    round_number: number;
    starting_double: number | null;
    scores: Record<string, Record<string, number>>;
}

const props = defineProps<{
    game: {
        id: number;
        name: string;
        base_game_type: string | null;
        target_score: number | null;
        low_score_wins: boolean;
        max_rounds: number | null;
        highest_double: number | null;
        doubles_order: DoublesOrder | null;
        is_complete: boolean;
        team_based: boolean;
        allow_self_scoring: boolean;
        started_at: string | null;
        score_fields: ScoreField[];
        household_id: number;
    };
    can: {
        score_all: boolean;
        self_competitor_id: number | null;
    };
    household: { id: number; name: string };
    competitors: Competitor[];
    availablePlayers: Array<{ id: number; name: string }>;
    suggestions: Array<{
        name: string;
        user_id: number | null;
        source: string;
    }>;
    rounds: Round[];
    totals: Record<string, number>;
    fieldSubtotals: Record<string, Record<string, number>>;
    standings: Array<{ competitor_id: number; name: string; total: number; rank: number }>;
    completionMet: boolean;
}>();

const page = usePage();

const fields = computed(() => props.game.score_fields);
const singleField = computed(() => fields.value.length === 1);

// Scorers edit everything; a guest playing in the game edits only their own
// column when the template allowed self-scoring.
const canEditCompetitor = (competitorId: number): boolean =>
    !props.game.is_complete &&
    (props.can.score_all ||
        (props.game.allow_self_scoring &&
            competitorId === props.can.self_competitor_id));
const isEditor = computed(
    () =>
        !props.game.is_complete &&
        (props.can.score_all ||
            (props.game.allow_self_scoring &&
                props.can.self_competitor_id != null)),
);
const countingKeys = computed(() =>
    fields.value.filter((f) => f.counts_toward_total).map((f) => f.key),
);

// This round's total for a competitor (sum of counting fields, from saved scores).
const roundTotal = (round: Round, competitorId: number): number =>
    countingKeys.value.reduce(
        (sum, key) => sum + (Number(round.scores?.[competitorId]?.[key]) || 0),
        0,
    );

// Size each score input to the biggest value that field deals with, so a
// 9,999-point game gets wide cells and a 9-point game gets narrow ones.
const digitsOf = (n: number) => Math.max(1, String(Math.trunc(Math.abs(n))).length);
// Tiers assume spinner-less inputs (see .no-spinner) — sized snugly: a
// 3-digit field fits exactly 999.
const widthForDigits = (d: number) =>
    d <= 2 ? 'w-10' : d === 3 ? 'w-12' : d === 4 ? 'w-14' : d === 5 ? 'w-16' : 'w-20';
const fieldWidths = computed<Record<string, string>>(() => {
    const digits: Record<string, number> = {};
    fields.value.forEach((f) => (digits[f.key] = 2));
    const consider = (key: string, raw: number | string | undefined) => {
        const v = Number(raw);
        if (!Number.isNaN(v) && v !== 0)
            digits[key] = Math.max(digits[key] ?? 2, digitsOf(v));
    };
    props.rounds.forEach((r) =>
        props.competitors.forEach((c) =>
            fields.value.forEach((f) => consider(f.key, r.scores?.[c.id]?.[f.key])),
        ),
    );
    Object.values(inputs).forEach((byComp) =>
        Object.values(byComp).forEach((byField) =>
            fields.value.forEach((f) => consider(f.key, byField[f.key])),
        ),
    );
    if (singleField.value && props.game.target_score != null)
        digits[fields.value[0].key] = Math.max(
            digits[fields.value[0].key],
            digitsOf(props.game.target_score),
        );

    const out: Record<string, string> = {};
    Object.entries(digits).forEach(([k, d]) => (out[k] = widthForDigits(d)));
    return out;
});

// Only the current (latest) round is editable by default; earlier rounds
// render as plain labels. The pencil on a past round unlocks it for fixes.
const currentRoundId = computed(() =>
    props.rounds.length ? props.rounds[props.rounds.length - 1].id : null,
);
const unlockedRounds = reactive(new Set<number>());
const roundHasUnsaved = (roundId: number): boolean =>
    [...dirty].some((k) => k.startsWith(`${roundId}:`));
// A round with unsaved edits stays editable even if it stops being current
// (e.g. a new round gets added mid-typing) so the edits stay visible.
const isRoundEditable = (roundId: number): boolean =>
    roundId === currentRoundId.value ||
    unlockedRounds.has(roundId) ||
    roundHasUnsaved(roundId);
const toggleRoundEdit = (roundId: number) => {
    if (!unlockedRounds.has(roundId)) {
        unlockedRounds.add(roundId);
        return;
    }
    if (
        roundHasUnsaved(roundId) &&
        !confirm('Discard unsaved changes to this round?')
    )
        return;
    // Relock: drop the round's unsaved edits so its labels show saved values.
    unlockedRounds.delete(roundId);
    [...dirty]
        .filter((k) => k.startsWith(`${roundId}:`))
        .forEach((k) => dirty.delete(k));
    const round = props.rounds.find((r) => r.id === roundId);
    if (round) {
        props.competitors.forEach((c) => {
            fields.value.forEach((f) => {
                inputs[roundId][c.id][f.key] =
                    round.scores?.[c.id]?.[f.key] ?? '';
            });
        });
    }
};

// Editable cells: inputs[roundId][competitorId][fieldKey]
const inputs = reactive<
    Record<number, Record<number, Record<string, number | string>>>
>({});
// Cells the user has typed into but not saved — protected from live refresh.
// Reactive so the Save button can enable itself when edits appear.
const dirty = reactive(new Set<string>());
const cellKey = (roundId: number, competitorId: number, fieldKey: string) =>
    `${roundId}:${competitorId}:${fieldKey}`;
// Field keys may themselves contain ':', so split on the first two only.
const parseCellKey = (key: string) => {
    const a = key.indexOf(':');
    const b = key.indexOf(':', a + 1);

    return {
        roundId: Number(key.slice(0, a)),
        competitorId: Number(key.slice(a + 1, b)),
        fieldKey: key.slice(b + 1),
    };
};
const markDirty = (roundId: number, competitorId: number, fieldKey: string) =>
    dirty.add(cellKey(roundId, competitorId, fieldKey));
function sync() {
    props.rounds.forEach((r) => {
        if (!inputs[r.id]) inputs[r.id] = {};
        props.competitors.forEach((c) => {
            if (!inputs[r.id][c.id]) inputs[r.id][c.id] = {};
            fields.value.forEach((f) => {
                // Server values flow in unless the cell has unsaved local edits.
                if (
                    inputs[r.id][c.id][f.key] === undefined ||
                    !dirty.has(cellKey(r.id, c.id, f.key))
                ) {
                    inputs[r.id][c.id][f.key] = r.scores?.[c.id]?.[f.key] ?? '';
                }
            });
        });
    });
}
sync();
watch(() => props.rounds, sync, { deep: true });

// Unsaved cells are also kept in this tab's storage. The live refresh reloads
// the whole page after a deploy, which would otherwise drop typed scores.
const draftKey = `scorecard-draft:${props.game.id}`;
const restoreDraft = () => {
    try {
        const draft: Record<string, number | string> = JSON.parse(
            sessionStorage.getItem(draftKey) ?? '{}',
        );
        Object.entries(draft).forEach(([key, value]) => {
            const { roundId, competitorId, fieldKey } = parseCellKey(key);
            if (inputs[roundId]?.[competitorId]?.[fieldKey] === undefined)
                return;
            if (!canEditCompetitor(competitorId)) return;
            inputs[roundId][competitorId][fieldKey] = value;
            dirty.add(key);
        });
    } catch {
        // No storage, or an unreadable draft: start from the saved scores.
    }
};
restoreDraft();
watch(
    [dirty, inputs],
    () => {
        const draft: Record<string, number | string> = {};
        dirty.forEach((key) => {
            const { roundId, competitorId, fieldKey } = parseCellKey(key);
            draft[key] = inputs[roundId]?.[competitorId]?.[fieldKey] ?? '';
        });
        try {
            if (dirty.size)
                sessionStorage.setItem(draftKey, JSON.stringify(draft));
            else sessionStorage.removeItem(draftKey);
        } catch {
            // Storage unavailable: scores still save normally.
        }
    },
    { deep: true },
);

// Live refresh: poll for other people's saves while the game is in progress.
const deleting = ref(false);
const REFRESH_MS = 5000;
let refreshTimer: ReturnType<typeof setInterval> | null = null;
const refresh = () => {
    if (
        deleting.value ||
        document.hidden ||
        props.game.is_complete ||
        saving.value
    )
        return;
    router.reload({
        only: [
            'rounds',
            'totals',
            'fieldSubtotals',
            'standings',
            'completionMet',
            'competitors',
            'availablePlayers',
            'suggestions',
            'game',
        ],
    });
};
onMounted(() => {
    refreshTimer = setInterval(refresh, REFRESH_MS);
});
onUnmounted(() => {
    if (refreshTimer) clearInterval(refreshTimer);
});

const saving = ref(false);
const saveFailed = ref(false);
// A save asked for while another is in flight runs as soon as that one ends;
// sending both at once would make Inertia drop the first one's result.
let saveAgain = false;
const hasUnsaved = computed(() => dirty.size > 0);

const rules = computed(() => {
    const parts: string[] = [];
    if (props.game.target_score !== null)
        parts.push(`First to ${props.game.target_score}`);
    if (props.game.max_rounds !== null)
        parts.push(`${props.game.max_rounds} rounds`);
    parts.push(
        props.game.low_score_wins ? 'lowest score wins' : 'highest score wins',
    );
    if (props.game.highest_double !== null)
        parts.push(
            doublesRule(props.game.highest_double, props.game.doubles_order),
        );
    if (props.game.team_based) parts.push('teams');
    return parts.join(' · ');
});

// Play date: displayed next to the rules, editable by scorers.
const playedOnLabel = computed(() =>
    props.game.started_at
        ? new Date(`${props.game.started_at}T00:00:00`).toLocaleDateString(
              undefined,
              { year: 'numeric', month: 'short', day: 'numeric' },
          )
        : '',
);
const editingDate = ref(false);
const dateForm = useForm({
    played_at: props.game.started_at ?? new Date().toISOString().slice(0, 10),
});
const startEditDate = () => {
    dateForm.played_at =
        props.game.started_at ?? new Date().toISOString().slice(0, 10);
    editingDate.value = true;
};
const saveDate = () => {
    dateForm.patch(route('scorekeeper.games.playdate.update', props.game.id), {
        preserveScroll: true,
        onSuccess: () => (editingDate.value = false),
    });
};

const winners = computed(() =>
    props.game.is_complete ? props.standings.filter((s) => s.rank === 1) : [],
);

const ordinal = (n: number): string => {
    const suffixes = ['th', 'st', 'nd', 'rd'];
    const v = n % 100;
    return n + (suffixes[(v - 20) % 10] ?? suffixes[v] ?? suffixes[0]);
};

// One color per competitor column, from the shared Scorekeeper palette
// (cycles for large rosters). Rendered as colored score TEXT, not a cell fill.
const colorAt = (i: number) => playerColorAt(i);
const colorIndexFor = (competitorId: number) =>
    props.competitors.findIndex((c) => c.id === competitorId);
const membersFor = (competitorId: number): string =>
    props.competitors
        .find((c) => c.id === competitorId)
        ?.members.map((m) => m.name)
        .join(', ') ?? '';

// Players in this game without an account — invitable even after the game
// completes, so a finished game night can still turn into sign-ups.
const uninvitedMembers = computed(() =>
    props.competitors.flatMap((c) =>
        c.members
            .filter((m) => !m.has_account)
            .map((m) => ({ ...m, competitor: c.name })),
    ),
);

// Colors stay attached to a competitor (by its Manage position), not the column
// slot — so sorting the grid doesn't reshuffle anyone's color. Returns a hex.
const colorFor = (competitorId: number): string =>
    colorAt(colorIndexFor(competitorId));

// View-only column sort. 'manage' = the order set in the Manage section.
// Field sorts use the MOST RECENT round's saved values (not the cumulative
// subtotal); Total sorts by the running total.
const sortBy = ref<string>('manage');
const latestRoundValues = (key: string): Record<number, number> => {
    // Walk back from the newest round to the last one with a saved value for
    // this field, so a just-added (unsaved) round doesn't sort everyone to 0.
    for (let i = props.rounds.length - 1; i >= 0; i--) {
        const r = props.rounds[i];
        const hasAny = props.competitors.some(
            (c) => r.scores?.[c.id]?.[key] != null,
        );
        if (hasAny) {
            const out: Record<number, number> = {};
            props.competitors.forEach(
                (c) => (out[c.id] = Number(r.scores?.[c.id]?.[key]) || 0),
            );
            return out;
        }
    }
    return {};
};
const orderedCompetitors = computed(() => {
    if (sortBy.value === 'manage') return props.competitors;

    if (sortBy.value === 'total') {
        // Leader first, respecting lowest-wins. Ties keep the set order
        // (sort is stable).
        const dir = props.game.low_score_wins ? 1 : -1;
        return [...props.competitors].sort(
            (a, b) =>
                ((props.totals[a.id] ?? 0) - (props.totals[b.id] ?? 0)) * dir,
        );
    }

    // Field sort: latest round's values, highest first. Ties follow the order
    // set at game start, rotated to begin at the field's OVERALL leader.
    const key = sortBy.value;
    const latest = latestRoundValues(key);
    const overall = (c: Competitor) => props.fieldSubtotals[c.id]?.[key] ?? 0;

    let anchor = 0;
    props.competitors.forEach((c, i) => {
        if (overall(c) > overall(props.competitors[anchor])) anchor = i;
    });
    const setIndex = new Map(props.competitors.map((c, i) => [c.id, i]));
    const rotated = (c: Competitor) => {
        const i = setIndex.get(c.id) ?? 0;
        return (i - anchor + props.competitors.length) % props.competitors.length;
    };

    return [...props.competitors].sort(
        (a, b) =>
            (latest[b.id] ?? 0) - (latest[a.id] ?? 0) ||
            rotated(a) - rotated(b),
    );
});

// --- Mid-game roster editing ----------------------------------------------
type AddPayload = {
    player_id?: number;
    new_player_name?: string;
    user_id?: number | null;
    add_to_household?: boolean;
};
const newTeamName = ref('');

const addPlayer = (payload: AddPayload) => {
    router.post(
        route('scorekeeper.games.competitors.store', props.game.id),
        payload,
        { preserveScroll: true },
    );
};
const addTeam = () => {
    if (!newTeamName.value.trim()) return;
    router.post(
        route('scorekeeper.games.competitors.store', props.game.id),
        { name: newTeamName.value },
        { preserveScroll: true, onSuccess: () => (newTeamName.value = '') },
    );
};
const addMemberToTeam = (competitorId: number, payload: AddPayload) => {
    router.post(
        route('scorekeeper.games.competitors.members.add', [
            props.game.id,
            competitorId,
        ]),
        payload,
        { preserveScroll: true },
    );
};
const removeCompetitor = (competitorId: number, label: string) => {
    if (!confirm(`Remove ${label} from the game? Their scores are discarded.`))
        return;
    router.delete(
        route('scorekeeper.games.competitors.destroy', [
            props.game.id,
            competitorId,
        ]),
        { preserveScroll: true },
    );
};
const removeMember = (competitorId: number, playerId: number) => {
    router.delete(
        route('scorekeeper.games.competitors.members.remove', [
            props.game.id,
            competitorId,
            playerId,
        ]),
        { preserveScroll: true },
    );
};
const applyOrder = (ids: number[]) => {
    router.post(
        route('scorekeeper.games.competitors.reorder', props.game.id),
        { competitor_ids: ids },
        { preserveScroll: true },
    );
};
const moveCompetitor = (index: number, direction: -1 | 1) => {
    const target = index + direction;
    if (target < 0 || target >= props.competitors.length) return;
    const ids = props.competitors.map((c) => c.id);
    [ids[index], ids[target]] = [ids[target], ids[index]];
    applyOrder(ids);
};

// Drag-to-reorder from the ⠿ handle (handle-initiated so inner inputs stay
// usable). Pointer events, so it works with a finger on phones too.
const { startDrag, isDragging, isDropTarget } = usePointerReorder(
    (from, to) => {
        const ids = props.competitors.map((c) => c.id);
        const [moved] = ids.splice(from, 1);
        ids.splice(to, 0, moved);
        applyOrder(ids);
    },
);

const addRound = () => {
    if (picksDoubles.value) {
        pickingFor.value = 'new';
        return;
    }
    router.post(
        route('scorekeeper.games.rounds.add', props.game.id),
        {},
        {
            preserveScroll: true,
            onSuccess: () => {
                if (usesRoundEntry.value && isPhone()) startRoundEntry();
            },
        },
    );
};

// --- phone score entry -------------------------------------------------
// With several scores per player the grid is too big for a phone, so phones
// get a list of the round's players with one open at a time. It edits the same
// cells as the grid.
const usesRoundEntry = computed(() => isEditor.value && !singleField.value);
// Matches the `sm` breakpoint the phone buttons hide at.
const isPhone = () => window.matchMedia('(max-width: 639px)').matches;
// Held by id: a round someone else adds must not swap in mid-entry.
const entryRoundId = ref<number | null>(null);
const entryRound = computed(() =>
    usesRoundEntry.value
        ? (props.rounds.find((r) => r.id === entryRoundId.value) ?? null)
        : null,
);
const currentRound = computed(() => props.rounds[props.rounds.length - 1]);
const startRoundEntry = (roundId = currentRoundId.value) => {
    // Scores already typed into the grid are saved on the way in.
    saveAll();
    entryRoundId.value = roundId;
};
const entryPlayers = computed(() =>
    props.competitors.map((c) => ({
        id: c.id,
        name: c.name,
        color: colorFor(c.id),
        members: props.game.team_based ? membersFor(c.id) : '',
        editable: canEditCompetitor(c.id),
    })),
);
const editEntry = (competitorId: number, fieldKey: string, value: string) => {
    if (!entryRound.value) return;
    inputs[entryRound.value.id][competitorId][fieldKey] = value;
    markDirty(entryRound.value.id, competitorId, fieldKey);
};
// Everyone this person can score has something entered in the current round.
const currentRoundEntered = computed(
    () =>
        currentRound.value !== undefined &&
        props.competitors
            .filter((c) => canEditCompetitor(c.id))
            .every((c) =>
                fields.value.some(
                    (f) =>
                        (inputs[currentRound.value.id]?.[c.id]?.[f.key] ??
                            '') !== '',
                ),
            ),
);

// --- dominoes ----------------------------------------------------------
// Each round starts with a double nobody has used yet. In-order games work
// out the next one; otherwise the scorekeeper picks it here.
const usesDoubles = computed(() => props.game.highest_double !== null);
const picksDoubles = computed(
    () => usesDoubles.value && props.game.doubles_order === 'pick',
);
const doublesLeft = computed(() =>
    props.game.highest_double === null
        ? []
        : unusedDoubles(props.game.highest_double, props.rounds),
);
const allDoublesPlayed = computed(
    () => usesDoubles.value && doublesLeft.value.length === 0,
);
const addRoundLabel = computed(() => {
    if (!usesDoubles.value || picksDoubles.value) return 'Add round';
    const next =
        props.game.doubles_order === 'up'
            ? Math.min(...doublesLeft.value)
            : Math.max(...doublesLeft.value);
    return `Add round: double ${next}`;
});

// What the next tapped double is for: a new round, or an existing round's id.
const pickingFor = ref<number | 'new' | null>(null);
const canPickDouble = computed(
    () => props.can.score_all && !props.game.is_complete,
);
// A round without a double yet (round 1 of a picked game) asks right away.
const pickTarget = computed<Round | 'new' | null>(() => {
    if (!canPickDouble.value || !usesDoubles.value) return null;
    if (pickingFor.value !== null && pickingFor.value !== 'new')
        return props.rounds.find((r) => r.id === pickingFor.value) ?? null;
    return (
        props.rounds.find((r) => r.starting_double === null) ?? pickingFor.value
    );
});
const pickPrompt = computed(() => {
    const target = pickTarget.value;
    if (target === null) return null;
    if (target !== 'new' && target.starting_double !== null)
        return `Change round ${target.round_number} from double ${target.starting_double}`;
    const n = target === 'new' ? props.rounds.length + 1 : target.round_number;
    return `Round ${n}: pick the starting double`;
});
const doubleForm = useForm({ double: null as number | null });
const cancelPick = () => {
    pickingFor.value = null;
    doubleForm.clearErrors();
};
const pickDouble = (double: number) => {
    const target = pickTarget.value;
    if (target === null || doubleForm.processing) return;
    doubleForm.double = double;
    const options = { preserveScroll: true, onSuccess: cancelPick };
    if (target === 'new') {
        doubleForm.post(
            route('scorekeeper.games.rounds.add', props.game.id),
            options,
        );
    } else {
        doubleForm.patch(
            route('scorekeeper.games.rounds.double', [props.game.id, target.id]),
            options,
        );
    }
};

// Tab (and Enter, where the keyboard has a return key) moves through all of a
// player's fields before advancing to the next player — the DOM's natural
// order is the opposite, across players per field. After a round's last cell
// it continues into the next round; after the final round it lands on Save.
const cellAt = (key: string) =>
    document.querySelector<HTMLElement>(`[data-cell="${key}"]`);

const stepFromCell = (
    roundId: number,
    competitorId: number,
    fieldKey: string,
    backwards: boolean,
): HTMLElement | null => {
    const cells = orderedCompetitors.value
        .filter((c) => canEditCompetitor(c.id))
        .flatMap((c) => fields.value.map((f) => ({ c: c.id, f: f.key })));
    const idx = cells.findIndex(
        (cell) => cell.c === competitorId && cell.f === fieldKey,
    );
    if (idx === -1) return null;

    const next = backwards ? cells[idx - 1] : cells[idx + 1];
    if (next) return cellAt(`${roundId}:${next.c}:${next.f}`);
    if (backwards) return null;

    // Continue into the next round that's open for editing (locked past
    // rounds have no inputs to land on).
    const ri = props.rounds.findIndex((r) => r.id === roundId);
    const nextRound = props.rounds
        .slice(ri + 1)
        .find((r) => isRoundEditable(r.id));

    return nextRound && cells[0]
        ? cellAt(`${nextRound.id}:${cells[0].c}:${cells[0].f}`)
        : document.querySelector<HTMLElement>('[data-save-all]');
};

const onScoreTab = (
    e: KeyboardEvent,
    roundId: number,
    competitorId: number,
    fieldKey: string,
) => {
    const target = stepFromCell(roundId, competitorId, fieldKey, e.shiftKey);
    if (target) {
        e.preventDefault();
        target.focus();
    }
};

const onScoreEnter = (
    roundId: number,
    competitorId: number,
    fieldKey: string,
) => stepFromCell(roundId, competitorId, fieldKey, false)?.focus();

// --- sign toggle -------------------------------------------------------
// The score inputs ask for the compact numeric keypad, which on iOS has no
// minus key. The focused row's label cell grows a ± button instead; it stays
// on screen because the browser keeps the focused input in view.
const focusedCell = ref<string | null>(null);
const onCellFocus = (key: string) => (focusedCell.value = key);
const onCellBlur = (key: string) => {
    // Focus lands on the next cell before blur fires here, so only clear if
    // nothing else claimed it — otherwise the ± would vanish mid-move.
    setTimeout(() => {
        if (focusedCell.value === key) focusedCell.value = null;
    }, 0);
};
// True while a cell in this round/field row holds focus (any competitor).
const rowHasFocus = (roundId: number, fieldKey: string): boolean =>
    focusedCell.value?.startsWith(`${roundId}:`) === true &&
    focusedCell.value?.endsWith(`:${fieldKey}`) === true;
const toggleFocusedSign = () => {
    const key = focusedCell.value;
    if (!key) return;
    const { roundId: rid, competitorId: cid, fieldKey } = parseCellKey(key);
    const current = Number(inputs[rid]?.[cid]?.[fieldKey]);
    // Nothing to flip on an empty cell — type the digits first, then tap ±.
    if (!current) return;
    inputs[rid][cid][fieldKey] = String(-current);
    markDirty(rid, cid, fieldKey);
    cellAt(key)?.focus();
};

const saveAll = () => {
    if (saving.value) {
        saveAgain = true;
        return;
    }
    const rounds: Record<
        number,
        Record<number, Record<string, number | null>>
    > = {};
    // Send only the cells this device actually edited. Submitting untouched
    // cells too would push our own (possibly seconds-stale) view of them over
    // whatever another player just saved from their phone — that's how a save
    // used to wipe everyone else's scores. The server merges what arrives.
    // What each key was worth at submit time, so edits typed while the save
    // is in flight keep their unsaved flag instead of being dropped.
    const submitted = new Map<string, number | null>();
    dirty.forEach((key) => {
        const { roundId, competitorId, fieldKey } = parseCellKey(key);
        // Locked past rounds and other people's columns can't be submitted
        // even if a stale dirty flag survives.
        if (!isRoundEditable(roundId)) return;
        if (!canEditCompetitor(competitorId)) return;

        const v = inputs[roundId]?.[competitorId]?.[fieldKey];
        const value =
            v === '' || v === null || v === undefined ? null : Number(v);
        if (!rounds[roundId]) rounds[roundId] = {};
        if (!rounds[roundId][competitorId]) rounds[roundId][competitorId] = {};
        rounds[roundId][competitorId][fieldKey] = value;
        submitted.set(key, value);
    });
    if (!submitted.size) return;

    saving.value = true;
    let saved = false;
    router.patch(
        route('scorekeeper.games.scores.update', props.game.id),
        { rounds },
        {
            preserveScroll: true,
            onFinish: () => {
                saving.value = false;
                saveFailed.value = !saved;
                if (saveAgain) {
                    saveAgain = false;
                    saveAll();
                }
            },
            onSuccess: () => {
                saved = true;
                // The server now holds these values, so let the live refresh
                // own them again — but only the ones that still match what we
                // sent. A cell retyped mid-flight stays unsaved.
                submitted.forEach((value, key) => {
                    const { roundId, competitorId, fieldKey } =
                        parseCellKey(key);
                    const v = inputs[roundId]?.[competitorId]?.[fieldKey];
                    const now =
                        v === '' || v === null || v === undefined
                            ? null
                            : Number(v);
                    if (now === value) dirty.delete(key);
                });
                // Past rounds opened for fixes lock back up once their edits
                // are safely saved.
                [...unlockedRounds]
                    .filter((id) => !roundHasUnsaved(id))
                    .forEach((id) => unlockedRounds.delete(id));
            },
        },
    );
};

const completeGame = () => {
    if (!confirm('Complete this game? No more scores can be entered.')) return;
    router.post(
        route('scorekeeper.games.complete', props.game.id),
        {},
        { preserveScroll: true },
    );
};

// Same game, same people, same order: opens a fresh scorecard at round 1.
const playAgainForm = useForm({});
const playAgainError = computed(
    () => (playAgainForm.errors as Record<string, string>).play_again,
);
const playAgain = () => {
    // The device's own calendar day, not UTC (which is already tomorrow
    // on a US game night).
    const now = new Date();
    const pad = (n: number) => String(n).padStart(2, '0');
    const today = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
    playAgainForm
        .transform(() => ({ played_at: today }))
        .post(route('scorekeeper.games.play-again', props.game.id));
};

const deleteGame = () => {
    if (
        !confirm(
            'Delete this game? It will be discarded permanently, along with its rounds and scores.',
        )
    )
        return;
    // Pause the live-refresh poll: once the game is deleted server-side, a
    // poll against this page would 404 before the redirect lands.
    deleting.value = true;
    router.delete(route('scorekeeper.games.destroy', props.game.id), {
        onError: () => (deleting.value = false),
    });
};
</script>

<template>
    <Head :title="game.name" />

    <ScorekeeperLayout :household="household" tab="games">
        <div class="py-8">
            <div class="space-y-6 px-4 sm:px-6 lg:px-8">
                <div class="flex items-baseline gap-3">
                    <Link
                        :href="
                            route(
                                'scorekeeper.households.games.index',
                                game.household_id,
                            )
                        "
                        class="text-sm text-muted hover:text-body"
                        >&larr; Games</Link
                    >
                    <h2
                        class="text-xl font-semibold leading-tight text-body"
                    >
                        {{ game.name }}
                    </h2>
                    <span class="text-sm text-muted">{{ rules }}</span>
                    <span
                        class="flex items-center gap-1.5 text-sm text-muted"
                    >
                        <template v-if="!editingDate">
                            <span v-if="playedOnLabel">· {{ playedOnLabel }}</span>
                            <button
                                v-if="can.score_all"
                                type="button"
                                class="text-subtle hover:text-primary"
                                title="Edit play date"
                                @click="startEditDate"
                            >
                                ✎
                            </button>
                        </template>
                        <template v-else>
                            <input
                                v-model="dateForm.played_at"
                                type="date"
                                class="rounded-md border-border-strong bg-surface text-body py-0.5 text-sm shadow-sm focus:border-primary focus:ring-primary"
                            />
                            <button
                                type="button"
                                class="font-medium text-primary hover:text-primary-hover disabled:opacity-40"
                                :disabled="dateForm.processing"
                                @click="saveDate"
                            >
                                Save
                            </button>
                            <button
                                type="button"
                                class="text-subtle hover:text-muted"
                                @click="editingDate = false"
                            >
                                Cancel
                            </button>
                        </template>
                    </span>
                </div>
                <div
                    v-if="page.props.flash?.success"
                    class="rounded-lg border border-primary/30 bg-primary/10 p-4 text-sm text-primary"
                >
                    {{ page.props.flash.success }}
                </div>

                <!-- Winner banner -->
                <div
                    v-if="game.is_complete"
                    class="rounded-lg border border-gold/40 bg-gold/10 p-4 text-gold"
                >
                    <div class="flex items-center justify-between gap-3">
                        <div>
                            <span class="font-semibold">
                                {{ winners.length > 1 ? 'Tie:' : 'Winner:' }}
                            </span>
                            {{ winners.map((w) => w.name).join(', ') }}
                            <span v-if="winners.length"
                                >({{ winners[0].total }})</span
                            >
                        </div>
                        <PrimaryButton
                            v-if="can.score_all"
                            type="button"
                            class="shrink-0"
                            :disabled="playAgainForm.processing"
                            @click="playAgain"
                            >Play again</PrimaryButton
                        >
                    </div>
                    <p v-if="playAgainError" class="mt-2 text-sm text-danger">
                        {{ playAgainError }}
                    </p>
                </div>

                <!-- Completion suggestion -->
                <div
                    v-else-if="completionMet"
                    class="flex items-center justify-between rounded-lg border border-warning/30 bg-warning/10 p-4 text-warning"
                >
                    <span>A completion condition has been met.</span>
                    <PrimaryButton v-if="can.score_all" @click="completeGame"
                        >Complete game</PrimaryButton
                    >
                </div>

                <!-- Standings -->
                <div class="overflow-hidden bg-surface rounded-lg border border-border">
                    <h3
                        class="border-b px-6 py-3 text-lg font-medium text-body"
                    >
                        Standings
                    </h3>
                    <ol class="divide-y divide-border">
                        <li
                            v-for="s in standings"
                            :key="s.competitor_id"
                            class="flex items-center gap-3 px-6 py-3"
                        >
                            <span
                                class="inline-flex min-w-[2.75rem] justify-center rounded-full px-2 py-0.5 text-sm font-semibold"
                                :class="
                                    s.rank === 1
                                        ? 'bg-gold text-surface-inset'
                                        : 'bg-surface-overlay text-muted'
                                "
                                >{{ ordinal(s.rank) }}</span
                            >
                            <span
                                class="h-3 w-3 shrink-0 rounded-full"
                                :style="{
                                    backgroundColor: colorFor(s.competitor_id),
                                }"
                            ></span>
                            <span
                                class="w-36 truncate font-medium text-body"
                                >{{ s.name }}</span
                            >
                            <span
                                class="w-14 text-right font-semibold tabular-nums text-body"
                                >{{ s.total }}</span
                            >
                            <span
                                v-if="
                                    game.team_based &&
                                    membersFor(s.competitor_id)
                                "
                                class="text-sm text-muted"
                                >{{ membersFor(s.competitor_id) }}</span
                            >
                        </li>
                    </ol>
                </div>

                <!-- Score grid -->
                <div class="overflow-hidden bg-surface rounded-lg border border-border">
                    <div
                        v-if="rounds.length"
                        class="flex items-center gap-3 border-b px-4 py-2 text-sm"
                    >
                        <span
                            v-if="!game.is_complete"
                            class="flex items-center gap-1.5 text-xs text-subtle"
                            title="Scores refresh automatically"
                        >
                            <span
                                class="h-2 w-2 animate-pulse rounded-full bg-success"
                            ></span>
                            Live
                        </span>
                        <label
                            for="sort-by"
                            class="sr-only text-muted sm:not-sr-only"
                            >Sort by</label>
                        <select
                            id="sort-by"
                            v-model="sortBy"
                            class="min-w-0 flex-1 rounded-md sm:flex-none border-border-strong bg-surface text-body text-sm shadow-sm focus:border-primary focus:ring-primary"
                        >
                            <option value="manage">Order set in Manage</option>
                            <option value="total">Total</option>
                            <template v-if="!singleField">
                                <option
                                    v-for="f in fields"
                                    :key="f.key"
                                    :value="f.key"
                                >
                                    {{ f.label }} (latest round)
                                </option>
                            </template>
                        </select>
                        <PrimaryButton
                            v-if="isEditor"
                            class="ml-auto shrink-0"
                            data-save-all
                            :disabled="saving || !hasUnsaved"
                            @click="saveAll"
                            >{{ saving ? 'Saving…' : 'Save scores' }}</PrimaryButton
                        >
                    </div>
                    <div class="max-h-[70vh] overflow-auto overscroll-x-contain">
                        <table class="min-w-full divide-y divide-border text-sm">
                            <thead>
                                <tr>
                                    <!-- Rd and the field labels stay frozen at
                                         the left edge so a wide multi-field
                                         game keeps its row headings on screen
                                         while the player columns scroll. The
                                         52px offset below is this cell's
                                         width: w-9 content + px-2 padding. -->
                                    <th
                                        class="sticky left-0 top-0 z-30 w-[52px] bg-surface px-2 py-3 text-left font-medium text-muted"
                                    >
                                        Rd
                                    </th>
                                    <th
                                        v-if="!singleField"
                                        class="sticky left-[52px] top-0 z-30 bg-surface px-2 py-3"
                                    ></th>
                                    <th
                                        v-for="c in orderedCompetitors"
                                        :key="c.id"
                                        class="sticky top-0 z-20 bg-surface px-2 py-3 text-left font-semibold"
                                        :style="{ color: colorFor(c.id) }"
                                    >
                                        <div class="flex items-center gap-1.5">
                                            <span
                                                class="h-2 w-2 shrink-0 rounded-full"
                                                :style="{ backgroundColor: colorFor(c.id) }"
                                            ></span>
                                            {{ c.name }}
                                        </div>
                                        <div
                                            v-if="game.team_based"
                                            class="text-xs font-normal text-muted"
                                        >
                                            {{ c.members.map((m) => m.name).join(', ') }}
                                        </div>
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-border">
                                <template v-for="r in rounds" :key="r.id">
                                <!-- Single field: one row per round -->
                                <tr v-if="singleField">
                                    <td
                                        class="sticky left-0 z-10 w-[52px] bg-surface px-2 py-2 align-top font-medium text-body"
                                    >
                                        <span class="flex w-9 items-center gap-1">
                                            {{ r.round_number }}
                                            <button
                                                v-if="
                                                    isEditor &&
                                                    r.id !== currentRoundId
                                                "
                                                type="button"
                                                :class="
                                                    unlockedRounds.has(r.id)
                                                        ? 'text-primary hover:text-primary-hover'
                                                        : 'text-subtle hover:text-primary'
                                                "
                                                :title="
                                                    unlockedRounds.has(r.id)
                                                        ? 'Done editing this round'
                                                        : 'Edit this round'
                                                "
                                                @click="toggleRoundEdit(r.id)"
                                            >
                                                ✎
                                            </button>
                                        </span>
                                        <RoundDouble
                                            v-if="r.starting_double !== null"
                                            :value="r.starting_double"
                                            :round-number="r.round_number"
                                            :editable="canPickDouble"
                                            @edit="pickingFor = r.id"
                                        />
                                    </td>
                                    <td
                                        v-for="c in orderedCompetitors"
                                        :key="c.id"
                                        class="px-2 py-2 align-top"
                                    >
                                        <template
                                            v-if="
                                                canEditCompetitor(c.id) &&
                                                isRoundEditable(r.id)
                                            "
                                        >
                                            <input
                                                v-model="
                                                    inputs[r.id][c.id][
                                                        fields[0].key
                                                    ]
                                                "
                                                type="number"
                                                inputmode="numeric"
                                                enterkeyhint="next"
                                                :data-cell="`${r.id}:${c.id}:${fields[0].key}`"
                                                @input="
                                                    markDirty(
                                                        r.id,
                                                        c.id,
                                                        fields[0].key,
                                                    )
                                                "
                                                @focus="
                                                    onCellFocus(
                                                        `${r.id}:${c.id}:${fields[0].key}`,
                                                    )
                                                "
                                                @blur="
                                                    onCellBlur(
                                                        `${r.id}:${c.id}:${fields[0].key}`,
                                                    )
                                                "
                                                @keydown.tab="
                                                    onScoreTab(
                                                        $event,
                                                        r.id,
                                                        c.id,
                                                        fields[0].key,
                                                    )
                                                "
                                                @keydown.enter.prevent="
                                                    onScoreEnter(
                                                        r.id,
                                                        c.id,
                                                        fields[0].key,
                                                    )
                                                "
                                                :style="{ color: colorFor(c.id) }"
                                                class="no-spinner rounded-md border-border-strong bg-surface-inset px-2 text-sm font-semibold focus:border-primary focus:ring-primary"
                                                :class="fieldWidths[fields[0].key]"
                                            />
                                            <button
                                                v-if="
                                                    focusedCell ===
                                                    `${r.id}:${c.id}:${fields[0].key}`
                                                "
                                                type="button"
                                                class="ml-1 inline-flex h-5 w-5 items-center justify-center rounded border border-border-strong align-middle text-xs font-semibold text-muted hover:border-primary hover:text-primary"
                                                title="Make this score negative"
                                                @pointerdown.prevent
                                                @click="toggleFocusedSign"
                                            >
                                                ±
                                            </button>
                                            <span
                                                v-else
                                                class="ml-1 inline-block h-5 w-5 align-middle"
                                                aria-hidden="true"
                                            ></span>
                                        </template>
                                        <span
                                            v-else
                                            class="font-semibold"
                                            :style="{ color: colorFor(c.id) }"
                                            >{{
                                                r.scores?.[c.id]?.[
                                                    fields[0].key
                                                ] ?? '—'
                                            }}</span
                                        >
                                    </td>
                                </tr>

                                <!-- Multi field: pad layout — labels once on
                                     the left, one sub-row per field -->
                                <template v-else>
                                    <tr v-for="(f, fi) in fields" :key="f.key">
                                        <td
                                            v-if="fi === 0"
                                            :rowspan="fields.length"
                                            class="sticky left-0 z-10 w-[52px] bg-surface px-2 py-2 align-top font-medium text-body"
                                        >
                                            <span
                                                class="flex w-9 items-center gap-1"
                                            >
                                                {{ r.round_number }}
                                                <button
                                                    v-if="
                                                        isEditor &&
                                                        r.id !== currentRoundId
                                                    "
                                                    type="button"
                                                    :class="
                                                        unlockedRounds.has(r.id)
                                                            ? 'text-primary hover:text-primary-hover'
                                                            : 'text-subtle hover:text-primary'
                                                    "
                                                    :title="
                                                        unlockedRounds.has(r.id)
                                                            ? 'Done editing this round'
                                                            : 'Edit this round'
                                                    "
                                                    @click="
                                                        toggleRoundEdit(r.id)
                                                    "
                                                >
                                                    ✎
                                                </button>
                                            </span>
                                            <button
                                                v-if="usesRoundEntry"
                                                type="button"
                                                class="-ml-2 grid h-11 w-11 place-items-center rounded-lg text-muted hover:text-primary sm:hidden"
                                                :aria-label="`Edit round ${r.round_number} one player at a time`"
                                                title="Edit one player at a time"
                                                @click="startRoundEntry(r.id)"
                                            >
                                                <ListBulletIcon
                                                    class="h-5 w-5"
                                                />
                                            </button>
                                            <RoundDouble
                                                v-if="r.starting_double !== null"
                                                :value="r.starting_double"
                                                :round-number="r.round_number"
                                                :editable="canPickDouble"
                                                @edit="pickingFor = r.id"
                                            />
                                        </td>
                                        <td
                                            class="sticky left-[52px] z-10 whitespace-nowrap bg-surface px-2 py-1"
                                        >
                                            <span
                                                class="flex max-w-[9rem] items-center gap-1.5 text-sm text-muted sm:max-w-none"
                                            >
                                                <span
                                                    v-if="f.color"
                                                    class="h-2.5 w-2.5 shrink-0 rounded-full"
                                                    :style="{
                                                        backgroundColor:
                                                            f.color,
                                                    }"
                                                ></span>
                                                <span
                                                    class="min-w-0 truncate"
                                                    :title="f.label"
                                                    >{{ f.label }}</span
                                                >
                                                <!-- Sign flip for the cell
                                                     being edited in this row;
                                                     the numeric keypad has no
                                                     minus key. The slot is
                                                     always reserved so the
                                                     frozen column never
                                                     reflows mid-typing. -->
                                                <button
                                                    v-if="rowHasFocus(r.id, f.key)"
                                                    type="button"
                                                    class="ml-auto flex h-5 w-5 shrink-0 items-center justify-center rounded border border-border-strong text-xs font-semibold text-muted hover:border-primary hover:text-primary"
                                                    title="Make this score negative"
                                                    @pointerdown.prevent
                                                    @click="toggleFocusedSign"
                                                >
                                                    ±
                                                </button>
                                                <span
                                                    v-else
                                                    class="ml-auto h-5 w-5 shrink-0"
                                                    aria-hidden="true"
                                                ></span>
                                            </span>
                                        </td>
                                        <td
                                            v-for="c in orderedCompetitors"
                                            :key="c.id"
                                            class="px-2 py-1"
                                        >
                                            <input
                                                v-if="
                                                    canEditCompetitor(c.id) &&
                                                    isRoundEditable(r.id)
                                                "
                                                v-model="
                                                    inputs[r.id][c.id][f.key]
                                                "
                                                type="number"
                                                inputmode="numeric"
                                                enterkeyhint="next"
                                                :data-cell="`${r.id}:${c.id}:${f.key}`"
                                                @input="
                                                    markDirty(r.id, c.id, f.key)
                                                "
                                                @focus="
                                                    onCellFocus(
                                                        `${r.id}:${c.id}:${f.key}`,
                                                    )
                                                "
                                                @blur="
                                                    onCellBlur(
                                                        `${r.id}:${c.id}:${f.key}`,
                                                    )
                                                "
                                                @keydown.tab="
                                                    onScoreTab(
                                                        $event,
                                                        r.id,
                                                        c.id,
                                                        f.key,
                                                    )
                                                "
                                                @keydown.enter.prevent="
                                                    onScoreEnter(
                                                        r.id,
                                                        c.id,
                                                        f.key,
                                                    )
                                                "
                                                :style="{ color: colorFor(c.id) }"
                                                class="no-spinner rounded-md border-border-strong bg-surface-inset px-2 text-sm font-semibold focus:border-primary focus:ring-primary"
                                                :class="fieldWidths[f.key]"
                                            />
                                            <span
                                                v-else
                                                :style="{ color: colorFor(c.id) }"
                                                >{{
                                                    r.scores?.[c.id]?.[f.key] ??
                                                    '—'
                                                }}</span
                                            >
                                        </td>
                                    </tr>
                                    <tr class="text-sm">
                                        <td
                                            colspan="2"
                                            class="sticky left-0 z-10 bg-surface px-2 py-1 font-medium text-muted"
                                        >
                                            Round total
                                        </td>
                                        <td
                                            v-for="c in orderedCompetitors"
                                            :key="c.id"
                                            class="px-2 py-1 font-semibold"
                                            :style="{ color: colorFor(c.id) }"
                                        >
                                            {{ roundTotal(r, c.id) }}
                                        </td>
                                    </tr>
                                </template>
                                </template>
                                <tr
                                    v-if="rounds.length === 0"
                                    class="text-muted"
                                >
                                    <td
                                        :colspan="
                                            competitors.length +
                                            (singleField ? 1 : 2)
                                        "
                                        class="px-4 py-6 text-center"
                                    >
                                        No rounds yet — add the first round to
                                        start scoring.
                                    </td>
                                </tr>
                            </tbody>
                            <tfoot>
                                <tr>
                                    <td
                                        :colspan="singleField ? 1 : 2"
                                        class="sticky left-0 z-10 border-t-2 border-border-strong bg-surface px-2 py-3 align-top font-semibold text-body"
                                    >
                                        Total
                                    </td>
                                    <td
                                        v-for="c in orderedCompetitors"
                                        :key="c.id"
                                        class="border-t-2 border-border-strong px-2 py-3 align-top"
                                        :style="{ color: colorFor(c.id) }"
                                    >
                                        <div class="font-bold">
                                            {{ totals[c.id] ?? 0 }}
                                        </div>
                                    </td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                    <DoublesPicker
                        v-if="
                            game.highest_double !== null &&
                            !game.is_complete &&
                            (picksDoubles || pickTarget !== null)
                        "
                        :highest="game.highest_double"
                        :rounds="rounds"
                        :prompt="pickPrompt"
                        :cancelable="pickingFor !== null"
                        :busy="doubleForm.processing"
                        :error="doubleForm.errors.double"
                        @pick="pickDouble"
                        @cancel="cancelPick"
                    />
                    <!-- Phones, several scores per player: enter the round one
                         player at a time. Only the next step is green, and
                         saving scores typed into the grid comes first. -->
                    <div
                        v-if="usesRoundEntry"
                        class="flex flex-wrap items-center gap-2 border-t px-4 py-3 sm:hidden"
                    >
                        <PrimaryButton
                            v-if="hasUnsaved || saving"
                            type="button"
                            class="min-h-[48px] w-full justify-center"
                            :disabled="saving"
                            @click="saveAll"
                            >{{
                                saving ? 'Saving…' : 'Save scores'
                            }}</PrimaryButton
                        >
                        <template v-if="can.score_all">
                            <component
                                :is="
                                    hasUnsaved ||
                                    (currentRound && !currentRoundEntered)
                                        ? SecondaryButton
                                        : PrimaryButton
                                "
                                v-if="!allDoublesPlayed"
                                type="button"
                                class="min-h-[48px] justify-center"
                                :disabled="pickTarget !== null || saving"
                                @click="addRound"
                                >{{ addRoundLabel }}</component
                            >
                            <p v-else class="text-sm text-muted">
                                Every double has been played.
                            </p>
                        </template>
                        <component
                            :is="
                                hasUnsaved || currentRoundEntered
                                    ? SecondaryButton
                                    : PrimaryButton
                            "
                            v-if="currentRound"
                            type="button"
                            class="min-h-[48px] flex-1 justify-center whitespace-nowrap"
                            @click="startRoundEntry()"
                            >{{
                                currentRoundEntered
                                    ? `Edit round ${currentRound.round_number}`
                                    : `Enter round ${currentRound.round_number} scores`
                            }}</component
                        >
                    </div>
                    <div
                        v-if="isEditor"
                        class="items-center gap-3 border-t px-4 py-3"
                        :class="usesRoundEntry ? 'hidden sm:flex' : 'flex'"
                    >
                        <template v-if="can.score_all">
                            <PrimaryButton
                                v-if="!allDoublesPlayed"
                                :disabled="pickTarget !== null || saving"
                                @click="addRound"
                                >{{ addRoundLabel }}</PrimaryButton
                            >
                            <p v-else class="text-sm text-muted">
                                Every double has been played.
                            </p>
                        </template>
                        <PrimaryButton
                            class="ml-auto"
                            :disabled="saving || !hasUnsaved"
                            @click="saveAll"
                            >{{
                                saving ? 'Saving…' : 'Save scores'
                            }}</PrimaryButton
                        >
                    </div>
                </div>

                <!-- Manage players / teams (in progress only) -->
                <div
                    v-if="!game.is_complete && can.score_all"
                    class="overflow-hidden bg-surface rounded-lg border border-border"
                >
                    <h3
                        class="border-b px-6 py-3 text-lg font-medium text-body"
                    >
                        {{ game.team_based ? 'Manage teams' : 'Manage players' }}
                    </h3>

                    <!-- Team-based -->
                    <div
                        v-if="game.team_based"
                        class="space-y-3 px-6 py-4"
                    >
                        <div
                            v-for="(c, ci) in competitors"
                            :key="c.id"
                            class="rounded-md border border-border p-3"
                            :class="{
                                'ring-2 ring-primary': isDropTarget(ci),
                                'opacity-50': isDragging(ci),
                            }"
                            :data-reorder-index="ci"
                        >
                            <div class="flex items-center justify-between">
                                <span
                                    class="flex items-center gap-2 font-medium text-body"
                                >
                                    <span
                                        class="-m-2 cursor-grab touch-none select-none p-2 text-lg leading-none text-subtle active:cursor-grabbing"
                                        title="Drag to reorder"
                                        aria-hidden="true"
                                        @pointerdown="startDrag(ci, $event)"
                                        >⠿</span
                                    >
                                    <span
                                        class="h-3 w-3 rounded-full"
                                        :style="{
                                            backgroundColor: colorAt(ci),
                                        }"
                                    ></span>
                                    {{ c.name }}
                                </span>
                                <div class="flex items-center gap-3">
                                    <div class="flex gap-1">
                                        <button
                                            type="button"
                                            class="rounded border border-border px-1.5 text-muted hover:bg-surface-elevated disabled:cursor-not-allowed disabled:opacity-30"
                                            :disabled="ci === 0"
                                            title="Move up"
                                            @click="moveCompetitor(ci, -1)"
                                        >
                                            ↑
                                        </button>
                                        <button
                                            type="button"
                                            class="rounded border border-border px-1.5 text-muted hover:bg-surface-elevated disabled:cursor-not-allowed disabled:opacity-30"
                                            :disabled="ci === competitors.length - 1"
                                            title="Move down"
                                            @click="moveCompetitor(ci, 1)"
                                        >
                                            ↓
                                        </button>
                                    </div>
                                    <button
                                        type="button"
                                        class="text-sm text-danger hover:text-danger/80 disabled:cursor-not-allowed disabled:opacity-40"
                                        :disabled="competitors.length <= 2"
                                        @click="removeCompetitor(c.id, c.name)"
                                    >
                                        Remove team
                                    </button>
                                </div>
                            </div>
                            <ul class="mt-2 space-y-1">
                                <li
                                    v-for="m in c.members"
                                    :key="m.id"
                                    class="flex items-center justify-between gap-3 text-sm"
                                >
                                    <span class="text-body">{{
                                        m.name
                                    }}</span>
                                    <span class="flex min-w-0 flex-wrap items-center justify-end gap-x-3 gap-y-1">
                                        <InvitePlayerControl
                                            v-if="!m.has_account"
                                            :household-id="household.id"
                                            :player-id="m.id"
                                            :invite="m.invite"
                                        />
                                        <button
                                            type="button"
                                            class="text-danger hover:text-danger/80 disabled:cursor-not-allowed disabled:opacity-40"
                                            :disabled="c.members.length <= 1"
                                            @click="removeMember(c.id, m.id)"
                                        >
                                            Remove
                                        </button>
                                    </span>
                                </li>
                            </ul>
                            <div class="mt-2">
                                <AddPlayerControl
                                    :available-players="availablePlayers"
                                    :suggestions="suggestions"
                                    @add="(p) => addMemberToTeam(c.id, p)"
                                />
                            </div>
                        </div>

                        <div class="flex items-end gap-2 border-t pt-3">
                            <div class="flex-1">
                                <InputLabel for="new-team" value="Add a team" />
                                <TextInput
                                    id="new-team"
                                    v-model="newTeamName"
                                    type="text"
                                    class="mt-1 block w-full"
                                    placeholder="Team name"
                                />
                            </div>
                            <SecondaryButton
                                type="button"
                                :disabled="!newTeamName.trim()"
                                @click="addTeam"
                                >Add team</SecondaryButton
                            >
                        </div>
                    </div>

                    <!-- Individual -->
                    <div v-else class="space-y-3 px-6 py-4">
                        <ul class="space-y-1">
                            <li
                                v-for="(c, ci) in competitors"
                                :key="c.id"
                                class="flex items-center justify-between rounded text-sm"
                                :class="{
                                    'ring-2 ring-primary': isDropTarget(ci),
                                    'opacity-50': isDragging(ci),
                                }"
                                :data-reorder-index="ci"
                            >
                                <span
                                    class="flex items-center gap-2 text-body"
                                >
                                    <span
                                        class="cursor-grab touch-none select-none px-2 py-1.5 text-lg leading-none text-subtle active:cursor-grabbing"
                                        title="Drag to reorder"
                                        aria-hidden="true"
                                        @pointerdown="startDrag(ci, $event)"
                                        >⠿</span
                                    >
                                    <span
                                        class="h-3 w-3 rounded-full"
                                        :style="{
                                            backgroundColor: colorAt(ci),
                                        }"
                                    ></span>
                                    {{ c.name }}
                                </span>
                                <div class="flex min-w-0 flex-wrap items-center justify-end gap-x-3 gap-y-1">
                                    <InvitePlayerControl
                                        v-if="
                                            c.members[0] &&
                                            !c.members[0].has_account
                                        "
                                        :household-id="household.id"
                                        :player-id="c.members[0].id"
                                        :invite="c.members[0].invite"
                                    />
                                    <div class="flex gap-1">
                                        <button
                                            type="button"
                                            class="rounded border border-border px-1.5 text-muted hover:bg-surface-elevated disabled:cursor-not-allowed disabled:opacity-30"
                                            :disabled="ci === 0"
                                            title="Move up"
                                            @click="moveCompetitor(ci, -1)"
                                        >
                                            ↑
                                        </button>
                                        <button
                                            type="button"
                                            class="rounded border border-border px-1.5 text-muted hover:bg-surface-elevated disabled:cursor-not-allowed disabled:opacity-30"
                                            :disabled="ci === competitors.length - 1"
                                            title="Move down"
                                            @click="moveCompetitor(ci, 1)"
                                        >
                                            ↓
                                        </button>
                                    </div>
                                    <button
                                        type="button"
                                        class="text-danger hover:text-danger/80 disabled:cursor-not-allowed disabled:opacity-40"
                                        :disabled="competitors.length <= 2"
                                        @click="removeCompetitor(c.id, c.name)"
                                    >
                                        Remove
                                    </button>
                                </div>
                            </li>
                        </ul>
                        <div class="border-t pt-3">
                            <AddPlayerControl
                                :available-players="availablePlayers"
                                :suggestions="suggestions"
                                label="Add a player"
                                @add="addPlayer"
                            />
                        </div>
                    </div>
                </div>

                <!-- Invite players from a completed game -->
                <div
                    v-if="
                        game.is_complete &&
                        can.score_all &&
                        uninvitedMembers.length
                    "
                    class="overflow-hidden bg-surface rounded-lg border border-border"
                >
                    <div class="border-b px-6 py-4">
                        <h3 class="text-lg font-medium text-body">
                            Invite players
                        </h3>
                        <p class="mt-1 text-sm text-muted">
                            These players don't have accounts yet — invite them
                            and they'll see this game (and their scores) when
                            they sign up.
                        </p>
                    </div>
                    <ul class="divide-y divide-border">
                        <li
                            v-for="m in uninvitedMembers"
                            :key="m.id"
                            class="flex items-center justify-between gap-3 px-6 py-3"
                        >
                            <span class="text-body">
                                {{ m.name }}
                                <span
                                    v-if="game.team_based"
                                    class="text-sm text-subtle"
                                    >· {{ m.competitor }}</span
                                >
                            </span>
                            <InvitePlayerControl
                                :household-id="household.id"
                                :player-id="m.id"
                                :invite="m.invite"
                            />
                        </li>
                    </ul>
                </div>

                <!-- Actions (scorekeepers only) -->
                <div v-if="can.score_all" class="flex items-center gap-3">
                    <SecondaryButton
                        v-if="!game.is_complete"
                        @click="completeGame"
                        >Complete game</SecondaryButton
                    >
                    <DangerButton class="ml-auto" @click="deleteGame"
                        >Delete game</DangerButton
                    >
                </div>
            </div>
        </div>

        <!-- Covers the screen; outside the spaced stack so it gets no margin -->
        <RoundScoreList
            v-if="entryRound"
            :key="entryRound.id"
            :game-name="game.name"
            :round-number="entryRound.round_number"
            :fields="fields"
            :players="entryPlayers"
            :values="inputs[entryRound.id] ?? {}"
            :saving="saving"
            :save-failed="saveFailed"
            :has-unsaved="hasUnsaved"
            @edit="editEntry"
            @save="saveAll"
            @close="entryRoundId = null"
        />
    </ScorekeeperLayout>
</template>

<style>
/* Hide the native number-input spinners on score cells to save width. */
.no-spinner::-webkit-outer-spin-button,
.no-spinner::-webkit-inner-spin-button {
    -webkit-appearance: none;
    margin: 0;
}
.no-spinner {
    -moz-appearance: textfield;
    appearance: textfield;
}
</style>
