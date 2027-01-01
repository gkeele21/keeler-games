<script setup lang="ts">
import GamePicker from '@/Components/Scorekeeper/GamePicker.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/Scorekeeper/InputLabel.vue';
import TextInput from '@/Components/Scorekeeper/TextInput.vue';
import { HIGHEST_DOUBLE, type DoublesOrder } from '@/dominoes';
import { computed, ref, watch } from 'vue';

interface ScoreField {
    label: string;
    counts_toward_total: boolean;
    color?: string | null;
}

interface TemplateForm {
    name: string;
    game_type_id: number | null;
    new_game_name: string | null;
    target_score: number | null;
    max_rounds: number | null;
    highest_double: number | null;
    doubles_order: DoublesOrder | null;
    low_score_wins: boolean;
    team_based: boolean;
    allow_self_scoring: boolean;
    is_global: boolean;
    score_fields: ScoreField[];
    errors: Record<string, string | undefined>;
}

const props = defineProps<{
    form: TemplateForm;
    games: Array<{ id: number; name: string }>;
    idPrefix?: string;
}>();

const fid = (name: string) => `${props.idPrefix ?? 'tpl'}-${name}`;

// Auto-suggest the template name from the chosen game. Only fills the name
// while it's empty or still our own suggestion — never a hand-typed name.
const lastSuggestion = ref('');
watch(
    () => [props.form.game_type_id, props.form.new_game_name],
    () => {
        const gameName =
            props.form.new_game_name?.trim() ||
            props.games.find((g) => g.id === props.form.game_type_id)?.name ||
            '';
        if (!gameName) return;
        if (
            props.form.name === '' ||
            props.form.name === lastSuggestion.value
        ) {
            props.form.name = gameName;
            lastSuggestion.value = gameName;
        }
    },
);

// Dominoes: having a highest double is what makes it a dominoes game.
const usesDoubles = computed({
    get: () => props.form.highest_double !== null,
    set: (on: boolean) => {
        props.form.highest_double = on ? 12 : null;
        props.form.doubles_order = on ? 'down' : null;
    },
});
const doublesOrders = computed(() => {
    const top = props.form.highest_double ?? 0;
    return [
        {
            value: 'down' as const,
            label: 'Count down in order',
            hint: `Starts at double ${top}, ends at 0`,
        },
        {
            value: 'up' as const,
            label: 'Count up in order',
            hint: `Starts at double 0, ends at ${top}`,
        },
        {
            value: 'pick' as const,
            label: 'Pick each round',
            hint: 'The highest or lowest unused double at the table',
        },
    ];
});

const addField = () => {
    props.form.score_fields.push({
        label: '',
        counts_toward_total: true,
        color: null,
    });
};

const removeField = (index: number) => {
    props.form.score_fields.splice(index, 1);
};
</script>

<template>
    <div class="space-y-4">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div>
                <GamePicker
                    :id="fid('game')"
                    :games="games"
                    v-model:game-type-id="form.game_type_id"
                    v-model:new-name="form.new_game_name"
                />
                <InputError
                    class="mt-1"
                    :message="form.errors.game_type_id ?? form.errors.new_game_name"
                />
            </div>
            <div>
                <InputLabel :for="fid('name')" value="Template name" />
                <TextInput
                    :id="fid('name')"
                    v-model="form.name"
                    type="text"
                    class="mt-1 block w-full"
                    placeholder="e.g. Hearts to 50"
                />
                <p class="mt-1 text-xs text-muted">
                    A game can have more than one template — name this set of
                    rules.
                </p>
                <InputError class="mt-1" :message="form.errors.name" />
            </div>
            <div>
                <InputLabel
                    :for="fid('target')"
                    value="Target score (optional)"
                />
                <input
                    :id="fid('target')"
                    v-model.number="form.target_score"
                    type="number"
                    min="0"
                    class="mt-1 block w-full rounded-lg border-border-strong bg-surface-inset text-body focus:border-primary focus:ring-primary"
                />
                <InputError class="mt-1" :message="form.errors.target_score" />
            </div>
            <div>
                <InputLabel
                    :for="fid('rounds')"
                    value="Max rounds (optional)"
                />
                <input
                    :id="fid('rounds')"
                    v-model.number="form.max_rounds"
                    type="number"
                    min="1"
                    class="mt-1 block w-full rounded-lg border-border-strong bg-surface-inset text-body focus:border-primary focus:ring-primary"
                />
                <InputError class="mt-1" :message="form.errors.max_rounds" />
            </div>
        </div>

        <label class="flex items-center gap-2">
            <input
                v-model="form.low_score_wins"
                type="checkbox"
                class="rounded border-border-strong bg-surface-inset text-primary focus:ring-primary"
            />
            <span class="text-sm text-body">Lowest score wins</span>
        </label>

        <label class="flex items-center gap-2">
            <input
                v-model="form.team_based"
                type="checkbox"
                class="rounded border-border-strong bg-surface-inset text-primary focus:ring-primary"
            />
            <span class="text-sm text-body">Played in teams</span>
        </label>

        <label class="flex items-center gap-2">
            <input
                v-model="form.allow_self_scoring"
                type="checkbox"
                class="rounded border-border-strong bg-surface-inset text-primary focus:ring-primary"
            />
            <span class="text-sm text-body"
                >Players can enter their own scores
                <span class="text-xs text-subtle"
                    >(invited players with accounts edit only their own
                    column)</span
                ></span
            >
        </label>

        <label class="flex items-center gap-2">
            <input
                v-model="form.is_global"
                type="checkbox"
                class="rounded border-border-strong bg-surface-inset text-primary focus:ring-primary"
            />
            <span class="text-sm text-body"
                >Share with all households</span
            >
        </label>

        <!-- Dominoes -->
        <label class="flex items-center gap-2">
            <input
                v-model="usesDoubles"
                type="checkbox"
                class="rounded border-border-strong bg-surface-inset text-primary focus:ring-primary"
            />
            <span class="text-sm text-body"
                >Dominoes: each round starts with a double</span
            >
        </label>
        <div
            v-if="usesDoubles"
            class="space-y-4 rounded-lg border border-border p-4"
        >
            <div>
                <InputLabel
                    :for="fid('highest-double')"
                    value="Highest double"
                />
                <select
                    :id="fid('highest-double')"
                    v-model.number="form.highest_double"
                    class="mt-1 block w-full rounded-lg border-border-strong bg-surface-inset text-body focus:border-primary focus:ring-primary"
                >
                    <option
                        v-for="n in HIGHEST_DOUBLE + 1"
                        :key="n - 1"
                        :value="n - 1"
                    >
                        Double {{ n - 1 }} ({{ n }}
                        {{ n === 1 ? 'round' : 'rounds' }})
                    </option>
                </select>
                <p class="mt-1 text-xs text-muted">
                    You can change this each time you start a game.
                </p>
                <InputError
                    class="mt-1"
                    :message="form.errors.highest_double"
                />
            </div>
            <fieldset>
                <legend class="text-sm font-medium text-muted">
                    Order of rounds
                </legend>
                <div class="mt-2 space-y-2">
                    <label
                        v-for="o in doublesOrders"
                        :key="o.value"
                        class="flex cursor-pointer gap-3 rounded-lg border px-3 py-2"
                        :class="
                            form.doubles_order === o.value
                                ? 'border-primary bg-primary/10'
                                : 'border-border hover:border-muted'
                        "
                    >
                        <input
                            v-model="form.doubles_order"
                            type="radio"
                            :name="fid('doubles-order')"
                            :value="o.value"
                            class="mt-1 border-border-strong bg-surface-inset text-primary focus:ring-primary"
                        />
                        <span>
                            <span
                                class="block text-sm font-semibold text-body"
                                >{{ o.label }}</span
                            >
                            <span class="text-sm text-muted">{{ o.hint }}</span>
                        </span>
                    </label>
                </div>
                <InputError class="mt-1" :message="form.errors.doubles_order" />
            </fieldset>
        </div>

        <!-- Score fields -->
        <div>
            <InputLabel value="Scores tracked each round" />
            <p class="mb-2 text-xs text-muted">
                Add a field for each number you record per round. Only fields
                marked "counts toward total" add up to decide the winner.
            </p>
            <div class="space-y-2">
                <div
                    v-for="(field, i) in form.score_fields"
                    :key="i"
                    class="flex items-center gap-3"
                >
                    <div class="flex shrink-0 items-center gap-1">
                        <input
                            type="color"
                            class="h-8 w-8 cursor-pointer rounded border border-border-strong bg-surface-inset p-0.5"
                            :value="field.color ?? '#cccccc'"
                            title="Score color (optional)"
                            @input="
                                field.color = (
                                    $event.target as HTMLInputElement
                                ).value
                            "
                        />
                        <button
                            v-if="field.color"
                            type="button"
                            class="text-xs text-subtle hover:text-muted"
                            title="Clear color"
                            @click="field.color = null"
                        >
                            clear
                        </button>
                    </div>
                    <TextInput
                        v-model="field.label"
                        type="text"
                        class="block w-full"
                        placeholder="e.g. base, base2, points"
                    />
                    <label
                        class="flex shrink-0 items-center gap-1 text-sm text-body"
                    >
                        <input
                            v-model="field.counts_toward_total"
                            type="checkbox"
                            class="rounded border-border-strong bg-surface-inset text-primary focus:ring-primary"
                        />
                        counts toward total
                    </label>
                    <button
                        v-if="form.score_fields.length > 1"
                        type="button"
                        class="shrink-0 text-sm text-danger hover:text-danger/80"
                        @click="removeField(i)"
                    >
                        Remove
                    </button>
                </div>
            </div>
            <button
                type="button"
                class="mt-2 text-sm font-medium text-primary hover:text-primary-hover"
                @click="addField"
            >
                + Add score field
            </button>
            <InputError class="mt-1" :message="form.errors.score_fields" />
        </div>
    </div>
</template>
