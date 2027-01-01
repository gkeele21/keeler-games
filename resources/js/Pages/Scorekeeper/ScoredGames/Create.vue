<script setup lang="ts">
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/Scorekeeper/InputLabel.vue';
import Modal from '@/Components/Modal.vue';
import PlayerBubble from '@/Components/Scorekeeper/PlayerBubble.vue';
import PrimaryButton from '@/Components/Scorekeeper/PrimaryButton.vue';
import ScorekeeperLayout from '@/Layouts/ScorekeeperLayout.vue';
import SecondaryButton from '@/Components/Scorekeeper/SecondaryButton.vue';
import TextInput from '@/Components/Scorekeeper/TextInput.vue';
import TemplateFormFields from '@/Components/Scorekeeper/TemplateFormFields.vue';
import {
    doublesOrderRule,
    doublesRule,
    HIGHEST_DOUBLE,
    type DoublesOrder,
} from '@/dominoes';
import { Head, useForm } from '@inertiajs/vue3';
import { computed, nextTick, ref } from 'vue';

interface Template {
    id: number;
    name: string;
    target_score: number | null;
    low_score_wins: boolean;
    max_rounds: number | null;
    highest_double: number | null;
    doubles_order: DoublesOrder | null;
    team_based: boolean;
    score_fields: Array<{ label: string; counts_toward_total: boolean }>;
}

interface Person {
    id: number;
    name: string;
}

const props = defineProps<{
    household: { id: number; name: string };
    templates: Template[];
    games: Array<{ id: number; name: string }>;
    players: Person[];
    /** Who played the most recent game, in playing order. */
    lastGroup: {
        team_based: boolean;
        competitors: Array<{ name: string; players: Person[] }>;
    } | null;
}>();

// Local calendar date: toISOString() is UTC, which is already tomorrow on a
// US game night.
const localToday = () => {
    const now = new Date();
    const pad = (n: number) => String(n).padStart(2, '0');
    return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
};

const form = useForm({
    game_template_id: null as number | null,
    played_at: localToday(), // backdatable
    highest_double: null as number | null, // dominoes only
    player_ids: [] as number[],
    teams: [] as Array<{ name: string; player_ids: number[] }>,
});

// --- Step 1: the game ------------------------------------------------------
const step = ref<1 | 2>(1);
const showDate = ref(false);

const selectedTemplate = computed(() =>
    props.templates.find((t) => t.id === form.game_template_id),
);
const isTeamBased = computed(() => !!selectedTemplate.value?.team_based);

const rules = (t: Template) => {
    const parts: string[] = [];
    if (t.team_based) parts.push('Teams');
    parts.push(t.low_score_wins ? 'Low score wins' : 'High score wins');
    if (t.target_score !== null) parts.push(`to ${t.target_score}`);
    if (t.max_rounds !== null)
        parts.push(`${t.max_rounds} ${t.max_rounds === 1 ? 'round' : 'rounds'}`);
    if (t.highest_double !== null)
        parts.push(doublesOrderRule(t.doubles_order));
    return parts.join(' · ');
};

const goToStep = (n: 1 | 2) => {
    step.value = n;
    nextTick(() => window.scrollTo({ top: 0 }));
};

const chooseGame = (id: number) => {
    // A different game starts from its own set; coming back to the same one
    // keeps what was chosen.
    if (id !== form.game_template_id) {
        form.highest_double =
            props.templates.find((t) => t.id === id)?.highest_double ?? null;
    }
    form.game_template_id = id;
    form.clearErrors();
    dealUnassigned();
    goToStep(2);
};

// --- Step 2: who's playing -------------------------------------------------
// In the order they were added, which becomes the playing order.
const picks = ref<Array<{ id: number; teamId: number | null }>>([]);

const teams = ref<Array<{ id: number; name: string }>>([
    { id: 1, name: 'Team 1' },
    { id: 2, name: 'Team 2' },
]);
let nextTeamId = 3;
const activeTeamId = ref(1);

// The last group can include one-off guests who aren't on the roster list.
const people = computed(() => {
    const byId = new Map<number, string>();
    props.lastGroup?.competitors.forEach((c) =>
        c.players.forEach((p) => byId.set(p.id, p.name)),
    );
    props.players.forEach((p) => byId.set(p.id, p.name));
    return byId;
});
const nameOf = (id: number) => people.value.get(id) ?? 'Player';

const isPicked = (id: number) => picks.value.some((p) => p.id === id);
const available = computed(() => props.players.filter((p) => !isPicked(p.id)));
const onTeam = (teamId: number) =>
    picks.value.filter((p) => p.teamId === teamId);

const addPick = (id: number) => {
    if (isPicked(id)) return;
    picks.value.push({
        id,
        teamId: isTeamBased.value ? activeTeamId.value : null,
    });
};
const removePick = (id: number) => {
    picks.value = picks.value.filter((p) => p.id !== id);
};

// People picked without a team (for an individual game, or from an individual
// last group) get dealt to the smallest team when the game needs teams.
function dealUnassigned() {
    if (!isTeamBased.value) return;
    picks.value.forEach((pick) => {
        if (pick.teamId !== null) return;
        pick.teamId = teams.value.reduce((a, b) =>
            onTeam(b.id).length < onTeam(a.id).length ? b : a,
        ).id;
    });
}

const addTeam = () => {
    const id = nextTeamId++;
    teams.value.push({ id, name: `Team ${teams.value.length + 1}` });
    activeTeamId.value = id;
};
const removeTeam = (id: number) => {
    teams.value = teams.value.filter((t) => t.id !== id);
    picks.value = picks.value.filter((p) => p.teamId !== id);
    if (activeTeamId.value === id) activeTeamId.value = teams.value[0].id;
};

// --- Same group as last time -----------------------------------------------
const lastPlayers = computed(
    () => props.lastGroup?.competitors.flatMap((c) => c.players) ?? [],
);

const useLastGroup = () => {
    const last = props.lastGroup;
    if (!last) return;
    if (last.team_based && isTeamBased.value) {
        teams.value = last.competitors.map((c) => ({
            id: nextTeamId++,
            name: c.name,
        }));
        picks.value = last.competitors.flatMap((c, i) =>
            c.players.map((p) => ({ id: p.id, teamId: teams.value[i].id })),
        );
        while (teams.value.length < 2) addTeam();
        activeTeamId.value = teams.value[0].id;
    } else {
        picks.value = lastPlayers.value.map((p) => ({ id: p.id, teamId: null }));
        dealUnassigned();
    }
};

// --- Start -----------------------------------------------------------------
const blocker = computed(() => {
    if (picks.value.length < 2) return 'Pick at least 2 players';
    if (!isTeamBased.value) return null;
    if (teams.value.some((t) => onTeam(t.id).length === 0))
        return 'Each team needs a player';
    if (teams.value.some((t) => !t.name.trim())) return 'Each team needs a name';
    return null;
});

const submit = () => {
    if (blocker.value || form.processing) return;
    form.transform((values) => ({
        ...values,
        player_ids: isTeamBased.value ? [] : picks.value.map((p) => p.id),
        teams: isTeamBased.value
            ? teams.value.map((t) => ({
                  name: t.name,
                  player_ids: onTeam(t.id).map((p) => p.id),
              }))
            : [],
    })).post(route('scorekeeper.households.games.store', props.household.id));
};

// --- Someone new (stays on this page) --------------------------------------
const addingNew = ref(false);
const playerForm = useForm({ name: '' });
const openNewPlayer = () => {
    addingNew.value = true;
    nextTick(() => document.getElementById('new-player')?.focus());
};
const addPlayer = () => {
    if (!playerForm.name.trim() || playerForm.processing) return;
    const existingIds = props.players.map((p) => p.id);
    playerForm.post(
        route('scorekeeper.households.players.store', props.household.id),
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: (page) => {
                const players =
                    (page.props as { players?: Person[] }).players ?? [];
                const created = players.find((p) => !existingIds.includes(p.id));
                if (created) addPick(created.id);
                playerForm.reset();
            },
        },
    );
};

// --- New game type (modal on step 1) ---------------------------------------
const showTemplateModal = ref(false);
const tplForm = useForm({
    name: '',
    game_type_id: null as number | null,
    new_game_name: null as string | null,
    target_score: null as number | null,
    low_score_wins: false,
    max_rounds: null as number | null,
    highest_double: null as number | null,
    doubles_order: null as DoublesOrder | null,
    team_based: false,
    allow_self_scoring: false,
    is_global: false,
    score_fields: [{ label: 'Score', counts_toward_total: true, color: null }],
});

const openTemplateModal = () => {
    tplForm.reset();
    tplForm.clearErrors();
    showTemplateModal.value = true;
};

const createTemplate = () => {
    const existingIds = props.templates.map((t) => t.id);
    tplForm.post(
        route('scorekeeper.households.templates.store', props.household.id),
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: (page) => {
                const templates =
                    ((page.props as { templates?: Array<{ id: number }> })
                        .templates) ?? [];
                const created = templates.find(
                    (t) => !existingIds.includes(t.id),
                );
                if (created) chooseGame(created.id);
                showTemplateModal.value = false;
                tplForm.reset();
            },
        },
    );
};
</script>

<template>
    <Head title="New game" />

    <ScorekeeperLayout :household="household" tab="games">
        <div class="py-6 sm:py-10">
            <div class="mx-auto max-w-2xl px-4 sm:px-6 lg:px-8">
                <!-- Step 1: the game -->
                <section
                    v-if="step === 1"
                    class="rounded-lg border border-border bg-surface p-4 sm:p-6"
                >
                    <div class="flex items-baseline justify-between gap-3">
                        <h2 class="text-xl font-semibold text-body">
                            What are you playing?
                        </h2>
                        <span class="shrink-0 text-sm text-muted"
                            >Step 1 of 2</span
                        >
                    </div>

                    <div class="mt-4 space-y-2">
                        <button
                            v-for="t in templates"
                            :key="t.id"
                            type="button"
                            class="flex w-full items-center gap-3 rounded-lg border px-4 py-3 text-left transition focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                            :class="
                                t.id === form.game_template_id
                                    ? 'border-primary bg-primary/10'
                                    : 'border-border hover:border-muted'
                            "
                            @click="chooseGame(t.id)"
                        >
                            <span class="min-w-0 flex-1">
                                <span class="block font-semibold text-body">{{
                                    t.name
                                }}</span>
                                <span class="text-sm text-muted">{{
                                    rules(t)
                                }}</span>
                            </span>
                            <svg
                                class="h-4 w-4 shrink-0 text-muted"
                                viewBox="0 0 20 20"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                                aria-hidden="true"
                            >
                                <path d="M8 4l6 6-6 6" />
                            </svg>
                        </button>

                        <button
                            type="button"
                            class="w-full rounded-lg border border-dashed border-border-strong px-4 py-3 text-left font-semibold text-primary hover:border-primary focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                            @click="openTemplateModal"
                        >
                            + New game type
                        </button>
                    </div>
                </section>

                <!-- Step 2: who's playing -->
                <form v-else @submit.prevent="submit">
                    <div
                        class="rounded-lg border border-border bg-surface p-4 sm:p-6"
                    >
                        <div class="flex items-center justify-between gap-3">
                            <button
                                type="button"
                                class="py-1 text-sm text-muted hover:text-body"
                                @click="goToStep(1)"
                            >
                                ← Change game
                            </button>
                            <span class="shrink-0 text-sm text-muted"
                                >Step 2 of 2</span
                            >
                        </div>
                        <h2 class="mt-1 text-xl font-semibold text-body">
                            {{ selectedTemplate?.name }}
                        </h2>
                        <p
                            v-if="selectedTemplate"
                            class="text-sm text-muted"
                        >
                            {{ rules(selectedTemplate) }}
                        </p>
                        <InputError
                            class="mt-1"
                            :message="form.errors.game_template_id"
                        />

                        <!-- Play date -->
                        <p v-if="!showDate" class="mt-1 text-sm text-muted">
                            Playing today ·
                            <button
                                type="button"
                                class="py-1 font-semibold text-primary hover:text-primary-hover"
                                @click="showDate = true"
                            >
                                Change date
                            </button>
                        </p>
                        <div v-else class="mt-3">
                            <InputLabel for="played-at" value="Play date" />
                            <input
                                id="played-at"
                                v-model="form.played_at"
                                type="date"
                                class="mt-1 block rounded-lg border-border-strong bg-surface-inset text-body focus:border-primary focus:ring-primary"
                            />
                        </div>
                        <InputError
                            class="mt-1"
                            :message="form.errors.played_at"
                        />

                        <!-- Dominoes: which set is on the table -->
                        <div
                            v-if="
                                selectedTemplate &&
                                selectedTemplate.highest_double !== null &&
                                form.highest_double !== null
                            "
                            class="mt-4"
                        >
                            <InputLabel
                                for="highest-double"
                                value="Highest double in your set"
                            />
                            <select
                                id="highest-double"
                                v-model.number="form.highest_double"
                                class="mt-1 block w-full rounded-lg border-border-strong bg-surface-inset text-body focus:border-primary focus:ring-primary"
                            >
                                <option
                                    v-for="n in HIGHEST_DOUBLE + 1"
                                    :key="n - 1"
                                    :value="n - 1"
                                >
                                    Double {{ n - 1 }}
                                </option>
                            </select>
                            <p class="mt-1 text-xs text-muted">
                                {{ form.highest_double + 1 }}
                                {{
                                    form.highest_double === 0
                                        ? 'round'
                                        : 'rounds'
                                }}:
                                {{
                                    doublesRule(
                                        form.highest_double,
                                        selectedTemplate.doubles_order,
                                    )
                                }}
                            </p>
                            <InputError
                                class="mt-1"
                                :message="form.errors.highest_double"
                            />
                        </div>

                        <!-- Same group as last time -->
                        <button
                            v-if="lastGroup"
                            type="button"
                            class="mt-5 w-full rounded-lg border border-border-strong bg-surface-overlay px-4 py-3 text-left hover:bg-surface-elevated focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                            @click="useLastGroup"
                        >
                            <span class="block font-semibold text-body"
                                >Same group as last time</span
                            >
                            <span class="text-sm text-muted">{{
                                lastPlayers.map((p) => p.name).join(', ')
                            }}</span>
                        </button>

                        <!-- Playing: individuals -->
                        <div v-if="!isTeamBased" class="mt-5">
                            <h3 class="text-sm font-medium text-muted">
                                Playing ({{ picks.length }})
                            </h3>
                            <div
                                class="mt-2 flex min-h-[4rem] flex-wrap content-start gap-2 rounded-lg border border-border bg-surface-inset p-3"
                            >
                                <PlayerBubble
                                    v-for="(p, i) in picks"
                                    :key="p.id"
                                    :name="nameOf(p.id)"
                                    :position="i + 1"
                                    @remove="removePick(p.id)"
                                />
                                <p
                                    v-if="picks.length === 0"
                                    class="self-center text-sm text-muted"
                                >
                                    Tap names below to add them.
                                </p>
                            </div>
                            <p class="mt-1 text-xs text-muted">
                                Add people in the order they'll play.
                            </p>
                        </div>

                        <!-- Playing: teams -->
                        <div v-else class="mt-5">
                            <div class="flex items-center justify-between">
                                <h3 class="text-sm font-medium text-muted">
                                    Teams, in playing order
                                </h3>
                                <button
                                    type="button"
                                    class="py-1 text-sm font-medium text-primary hover:text-primary-hover"
                                    @click="addTeam"
                                >
                                    + Add team
                                </button>
                            </div>
                            <div class="mt-2 space-y-3">
                                <div
                                    v-for="team in teams"
                                    :key="team.id"
                                    class="cursor-pointer rounded-lg border p-3"
                                    :class="
                                        team.id === activeTeamId
                                            ? 'border-primary bg-surface-inset'
                                            : 'border-border'
                                    "
                                    @click="activeTeamId = team.id"
                                >
                                    <div class="flex items-center gap-3">
                                        <TextInput
                                            v-model="team.name"
                                            type="text"
                                            class="block w-full min-w-0"
                                            placeholder="Team name"
                                            aria-label="Team name"
                                            @focus="activeTeamId = team.id"
                                        />
                                        <button
                                            type="button"
                                            class="shrink-0 py-1 text-sm"
                                            :class="
                                                team.id === activeTeamId
                                                    ? 'text-primary'
                                                    : 'text-muted hover:text-body'
                                            "
                                            :aria-pressed="
                                                team.id === activeTeamId
                                            "
                                        >
                                            {{
                                                team.id === activeTeamId
                                                    ? 'Adding here'
                                                    : 'Add here'
                                            }}
                                        </button>
                                        <button
                                            v-if="teams.length > 2"
                                            type="button"
                                            class="shrink-0 py-1 text-sm text-danger hover:text-danger/80"
                                            @click.stop="removeTeam(team.id)"
                                        >
                                            Remove
                                        </button>
                                    </div>
                                    <div
                                        class="mt-2 flex min-h-[2.5rem] flex-wrap gap-2"
                                    >
                                        <PlayerBubble
                                            v-for="p in onTeam(team.id)"
                                            :key="p.id"
                                            :name="nameOf(p.id)"
                                            @remove="removePick(p.id)"
                                        />
                                    </div>
                                </div>
                            </div>
                        </div>
                        <InputError
                            class="mt-1"
                            :message="form.errors.player_ids ?? form.errors.teams"
                        />

                        <!-- Everyone else -->
                        <div class="mt-5">
                            <h3 class="text-sm font-medium text-muted">
                                Tap to add
                            </h3>
                            <div class="mt-2 flex flex-wrap gap-2">
                                <button
                                    v-for="p in available"
                                    :key="p.id"
                                    type="button"
                                    class="inline-flex min-h-[2.5rem] max-w-full items-center rounded-full border border-border-strong px-4 text-body hover:border-muted focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                                    :aria-label="`Add ${p.name}`"
                                    @click="addPick(p.id)"
                                >
                                    <span class="mr-2 text-muted">+</span>
                                    <span class="truncate">{{ p.name }}</span>
                                </button>
                                <p
                                    v-if="available.length === 0"
                                    class="text-sm text-muted"
                                >
                                    {{
                                        players.length === 0
                                            ? 'No players in the household yet.'
                                            : 'Everyone is playing.'
                                    }}
                                </p>
                            </div>

                            <button
                                v-if="!addingNew"
                                type="button"
                                class="mt-3 py-1 font-semibold text-primary hover:text-primary-hover"
                                @click="openNewPlayer"
                            >
                                + Someone new
                            </button>
                            <div v-else class="mt-3">
                                <InputLabel
                                    for="new-player"
                                    value="New player's name"
                                />
                                <div class="mt-1 flex gap-2">
                                    <TextInput
                                        id="new-player"
                                        v-model="playerForm.name"
                                        type="text"
                                        class="block w-full min-w-0"
                                        placeholder="Name"
                                        @keydown.enter.prevent="addPlayer"
                                    />
                                    <SecondaryButton
                                        :disabled="
                                            !playerForm.name.trim() ||
                                            playerForm.processing
                                        "
                                        @click="addPlayer"
                                        >Add</SecondaryButton
                                    >
                                </div>
                                <InputError
                                    class="mt-1"
                                    :message="playerForm.errors.name"
                                />
                            </div>
                        </div>
                    </div>

                    <PrimaryButton
                        class="mt-4 min-h-[2.75rem] w-full justify-center"
                        :disabled="blocker !== null || form.processing"
                    >
                        {{
                            blocker ?? `Start game with ${picks.length} players`
                        }}
                    </PrimaryButton>
                </form>
            </div>
        </div>

        <!-- New game type, without leaving the New Game flow -->
        <Modal :show="showTemplateModal" @close="showTemplateModal = false">
            <form class="space-y-4 bg-surface p-6 text-body" @submit.prevent="createTemplate">
                <h3 class="text-lg font-medium text-body">
                    New game type
                </h3>
                <TemplateFormFields
                    :form="tplForm"
                    :games="games"
                    id-prefix="modal"
                />
                <div class="flex justify-end gap-3">
                    <SecondaryButton
                        type="button"
                        @click="showTemplateModal = false"
                        >Cancel</SecondaryButton
                    >
                    <PrimaryButton :disabled="tplForm.processing"
                        >Create and choose players</PrimaryButton
                    >
                </div>
            </form>
        </Modal>
    </ScorekeeperLayout>
</template>
