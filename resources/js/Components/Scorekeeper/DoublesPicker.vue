<script setup lang="ts">
import InputError from '@/Components/InputError.vue';
import { allDoubles, unusedDoubles } from '@/dominoes';
import { computed, ref, watch } from 'vue';

const props = defineProps<{
    highest: number;
    rounds: Array<{ round_number: number; starting_double: number | null }>;
    /** What a tap is for. Null just shows which doubles are used and left. */
    prompt: string | null;
    cancelable: boolean;
    busy: boolean;
    error?: string;
}>();

defineEmits<{ (e: 'pick', double: number): void; (e: 'cancel'): void }>();

const tiles = computed(() =>
    allDoubles(props.highest).map((double) => ({
        double,
        usedIn:
            props.rounds.find((r) => r.starting_double === double)
                ?.round_number ?? null,
    })),
);
const left = computed(() => unusedDoubles(props.highest, props.rounds).length);

// Opened on purpose (Add round, or tapping a round's double further up a long
// scorecard): make sure the tiles are on screen.
const root = ref<HTMLElement | null>(null);
watch(
    () => props.cancelable,
    (open) => {
        if (open) root.value?.scrollIntoView({ block: 'nearest' });
    },
    { immediate: true, flush: 'post' },
);
</script>

<template>
    <div
        ref="root"
        class="border-t px-4 py-3"
        :class="prompt ? 'border-primary bg-surface-inset' : 'border-border'"
    >
        <div class="flex min-h-[2rem] items-center justify-between gap-3">
            <h4
                class="text-sm font-semibold"
                :class="prompt ? 'text-body' : 'text-muted'"
                aria-live="polite"
            >
                {{ prompt ?? `Doubles left: ${left} of ${highest + 1}` }}
            </h4>
            <button
                v-if="cancelable"
                type="button"
                class="py-1 text-sm text-muted hover:text-body"
                @click="$emit('cancel')"
            >
                Cancel
            </button>
        </div>
        <div class="mt-2 flex flex-wrap gap-x-2 gap-y-1">
            <button
                v-for="t in tiles"
                :key="t.double"
                type="button"
                class="rounded-md text-center focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                :disabled="!prompt || t.usedIn !== null || busy"
                :aria-label="
                    t.usedIn !== null
                        ? `Double ${t.double}, used in round ${t.usedIn}`
                        : `Double ${t.double}`
                "
                @click="$emit('pick', t.double)"
            >
                <span
                    class="flex h-14 w-9 flex-col divide-y rounded-md border text-sm font-bold"
                    :class="
                        t.usedIn !== null
                            ? 'divide-border border-border bg-surface text-subtle'
                            : prompt
                              ? 'divide-primary/45 border-primary bg-primary/15 text-body hover:bg-primary/30'
                              : 'divide-border-strong border-border-strong bg-surface-overlay text-body'
                    "
                >
                    <span
                        v-for="half in 2"
                        :key="half"
                        class="grid flex-1 place-items-center"
                        >{{ t.double }}</span
                    >
                </span>
                <span class="mt-1 block h-4 text-xs text-muted">{{
                    t.usedIn !== null ? `Rd ${t.usedIn}` : ''
                }}</span>
            </button>
        </div>
        <InputError :message="error" />
    </div>
</template>
