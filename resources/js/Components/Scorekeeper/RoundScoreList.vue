<script setup lang="ts">
import PrimaryButton from '@/Components/Scorekeeper/PrimaryButton.vue';
import SecondaryButton from '@/Components/Scorekeeper/SecondaryButton.vue';
import { computed, nextTick, onMounted, onUnmounted, ref } from 'vue';

// Phone score entry for games with several scores per player: the whole round
// as a list, with one player open at a time. The scorecard owns the values and
// the saving; this only shows them and reports edits.
interface Field {
    key: string;
    label: string;
    counts_toward_total: boolean;
    color?: string | null;
}
interface Player {
    id: number;
    name: string;
    color: string;
    members: string;
    editable: boolean;
}

const props = defineProps<{
    gameName: string;
    roundNumber: number;
    fields: Field[];
    players: Player[];
    values: Record<number, Record<string, number | string>>;
    saving: boolean;
    saveFailed: boolean;
    hasUnsaved: boolean;
}>();
const emit = defineEmits<{
    edit: [competitorId: number, fieldKey: string, value: string];
    save: [];
    close: [];
}>();

const entered = (id: number): boolean =>
    props.fields.some((f) => (props.values[id]?.[f.key] ?? '') !== '');
const roundTotal = (id: number): number =>
    props.fields
        .filter((f) => f.counts_toward_total)
        .reduce((sum, f) => sum + (Number(props.values[id]?.[f.key]) || 0), 0);

const editable = computed(() => props.players.filter((p) => p.editable));
const openId = ref<number | null>(null);
const nextPlayer = computed(() => {
    const i = editable.value.findIndex((p) => p.id === openId.value);
    return i === -1 ? null : (editable.value[i + 1] ?? null);
});

const list = ref<HTMLElement | null>(null);
const inputFor = (fieldKey: string | undefined) =>
    [
        ...(list.value?.querySelectorAll<HTMLInputElement>('input[data-field]') ??
            []),
    ].find((el) => el.dataset.field === fieldKey);

// Bring the open player fully into the space above the keyboard.
const revealOpen = () => {
    const box = list.value;
    const panel = box?.querySelector<HTMLElement>('[data-open]');
    if (!box || !panel) return;
    const b = box.getBoundingClientRect();
    const p = panel.getBoundingClientRect();
    if (p.top < b.top || p.height > b.height) box.scrollTop += p.top - b.top;
    else if (p.bottom > b.bottom) box.scrollTop += p.bottom - b.bottom;
};

const lastField = ref<string | undefined>();
const open = async (id: number) => {
    openId.value = id;
    lastField.value = props.fields[0]?.key;
    await nextTick();
    // Focus in the same tap, so the phone keeps its keyboard up.
    inputFor(lastField.value)?.focus({ preventScroll: true });
    revealOpen();
};
const goTo = (id: number) => {
    emit('save');
    open(id);
};
const next = () => {
    if (nextPlayer.value) goTo(nextPlayer.value.id);
    else close();
};
const close = () => {
    emit('save');
    emit('close');
};

const onEnter = (index: number) => {
    const field = props.fields[index + 1];
    if (field) inputFor(field.key)?.focus({ preventScroll: true });
    else next();
};

// The numeric keypad has no minus key on iPhones.
const flipSign = () => {
    const key = lastField.value;
    if (openId.value === null || key === undefined) return;
    const current = Number(props.values[openId.value]?.[key]);
    if (current) emit('edit', openId.value, key, String(-current));
};

// A phone keyboard covers the page rather than resizing it, so follow the part
// of the screen that is still visible.
const frame = ref<Record<string, string>>({ top: '0px', height: '100%' });
const fitToScreen = async () => {
    const vv = window.visualViewport;
    if (!vv) return;
    frame.value = { top: `${vv.offsetTop}px`, height: `${vv.height}px` };
    await nextTick();
    revealOpen();
};
let previousOverflow = '';
onMounted(() => {
    previousOverflow = document.documentElement.style.overflow;
    document.documentElement.style.overflow = 'hidden';
    fitToScreen();
    window.visualViewport?.addEventListener('resize', fitToScreen);
    window.visualViewport?.addEventListener('scroll', fitToScreen);
    const first =
        editable.value.find((p) => !entered(p.id)) ?? editable.value[0];
    if (first) open(first.id);
});
onUnmounted(() => {
    document.documentElement.style.overflow = previousOverflow;
    window.visualViewport?.removeEventListener('resize', fitToScreen);
    window.visualViewport?.removeEventListener('scroll', fitToScreen);
});
</script>

<template>
    <div
        class="fixed inset-x-0 z-50 flex flex-col bg-surface text-body"
        :style="frame"
        role="dialog"
        aria-modal="true"
        :aria-label="`Round ${roundNumber} scores`"
        @keydown.esc="close"
    >
        <div
            class="flex shrink-0 items-center gap-2 border-b border-border bg-surface-header py-1 pl-4 pr-1"
        >
            <span class="truncate font-semibold">{{ gameName }}</span>
            <span class="shrink-0 text-sm text-muted"
                >Round {{ roundNumber }}</span
            >
            <span class="ml-auto shrink-0 text-sm" aria-live="polite">
                <span v-if="saving" class="text-muted">Saving…</span>
                <button
                    v-else-if="saveFailed && hasUnsaved"
                    type="button"
                    class="min-h-[44px] font-semibold text-danger"
                    @pointerdown.prevent
                    @click="emit('save')"
                >
                    Not saved. Retry
                </button>
            </span>
            <button
                type="button"
                class="grid h-11 w-11 shrink-0 place-items-center rounded-lg text-xl text-muted hover:text-body"
                aria-label="Back to scoreboard"
                @click="close"
            >
                ✕
            </button>
        </div>

        <div
            ref="list"
            class="min-h-0 flex-1 overflow-y-auto overscroll-contain"
        >
            <template v-for="p in players" :key="p.id">
                <div
                    v-if="p.id === openId && p.editable"
                    data-open
                    class="border-b border-border bg-surface-elevated px-4 py-2"
                >
                    <div class="flex items-center gap-2">
                        <span
                            class="h-2.5 w-2.5 shrink-0 rounded-full"
                            :style="{ backgroundColor: p.color }"
                        ></span>
                        <span
                            class="min-w-0 truncate text-lg font-bold"
                            :style="{ color: p.color }"
                            >{{ p.name }}</span
                        >
                        <span
                            v-if="p.members"
                            class="min-w-0 truncate text-xs text-muted"
                            >{{ p.members }}</span
                        >
                        <span
                            class="ml-auto shrink-0 text-lg font-bold tabular-nums"
                            >{{ roundTotal(p.id) }}</span
                        >
                    </div>
                    <label
                        v-for="(f, i) in fields"
                        :key="f.key"
                        class="flex min-h-[48px] items-center gap-2"
                    >
                        <span
                            v-if="f.color"
                            class="h-2.5 w-2.5 shrink-0 rounded-full"
                            :style="{ backgroundColor: f.color }"
                        ></span>
                        <span class="min-w-0 flex-1">{{ f.label }}</span>
                        <input
                            type="number"
                            inputmode="numeric"
                            enterkeyhint="next"
                            :data-field="f.key"
                            :value="values[p.id]?.[f.key] ?? ''"
                            class="no-spinner h-11 w-24 shrink-0 rounded-lg border-border-strong bg-surface-inset px-3 text-right text-xl font-bold focus:border-primary focus:ring-primary"
                            :style="{ color: p.color }"
                            @input="
                                emit(
                                    'edit',
                                    p.id,
                                    f.key,
                                    ($event.target as HTMLInputElement).value,
                                )
                            "
                            @focus="lastField = f.key"
                            @keydown.enter.prevent="onEnter(i)"
                        />
                    </label>
                    <div class="mt-1 flex gap-2">
                        <!-- pointerdown.prevent keeps the field focused, so
                             the keyboard stays up -->
                        <SecondaryButton
                            class="min-h-[48px] w-12 justify-center text-lg"
                            title="Make this score negative"
                            aria-label="Make this score negative"
                            @pointerdown.prevent
                            @click="flipSign"
                            >±</SecondaryButton
                        >
                        <PrimaryButton
                            type="button"
                            class="min-h-[48px] min-w-0 flex-1 justify-center text-base"
                            @pointerdown.prevent
                            @click="next"
                            ><span class="truncate">{{
                                nextPlayer
                                    ? `Next: ${nextPlayer.name}`
                                    : 'Finish round'
                            }}</span></PrimaryButton
                        >
                    </div>
                </div>
                <button
                    v-else
                    type="button"
                    class="flex min-h-[48px] w-full items-center gap-2 border-b border-border px-4 text-left"
                    :disabled="!p.editable"
                    @pointerdown.prevent
                    @click="goTo(p.id)"
                >
                    <span
                        class="h-2.5 w-2.5 shrink-0 rounded-full"
                        :style="{ backgroundColor: p.color }"
                    ></span>
                    <span class="min-w-0 truncate font-semibold">{{
                        p.name
                    }}</span>
                    <span
                        v-if="entered(p.id)"
                        class="ml-auto shrink-0 font-bold tabular-nums"
                        >{{ roundTotal(p.id) }}</span
                    >
                    <span v-else class="ml-auto shrink-0 text-sm text-muted"
                        >Not entered</span
                    >
                </button>
            </template>
        </div>
    </div>
</template>
